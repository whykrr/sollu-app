<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\ShiftCashLogType;
use App\Enums\ShiftStatus;
use App\Models\Sales\ShiftCashLog;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ApproveRejectCashTransactionService
{
    public function __construct(
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    public function approve(CashTransaction $cashTx, User $approver, bool $loadRelations = true): CashTransaction
    {
        if ($cashTx->business_id !== $approver->business_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi kas ini.');
        }

        if (! $approver->is_root_user && $cashTx->created_by === $approver->id) {
            abort(403, 'Pelanggaran SoD: Pembuat transaksi kas tidak dapat menyetujui pengajuannya sendiri.');
        }

        return DB::transaction(function () use ($cashTx, $approver, $loadRelations): CashTransaction {
            /** @var CashTransaction $locked */
            $locked = CashTransaction::with(['category:id,name', 'shift:id,status'])
                ->where('id', $cashTx->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== CashFlowStatusEnum::PendingApproval) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya transaksi kas berstatus Menunggu Persetujuan yang dapat disetujui.',
                ]);
            }

            $shiftCashLogId = $locked->shift_cash_log_id;
            if ($locked->shift_id && ! $shiftCashLogId) {
                $shift = $locked->shift;
                if ($shift && $shift->status === ShiftStatus::Open) {
                    $typeVal = $locked->type instanceof CashFlowTypeEnum ? $locked->type->value : (string) $locked->type;
                    $log = ShiftCashLog::create([
                        'id' => (string) Str::uuid(),
                        'shift_id' => $shift->id,
                        'type' => $typeVal === CashFlowTypeEnum::CashIn->value
                            ? ShiftCashLogType::CashIn->value
                            : ShiftCashLogType::CashOut->value,
                        'amount' => $locked->amount,
                        'description' => trim("[Backoffice {$locked->reference_number}] ".($locked->category?->name ?? '')),
                    ]);
                    $shiftCashLogId = $log->id;
                }
            }

            $locked->update([
                'status' => CashFlowStatusEnum::Posted,
                'shift_cash_log_id' => $shiftCashLogId,
                'approved_by' => $approver->id,
                'approved_at' => now(),
                'updated_by' => $approver->id,
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'cash_flow.approved',
                description: "Transaksi kas {$locked->reference_number} disetujui oleh {$approver->name}.",
                subject: $locked,
                causer: $approver,
                businessId: $locked->business_id,
                outletId: $locked->outlet_id,
            );

            return $loadRelations
                ? $locked->fresh(['category', 'paymentMethod', 'outlet', 'shift', 'creator', 'approver'])
                : $locked;
        });
    }

    public function reject(
        CashTransaction $cashTx,
        User $approver,
        string $reason,
        bool $loadRelations = true
    ): CashTransaction {
        if ($cashTx->business_id !== $approver->business_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi kas ini.');
        }

        if (! $approver->is_root_user && $cashTx->created_by === $approver->id) {
            abort(403, 'Pelanggaran SoD: Pembuat transaksi kas tidak dapat menolak pengajuannya sendiri.');
        }

        return DB::transaction(function () use ($cashTx, $approver, $reason, $loadRelations): CashTransaction {
            /** @var CashTransaction $locked */
            $locked = CashTransaction::where('id', $cashTx->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CashFlowStatusEnum::PendingApproval) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya transaksi kas berstatus Menunggu Persetujuan yang dapat ditolak.',
                ]);
            }

            $locked->update([
                'status' => CashFlowStatusEnum::Rejected,
                'rejected_by' => $approver->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
                'updated_by' => $approver->id,
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'cash_flow.rejected',
                description: "Transaksi kas {$locked->reference_number} ditolak oleh {$approver->name}. Alasan: {$reason}",
                subject: $locked,
                causer: $approver,
                businessId: $locked->business_id,
                outletId: $locked->outlet_id,
                properties: ['reason' => $reason]
            );

            return $loadRelations
                ? $locked->fresh(['category', 'paymentMethod', 'outlet', 'creator', 'rejector'])
                : $locked;
        });
    }
}
