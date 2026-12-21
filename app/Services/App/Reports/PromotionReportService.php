<?php

namespace App\Services\App\Reports;

use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class PromotionReportService
{
    /**
     * Dapatkan Laporan Promosi lengkap dengan ringkasan KPI dan data terpaginasi.
     *
     * @param  array<string>  $outletIds
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getReport(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        array $filters = []
    ): array {
        $outletIds = array_values(array_filter($outletIds));
        $includeSummary = (bool) ($filters['include_summary'] ?? true);

        return [
            'summary' => $includeSummary ? $this->getSummary($businessId, $outletIds, $startDate, $endDate) : null,
            'promotions' => $this->getPaginatedReport($businessId, $outletIds, $startDate, $endDate, $filters),
        ];
    }

    /**
     * Dapatkan ringkasan KPI penggunaan promosi.
     *
     * @param  array<string>  $outletIds
     * @return array<string, float|int>
     */
    public function getSummary(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $outletIds = array_values(array_filter($outletIds));

        $result = DB::table('transaction_promos')
            ->join('transactions', 'transaction_promos.transaction_id', '=', 'transactions.id')
            ->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->join('promotions', 'transaction_promos.promo_id', '=', 'promotions.id')
            ->where('outlets.business_id', $businessId)
            ->where('promotions.business_id', $businessId)
            ->where('transactions.status', 'completed')
            ->whereBetween('transactions.created_at', [$startDate, $endDate])
            ->when(! empty($outletIds), function ($query) use ($outletIds) {
                $query->whereIn('transactions.outlet_id', $outletIds);
            })
            ->selectRaw('
                COUNT(transaction_promos.id) as total_usage,
                COALESCE(SUM(transaction_promos.discount_amount), 0) as total_discount_given,
                COUNT(DISTINCT promotions.id) as total_active_promos
            ')
            ->first();

        return [
            'total_usage' => (int) ($result?->total_usage ?? 0),
            'total_discount_given' => (float) ($result?->total_discount_given ?? 0),
            'total_active_promos' => (int) ($result?->total_active_promos ?? 0),
        ];
    }

    /**
     * Resolve whitelisted sort column and direction.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function resolveSort(?string $sort, ?string $direction): array
    {
        $allowed = [
            'promo_name' => 'promotions.name',
            'promo_type' => 'promotions.discount_type',
            'total_usage' => 'total_usage',
            'total_discount_given' => 'total_discount_given',
        ];

        if ($sort === null || ! array_key_exists($sort, $allowed)) {
            return ['total_usage', 'total_usage', 'desc'];
        }

        $normalizedDirection = strtolower((string) $direction) === 'asc' ? 'asc' : 'desc';

        return [$sort, $allowed[$sort], $normalizedDirection];
    }

    /**
     * Dapatkan data daftar promosi terpaginasi.
     *
     * @param  array<string>  $outletIds
     * @param  array<string, mixed>  $filters
     */
    public function getPaginatedReport(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        array $filters = []
    ): LengthAwarePaginator {
        $outletIds = array_values(array_filter($outletIds));
        $perPage = max(1, min(100, (int) ($filters['perpage'] ?? 20)));
        $search = trim((string) ($filters['search'] ?? ''));
        [, $sortColumn, $direction] = $this->resolveSort(
            $filters['sort'] ?? null,
            $filters['direction'] ?? null
        );

        $paginator = DB::table('transaction_promos')
            ->join('transactions', 'transaction_promos.transaction_id', '=', 'transactions.id')
            ->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->join('promotions', 'transaction_promos.promo_id', '=', 'promotions.id')
            ->where('outlets.business_id', $businessId)
            ->where('promotions.business_id', $businessId)
            ->where('transactions.status', 'completed')
            ->whereBetween('transactions.created_at', [$startDate, $endDate])
            ->when(! empty($outletIds), function ($query) use ($outletIds) {
                $query->whereIn('transactions.outlet_id', $outletIds);
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($sub) use ($search) {
                    $sub->whereLike('promotions.name', "%{$search}%")
                        ->orWhereLike('promotions.promo_code', "%{$search}%");
                });
            })
            ->select(
                'promotions.id as promo_id',
                'promotions.name as promo_name',
                'promotions.discount_type as promo_type',
                DB::raw('COUNT(transaction_promos.id) as total_usage'),
                DB::raw('COALESCE(SUM(transaction_promos.discount_amount), 0) as total_discount_given')
            )
            ->groupBy('promotions.id', 'promotions.name', 'promotions.discount_type')
            ->orderBy($sortColumn, $direction)
            ->orderBy('promotions.id', 'asc')
            ->paginate($perPage)
            ->withQueryString();

        $paginator->getCollection()->transform(function ($item) {
            return (object) [
                'promo_id' => (string) $item->promo_id,
                'promo_name' => (string) $item->promo_name,
                'promo_type' => (string) $item->promo_type,
                'total_usage' => (int) $item->total_usage,
                'total_discount_given' => (float) $item->total_discount_given,
            ];
        });

        return $paginator;
    }
}
