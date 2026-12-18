<?php

declare(strict_types=1);

namespace App\Services\Pos\SyncV2;

use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\OutletDevice;
use App\Models\Sales\Transaction;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class PosDeviceTransactionHistoryService
{
    public function __construct(
        private readonly PosShiftRecoveryService $shiftRecoveryService,
    ) {}

    /**
     * Paginate historical transactions originating from the authenticated POS device,
     * across closed shifts, open shifts, or shiftless transactions.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginateForDevice(OutletDevice $device, array $filters): array
    {
        $isSingleDeviceOutlet = OutletDevice::where('outlet_id', $device->outlet_id)->count() <= 1;

        $query = Transaction::query()
            ->with(['items', 'payments', 'promos', 'creator:id,name'])
            ->where('outlet_id', $device->outlet_id)
            ->where(function (Builder $deviceQuery) use ($device, $isSingleDeviceOutlet): void {
                $deviceQuery->where('outlet_device_id', $device->id)
                    ->orWhereHas('shift', function (Builder $shiftQuery) use ($device): void {
                        $shiftQuery->where('outlet_device_id', $device->id);
                    });

                if ($isSingleDeviceOutlet) {
                    $deviceQuery->orWhere(function (Builder $legacyQuery): void {
                        $legacyQuery->whereNull('outlet_device_id')
                            ->where(function (Builder $shiftFallback): void {
                                $shiftFallback->whereNull('shift_id')
                                    ->orWhereHas('shift', function (Builder $shiftQuery): void {
                                        $shiftQuery->whereNull('outlet_device_id');
                                    });
                            });
                    });
                }
            });

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        if ($search !== '') {
            $lowerTerm = mb_strtolower($search);
            $query->where(function (Builder $searchQuery) use ($lowerTerm): void {
                $searchQuery->whereRaw('LOWER(transaction_number) LIKE ?', ["%{$lowerTerm}%"])
                    ->orWhereRaw('LOWER(COALESCE(promo_name, \'\')) LIKE ?', ["%{$lowerTerm}%"])
                    ->orWhereRaw('LOWER(COALESCE(notes, \'\')) LIKE ?', ["%{$lowerTerm}%"]);
            });
        }

        if (! empty($filters['date'])) {
            $parsedDate = Carbon::parse((string) $filters['date']);
            $query->whereBetween('transaction_date', [
                $parsedDate->copy()->startOfDay(),
                $parsedDate->copy()->endOfDay(),
            ]);
        }

        if (! empty($filters['channel'])) {
            $query->where('channel', (string) $filters['channel']);
        }

        if (! empty($filters['payment_method_id'])) {
            $paymentMethodId = (string) $filters['payment_method_id'];
            $query->whereHas('payments', function (Builder $paymentQuery) use ($paymentMethodId): void {
                $paymentQuery->where('payment_method_id', $paymentMethodId);
            });
        }

        $status = (string) ($filters['status'] ?? 'all');
        if ($status === 'void') {
            $query->where('status', TransactionStatus::Void->value);
        } elseif ($status === 'paid') {
            $query->where('status', '!=', TransactionStatus::Void->value)
                ->where('payment_status', TransactionPaymentStatus::Paid->value);
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 30)));

        $paginator = $query
            ->orderByDesc('transaction_date')
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'page', $page);

        $transactions = collect($paginator->items())
            ->map(fn (Transaction $tx): array => $this->shiftRecoveryService->serializeTransaction($tx))
            ->values()
            ->all();

        return [
            'transactions' => $transactions,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ];
    }
}
