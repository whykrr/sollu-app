<?php

namespace App\Services\App\Reports;

use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class ProductReportService
{
    /**
     * Get complete product sales report with summary KPIs and paginated list.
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
            'products' => $this->getPaginatedReport($businessId, $outletIds, $startDate, $endDate, $filters),
        ];
    }

    /**
     * Get aggregated KPI summary for product sales.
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

        $result = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->join('products', 'transaction_items.product_id', '=', 'products.id')
            ->where('outlets.business_id', $businessId)
            ->where('products.business_id', $businessId)
            ->where('transactions.status', 'completed')
            ->whereBetween('transactions.created_at', [$startDate, $endDate])
            ->when(! empty($outletIds), function ($query) use ($outletIds) {
                $query->whereIn('transactions.outlet_id', $outletIds);
            })
            ->selectRaw('
                COALESCE(SUM(transaction_items.qty), 0) as total_qty,
                COALESCE(SUM(transaction_items.subtotal), 0) as total_sales,
                COUNT(DISTINCT transaction_items.product_id) as total_products
            ')
            ->first();

        return [
            'total_qty' => (float) ($result->total_qty ?? 0),
            'total_sales' => (float) ($result->total_sales ?? 0),
            'total_products' => (int) ($result->total_products ?? 0),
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
            'product_name' => 'product_name',
            'category_name' => 'category_name',
            'total_qty' => 'total_qty',
            'total_sales' => 'total_sales',
        ];

        if ($sort === null || ! array_key_exists($sort, $allowed)) {
            return ['total_qty', 'total_qty', 'desc'];
        }

        $normalizedDirection = strtolower((string) $direction) === 'asc' ? 'asc' : 'desc';

        return [$sort, $allowed[$sort], $normalizedDirection];
    }

    /**
     * Get paginated product performance list.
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

        $paginator = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->join('products', 'transaction_items.product_id', '=', 'products.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->where('outlets.business_id', $businessId)
            ->where('products.business_id', $businessId)
            ->where('transactions.status', 'completed')
            ->whereBetween('transactions.created_at', [$startDate, $endDate])
            ->when(! empty($outletIds), function ($query) use ($outletIds) {
                $query->whereIn('transactions.outlet_id', $outletIds);
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($sub) use ($search) {
                    $sub->whereLike('products.name', "%{$search}%")
                        ->orWhereLike('transaction_items.sku', "%{$search}%")
                        ->orWhereLike('product_categories.name', "%{$search}%");
                });
            })
            ->selectRaw("
                products.id as product_id,
                products.name as product_name,
                COALESCE(product_categories.name, 'Tanpa Kategori') as category_name,
                COALESCE(SUM(transaction_items.qty), 0) as total_qty,
                COALESCE(SUM(transaction_items.subtotal), 0) as total_sales
            ")
            ->groupBy('products.id', 'products.name', 'product_categories.name')
            ->orderBy($sortColumn, $direction)
            ->orderBy('products.id', 'asc')
            ->paginate($perPage)
            ->withQueryString();

        $paginator->getCollection()->transform(function ($item) {
            return (object) [
                'product_id' => (string) $item->product_id,
                'product_name' => (string) $item->product_name,
                'category_name' => (string) $item->category_name,
                'total_qty' => (float) $item->total_qty,
                'total_sales' => (float) $item->total_sales,
            ];
        });

        return $paginator;
    }
}
