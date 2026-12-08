<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\TransactionStatus;
use App\Models\Sales\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApproveRejectSalesInvoiceService
{
    public function __construct(
        private readonly IssueSalesInvoiceService $issueService,
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    public function approve(Transaction $transaction, User $approver, bool $loadRelations = true): Transaction
    {
        if ($transaction->outlet?->business_id !== $approver->business_id) {
            abort(403, 'Anda tidak memiliki akses ke faktur ini.');
        }

        if (! $approver->is_root_user && $transaction->created_by === $approver->id) {
            abort(403, 'Pelanggaran SoD: Pembuat faktur tidak dapat menyetujui transaksinya sendiri.');
        }

        if ($transaction->status !== TransactionStatus::PendingApproval) {
            throw ValidationException::withMessages([
                'status' => 'Hanya faktur dengan status Menunggu Persetujuan yang dapat disetujui.',
            ]);
        }

        return $this->issueService->execute($transaction, $approver, approvedBy: $approver, loadRelations: $loadRelations);
    }

    public function reject(Transaction $transaction, User $approver, string $reason, bool $loadRelations = true): Transaction
    {
        if ($transaction->business_id !== $approver->business_id && $transaction->outlet?->business_id !== $approver->business_id) {
            abort(403, 'Anda tidak memiliki akses ke faktur ini.');
        }

        if (! $approver->is_root_user && $transaction->created_by === $approver->id) {
            abort(403, 'Pelanggaran SoD: Pembuat faktur tidak dapat menolak transaksinya sendiri.');
        }

        return DB::transaction(function () use ($transaction, $approver, $reason, $loadRelations): Transaction {
            /** @var Transaction $locked */
            $locked = Transaction::with(['outlet:id,business_id,name', 'invoice'])
                ->where('id', $transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== TransactionStatus::PendingApproval) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya faktur dengan status Menunggu Persetujuan yang dapat ditolak.',
                ]);
            }

            $locked->status = TransactionStatus::Cancelled;
            $locked->updated_by = $approver->id;
            $locked->save();

            if ($locked->invoice) {
                $locked->invoice->update([
                    'status' => TransactionStatus::Cancelled,
                    'rejected_by' => $approver->id,
                    'rejected_at' => now(),
                    'rejection_reason' => $reason,
                ]);
            }

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'sales_invoice.rejected',
                description: "Faktur {$locked->transaction_number} ditolak oleh {$approver->name}. Alasan: {$reason}",
                subject: $locked,
                causer: $approver,
                businessId: $approver->business_id,
                outletId: $locked->outlet_id,
                properties: ['reason' => $reason]
            );

            return $loadRelations
                ? $locked->fresh(['invoice', 'customer', 'outlet'])
                : $locked;
        });
    }
}
