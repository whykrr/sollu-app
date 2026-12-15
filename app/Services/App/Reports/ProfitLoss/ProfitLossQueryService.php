<?php

declare(strict_types=1);

namespace App\Services\App\Reports\ProfitLoss;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\SalesReturnStatus;
use App\Enums\TransactionStatus;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProfitLossQueryService
{
    /**
     * Single-pass conditional aggregation on transactions for current and previous periods.
     *
     * @param  array<string>  $outletIds
     * @return array{now: array<string, float|int>, prev: array<string, float|int>}
     */
    public function queryPeriodTransactionMetrics(
        string $businessId,
        array $outletIds,
        Carbon $windowStart,
        Carbon $windowEnd,
        Carbon $currentStart,
        string $channel
    ): array {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $currentStartStr = $currentStart->toDateTimeString();

        $query = DB::table('transactions');
        $this->applyTransactionScope($query, $businessId, $outletIds, $windowStart, $windowEnd, $channel, $isPgsql);

        $rows = $query
            ->selectRaw(
                "CASE WHEN transactions.transaction_date >= ? THEN 'now' ELSE 'prev' END as period_bucket, ".
                'COALESCE(SUM(COALESCE(transactions.subtotal, 0)), 0) as gross_sales, '.
                'COALESCE(SUM(COALESCE(transactions.discount_amount, 0)), 0) as total_discounts, '.
                'COALESCE(SUM(COALESCE(transactions.total, 0) - COALESCE(transactions.tax_amount, 0) - COALESCE(transactions.shipping_fee, 0) - COALESCE(transactions.service_charge_amount, 0)), 0) as net_sales, '.
                'COALESCE(SUM(COALESCE(transactions.tax_amount, 0)), 0) as total_tax, '.
                'COALESCE(SUM(COALESCE(transactions.service_charge_amount, 0)), 0) as total_service_charge, '.
                'COALESCE(SUM(COALESCE(transactions.shipping_fee, 0)), 0) as total_shipping_fee, '.
                'COUNT(transactions.id) as transaction_count',
                [$currentStartStr]
            )
            ->groupBy('period_bucket')
            ->get();

        $empty = [
            'gross_sales' => 0.0,
            'total_discounts' => 0.0,
            'net_sales' => 0.0,
            'total_tax' => 0.0,
            'total_service_charge' => 0.0,
            'total_shipping_fee' => 0.0,
            'transaction_count' => 0,
        ];

        $result = ['now' => $empty, 'prev' => $empty];
        foreach ($rows as $row) {
            $bucket = $row->period_bucket === 'prev' ? 'prev' : 'now';
            $result[$bucket] = [
                'gross_sales' => (float) $row->gross_sales,
                'total_discounts' => (float) $row->total_discounts,
                'net_sales' => max(0.0, (float) $row->net_sales),
                'total_tax' => (float) $row->total_tax,
                'total_service_charge' => (float) $row->total_service_charge,
                'total_shipping_fee' => (float) $row->total_shipping_fee,
                'transaction_count' => (int) $row->transaction_count,
            ];
        }

        return $result;
    }

    /**
     * Single-pass conditional aggregation on transaction_items for COGS.
     *
     * @param  array<string>  $outletIds
     * @return array{now: array<string, float>, prev: array<string, float>}
     */
    public function queryPeriodCogsMetrics(
        string $businessId,
        array $outletIds,
        Carbon $windowStart,
        Carbon $windowEnd,
        Carbon $currentStart,
        string $channel
    ): array {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $currentStartStr = $currentStart->toDateTimeString();

        $query = DB::table('transaction_items');
        $this->applyTransactionItemScope($query, $businessId, $outletIds, $windowStart, $windowEnd, $channel, $isPgsql);

        $rows = $query
            ->selectRaw(
                "CASE WHEN transactions.transaction_date >= ? THEN 'now' ELSE 'prev' END as period_bucket, ".
                'COALESCE(SUM(COALESCE(transaction_items.cogs_amount, 0)), 0) as total_cogs, '.
                'COALESCE(SUM(COALESCE(transaction_items.qty, 0)), 0) as total_items_sold',
                [$currentStartStr]
            )
            ->groupBy('period_bucket')
            ->get();

        $empty = ['total_cogs' => 0.0, 'total_items_sold' => 0.0];
        $result = ['now' => $empty, 'prev' => $empty];

        foreach ($rows as $row) {
            $bucket = $row->period_bucket === 'prev' ? 'prev' : 'now';
            $result[$bucket] = [
                'total_cogs' => (float) $row->total_cogs,
                'total_items_sold' => (float) $row->total_items_sold,
            ];
        }

        return $result;
    }

    /**
     * Single-pass conditional aggregation on approved sales_returns (backed by idx_sales_ret_pnl).
     *
     * @param  array<string>  $outletIds
     * @return array{now: array<string, float|int>, prev: array<string, float|int>}
     */
    public function queryPeriodSalesReturnMetrics(
        string $businessId,
        array $outletIds,
        Carbon $windowStart,
        Carbon $windowEnd,
        Carbon $currentStart,
        string $channel
    ): array {
        $currentStartStr = $currentStart->toDateTimeString();

        $rows = DB::table('sales_returns')
            ->where('sales_returns.business_id', $businessId)
            ->when(! empty($outletIds), fn (Builder $q) => $q->whereIn('sales_returns.outlet_id', $outletIds))
            ->when($channel !== '', fn (Builder $q) => $q->where('sales_returns.channel', $channel))
            ->where('sales_returns.status', SalesReturnStatus::Approved->value)
            ->whereBetween('sales_returns.return_date', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
            ->selectRaw(
                "CASE WHEN sales_returns.return_date >= ? THEN 'now' ELSE 'prev' END as period_bucket, ".
                'COALESCE(SUM(COALESCE(sales_returns.subtotal_returned, 0) - COALESCE(sales_returns.discount_returned, 0)), 0) as sales_returns_net, '.
                'COALESCE(SUM(COALESCE(sales_returns.total_cogs_reversed, 0)), 0) as sales_returns_cogs_reversed, '.
                'COUNT(sales_returns.id) as sales_returns_count',
                [$currentStartStr]
            )
            ->groupBy('period_bucket')
            ->get();

        $empty = [
            'sales_returns_net' => 0.0,
            'sales_returns_cogs_reversed' => 0.0,
            'sales_returns_count' => 0,
        ];
        $result = ['now' => $empty, 'prev' => $empty];

        foreach ($rows as $row) {
            $bucket = $row->period_bucket === 'prev' ? 'prev' : 'now';
            $result[$bucket] = [
                'sales_returns_net' => max(0.0, (float) $row->sales_returns_net),
                'sales_returns_cogs_reversed' => max(0.0, (float) $row->sales_returns_cogs_reversed),
                'sales_returns_count' => (int) $row->sales_returns_count,
            ];
        }

        return $result;
    }

    /**
     * Single-pass conditional aggregation on inventory_movements for Operating P&L loss/recovery
     * and non-P&L Opening Equity memo figures (backed by idx_inv_mov_pnl_agg).
     *
     * @param  array<string>  $outletIds
     * @return array{now: array<string, float>, prev: array<string, float>}
     */
    public function queryPeriodInventoryLossMetrics(
        string $businessId,
        array $outletIds,
        Carbon $windowStart,
        Carbon $windowEnd,
        Carbon $currentStart
    ): array {
        $currentStartStr = $currentStart->toDateTimeString();
        $operatingPnl = InventoryAccountingImpact::OperatingPnl->value;
        $openingEquity = InventoryAccountingImpact::OpeningEquity->value;

        $rows = DB::table('inventory_movements')
            ->where('inventory_movements.business_id', $businessId)
            ->when(! empty($outletIds), fn (Builder $q) => $q->whereIn('inventory_movements.outlet_id', $outletIds))
            ->whereIn('inventory_movements.accounting_impact', [$operatingPnl, $openingEquity])
            ->whereBetween('inventory_movements.effective_at', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
            ->selectRaw(
                "CASE WHEN inventory_movements.effective_at >= ? THEN 'now' ELSE 'prev' END as period_bucket, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.accounting_impact = ? AND inventory_movements.movement_type IN ('waste', 'adjustment_out', 'adjustment_in', 'adjustment_void_in', 'adjustment_void_out') THEN COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as waste_cost, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.accounting_impact = ? AND inventory_movements.movement_type IN ('internal_consumption', 'internal_consumption_void') THEN COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as internal_consumption_cost, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.accounting_impact = ? AND inventory_movements.movement_type = 'sales_return_scrap' THEN COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as sales_return_scrap_cost, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.accounting_impact = ? AND inventory_movements.movement_type = 'landed_cost_variance' THEN COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as landed_cost_variance, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.accounting_impact = ? AND inventory_movements.movement_type IN ('opname_deficit', 'opname_void_deficit') THEN COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as opname_deficit_cost, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.accounting_impact = ? AND inventory_movements.movement_type IN ('opname_surplus', 'opname_void_surplus') THEN -COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as opname_surplus_cost, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.accounting_impact = ? AND inventory_movements.movement_type = 'transit_loss' THEN COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as transit_loss_cost, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.accounting_impact = ? THEN (CASE WHEN inventory_movements.movement_type = 'cost_revaluation' THEN COALESCE(inventory_movements.total_cost, 0) WHEN inventory_movements.qty_change >= 0 THEN COALESCE(inventory_movements.total_cost, 0) ELSE -COALESCE(inventory_movements.total_cost, 0) END) ELSE 0 END), 0) as opening_equity_adjustment",
                [
                    $currentStartStr,
                    $operatingPnl,
                    $operatingPnl,
                    $operatingPnl,
                    $operatingPnl,
                    $operatingPnl,
                    $operatingPnl,
                    $operatingPnl,
                    $openingEquity,
                ]
            )
            ->groupBy('period_bucket')
            ->get();

        $empty = [
            'waste_cost' => 0.0,
            'internal_consumption_cost' => 0.0,
            'sales_return_scrap_cost' => 0.0,
            'landed_cost_variance' => 0.0,
            'opname_deficit_cost' => 0.0,
            'opname_surplus_cost' => 0.0,
            'transit_loss_cost' => 0.0,
            'opening_equity_adjustment' => 0.0,
        ];
        $result = ['now' => $empty, 'prev' => $empty];

        foreach ($rows as $row) {
            $bucket = $row->period_bucket === 'prev' ? 'prev' : 'now';
            $result[$bucket] = [
                'waste_cost' => (float) $row->waste_cost,
                'internal_consumption_cost' => (float) $row->internal_consumption_cost,
                'sales_return_scrap_cost' => (float) $row->sales_return_scrap_cost,
                'landed_cost_variance' => (float) $row->landed_cost_variance,
                'opname_deficit_cost' => (float) $row->opname_deficit_cost,
                'opname_surplus_cost' => (float) $row->opname_surplus_cost,
                'transit_loss_cost' => (float) $row->transit_loss_cost,
                'opening_equity_adjustment' => (float) $row->opening_equity_adjustment,
            ];
        }

        return $result;
    }

    /**
     * Single-pass aggregation on posted cash_transactions grouped by category (excludes CAPITAL).
     *
     * @param  array<string>  $outletIds
     * @return array{now: array<string, array<string, mixed>>, prev: array<string, array<string, mixed>>}
     */
    public function queryPeriodCashFlowMetrics(
        string $businessId,
        array $outletIds,
        Carbon $windowStart,
        Carbon $windowEnd,
        Carbon $currentStart
    ): array {
        $currentStartStr = $currentStart->toDateTimeString();

        $rows = DB::table('cash_transactions')
            ->join('cash_categories', 'cash_transactions.cash_category_id', '=', 'cash_categories.id')
            ->where('cash_transactions.business_id', $businessId)
            ->when(! empty($outletIds), fn (Builder $q) => $q->whereIn('cash_transactions.outlet_id', $outletIds))
            ->where('cash_transactions.status', CashFlowStatusEnum::Posted->value)
            ->whereBetween('cash_transactions.transaction_date', [$windowStart->toDateTimeString(), $windowEnd->toDateTimeString()])
            ->whereRaw("UPPER(COALESCE(cash_categories.code, '')) != 'CAPITAL'")
            ->whereRaw("COALESCE(cash_transactions.source, '') != ?", [CashFlowSourceEnum::SalesReturn->value])
            ->selectRaw(
                "CASE WHEN cash_transactions.transaction_date >= ? THEN 'now' ELSE 'prev' END as period_bucket, ".
                'cash_transactions.type, '.
                'cash_categories.id as category_id, '.
                'cash_categories.name as category_name, '.
                'cash_categories.sort_order as sort_order, '.
                'COALESCE(SUM(COALESCE(cash_transactions.amount, 0)), 0) as total_amount',
                [$currentStartStr]
            )
            ->groupBy('period_bucket', 'cash_transactions.type', 'cash_categories.id', 'cash_categories.name', 'cash_categories.sort_order')
            ->orderBy('cash_categories.sort_order')
            ->orderBy('cash_categories.name')
            ->get();

        $result = [
            'now' => ['cash_out' => [], 'cash_in' => []],
            'prev' => ['cash_out' => [], 'cash_in' => []],
        ];

        foreach ($rows as $row) {
            $bucket = $row->period_bucket === 'prev' ? 'prev' : 'now';
            $typeKey = $row->type === CashFlowTypeEnum::CashIn->value ? 'cash_in' : 'cash_out';
            $catKey = (string) $row->category_id;

            $result[$bucket][$typeKey][$catKey] = [
                'key' => $catKey,
                'name' => (string) $row->category_name,
                'sort_order' => (int) $row->sort_order,
                'amount' => (float) $row->total_amount,
            ];
        }

        return $result;
    }

    /**
     * Build sorted daily P&L breakdown collection using pre-aggregated index-backed queries.
     *
     * @param  array<string>  $outletIds
     * @return Collection<int, array<string, mixed>>
     */
    public function queryDailyBreakdownCollection(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        string $channel,
        bool $includeCashFlow,
        string $sortField,
        string $direction
    ): Collection {
        $driver = DB::connection()->getDriverName();
        $isPgsql = $driver === 'pgsql';

        $txDateExpr = $this->dateGroupExpression($driver, 'transactions.transaction_date');
        $returnDateExpr = $this->dateGroupExpression($driver, 'sales_returns.return_date');
        $moveDateExpr = $this->dateGroupExpression($driver, 'inventory_movements.effective_at');
        $cashDateExpr = $this->dateGroupExpression($driver, 'cash_transactions.transaction_date');

        $salesQuery = DB::table('transactions');
        $this->applyTransactionScope($salesQuery, $businessId, $outletIds, $startDate, $endDate, $channel, $isPgsql);
        $dailySales = $salesQuery
            ->selectRaw(
                "{$txDateExpr} as sale_date, ".
                'COALESCE(SUM(COALESCE(transactions.total, 0) - COALESCE(transactions.tax_amount, 0) - COALESCE(transactions.shipping_fee, 0) - COALESCE(transactions.service_charge_amount, 0)), 0) as net_sales, '.
                'COALESCE(SUM(COALESCE(transactions.service_charge_amount, 0) + COALESCE(transactions.shipping_fee, 0)), 0) as other_operating_revenue'
            )
            ->groupByRaw($txDateExpr)
            ->get()
            ->keyBy('sale_date');

        $cogsQuery = DB::table('transaction_items');
        $this->applyTransactionItemScope($cogsQuery, $businessId, $outletIds, $startDate, $endDate, $channel, $isPgsql);
        $dailyCogs = $cogsQuery
            ->selectRaw("{$txDateExpr} as sale_date, COALESCE(SUM(COALESCE(transaction_items.cogs_amount, 0)), 0) as cogs_amount")
            ->groupByRaw($txDateExpr)
            ->get()
            ->keyBy('sale_date');

        $dailyLosses = DB::table('inventory_movements')
            ->where('inventory_movements.business_id', $businessId)
            ->when(! empty($outletIds), fn (Builder $q) => $q->whereIn('inventory_movements.outlet_id', $outletIds))
            ->where('inventory_movements.accounting_impact', InventoryAccountingImpact::OperatingPnl->value)
            ->whereBetween('inventory_movements.effective_at', [$startDate->toDateTimeString(), $endDate->toDateTimeString()])
            ->selectRaw(
                "{$moveDateExpr} as move_date, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.movement_type = 'landed_cost_variance' THEN COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as landed_cost_variance, ".
                "COALESCE(SUM(CASE WHEN inventory_movements.movement_type != 'landed_cost_variance' THEN COALESCE(inventory_movements.pnl_effect_amount, 0) ELSE 0 END), 0) as net_inv_loss"
            )
            ->groupByRaw($moveDateExpr)
            ->get()
            ->keyBy('move_date');

        $dailyReturns = DB::table('sales_returns')
            ->where('sales_returns.business_id', $businessId)
            ->when(! empty($outletIds), fn (Builder $q) => $q->whereIn('sales_returns.outlet_id', $outletIds))
            ->when($channel !== '', fn (Builder $q) => $q->where('sales_returns.channel', $channel))
            ->where('sales_returns.status', SalesReturnStatus::Approved->value)
            ->whereBetween('sales_returns.return_date', [$startDate->toDateTimeString(), $endDate->toDateTimeString()])
            ->selectRaw(
                "{$returnDateExpr} as return_date, ".
                'COALESCE(SUM(COALESCE(sales_returns.subtotal_returned, 0) - COALESCE(sales_returns.discount_returned, 0)), 0) as sales_returns_net, '.
                'COALESCE(SUM(COALESCE(sales_returns.total_cogs_reversed, 0)), 0) as sales_returns_cogs_reversed'
            )
            ->groupByRaw($returnDateExpr)
            ->get()
            ->keyBy('return_date');

        $dailyCash = collect();
        if ($includeCashFlow) {
            $dailyCash = DB::table('cash_transactions')
                ->join('cash_categories', 'cash_transactions.cash_category_id', '=', 'cash_categories.id')
                ->where('cash_transactions.business_id', $businessId)
                ->when(! empty($outletIds), fn (Builder $q) => $q->whereIn('cash_transactions.outlet_id', $outletIds))
                ->where('cash_transactions.status', CashFlowStatusEnum::Posted->value)
                ->whereBetween('cash_transactions.transaction_date', [$startDate->toDateTimeString(), $endDate->toDateTimeString()])
                ->whereRaw("UPPER(COALESCE(cash_categories.code, '')) != 'CAPITAL'")
                ->whereRaw("COALESCE(cash_transactions.source, '') != ?", [CashFlowSourceEnum::SalesReturn->value])
                ->selectRaw(
                    "{$cashDateExpr} as cash_date, ".
                    'COALESCE(SUM(CASE WHEN cash_transactions.type = ? THEN COALESCE(cash_transactions.amount, 0) ELSE 0 END), 0) as cash_expenses, '.
                    'COALESCE(SUM(CASE WHEN cash_transactions.type = ? THEN COALESCE(cash_transactions.amount, 0) ELSE 0 END), 0) as other_income',
                    [CashFlowTypeEnum::CashOut->value, CashFlowTypeEnum::CashIn->value]
                )
                ->groupByRaw($cashDateExpr)
                ->get()
                ->keyBy('cash_date');
        }

        $allDates = $dailySales->keys()
            ->merge($dailyCogs->keys())
            ->merge($dailyReturns->keys())
            ->merge($dailyLosses->keys())
            ->merge($dailyCash->keys())
            ->unique();

        $rows = $allDates->map(function ($date) use ($dailySales, $dailyCogs, $dailyReturns, $dailyLosses, $dailyCash): array {
            $sale = $dailySales[$date] ?? null;
            $cogs = $dailyCogs[$date] ?? null;
            $ret = $dailyReturns[$date] ?? null;
            $loss = $dailyLosses[$date] ?? null;
            $cash = $dailyCash[$date] ?? null;

            $returnsNet = max(0.0, (float) ($ret?->sales_returns_net ?? 0.0));
            $returnsCogs = max(0.0, (float) ($ret?->sales_returns_cogs_reversed ?? 0.0));
            $landedVar = (float) ($loss?->landed_cost_variance ?? 0.0);

            $netSales = max(0.0, (float) ($sale?->net_sales ?? 0.0) - $returnsNet);
            $opRev = $netSales + (float) ($sale?->other_operating_revenue ?? 0.0);
            $cogsAmount = (float) ($cogs?->cogs_amount ?? 0.0) - $returnsCogs + $landedVar;
            $grossProfit = $opRev - $cogsAmount;
            $grossMargin = $opRev > 0 ? round(($grossProfit / $opRev) * 100, 2) : 0.0;

            $invLosses = (float) ($loss?->net_inv_loss ?? 0.0);
            $cashExpenses = (float) ($cash?->cash_expenses ?? 0.0);
            $totalOpex = $invLosses + $cashExpenses;
            $otherIncome = (float) ($cash?->other_income ?? 0.0);
            $netProfit = $grossProfit - $totalOpex + $otherIncome;
            $netMargin = $opRev > 0 ? round(($netProfit / $opRev) * 100, 2) : 0.0;

            return [
                'date' => (string) $date,
                'net_sales' => $netSales,
                'total_operating_revenue' => $opRev,
                'cogs_amount' => $cogsAmount,
                'gross_profit' => $grossProfit,
                'gross_profit_margin_pct' => $grossMargin,
                'operating_expenses' => $totalOpex,
                'other_income' => $otherIncome,
                'net_profit' => $netProfit,
                'net_profit_margin_pct' => $netMargin,
            ];
        });

        return ($direction === 'asc' ? $rows->sortBy($sortField) : $rows->sortByDesc($sortField))->values();
    }

    /**
     * Paginated profitability breakdown per product category.
     *
     * @param  array<string>  $outletIds
     */
    public function queryCategoryBreakdownPaginated(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        string $channel,
        int $perPage,
        string $sortColumn,
        string $direction
    ): LengthAwarePaginator {
        return $this->baseCategoryQuery($businessId, $outletIds, $startDate, $endDate, $channel)
            ->orderBy($sortColumn, $direction)
            ->paginate($perPage)
            ->through(fn (object $cat) => $this->mapCategoryRow($cat))
            ->withQueryString();
    }

    /**
     * Unpaginated profitability breakdown per product category for exports.
     *
     * @param  array<string>  $outletIds
     * @return Collection<int, array<string, mixed>>
     */
    public function queryCategoryBreakdownCollection(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        string $channel,
        int $limit = 500
    ): Collection {
        return $this->baseCategoryQuery($businessId, $outletIds, $startDate, $endDate, $channel)
            ->orderByDesc('total_sales')
            ->limit($limit)
            ->get()
            ->map(fn (object $cat) => $this->mapCategoryRow($cat));
    }

    /**
     * @param  array<string>  $outletIds
     */
    private function baseCategoryQuery(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        string $channel
    ): Builder {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $query = DB::table('transaction_items');

        $this->applyTransactionItemScope($query, $businessId, $outletIds, $startDate, $endDate, $channel, $isPgsql);

        return $query
            ->leftJoin('products', 'transaction_items.product_id', '=', 'products.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->selectRaw(
                "COALESCE(product_categories.name, 'Tanpa Kategori') as category_name, ".
                'COALESCE(SUM(COALESCE(transaction_items.qty, 0)), 0) as total_qty, '.
                'COALESCE(SUM(COALESCE(transaction_items.subtotal, 0)), 0) as total_sales, '.
                'COALESCE(SUM(COALESCE(transaction_items.cogs_amount, 0)), 0) as total_cogs, '.
                '(COALESCE(SUM(COALESCE(transaction_items.subtotal, 0)), 0) - COALESCE(SUM(COALESCE(transaction_items.cogs_amount, 0)), 0)) as gross_profit, '.
                'CASE WHEN COALESCE(SUM(COALESCE(transaction_items.subtotal, 0)), 0) > 0 THEN ((COALESCE(SUM(COALESCE(transaction_items.subtotal, 0)), 0) - COALESCE(SUM(COALESCE(transaction_items.cogs_amount, 0)), 0)) / COALESCE(SUM(COALESCE(transaction_items.subtotal, 0)), 0)) * 100 ELSE 0 END as gross_profit_margin_pct'
            )
            ->groupByRaw("COALESCE(product_categories.name, 'Tanpa Kategori')");
    }

    /**
     * @param  array<string>  $outletIds
     */
    private function applyTransactionScope(
        Builder $query,
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        string $channel,
        bool $isPgsql
    ): void {
        $query->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->where('outlets.business_id', $businessId)
            ->when($isPgsql, fn (Builder $q) => $q->where('transactions.business_id', $businessId))
            ->when(! empty($outletIds), fn (Builder $q) => $q->whereIn('transactions.outlet_id', $outletIds))
            ->when($channel !== '', fn (Builder $q) => $q->where('transactions.channel', $channel))
            ->where('transactions.status', TransactionStatus::Completed->value)
            ->whereBetween('transactions.transaction_date', [$startDate->toDateTimeString(), $endDate->toDateTimeString()]);
    }

    /**
     * @param  array<string>  $outletIds
     */
    private function applyTransactionItemScope(
        Builder $query,
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        string $channel,
        bool $isPgsql
    ): void {
        $startStr = $startDate->toDateTimeString();
        $endStr = $endDate->toDateTimeString();

        $query->join('transactions', function ($join) use ($isPgsql): void {
            $join->on('transaction_items.transaction_id', '=', 'transactions.id');
            if ($isPgsql) {
                $join->on('transaction_items.transaction_date', '=', 'transactions.transaction_date');
            }
        })
            ->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->where('outlets.business_id', $businessId)
            ->when($isPgsql, function (Builder $q) use ($businessId, $startStr, $endStr): void {
                $q->where('transactions.business_id', $businessId)
                    ->where('transaction_items.business_id', $businessId)
                    ->whereBetween('transaction_items.transaction_date', [$startStr, $endStr]);
            })
            ->when(! empty($outletIds), fn (Builder $q) => $q->whereIn('transactions.outlet_id', $outletIds))
            ->when($channel !== '', fn (Builder $q) => $q->where('transactions.channel', $channel))
            ->where('transactions.status', TransactionStatus::Completed->value)
            ->whereBetween('transactions.transaction_date', [$startStr, $endStr]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapCategoryRow(object $cat): array
    {
        $sales = (float) ($cat->total_sales ?? 0.0);
        $cogs = (float) ($cat->total_cogs ?? 0.0);
        $profit = $sales - $cogs;

        return [
            'category_name' => (string) $cat->category_name,
            'total_qty' => (float) ($cat->total_qty ?? 0.0),
            'total_sales' => $sales,
            'total_cogs' => $cogs,
            'gross_profit' => $profit,
            'gross_profit_margin_pct' => $sales > 0 ? round(($profit / $sales) * 100, 2) : 0.0,
        ];
    }

    private function dateGroupExpression(string $driver, string $column): string
    {
        return match ($driver) {
            'pgsql' => "to_char({$column}, 'YYYY-MM-DD')",
            'sqlite' => "strftime('%Y-%m-%d', {$column})",
            default => "DATE({$column})",
        };
    }
}
