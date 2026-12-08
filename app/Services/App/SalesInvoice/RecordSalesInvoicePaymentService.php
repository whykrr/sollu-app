<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Master\PaymentMethod;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordSalesInvoicePaymentService
{
    public function __construct(
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * Record a DP, installment, or full settlement payment on an issued invoice.
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(
        Transaction $transaction,
        array $data,
        User $actor,
        bool $skipAuditLog = false,
        bool $loadRelations = true
    ): Transaction {
        return DB::transaction(function () use ($transaction, $data, $actor, $skipAuditLog, $loadRelations) {
            /** @var Transaction $locked */
            $locked = $transaction->relationLoaded('outlet') && $transaction->relationLoaded('invoice') && $skipAuditLog
                ? $transaction
                : Transaction::with(['outlet:id,business_id,name', 'invoice'])
                    ->where('id', $transaction->id)
                    ->lockForUpdate()
                    ->firstOrFail();

            if ($locked->business_id !== $actor->business_id && $locked->outlet?->business_id !== $actor->business_id) {
                abort(403, 'Anda tidak memiliki akses ke faktur ini.');
            }

            if ($locked->status !== TransactionStatus::Completed) {
                throw ValidationException::withMessages([
                    'amount' => 'Pembayaran hanya dapat dicatat pada faktur yang sudah diterbitkan.',
                ]);
            }

            if ($locked->payment_status === TransactionPaymentStatus::Paid) {
                throw ValidationException::withMessages([
                    'amount' => 'Faktur ini sudah lunas sepenuhnya.',
                ]);
            }

            $amount = round((float) ($data['amount'] ?? 0), 4);
            $changeAmount = max(0.0, round((float) ($data['change_amount'] ?? 0), 4));
            $netAmount = round($amount - $changeAmount, 4);

            if ($netAmount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Nominal pembayaran bersih harus lebih besar dari 0.',
                ]);
            }

            $balanceDue = (float) $locked->balance_due;
            if ($netAmount > $balanceDue + 0.01) {
                throw ValidationException::withMessages([
                    'amount' => 'Nominal pembayaran melebihi sisa tagihan (Rp '.number_format($balanceDue, 0, ',', '.').').',
                ]);
            }

            $paymentMethod = PaymentMethod::where('business_id', $actor->business_id)
                ->where('is_active', true)
                ->find($data['payment_method_id'] ?? '');

            if (! $paymentMethod) {
                throw ValidationException::withMessages([
                    'payment_method_id' => 'Metode pembayaran tidak valid atau tidak aktif.',
                ]);
            }

            $payment = TransactionPayment::create([
                'transaction_id' => $locked->id,
                'transaction_date' => $locked->transaction_date,
                'payment_method_id' => $paymentMethod->id,
                'amount' => $amount,
                'change_amount' => $changeAmount,
                'payment_reference' => $data['payment_reference'] ?? null,
                'payment_date' => ! empty($data['payment_date']) ? Carbon::parse((string) $data['payment_date']) : now(),
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            // Single aggregate query to prevent drift
            $totals = $locked->payments()
                ->selectRaw('COALESCE(SUM(amount), 0) as sum_amount, COALESCE(SUM(change_amount), 0) as sum_change')
                ->first();

            $totalPaid = max(0.0, round((float) ($totals?->sum_amount ?? 0) - (float) ($totals?->sum_change ?? 0), 4));
            $newBalanceDue = max(0.0, round((float) $locked->total - $totalPaid, 4));

            $paymentStatus = match (true) {
                $newBalanceDue <= 0.01 => TransactionPaymentStatus::Paid,
                $totalPaid > 0 => TransactionPaymentStatus::Partial,
                default => TransactionPaymentStatus::Unpaid,
            };

            $locked->total_paid = $totalPaid;
            $locked->balance_due = $paymentStatus === TransactionPaymentStatus::Paid ? 0.0 : $newBalanceDue;
            $locked->payment_status = $paymentStatus;
            $locked->updated_by = $actor->id;
            $locked->save();

            if (! $skipAuditLog) {
                $invoiceNum = $locked->invoice?->invoice_number ?? $locked->transaction_number;
                $this->auditLogger->log(
                    module: AuditModuleEnum::POS->value,
                    action: 'sales_invoice.payment_recorded',
                    description: "Pembayaran faktur {$invoiceNum} sebesar Rp ".number_format($netAmount, 0, ',', '.')." via {$paymentMethod->name}.",
                    subject: $locked,
                    causer: $actor,
                    businessId: $actor->business_id,
                    outletId: $locked->outlet_id,
                    properties: [
                        'payment_id' => $payment->id,
                        'amount' => $netAmount,
                        'payment_method' => $paymentMethod->name,
                        'payment_status' => $paymentStatus->value,
                        'balance_due' => (float) $locked->balance_due,
                    ]
                );
            }

            return $loadRelations
                ? $locked->fresh(['invoice', 'payments.paymentMethod', 'customer', 'outlet'])
                : $locked;
        });
    }
}
