<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\CashFlowSourceEnum;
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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateCashTransactionService
{
    public function __construct(
        private readonly CashFlowSettingResolver $settingResolver,
        private readonly CashFlowNumberService $numberService,
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(
        array $data,
        User $actor,
        ?UploadedFile $attachment = null,
        bool $loadRelations = true,
        CashFlowSourceEnum $source = CashFlowSourceEnum::Manual,
        bool $autoPostFromSystem = false,
    ): CashTransaction {
        $outlet = Outlet::where('business_id', $actor->business_id)
            ->select(['id', 'business_id', 'name', 'slug', 'is_stock_frozen'])
            ->find($data['outlet_id']);

        if (! $outlet) {
            throw ValidationException::withMessages([
                'outlet_id' => 'Outlet tidak ditemukan atau tidak tersedia untuk bisnis ini.',
            ]);
        }

        $settings = $this->settingResolver->resolve($outlet);

        $category = CashCategory::where('business_id', $actor->business_id)
            ->where('is_active', true)
            ->find($data['cash_category_id']);

        if (! $category) {
            throw ValidationException::withMessages([
                'cash_category_id' => 'Kategori kas tidak valid atau sudah nonaktif.',
            ]);
        }

        $type = $category->type instanceof CashFlowTypeEnum
            ? $category->type->value
            : (string) $category->type;

        $amount = round((float) $data['amount'], 4);
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal transaksi kas harus lebih besar dari 0.',
            ]);
        }

        // Attachment threshold check
        $attachmentThreshold = (float) $settings['attachment_threshold_amount'];
        $attachmentRequired = $settings['require_attachment']
            && ($attachmentThreshold <= 0 || $amount >= $attachmentThreshold);

        $action = (string) ($data['action'] ?? 'post'); // draft | submit_approval | post
        if (! $autoPostFromSystem && $action !== 'draft' && $attachmentRequired && ! $attachment) {
            throw ValidationException::withMessages([
                'attachment' => 'Lampiran bukti transaksi wajib diunggah sesuai pengaturan outlet.',
            ]);
        }

        $paymentMethod = null;
        if (! empty($data['payment_method_id'])) {
            $paymentMethod = PaymentMethod::where('business_id', $actor->business_id)
                ->where('is_active', true)
                ->find($data['payment_method_id']);

            if (! $paymentMethod) {
                throw ValidationException::withMessages([
                    'payment_method_id' => 'Metode pembayaran / sumber dana tidak valid.',
                ]);
            }
        }

        $linkToShift = filter_var($data['link_to_active_shift'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $targetShift = null;

        if ($linkToShift) {
            if (! $settings['allow_link_to_active_shift']) {
                throw ValidationException::withMessages([
                    'link_to_active_shift' => 'Penautan kas ke Shift Kasir tidak diaktifkan pada pengaturan outlet.',
                ]);
            }

            if (! $paymentMethod || strtolower((string) $paymentMethod->type) !== 'cash') {
                throw ValidationException::withMessages([
                    'payment_method_id' => 'Penautan ke laci Shift Kasir hanya diperbolehkan untuk sumber dana Tunai.',
                ]);
            }

            $shiftQuery = Shift::where('outlet_id', $outlet->id)
                ->where('status', ShiftStatus::Open->value);

            if (! empty($data['shift_id'])) {
                $shiftQuery->where('id', $data['shift_id']);
            }

            $targetShift = $shiftQuery->latest('created_at')->first();
            if (! $targetShift) {
                throw ValidationException::withMessages([
                    'shift_id' => 'Tidak ada shift kasir yang sedang terbuka di outlet ini.',
                ]);
            }
        }

        // Determine SoD approval requirement
        $canApprove = $actor->is_root_user || $actor->can(PermissionEnum::CASH_FLOW_APPROVE->value);
        $approvalThreshold = (float) $settings['approval_threshold_amount'];
        $needsApproval = $type === CashFlowTypeEnum::CashOut->value
            && $settings['require_approval']
            && ($approvalThreshold <= 0 || $amount >= $approvalThreshold);

        $requiresApproval = ! $autoPostFromSystem && (
            $action === 'submit_approval'
            || ($action === 'post' && $needsApproval && ! $canApprove)
        );

        $status = match (true) {
            $autoPostFromSystem => CashFlowStatusEnum::Posted,
            $action === 'draft' => CashFlowStatusEnum::Draft,
            $requiresApproval => CashFlowStatusEnum::PendingApproval,
            default => CashFlowStatusEnum::Posted,
        };

        $attachmentPath = null;
        if ($attachment) {
            $attachmentPath = $attachment->store("cash-flows/{$actor->business_id}", 'public');
        }

        return DB::transaction(function () use (
            $data,
            $outlet,
            $actor,
            $category,
            $paymentMethod,
            $targetShift,
            $type,
            $amount,
            $status,
            $requiresApproval,
            $attachmentPath,
            $loadRelations,
            $source
        ): CashTransaction {
            $transactionDate = ! empty($data['transaction_date'])
                ? Carbon::parse((string) $data['transaction_date'])
                : now();

            $referenceNumber = $this->numberService->generate($outlet, $transactionDate);

            $shiftCashLogId = null;
            if ($targetShift && $status === CashFlowStatusEnum::Posted) {
                $shiftLog = ShiftCashLog::create([
                    'id' => (string) Str::uuid(),
                    'shift_id' => $targetShift->id,
                    'type' => $type === CashFlowTypeEnum::CashIn->value
                        ? ShiftCashLogType::CashIn->value
                        : ShiftCashLogType::CashOut->value,
                    'amount' => $amount,
                    'description' => trim("[Backoffice {$referenceNumber}] {$category->name}".(! empty($data['description']) ? " - {$data['description']}" : '')),
                ]);
                $shiftCashLogId = $shiftLog->id;
            }

            $cashTx = CashTransaction::create([
                'id' => (string) Str::uuid(),
                'business_id' => $outlet->business_id,
                'outlet_id' => $outlet->id,
                'cash_category_id' => $category->id,
                'payment_method_id' => $paymentMethod?->id,
                'shift_id' => $targetShift?->id,
                'shift_cash_log_id' => $shiftCashLogId,
                'reference_number' => $referenceNumber,
                'type' => $type,
                'source' => $source,
                'transaction_date' => $transactionDate,
                'amount' => $amount,
                'counterparty_name' => $data['counterparty_name'] ?? null,
                'description' => $data['description'] ?? null,
                'attachment_path' => $attachmentPath,
                'status' => $status,
                'requires_approval' => $requiresApproval,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'cash_flow.created',
                description: "Pencatatan {$category->type->label()} ({$referenceNumber}) sebesar Rp ".number_format($amount, 0, ',', '.')." oleh {$actor->name}.",
                subject: $cashTx,
                causer: $actor,
                businessId: $outlet->business_id,
                outletId: $outlet->id,
                properties: [
                    'type' => $type,
                    'amount' => $amount,
                    'status' => $status->value,
                    'linked_shift_id' => $targetShift?->id,
                ]
            );

            return $loadRelations
                ? $cashTx->fresh(['category', 'paymentMethod', 'outlet', 'shift', 'creator'])
                : $cashTx;
        });
    }
}
