<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ShiftCashLogType;
use App\Enums\ShiftStatus;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Transactions\CashCategory;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UpdateCashTransactionService
{
    public function __construct(
        private readonly CashFlowSettingResolver $settingResolver,
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(
        CashTransaction $cashTx,
        array $data,
        User $actor,
        ?UploadedFile $attachment = null,
        bool $loadRelations = true
    ): CashTransaction {
        return DB::transaction(function () use ($cashTx, $data, $actor, $attachment, $loadRelations): CashTransaction {
            /** @var CashTransaction $locked */
            $locked = CashTransaction::with('outlet:id,business_id,name,slug,is_stock_frozen')
                ->where('id', $cashTx->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->business_id !== $actor->business_id) {
                abort(403, 'Anda tidak memiliki akses ke transaksi kas ini.');
            }

            if (! in_array($locked->status, [CashFlowStatusEnum::Draft, CashFlowStatusEnum::PendingApproval], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya transaksi kas berstatus Draf atau Menunggu Persetujuan yang dapat diubah.',
                ]);
            }

            $outlet = $locked->outlet ?? Outlet::select(['id', 'business_id', 'name', 'slug', 'is_stock_frozen'])->findOrFail($locked->outlet_id);
            $settings = $this->settingResolver->resolve($outlet);

            $category = CashCategory::where('business_id', $actor->business_id)
                ->where('is_active', true)
                ->find($data['cash_category_id'] ?? $locked->cash_category_id);

            if (! $category) {
                throw ValidationException::withMessages([
                    'cash_category_id' => 'Kategori kas tidak valid atau sudah nonaktif.',
                ]);
            }

            $type = $category->type instanceof CashFlowTypeEnum ? $category->type->value : (string) $category->type;
            $amount = round((float) ($data['amount'] ?? $locked->amount), 4);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Nominal transaksi kas harus lebih besar dari 0.',
                ]);
            }

            $paymentMethod = null;
            $pmId = array_key_exists('payment_method_id', $data) ? $data['payment_method_id'] : $locked->payment_method_id;
            if (! empty($pmId)) {
                $paymentMethod = PaymentMethod::where('business_id', $actor->business_id)
                    ->where('is_active', true)
                    ->find($pmId);

                if (! $paymentMethod) {
                    throw ValidationException::withMessages([
                        'payment_method_id' => 'Metode pembayaran tidak valid.',
                    ]);
                }
            }

            $attachmentPath = $locked->attachment_path;
            if ($attachment) {
                if ($attachmentPath) {
                    Storage::disk('public')->delete($attachmentPath);
                }
                $attachmentPath = $attachment->store("cash-flows/{$actor->business_id}", 'public');
            }

            $action = (string) ($data['action'] ?? ($locked->status === CashFlowStatusEnum::PendingApproval ? 'submit_approval' : 'draft'));
            $attachmentThreshold = (float) $settings['attachment_threshold_amount'];
            $attachmentRequired = $settings['require_attachment'] && ($attachmentThreshold <= 0 || $amount >= $attachmentThreshold);
            if ($action !== 'draft' && $attachmentRequired && empty($attachmentPath)) {
                throw ValidationException::withMessages([
                    'attachment' => 'Lampiran bukti transaksi wajib diunggah sesuai pengaturan outlet.',
                ]);
            }

            $canApprove = $actor->is_root_user || $actor->can(PermissionEnum::CASH_FLOW_APPROVE->value);
            $approvalThreshold = (float) $settings['approval_threshold_amount'];
            $needsApproval = $type === CashFlowTypeEnum::CashOut->value
                && $settings['require_approval']
                && ($approvalThreshold <= 0 || $amount >= $approvalThreshold);

            $requiresApproval = $action === 'submit_approval'
                || ($action === 'post' && $needsApproval && ! $canApprove);

            $nextStatus = match (true) {
                $action === 'draft' => CashFlowStatusEnum::Draft,
                $requiresApproval => CashFlowStatusEnum::PendingApproval,
                default => CashFlowStatusEnum::Posted,
            };

            $linkToShift = filter_var($data['link_to_active_shift'] ?? ($locked->shift_id !== null), FILTER_VALIDATE_BOOLEAN);
            $targetShiftId = $locked->shift_id;
            $shiftCashLogId = $locked->shift_cash_log_id;

            if ($linkToShift) {
                if (! $settings['allow_link_to_active_shift'] || ! $paymentMethod || strtolower((string) $paymentMethod->type) !== 'cash') {
                    throw ValidationException::withMessages([
                        'link_to_active_shift' => 'Penautan ke Shift Kasir hanya valid untuk sumber dana Tunai saat pengaturan aktif.',
                    ]);
                }

                $targetShift = Shift::where('outlet_id', $outlet->id)
                    ->where('status', ShiftStatus::Open->value)
                    ->when($data['shift_id'] ?? $targetShiftId, fn ($q, $sid) => $q->where('id', $sid))
                    ->latest('created_at')
                    ->first();

                if (! $targetShift) {
                    throw ValidationException::withMessages([
                        'shift_id' => 'Tidak ada shift kasir terbuka di outlet ini.',
                    ]);
                }

                $targetShiftId = $targetShift->id;

                if ($nextStatus === CashFlowStatusEnum::Posted && ! $shiftCashLogId) {
                    $log = ShiftCashLog::create([
                        'id' => (string) Str::uuid(),
                        'shift_id' => $targetShift->id,
                        'type' => $type === CashFlowTypeEnum::CashIn->value ? ShiftCashLogType::CashIn->value : ShiftCashLogType::CashOut->value,
                        'amount' => $amount,
                        'description' => trim("[Backoffice {$locked->reference_number}] {$category->name}"),
                    ]);
                    $shiftCashLogId = $log->id;
                }
            } else {
                $targetShiftId = null;
            }

            $locked->update([
                'cash_category_id' => $category->id,
                'payment_method_id' => $paymentMethod?->id,
                'shift_id' => $targetShiftId,
                'shift_cash_log_id' => $shiftCashLogId,
                'type' => $type,
                'transaction_date' => ! empty($data['transaction_date']) ? Carbon::parse((string) $data['transaction_date']) : $locked->transaction_date,
                'amount' => $amount,
                'counterparty_name' => $data['counterparty_name'] ?? $locked->counterparty_name,
                'description' => $data['description'] ?? $locked->description,
                'attachment_path' => $attachmentPath,
                'status' => $nextStatus,
                'requires_approval' => $requiresApproval,
                'updated_by' => $actor->id,
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'cash_flow.updated',
                description: "Transaksi kas {$locked->reference_number} diperbarui oleh {$actor->name}.",
                subject: $locked,
                causer: $actor,
                businessId: $outlet->business_id,
                outletId: $outlet->id,
            );

            return $loadRelations
                ? $locked->fresh(['category', 'paymentMethod', 'outlet', 'shift', 'creator'])
                : $locked;
        });
    }
}
