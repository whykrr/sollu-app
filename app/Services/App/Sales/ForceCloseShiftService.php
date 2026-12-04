<?php

declare(strict_types=1);

namespace App\Services\App\Sales;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\ShiftCashLogType;
use App\Enums\ShiftStatus;
use App\Enums\TransactionStatus;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\Pos\PosNudgeQueueService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ForceCloseShiftService
{
    public function __construct(
        private readonly ActivityLoggerInterface $auditLogger,
        private readonly PosNudgeQueueService $nudgeQueue,
    ) {}

    /**
     * Calculate live cash & sales summary for a shift directly from server DB.
     *
     * @return array{
     *   opening_cash: float,
     *   cash_sales: float,
     *   non_cash_sales: float,
     *   total_sales: float,
     *   cash_in: float,
     *   cash_out: float,
     *   expected_cash: float,
     *   transaction_count: int
     * }
     */
    public function calculateLiveSummary(Shift $shift): array
    {
        $openingCash = (float) ($shift->opening_cash ?? 0);

        $transactions = Transaction::with(['payments.paymentMethod:id,type,name'])
            ->where('outlet_id', $shift->outlet_id)
            ->where('shift_id', $shift->id)
            ->whereIn('status', [TransactionStatus::Completed->value, 'paid'])
            ->get();

        $totalSales = 0.0;
        $cashSales = 0.0;
        $nonCashSales = 0.0;

        foreach ($transactions as $tx) {
            $txTotal = (float) ($tx->total ?? 0);
            $totalSales += $txTotal;

            if ($tx->payments->isEmpty()) {
                $cashSales += $txTotal;

                continue;
            }

            foreach ($tx->payments as $payment) {
                $netAmount = max(0.0, (float) $payment->amount - (float) $payment->change_amount);
                $method = $payment->paymentMethod;
                $isCash = $method === null
                    || strtolower((string) $method->type) === 'cash'
                    || str_contains(strtolower((string) $method->name), 'tunai');

                if ($isCash) {
                    $cashSales += $netAmount;
                } else {
                    $nonCashSales += $netAmount;
                }
            }
        }

        $cashLogs = ShiftCashLog::query()
            ->where('shift_id', $shift->id)
            ->get();

        $cashIn = 0.0;
        $cashOut = 0.0;
        foreach ($cashLogs as $log) {
            $type = $log->type instanceof \BackedEnum ? $log->type->value : (string) $log->type;
            if ($type === ShiftCashLogType::CashIn->value) {
                $cashIn += (float) $log->amount;
            } elseif ($type === ShiftCashLogType::CashOut->value) {
                $cashOut += (float) $log->amount;
            }
        }

        $expectedCash = round($openingCash + $cashSales + ($cashIn - $cashOut), 4);

        return [
            'opening_cash' => round($openingCash, 4),
            'cash_sales' => round($cashSales, 4),
            'non_cash_sales' => round($nonCashSales, 4),
            'total_sales' => round($totalSales, 4),
            'cash_in' => round($cashIn, 4),
            'cash_out' => round($cashOut, 4),
            'expected_cash' => $expectedCash,
            'transaction_count' => $transactions->count(),
        ];
    }

    /**
     * Force-close an open shift from Backoffice Web (e.g. when the POS device is lost/broken).
     *
     * @param  array<string, mixed>  $data
     */
    public function forceClose(Shift $shift, User $actor, array $data): Shift
    {
        $closedShift = DB::transaction(function () use ($shift, $actor, $data): Shift {
            $locked = Shift::with(['outlet', 'outletDevice'])
                ->where('id', $shift->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentStatus = $locked->status instanceof \BackedEnum
                ? $locked->status->value
                : (string) $locked->status;

            if ($currentStatus === ShiftStatus::Closed->value) {
                throw new InvalidArgumentException('Shift ini sudah dalam status ditutup.');
            }

            $summary = $this->calculateLiveSummary($locked);

            $closingCash = max(0.0, (float) ($data['closing_cash'] ?? 0));
            $retainedCash = min($closingCash, max(0.0, (float) ($data['retained_cash'] ?? 0)));
            if (
                ! array_key_exists('retained_cash', $data)
                && array_key_exists('deposited_cash', $data)
                && $data['deposited_cash'] !== null
            ) {
                $depositedCash = min($closingCash, max(0.0, (float) $data['deposited_cash']));
                $retainedCash = max(0.0, round($closingCash - $depositedCash, 4));
            } else {
                $depositedCash = max(0.0, round($closingCash - $retainedCash, 4));
            }

            $rawNote = trim((string) ($data['closing_note'] ?? ''));
            $closingNote = str_starts_with($rawNote, '[TUTUP PAKSA')
                ? $rawNote
                : '[TUTUP PAKSA BACKOFFICE] '.$rawNote;

            $locked->update([
                'closing_cash' => $closingCash,
                'retained_cash' => $retainedCash,
                'deposited_cash' => $depositedCash,
                'expected_cash' => $summary['expected_cash'],
                'total_sales' => $summary['total_sales'],
                'closing_note' => $closingNote,
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'status' => ShiftStatus::Closed->value,
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'shift.force_closed',
                description: "Tutup paksa shift #{$locked->shift_number} dari Backoffice dengan kas aktual Rp ".number_format($closingCash, 0, ',', '.'),
                subject: $locked,
                causer: $actor,
                businessId: $locked->outlet?->business_id ?? $actor->business_id,
                outletId: $locked->outlet_id,
                properties: [
                    'shift_number' => $locked->shift_number,
                    'outlet_device_id' => $locked->outlet_device_id,
                    'device_name' => $locked->outletDevice?->device_name,
                    'closing_cash' => $closingCash,
                    'expected_cash' => $summary['expected_cash'],
                    'retained_cash' => $retainedCash,
                    'deposited_cash' => $depositedCash,
                    'closing_note' => $closingNote,
                ]
            );

            return $locked->fresh(['user:id,name,email', 'outlet:id,name', 'outletDevice:id,device_name,device_type', 'closedBy:id,name']) ?? $locked;
        });

        try {
            $this->nudgeQueue->queueSignal($closedShift->outlet_id, 'shift');
        } catch (\Throwable) {
            // Best-effort broadcast nudge must never fail shift closure
        }

        return $closedShift;
    }
}
