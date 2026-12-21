<?php

namespace App\Services\App\Reports;

use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class StockAssetReportService
{
    /**
     * Resolve whitelisted sort column and direction (cost columns gated by $canViewCost).
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function resolveSort(?string $sort, ?string $direction, bool $canViewCost = true): array
    {
        $allowed = [
            'item_name' => 'item_name',
            'item_type' => 'item_type',
            'starting_stock' => 'starting_stock',
            'stock_in' => 'stock_in',
            'stock_out' => 'stock_out',
            'closing_stock' => 'closing_stock',
        ];

        if ($canViewCost) {
            $allowed['closing_asset_value'] = 'closing_asset_value';
        }

        if ($sort === null || ! array_key_exists($sort, $allowed)) {
            return ['item_name', 'item_name', 'asc'];
        }

        $normalizedDirection = strtolower((string) $direction) === 'desc' ? 'desc' : 'asc';

        return [$sort, $allowed[$sort], $normalizedDirection];
    }

    /**
     * Dapatkan Laporan Lengkap Stok & Valuasi Aset Persediaan untuk periode tertentu.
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
        array $filters = [],
        bool $canViewCost = true
    ): array {
        $outletIds = array_values(array_filter($outletIds));
        $includeSummary = (bool) ($filters['include_summary'] ?? true);

        return [
            'summary' => $includeSummary ? $this->getValuationSummary($businessId, $outletIds, $startDate, $endDate, $canViewCost) : null,
            'items' => $this->getPaginatedReport($businessId, $outletIds, $startDate, $endDate, $filters, $canViewCost),
        ];
    }

    /**
     * Dapatkan data tabular terpaginasi untuk Laporan Stok & Valuasi Aset Persediaan.
     *
     * @param  array<string>  $outletIds
     * @param  array<string, mixed>  $filters
     */
    public function getPaginatedReport(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        array $filters = [],
        bool $canViewCost = true
    ): LengthAwarePaginator {
        $outletIds = array_values(array_filter($outletIds));
        $perPage = max(1, min(100, (int) ($filters['perpage'] ?? 20)));
        $search = trim((string) ($filters['search'] ?? ''));
        [, $sortColumn, $direction] = $this->resolveSort(
            $filters['sort'] ?? null,
            $filters['direction'] ?? null,
            $canViewCost
        );

        $balancesSub = DB::table('inventory_balances')
            ->where('inventory_balances.business_id', $businessId)
            ->when(! empty($outletIds), fn ($q) => $q->whereIn('inventory_balances.outlet_id', $outletIds))
            ->select(
                'inventory_balances.inventory_item_id',
                DB::raw('SUM(inventory_balances.current_stock) as current_stock'),
                DB::raw('AVG(inventory_balances.average_cost) as average_cost'),
                DB::raw('SUM(inventory_balances.total_value) as total_value')
            )
            ->groupBy('inventory_balances.inventory_item_id');

        $movementsInPeriodSub = DB::table('inventory_movements')
            ->where('inventory_movements.business_id', $businessId)
            ->when(! empty($outletIds), fn ($q) => $q->whereIn('inventory_movements.outlet_id', $outletIds))
            ->whereBetween('inventory_movements.effective_at', [$startDate, $endDate])
            ->select(
                'inventory_movements.inventory_item_id',
                DB::raw('SUM(CASE WHEN inventory_movements.qty_change > 0 THEN inventory_movements.qty_change ELSE 0 END) as qty_in'),
                DB::raw('SUM(CASE WHEN inventory_movements.qty_change < 0 THEN ABS(inventory_movements.qty_change) ELSE 0 END) as qty_out'),
                DB::raw('SUM(CASE WHEN inventory_movements.qty_change > 0 THEN inventory_movements.total_cost ELSE 0 END) as cost_in'),
                DB::raw('SUM(CASE WHEN inventory_movements.qty_change < 0 THEN inventory_movements.total_cost ELSE 0 END) as cost_out')
            )
            ->groupBy('inventory_movements.inventory_item_id');

        $movementsAfterPeriodSub = DB::table('inventory_movements')
            ->where('inventory_movements.business_id', $businessId)
            ->when(! empty($outletIds), fn ($q) => $q->whereIn('inventory_movements.outlet_id', $outletIds))
            ->where('inventory_movements.effective_at', '>', $endDate)
            ->select(
                'inventory_movements.inventory_item_id',
                DB::raw('SUM(inventory_movements.qty_change) as net_change_after')
            )
            ->groupBy('inventory_movements.inventory_item_id');

        $closingCutoffSub = $this->buildHistoricalValuationSubquery($businessId, $outletIds, $endDate, inclusive: true);
        $startingCutoffSub = $this->buildHistoricalValuationSubquery($businessId, $outletIds, $startDate, inclusive: false);

        $closingStockExpr = '(COALESCE(bal.current_stock, 0) - COALESCE(after_mov.net_change_after, 0))';
        $qtyInExpr = 'COALESCE(in_mov.qty_in, 0)';
        $qtyOutExpr = 'COALESCE(in_mov.qty_out, 0)';
        $startingStockExpr = "($closingStockExpr - $qtyInExpr + $qtyOutExpr)";
        $closingAssetValueExpr = 'COALESCE(close_val.asset_value, CASE WHEN after_mov.net_change_after IS NULL THEN COALESCE(bal.total_value, 0) ELSE 0 END)';
        $startingAssetValueExpr = 'COALESCE(start_val.asset_value, 0)';
        $unitCostExpr = "CASE WHEN $closingStockExpr > 0.0001 THEN ($closingAssetValueExpr / $closingStockExpr) ELSE COALESCE(bal.average_cost, 0) END";

        $query = DB::table('inventory_items')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoinSub($balancesSub, 'bal', 'bal.inventory_item_id', '=', 'inventory_items.id')
            ->leftJoinSub($movementsInPeriodSub, 'in_mov', 'in_mov.inventory_item_id', '=', 'inventory_items.id')
            ->leftJoinSub($movementsAfterPeriodSub, 'after_mov', 'after_mov.inventory_item_id', '=', 'inventory_items.id')
            ->leftJoinSub($closingCutoffSub, 'close_val', 'close_val.inventory_item_id', '=', 'inventory_items.id')
            ->leftJoinSub($startingCutoffSub, 'start_val', 'start_val.inventory_item_id', '=', 'inventory_items.id')
            ->where('inventory_items.business_id', $businessId)
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->whereLike('product_items.name', "%{$search}%")
                        ->orWhereLike('product_items.sku', "%{$search}%");
                });
            })
            ->select([
                'inventory_items.id as item_id',
                'product_items.name as item_name',
                'product_items.sku',
                'product_items.item_type',
                DB::raw("$startingStockExpr as starting_stock"),
                DB::raw("$qtyInExpr as stock_in"),
                DB::raw("$qtyOutExpr as stock_out"),
                DB::raw("$closingStockExpr as closing_stock"),
                DB::raw("$unitCostExpr as unit_cost"),
                DB::raw("$startingAssetValueExpr as starting_asset_value"),
                DB::raw('COALESCE(in_mov.cost_in, 0) as inflow_asset_value'),
                DB::raw('COALESCE(in_mov.cost_out, 0) as outflow_asset_value'),
                DB::raw("$closingAssetValueExpr as closing_asset_value"),
            ])
            ->orderBy($sortColumn, $direction)
            ->orderBy('inventory_items.id', 'asc');

        $paginator = $query->paginate($perPage)->withQueryString();

        $paginator->getCollection()->transform(function ($item) use ($canViewCost) {
            return (object) [
                'item_id' => (string) $item->item_id,
                'item_name' => (string) $item->item_name,
                'sku' => (string) $item->sku,
                'item_type' => (string) $item->item_type,
                'starting_stock' => (float) $item->starting_stock,
                'stock_in' => (float) $item->stock_in,
                'stock_out' => (float) $item->stock_out,
                'closing_stock' => (float) $item->closing_stock,
                'unit_cost' => $canViewCost ? (float) $item->unit_cost : null,
                'starting_asset_value' => $canViewCost ? (float) $item->starting_asset_value : null,
                'inflow_asset_value' => $canViewCost ? (float) $item->inflow_asset_value : null,
                'outflow_asset_value' => $canViewCost ? (float) $item->outflow_asset_value : null,
                'closing_asset_value' => $canViewCost ? (float) $item->closing_asset_value : null,
            ];
        });

        return $paginator;
    }

    /**
     * Dapatkan ringkasan total nilai aset persediaan (Summary KPIs).
     *
     * @param  array<string>  $outletIds
     * @return array<string, float|int|null>
     */
    public function getValuationSummary(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        bool $canViewCost = true
    ): array {
        $outletIds = array_values(array_filter($outletIds));

        $balances = DB::table('inventory_balances')
            ->where('inventory_balances.business_id', $businessId)
            ->when(! empty($outletIds), fn ($q) => $q->whereIn('inventory_balances.outlet_id', $outletIds))
            ->select(
                DB::raw('COUNT(DISTINCT inventory_balances.inventory_item_id) as total_items'),
                DB::raw('SUM(inventory_balances.current_stock) as total_current_stock'),
                DB::raw('SUM(inventory_balances.total_value) as total_current_value')
            )
            ->first();

        $movements = DB::table('inventory_movements')
            ->where('inventory_movements.business_id', $businessId)
            ->when(! empty($outletIds), fn ($q) => $q->whereIn('inventory_movements.outlet_id', $outletIds))
            ->whereBetween('inventory_movements.effective_at', [$startDate, $endDate])
            ->select(
                DB::raw('SUM(CASE WHEN inventory_movements.qty_change > 0 THEN inventory_movements.qty_change ELSE 0 END) as total_qty_in'),
                DB::raw('SUM(CASE WHEN inventory_movements.qty_change < 0 THEN ABS(inventory_movements.qty_change) ELSE 0 END) as total_qty_out'),
                DB::raw('SUM(CASE WHEN inventory_movements.qty_change > 0 THEN inventory_movements.total_cost ELSE 0 END) as total_cost_in'),
                DB::raw('SUM(CASE WHEN inventory_movements.qty_change < 0 THEN inventory_movements.total_cost ELSE 0 END) as total_cost_out')
            )
            ->first();

        return [
            'total_items' => (int) ($balances?->total_items ?? 0),
            'total_current_stock' => (float) ($balances?->total_current_stock ?? 0),
            'total_asset_value' => $canViewCost ? (float) ($balances?->total_current_value ?? 0) : null,
            'period_qty_in' => (float) ($movements?->total_qty_in ?? 0),
            'period_qty_out' => (float) ($movements?->total_qty_out ?? 0),
            'period_cost_in' => $canViewCost ? (float) ($movements?->total_cost_in ?? 0) : null,
            'period_cost_out' => $canViewCost ? (float) ($movements?->total_cost_out ?? 0) : null,
        ];
    }

    /**
     * Build a set-based subquery returning summed balance_value_after per inventory_item_id
     * as of the given cutoff timestamp (backed by idx_inv_mov_cutoff_val).
     *
     * @param  array<string>  $outletIds
     */
    private function buildHistoricalValuationSubquery(
        string $businessId,
        array $outletIds,
        Carbon $cutoffDate,
        bool $inclusive = true,
    ) {
        $operator = $inclusive ? '<=' : '<';
        $cutoffStr = $cutoffDate->toDateTimeString();
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        $valueExpr = 'CASE WHEN COALESCE(%sbalance_value_after, 0) > 0 THEN %sbalance_value_after WHEN COALESCE(%sstock_after, 0) > 0.0001 AND COALESCE(%sunit_cost, 0) > 0 THEN (%sstock_after * %sunit_cost) ELSE 0 END';

        if ($isPgsql) {
            $latestPerOutletItem = DB::table('inventory_movements')
                ->where('business_id', $businessId)
                ->when(! empty($outletIds), fn ($q) => $q->whereIn('outlet_id', $outletIds))
                ->where('effective_at', $operator, $cutoffStr)
                ->selectRaw('DISTINCT ON (outlet_id, inventory_item_id) inventory_item_id, stock_after, unit_cost, balance_value_after')
                ->orderBy('outlet_id')
                ->orderBy('inventory_item_id')
                ->orderByDesc('effective_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id');

            return DB::query()
                ->fromSub($latestPerOutletItem, 'latest_bal')
                ->select(
                    'inventory_item_id',
                    DB::raw('SUM('.sprintf($valueExpr, '', '', '', '', '', '').') as asset_value')
                )
                ->groupBy('inventory_item_id');
        }

        $outletFilterSql = '';
        $bindings = [$businessId, $cutoffStr, $cutoffStr];
        if (! empty($outletIds)) {
            $placeholders = implode(',', array_fill(0, count($outletIds), '?'));
            $outletFilterSql = " AND m1.outlet_id IN ({$placeholders})";
            $bindings = [$businessId, ...$outletIds, $cutoffStr, $cutoffStr];
        }

        return DB::table('inventory_movements as m1')
            ->whereRaw(
                "m1.business_id = ?{$outletFilterSql} AND m1.effective_at {$operator} ? AND NOT EXISTS (".
                'SELECT 1 FROM inventory_movements m2 '.
                'WHERE m2.business_id = m1.business_id '.
                'AND m2.outlet_id = m1.outlet_id '.
                'AND m2.inventory_item_id = m1.inventory_item_id '.
                "AND m2.effective_at {$operator} ? ".
                'AND (m2.effective_at > m1.effective_at OR (m2.effective_at = m1.effective_at AND m2.created_at > m1.created_at) OR (m2.effective_at = m1.effective_at AND m2.created_at = m1.created_at AND m2.id > m1.id))'.
                ')',
                $bindings
            )
            ->select(
                'm1.inventory_item_id',
                DB::raw('SUM('.sprintf($valueExpr, 'm1.', 'm1.', 'm1.', 'm1.', 'm1.', 'm1.').') as asset_value')
            )
            ->groupBy('m1.inventory_item_id');
    }
}
