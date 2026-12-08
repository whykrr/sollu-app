<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\ShiftStatus;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoidCashTransactionService
{
    public function __construct(
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    public function execute(
        CashTransaction $cashTx,
        User $actor,
        string $reason,
        bool $loadRelations = true
    ): CashTransaction {
        return DB::transaction(function () use ($cashTx, $actor, $reason, $loadRelations): CashTransaction {
            /** @var CashTransaction $locked */
            $locked = CashTransaction::with('shift')
                ->where('id', $cashTx->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->business_id !== $actor->business_id) {
                abort(403, 'Anda tidak memiliki akses ke transaksi kas ini.');
            }

            if ($locked->status === CashFlowStatusEnum::Void) {
                throw ValidationException::withMessages([
                    'status' => 'Transaksi kas ini sudah dibatalkan (Void).',
                ]);
            }

            if ($locked->status !== CashFlowStatusEnum::Posted) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya transaksi kas berstatus Tercatat yang dapat di-Void.',
                ]);
            }

            // Protect closed shift cash drawer reconciliation integrity
            $logIdToDelete = null;
            if ($locked->shift_cash_log_id) {
                $shift = $locked->shift ?? Shift::find($locked->shift_id);
                if ($shift && $shift->status !== ShiftStatus::Open) {
                    throw ValidationException::withMessages([
                        'shift_id' => 'Transaksi kas ini tertaut dengan Shift Kasir yang sudah ditutup sehingga tidak dapat di-Void demi menjaga integritas rekonsiliasi kas.',
                    ]);
                }

                $logIdToDelete = $locked->shift_cash_log_id;
            }

            $locked->update([
                'shift_cash_log_id' => null,
                'status' => CashFlowStatusEnum::Void,
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'void_reason' => $reason,
                'updated_by' => $actor->id,
            ]);

            if ($logIdToDelete) {
                ShiftCashLog::where('id', $logIdToDelete)->delete();
            }

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'cash_flow.voided',
                description: "Transaksi kas {$locked->reference_number} dibatalkan (Void) oleh {$actor->name}. Alasan: {$reason}",
                subject: $locked,
                causer: $actor,
                businessId: $locked->business_id,
                outletId: $locked->outlet_id,
                properties: ['reason' => $reason]
            );

            return $loadRelations
                ? $locked->fresh(['category', 'paymentMethod', 'outlet', 'creator', 'voider'])
                : $locked;
        });
    }
}
