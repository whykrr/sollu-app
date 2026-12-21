<?php

declare(strict_types=1);

namespace App\Services\App\Reports;

use App\Enums\SalesChannelEnum;
use App\Services\App\Reports\ProfitLoss\ProfitLossQueryService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class ProfitLossReportService
{
    public function __construct(
        private readonly ?ProfitLossQueryService $queryService = null,
    ) {}

    private function queries(): ProfitLossQueryService
    {
        return $this->queryService ?? app(ProfitLossQueryService::class);
    }

    public function resolveTab(?string $tab): string
    {
        return in_array($tab, ['statement', 'daily', 'category'], true) ? $tab : 'statement';
    }

    public function resolveChannel(?string $channel): string
    {
        return in_array($channel, [SalesChannelEnum::POS->value, SalesChannelEnum::Wholesale->value], true)
            ? $channel
            : '';
    }

    public function resolveIncludeCashFlow(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * Resolve whitelisted sort column and direction for the active tab.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function resolveSort(string $tab, ?string $sort, ?string $direction): array
    {
        $normalizedDirection = strtolower((string) $direction) === 'asc' ? 'asc' : 'desc';

        if ($tab === 'category') {
            $allowed = [
                'category_name' => 'category_name',
                'total_qty' => 'total_qty',
                'total_sales' => 'total_sales',
                'total_cogs' => 'total_cogs',
                'gross_profit' => 'gross_profit',
                'gross_profit_margin_pct' => 'gross_profit_margin_pct',
            ];
            $defaultSort = 'total_sales';
            $defaultDirection = 'desc';
        } else {
            $allowed = [
                'date' => 'date',
                'net_sales' => 'net_sales',
                'total_operating_revenue' => 'total_operating_revenue',
                'cogs_amount' => 'cogs_amount',
                'gross_profit' => 'gross_profit',
                'operating_expenses' => 'operating_expenses',
                'net_profit' => 'net_profit',
            ];
            $defaultSort = 'date';
            $defaultDirection = 'desc';
        }

        if ($sort === null || ! array_key_exists($sort, $allowed)) {
            return [$defaultSort, $allowed[$defaultSort], $defaultDirection];
        }

        return [$sort, $allowed[$sort], $normalizedDirection];
    }

    /**
     * Resolve the immediate preceding period of identical day length.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function resolvePreviousPeriod(Carbon $startDate, Carbon $endDate): array
    {
        $days = max(1, (int) $startDate->copy()->startOfDay()->diffInDays($endDate->copy()->startOfDay()) + 1);
        $prevEndDate = $startDate->copy()->startOfDay()->subSecond();
        $prevStartDate = $prevEndDate->copy()->startOfDay()->subDays($days - 1);

        return [$prevStartDate, $prevEndDate];
    }

    /**
     * Get comprehensive Multi-Step Profit & Loss report for web UI.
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
        $tab = $this->resolveTab($filters['tab'] ?? null);
        $channel = $this->resolveChannel($filters['channel'] ?? null);
        $includeCashFlow = $this->resolveIncludeCashFlow($filters['include_cash_flow'] ?? true);
        $perPage = max(1, min(100, (int) ($filters['perpage'] ?? 20)));
        $loadAllTabs = (bool) ($filters['all_tabs'] ?? false);
        $includeSummary = (bool) ($filters['include_summary'] ?? true);

        [$prevStartDate, $prevEndDate] = $this->resolvePreviousPeriod($startDate, $endDate);

        $needStatement = $tab === 'statement' || $loadAllTabs || $includeSummary;
        $statementData = $needStatement
            ? $this->buildStatementDataset(
                $businessId,
                $outletIds,
                $startDate,
                $endDate,
                $prevStartDate,
                $prevEndDate,
                $channel,
                $includeCashFlow
            )
            : ['summary' => null, 'statement' => []];

        [, $dailySort, $dailyDir] = $this->resolveSort('daily', $filters['sort'] ?? null, $filters['direction'] ?? null);
        [, $catSort, $catDir] = $this->resolveSort('category', $filters['sort'] ?? null, $filters['direction'] ?? null);

        $dailyBreakdown = ($tab === 'daily' || $loadAllTabs)
            ? $this->paginateCollection(
                $this->queries()->queryDailyBreakdownCollection($businessId, $outletIds, $startDate, $endDate, $channel, $includeCashFlow, $dailySort, $dailyDir),
                $perPage
            )
            : $this->emptyPaginator($perPage);

        $categoryBreakdown = ($tab === 'category' || $loadAllTabs)
            ? $this->queries()->queryCategoryBreakdownPaginated($businessId, $outletIds, $startDate, $endDate, $channel, $perPage, $catSort, $catDir)
            : $this->emptyPaginator($perPage);

        return [
            'period_info' => [
                'current_start' => $startDate->toDateString(),
                'current_end' => $endDate->toDateString(),
                'previous_start' => $prevStartDate->toDateString(),
                'previous_end' => $prevEndDate->toDateString(),
            ],
            'summary' => $includeSummary ? $statementData['summary'] : null,
            'statement' => $statementData['statement'],
            'daily_breakdown' => $dailyBreakdown,
            'category_breakdown' => $categoryBreakdown,
        ];
    }

    /**
     * Get unpaginated dataset for async PDF and Excel export jobs.
     *
     * @param  array<string>  $outletIds
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getExportDataset(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        array $filters = []
    ): array {
        $outletIds = array_values(array_filter($outletIds));
        $channel = $this->resolveChannel($filters['channel'] ?? null);
        $includeCashFlow = $this->resolveIncludeCashFlow($filters['include_cash_flow'] ?? true);

        [$prevStartDate, $prevEndDate] = $this->resolvePreviousPeriod($startDate, $endDate);

        $statementData = $this->buildStatementDataset(
            $businessId,
            $outletIds,
            $startDate,
            $endDate,
            $prevStartDate,
            $prevEndDate,
            $channel,
            $includeCashFlow
        );

        return [
            'period_info' => [
                'current_start' => $startDate->toDateString(),
                'current_end' => $endDate->toDateString(),
                'previous_start' => $prevStartDate->toDateString(),
                'previous_end' => $prevEndDate->toDateString(),
            ],
            'channel' => $channel,
            'include_cash_flow' => $includeCashFlow,
            'summary' => $statementData['summary'],
            'statement' => $statementData['statement'],
            'daily_breakdown' => $this->queries()->queryDailyBreakdownCollection($businessId, $outletIds, $startDate, $endDate, $channel, $includeCashFlow, 'date', 'desc')
                ->take(1000)
                ->values()
                ->all(),
            'category_breakdown' => $this->queries()->queryCategoryBreakdownCollection($businessId, $outletIds, $startDate, $endDate, $channel, 500)
                ->values()
                ->all(),
        ];
    }

    /**
     * Assemble Multi-Step P&L statement & KPI summary using 4 O(1) aggregate queries.
     *
     * @param  array<string>  $outletIds
     * @return array{summary: array<string, mixed>, statement: array<int, array<string, mixed>>}
     */
    protected function buildStatementDataset(
        string $businessId,
        array $outletIds,
        Carbon $startDate,
        Carbon $endDate,
        Carbon $prevStartDate,
        Carbon $prevEndDate,
        string $channel,
        bool $includeCashFlow
    ): array {
        $queries = $this->queries();
        $txMetrics = $queries->queryPeriodTransactionMetrics($businessId, $outletIds, $prevStartDate, $endDate, $startDate, $channel);
        $cogsMetrics = $queries->queryPeriodCogsMetrics($businessId, $outletIds, $prevStartDate, $endDate, $startDate, $channel);
        $returnMetrics = $queries->queryPeriodSalesReturnMetrics($businessId, $outletIds, $prevStartDate, $endDate, $startDate, $channel);
        $invMetrics = $queries->queryPeriodInventoryLossMetrics($businessId, $outletIds, $prevStartDate, $endDate, $startDate);
        $cashMetrics = $includeCashFlow
            ? $queries->queryPeriodCashFlowMetrics($businessId, $outletIds, $prevStartDate, $endDate, $startDate)
            : ['now' => ['cash_out' => [], 'cash_in' => []], 'prev' => ['cash_out' => [], 'cash_in' => []]];

        $now = $this->computePeriodFigures($txMetrics['now'], $cogsMetrics['now'], $invMetrics['now'], $cashMetrics['now'], $returnMetrics['now']);
        $prev = $this->computePeriodFigures($txMetrics['prev'], $cogsMetrics['prev'], $invMetrics['prev'], $cashMetrics['prev'], $returnMetrics['prev']);

        $baseRevenue = $now['total_operating_revenue'];
        $makeRow = fn (
            string $code,
            string $label,
            string $rowType,
            float $current,
            float $previous,
            int $indent = 0
        ): array => [
            'code' => $code,
            'label' => $label,
            'row_type' => $rowType,
            'indent' => $indent,
            'current' => round($current, 2),
            'previous' => round($previous, 2),
            'common_size_pct' => $baseRevenue > 0 ? round(($current / $baseRevenue) * 100, 2) : 0.0,
            'variance_amount' => round($current - $previous, 2),
            'variance_pct' => $this->calcGrowthPct($current, $previous),
        ];

        $revenueRows = [
            $makeRow('gross_sales', 'Penjualan Kotor (Gross Sales)', 'item', $now['gross_sales'], $prev['gross_sales'], 1),
            $makeRow('total_discounts', 'Diskon Penjualan', 'deduction', $now['total_discounts'], $prev['total_discounts'], 1),
            $makeRow('sales_returns', 'Retur Penjualan (Nota Kredit)', 'deduction', $now['sales_returns'], $prev['sales_returns'], 1),
        ];

        if ($now['inclusive_tax_adjustment'] > 0.01 || $prev['inclusive_tax_adjustment'] > 0.01) {
            $revenueRows[] = $makeRow(
                'inclusive_tax_adjustment',
                'Koreksi Pajak Inklusif (PPN Termasuk Harga)',
                'deduction',
                $now['inclusive_tax_adjustment'],
                $prev['inclusive_tax_adjustment'],
                1
            );
        }

        $revenueRows[] = $makeRow('net_sales', 'Penjualan Bersih (Net Sales)', 'subtotal', $now['net_sales'], $prev['net_sales'], 0);
        $revenueRows[] = $makeRow('total_service_charge', 'Pendapatan Service Charge', 'addition', $now['total_service_charge'], $prev['total_service_charge'], 1);
        $revenueRows[] = $makeRow('total_shipping_fee', 'Pendapatan Biaya Pengiriman', 'addition', $now['total_shipping_fee'], $prev['total_shipping_fee'], 1);
        $revenueRows[] = $makeRow('total_operating_revenue', 'Total Pendapatan Usaha', 'total', $now['total_operating_revenue'], $prev['total_operating_revenue'], 0);

        $cogsRows = [
            $makeRow('total_cogs', 'Harga Pokok Penjualan (HPP)', 'deduction', $now['gross_cogs'], $prev['gross_cogs'], 1),
        ];
        if ($now['cogs_return_reversal'] > 0.0001 || $prev['cogs_return_reversal'] > 0.0001) {
            $cogsRows[] = $makeRow('cogs_return_reversal', 'Pembalikan HPP Retur Penjualan', 'addition', $now['cogs_return_reversal'], $prev['cogs_return_reversal'], 1);
        }
        $cogsRows[] = $makeRow('landed_cost_variance', 'Penyesuaian HPP — Varians Biaya Tambahan', 'deduction', $now['landed_cost_variance'], $prev['landed_cost_variance'], 1);
        $cogsRows[] = $makeRow('gross_profit', 'Laba Kotor (Gross Profit)', 'subtotal', $now['gross_profit'], $prev['gross_profit'], 0);

        $opexRows = [
            $makeRow('waste_cost', 'Beban Barang Rusak / Penyesuaian Stok', 'item', $now['waste_cost'], $prev['waste_cost'], 1),
            $makeRow('internal_consumption_cost', 'Beban Pemakaian Internal', 'item', $now['internal_consumption_cost'], $prev['internal_consumption_cost'], 1),
            $makeRow('sales_return_scrap_cost', 'Beban Barang Retur Rusak / Scrap', 'item', $now['sales_return_scrap_cost'], $prev['sales_return_scrap_cost'], 1),
            $makeRow('opname_deficit_cost', 'Selisih Kurang Stock Opname', 'item', $now['opname_deficit_cost'], $prev['opname_deficit_cost'], 1),
            $makeRow('opname_surplus_cost', 'Pemulihan / Surplus Stock Opname', 'deduction', $now['opname_surplus_cost'], $prev['opname_surplus_cost'], 1),
            $makeRow('transit_loss_cost', 'Beban Susut / Hilang Transit Transfer', 'item', $now['transit_loss_cost'], $prev['transit_loss_cost'], 1),
        ];

        if ($includeCashFlow) {
            foreach ($this->mergeCategoryRows($cashMetrics['now']['cash_out'], $cashMetrics['prev']['cash_out']) as $cat) {
                $opexRows[] = $makeRow('opex_cat_'.$cat['key'], $cat['name'], 'item', $cat['current'], $cat['previous'], 1);
            }
        }

        $opexRows[] = $makeRow('total_operating_expenses', 'Total Beban Operasional', 'subtotal', $now['total_operating_expenses'], $prev['total_operating_expenses'], 0);
        $opexRows[] = $makeRow('operating_profit', 'Laba Operasional (EBIT)', 'subtotal', $now['operating_profit'], $prev['operating_profit'], 0);

        $statement = [
            ['id' => 'revenue', 'title' => 'Pendapatan Usaha', 'rows' => $revenueRows],
            ['id' => 'cogs', 'title' => 'Harga Pokok Penjualan (HPP) & Laba Kotor', 'rows' => $cogsRows],
            ['id' => 'opex', 'title' => 'Beban Operasional (OPEX)', 'rows' => $opexRows],
        ];

        if ($includeCashFlow) {
            $otherIncomeRows = [];
            foreach ($this->mergeCategoryRows($cashMetrics['now']['cash_in'], $cashMetrics['prev']['cash_in']) as $cat) {
                $otherIncomeRows[] = $makeRow('income_cat_'.$cat['key'], $cat['name'], 'addition', $cat['current'], $cat['previous'], 1);
            }
            $otherIncomeRows[] = $makeRow('total_other_income', 'Total Pendapatan Lain-lain', 'subtotal', $now['total_other_income'], $prev['total_other_income'], 0);
            $statement[] = ['id' => 'other_income', 'title' => 'Pendapatan Lain-lain (Arus Kas Masuk Non-Modal)', 'rows' => $otherIncomeRows];
        }

        $statement[] = [
            'id' => 'net_profit',
            'title' => 'Laba / (Rugi) Bersih',
            'rows' => [
                $makeRow('net_profit', 'Laba / (Rugi) Bersih (Net Profit)', 'total', $now['net_profit'], $prev['net_profit'], 0),
            ],
        ];

        $statement[] = [
            'id' => 'memo',
            'title' => 'Catatan Informatif (Di Luar Laba Rugi)',
            'rows' => [
                $makeRow('total_tax', 'Total Pajak / PPN Dipungut (Titipan Pajak)', 'memo', $now['total_tax'], $prev['total_tax'], 1),
                $makeRow('opening_equity_adjustment', 'Koreksi Saldo Awal / Migrasi & Revaluasi HPP (Non-P&L)', 'memo', $now['opening_equity_adjustment'], $prev['opening_equity_adjustment'], 1),
            ],
        ];

        $summary = [
            ...$now,
            'previous' => [
                'total_operating_revenue' => $prev['total_operating_revenue'],
                'gross_profit' => $prev['gross_profit'],
                'total_operating_expenses' => $prev['total_operating_expenses'],
                'operating_profit' => $prev['operating_profit'],
                'net_profit' => $prev['net_profit'],
            ],
            'growth' => [
                'operating_revenue_pct' => $this->calcGrowthPct($now['total_operating_revenue'], $prev['total_operating_revenue']),
                'gross_profit_pct' => $this->calcGrowthPct($now['gross_profit'], $prev['gross_profit']),
                'operating_expenses_pct' => $this->calcGrowthPct($now['total_operating_expenses'], $prev['total_operating_expenses']),
                'net_profit_pct' => $this->calcGrowthPct($now['net_profit'], $prev['net_profit']),
            ],
        ];

        return [
            'summary' => $summary,
            'statement' => $statement,
        ];
    }

    /**
     * @param  array<string, float|int>  $tx
     * @param  array<string, float>  $cogs
     * @param  array<string, float>  $inv
     * @param  array{cash_out: array<string, array{key: string, name: string, sort_order: int, amount: float}>, cash_in: array<string, array{key: string, name: string, sort_order: int, amount: float}>}  $cash
     * @return array<string, float|int>
     */
    protected function computePeriodFigures(array $tx, array $cogs, array $inv, array $cash, array $returns = []): array
    {
        $grossSales = (float) ($tx['gross_sales'] ?? 0.0);
        $totalDiscounts = (float) ($tx['total_discounts'] ?? 0.0);
        $rawNetSales = (float) ($tx['net_sales'] ?? 0.0);
        $inclusiveTaxAdjustment = max(0.0, ($grossSales - $totalDiscounts) - $rawNetSales);
        $salesReturns = max(0.0, (float) ($returns['sales_returns_net'] ?? 0.0));
        $netSales = max(0.0, $rawNetSales - $salesReturns);

        $totalServiceCharge = (float) ($tx['total_service_charge'] ?? 0.0);
        $totalShippingFee = (float) ($tx['total_shipping_fee'] ?? 0.0);
        $otherOperatingRevenue = $totalServiceCharge + $totalShippingFee;
        $totalOperatingRevenue = $netSales + $otherOperatingRevenue;

        $grossCogs = (float) ($cogs['total_cogs'] ?? 0.0);
        $cogsReturnReversal = max(0.0, (float) ($returns['sales_returns_cogs_reversed'] ?? 0.0));
        $landedCostVariance = (float) ($inv['landed_cost_variance'] ?? 0.0);
        $totalCogs = $grossCogs - $cogsReturnReversal + $landedCostVariance;
        $grossProfit = $totalOperatingRevenue - $totalCogs;
        $grossMargin = $totalOperatingRevenue > 0 ? round(($grossProfit / $totalOperatingRevenue) * 100, 2) : 0.0;

        $wasteCost = (float) ($inv['waste_cost'] ?? 0.0);
        $internalConsumptionCost = (float) ($inv['internal_consumption_cost'] ?? 0.0);
        $salesReturnScrapCost = (float) ($inv['sales_return_scrap_cost'] ?? 0.0);
        $opnameDeficitCost = (float) ($inv['opname_deficit_cost'] ?? 0.0);
        $opnameSurplusCost = (float) ($inv['opname_surplus_cost'] ?? 0.0);
        $transitLossCost = (float) ($inv['transit_loss_cost'] ?? 0.0);
        $openingEquityAdjustment = (float) ($inv['opening_equity_adjustment'] ?? 0.0);
        $netInventoryLoss = ($wasteCost + $internalConsumptionCost + $salesReturnScrapCost + $opnameDeficitCost + $transitLossCost) - $opnameSurplusCost;

        $totalCashExpenses = (float) array_sum(array_column($cash['cash_out'], 'amount'));
        $totalOperatingExpenses = $netInventoryLoss + $totalCashExpenses;

        $operatingProfit = $grossProfit - $totalOperatingExpenses;
        $operatingMargin = $totalOperatingRevenue > 0 ? round(($operatingProfit / $totalOperatingRevenue) * 100, 2) : 0.0;

        $totalOtherIncome = (float) array_sum(array_column($cash['cash_in'], 'amount'));
        $netProfit = $operatingProfit + $totalOtherIncome;
        $netMargin = $totalOperatingRevenue > 0 ? round(($netProfit / $totalOperatingRevenue) * 100, 2) : 0.0;

        return [
            'gross_sales' => $grossSales,
            'total_discounts' => $totalDiscounts,
            'sales_returns' => $salesReturns,
            'sales_returns_count' => (int) ($returns['sales_returns_count'] ?? 0),
            'inclusive_tax_adjustment' => $inclusiveTaxAdjustment,
            'net_sales' => $netSales,
            'total_service_charge' => $totalServiceCharge,
            'total_shipping_fee' => $totalShippingFee,
            'other_operating_revenue' => $otherOperatingRevenue,
            'total_operating_revenue' => $totalOperatingRevenue,
            'total_tax' => (float) ($tx['total_tax'] ?? 0.0),
            'transaction_count' => (int) ($tx['transaction_count'] ?? 0),
            'total_items_sold' => (float) ($cogs['total_items_sold'] ?? 0.0),
            'gross_cogs' => $grossCogs,
            'total_cogs' => $totalCogs,
            'cogs_return_reversal' => $cogsReturnReversal,
            'landed_cost_variance' => $landedCostVariance,
            'gross_profit' => $grossProfit,
            'gross_profit_margin_pct' => $grossMargin,
            'waste_cost' => $wasteCost,
            'internal_consumption_cost' => $internalConsumptionCost,
            'sales_return_scrap_cost' => $salesReturnScrapCost,
            'opname_deficit_cost' => $opnameDeficitCost,
            'opname_surplus_cost' => $opnameSurplusCost,
            'transit_loss_cost' => $transitLossCost,
            'opening_equity_adjustment' => $openingEquityAdjustment,
            'net_inventory_loss' => $netInventoryLoss,
            'total_cash_expenses' => $totalCashExpenses,
            'total_operating_expenses' => $totalOperatingExpenses,
            'operating_profit' => $operatingProfit,
            'operating_profit_margin_pct' => $operatingMargin,
            'total_other_income' => $totalOtherIncome,
            'net_profit' => $netProfit,
            'net_profit_margin_pct' => $netMargin,
        ];
    }

    /**
     * @param  array<string, array{key: string, name: string, sort_order: int, amount: float}>  $nowCategories
     * @param  array<string, array{key: string, name: string, sort_order: int, amount: float}>  $prevCategories
     * @return array<int, array{key: string, name: string, sort_order: int, current: float, previous: float}>
     */
    private function mergeCategoryRows(array $nowCategories, array $prevCategories): array
    {
        $allKeys = array_unique([...array_keys($nowCategories), ...array_keys($prevCategories)]);
        $merged = [];

        foreach ($allKeys as $key) {
            $nowItem = $nowCategories[$key] ?? null;
            $prevItem = $prevCategories[$key] ?? null;

            $merged[] = [
                'key' => $key,
                'name' => $nowItem['name'] ?? $prevItem['name'] ?? 'Lain-lain',
                'sort_order' => $nowItem['sort_order'] ?? $prevItem['sort_order'] ?? 999,
                'current' => (float) ($nowItem['amount'] ?? 0.0),
                'previous' => (float) ($prevItem['amount'] ?? 0.0),
            ];
        }

        usort($merged, fn (array $a, array $b) => ($a['sort_order'] <=> $b['sort_order']) ?: strcmp($a['name'], $b['name']));

        return $merged;
    }

    private function calcGrowthPct(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.0001) {
            return null;
        }

        return round((($current - $previous) / abs($previous)) * 100, 2);
    }

    private function paginateCollection(Collection $items, int $perPage): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage();
        $sliced = $items->forPage($page, $perPage)->values();

        return (new LengthAwarePaginator(
            $sliced,
            $items->count(),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        ))->withQueryString();
    }

    private function emptyPaginator(int $perPage): LengthAwarePaginator
    {
        return (new LengthAwarePaginator(
            [],
            0,
            $perPage,
            1,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        ))->withQueryString();
    }
}
