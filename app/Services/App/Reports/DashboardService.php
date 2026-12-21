<?php

namespace App\Services\App\Reports;

use App\Enums\DatePresetEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionStatus;
use App\Models\Outlet;
use App\Services\App\Reports\Dashboard\DashboardOperationsService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    private const CACHE_TTL_SECONDS = 30;

    public function __construct(
        private readonly ?DashboardOperationsService $operationsService = null,
    ) {}

    private function operations(): DashboardOperationsService
    {
        return $this->operationsService ?? app(DashboardOperationsService::class);
    }

    /**
     * Invalidate cached dashboard overview metrics for a business.
     */
    public static function invalidateForBusiness(?string $businessId): void
    {
        if (empty($businessId)) {
            return;
        }

        $versionKey = self::getVersionKey($businessId);
        Cache::add($versionKey, 1, 86400);
        Cache::increment($versionKey);
    }

    /**
     * Build the cache version key for a business.
     */
    private static function getVersionKey(string $businessId): string
    {
        return "app:dashboard:v:{$businessId}";
    }

    /**
     * Get complete dashboard overview dataset for Tenant App with versioned & capability-isolated caching.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string>  $accessibleOutletIds
     * @param  array<string, bool>  $capabilities
     * @param  array<string, bool>  $visibility
     * @return array<string, mixed>
     */
    public function getDashboardData(
        string $businessId,
        array $filters = [],
        array $accessibleOutletIds = [],
        bool $canViewCost = false,
        bool $restrictEmptyOutlets = false,
        array $capabilities = [],
        array $visibility = []
    ): array {
        $period = (string) ($filters['period'] ?? 'today');
        $outletId = ! empty($filters['outlet']) ? (string) $filters['outlet'] : null;
        $customStart = ! empty($filters['start_date']) ? (string) $filters['start_date'] : null;
        $customEnd = ! empty($filters['end_date']) ? (string) $filters['end_date'] : null;

        $resolvedCapabilities = $this->resolveCapabilities($capabilities, $canViewCost);
        ksort($resolvedCapabilities);
        $capsHash = substr(md5((string) json_encode($resolvedCapabilities)), 0, 10);

        $resolvedVisibility = $this->resolveVisibility($visibility);
        ksort($resolvedVisibility);
        $visHash = substr(md5((string) json_encode($resolvedVisibility)), 0, 10);

        $version = (int) Cache::get(self::getVersionKey($businessId), 1);
        $accessibleKey = ! empty($accessibleOutletIds) ? implode(',', $accessibleOutletIds) : ($restrictEmptyOutlets ? 'none' : 'all');
        $costKey = $canViewCost ? 'cost1' : 'cost0';
        $cacheKey = "app:dashboard:v{$version}:{$businessId}:{$period}:".($outletId ?? 'all').':'.($customStart ?? 'none').':'.($customEnd ?? 'none').":{$accessibleKey}:{$costKey}:{$capsHash}:{$visHash}";

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use (
            $businessId,
            $period,
            $outletId,
            $customStart,
            $customEnd,
            $accessibleOutletIds,
            $canViewCost,
            $restrictEmptyOutlets,
            $resolvedCapabilities,
            $resolvedVisibility
        ) {
            [$startDate, $endDate, $prevStartDate, $prevEndDate, $periodLabel] = $this->resolveDateRanges($period, $customStart, $customEnd);

            if ($restrictEmptyOutlets && empty($accessibleOutletIds)) {
                return $this->emptyDashboardPayload($period, $outletId, $startDate, $endDate, $periodLabel, $canViewCost, $resolvedCapabilities, $resolvedVisibility);
            }

            $outletIds = $this->resolveOutletIds($businessId, $outletId, $accessibleOutletIds);
            if (! empty($outletId) && empty($outletIds)) {
                return $this->emptyDashboardPayload($period, $outletId, $startDate, $endDate, $periodLabel, $canViewCost, $resolvedCapabilities, $resolvedVisibility);
            }

            $canReportSales = (bool) ($resolvedCapabilities['report_sales'] ?? false);
            $canReportProduct = (bool) ($resolvedCapabilities['report_product'] ?? false);
            $canInventory = (bool) ($resolvedCapabilities['inventory'] ?? false);
            $canCashFlow = (bool) ($resolvedCapabilities['cash_flow'] ?? false);
            $canMultiOutlet = (bool) ($resolvedCapabilities['multi_outlet'] ?? false);

            $showKpi = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_KPI_SUMMARY->value];
            $showFlash = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value];
            $showFinancePulse = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_FINANCE_PULSE->value];
            $showActionCenter = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_ACTION_CENTER->value];
            $showSalesTrend = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_SALES_TREND->value];
            $showPeakHours = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_PEAK_HOURS->value];
            $showCategorySales = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_CATEGORY_SALES->value];
            $showPaymentMethods = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_PAYMENT_METHODS->value];
            $showOutletPerformance = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_OUTLET_PERFORMANCE->value];
            $showMostSold = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_MOST_SOLD_PRODUCTS->value];
            $showLowStock = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_LOW_STOCK_PRODUCTS->value];
            $showNotSold = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_NOT_SOLD_PRODUCTS->value];
            $showRecentTransactions = $resolvedVisibility[ReportVisibilityKeyEnum::OVERVIEW_RECENT_TRANSACTIONS->value];

            $needSalesConsolidated = $canReportSales && ($showKpi || $showFlash || $showSalesTrend || $showPeakHours);
            $needPaymentMethods = $canReportSales && $showPaymentMethods;
            $needCogs = $canReportSales && $canViewCost && $showFlash;
            $needCategories = $canReportProduct && $showCategorySales;
            $needTopProducts = $canReportProduct && $showMostSold;
            $needInventory = $canInventory && ($showKpi || $showLowStock || $showActionCenter);
            $needFinancePulse = $showFinancePulse || $showActionCenter;
            $needActiveShifts = ($resolvedCapabilities['shift'] ?? false) && $showActionCenter;
            $needOutletList = ($needFinancePulse && $canCashFlow) || ($canReportSales && $canMultiOutlet && $showOutletPerformance && empty($outletId));

            $resolvedModuleOutletIds = ! empty($outletIds)
                ? $outletIds
                : ($needOutletList ? Outlet::where('business_id', $businessId)->pluck('id')->all() : []);

            $isHourly = in_array($period, ['today', 'yesterday'], true) || ($startDate && $endDate && $startDate->isSameDay($endDate));

            // 1. Consolidated sales metrics + sales trend + channel breakdown + peak hours (gated by report_sales & visibility)
            if ($needSalesConsolidated) {
                $consolidated = $this->queryConsolidatedSalesAndTrend(
                    $businessId,
                    $outletIds,
                    $startDate,
                    $endDate,
                    $prevStartDate,
                    $prevEndDate,
                    $isHourly
                );

                $nowSummary = $consolidated['now'];
                $prevSummary = $consolidated['prev'];

                $nowGrossSales = (float) $nowSummary['gross_sales'];
                $nowDiscount = (float) $nowSummary['total_discount'];
                $nowTax = (float) $nowSummary['total_tax'];
                $nowServiceCharge = (float) $nowSummary['total_service_charge'];
                $nowNetSales = (float) $nowSummary['net_sales'];
                $prevNetSales = (float) $prevSummary['net_sales'];

                $nowTotalTx = (int) $nowSummary['total_transactions'];
                $prevTotalTx = (int) $prevSummary['total_transactions'];

                $nowAov = $nowTotalTx > 0 ? $nowNetSales / $nowTotalTx : 0.0;
                $prevAov = $prevTotalTx > 0 ? $prevNetSales / $prevTotalTx : 0.0;

                $salesTrend = $showSalesTrend
                    ? $this->buildSalesTrendSeries(
                        $consolidated['nowTrend'],
                        $consolidated['prevTrend'],
                        $startDate,
                        $endDate,
                        $prevStartDate,
                        $isHourly
                    )
                    : ['label' => [], 'value' => []];
                $peakHours = $showPeakHours
                    ? $this->buildPeakHoursSeries($consolidated['hourlyBuckets'])
                    : $this->buildPeakHoursSeries([]);
                $channelBreakdown = $showFlash
                    ? $consolidated['channelBreakdown']
                    : $this->formatChannelBreakdown([], 0.0);
            } else {
                $nowGrossSales = 0.0;
                $nowDiscount = 0.0;
                $nowTax = 0.0;
                $nowServiceCharge = 0.0;
                $nowNetSales = 0.0;
                $prevNetSales = 0.0;
                $nowTotalTx = 0;
                $prevTotalTx = 0;
                $nowAov = 0.0;
                $prevAov = 0.0;
                $salesTrend = ['label' => [], 'value' => []];
                $peakHours = $this->buildPeakHoursSeries([]);
                $channelBreakdown = $this->formatChannelBreakdown([], 0.0);
            }

            $paymentMethodSummary = $needPaymentMethods
                ? $this->getPaymentMethodSummary($businessId, $outletIds, $startDate, $endDate)
                : ['label' => [], 'value' => [], 'revenue' => []];

            // 2. Consolidated Item Analytics CTE (COGS + Top 5 Categories + Top 5 Products in 1 query)
            $itemAnalytics = $this->queryConsolidatedItemAnalytics(
                $businessId,
                $outletIds,
                $startDate,
                $endDate,
                $needCogs,
                $needCategories,
                $needTopProducts
            );

            $nowCogs = $needCogs ? $itemAnalytics['totalCogs'] : null;
            $grossProfit = $needCogs ? round($nowNetSales - (float) $nowCogs, 2) : null;
            $grossProfitMargin = $needCogs
                ? ($nowNetSales > 0 ? round(($grossProfit / $nowNetSales) * 100, 1) : 0.0)
                : null;

            // 3. Consolidated Inventory Health & Top 5 Critical Low-Stock Items (1 CTE scan)
            $ops = $this->operations();
            if ($needInventory) {
                $inventoryData = $ops->getConsolidatedInventory(
                    $businessId,
                    $outletIds,
                    $canViewCost,
                    $canInventory
                );
                $inventoryHealth = $inventoryData['health'];
                $lowStockSummary = [
                    'count' => $inventoryData['lowStockCount'],
                    'items' => $showLowStock ? $inventoryData['lowStockItems'] : [],
                ];
            } else {
                $inventoryHealth = [
                    'enabled' => $canInventory,
                    'total_tracked_skus' => 0,
                    'low_stock_count' => 0,
                    'out_of_stock_count' => 0,
                    'total_stock_value' => $canViewCost ? 0.0 : null,
                ];
                $lowStockSummary = [
                    'count' => 0,
                    'items' => [],
                ];
            }

            // 4. Finance Pulse (Cash Flow + Wholesale Receivables)
            $financePulse = $needFinancePulse
                ? $ops->getFinancePulse(
                    $businessId,
                    $outletIds,
                    $resolvedModuleOutletIds,
                    $startDate,
                    $endDate,
                    $resolvedCapabilities
                )
                : [
                    'cash_flow' => [
                        'enabled' => $resolvedCapabilities['cash_flow'] ?? false,
                        'total_cash_in' => 0.0,
                        'total_cash_out' => 0.0,
                        'net_cash_flow' => 0.0,
                        'pending_count' => 0,
                    ],
                    'receivables' => [
                        'enabled' => $resolvedCapabilities['sales_invoice'] ?? false,
                        'unpaid_amount' => 0.0,
                        'unpaid_count' => 0,
                        'overdue_amount' => 0.0,
                        'overdue_count' => 0,
                        'pending_approval_count' => 0,
                    ],
                ];

            // 5. Active Cashier Shifts & Operational Action Center
            $activeShifts = $needActiveShifts
                ? $ops->getActiveShifts(
                    $businessId,
                    $outletIds,
                    $resolvedCapabilities['shift'] ?? false
                )
                : [
                    'enabled' => $resolvedCapabilities['shift'] ?? false,
                    'open_count' => 0,
                    'total_opening_cash' => 0.0,
                    'total_live_sales' => 0.0,
                    'items' => [],
                ];
            $actionCenter = $showActionCenter
                ? $ops->getActionCenter(
                    $businessId,
                    $outletIds,
                    $resolvedCapabilities,
                    $financePulse,
                    $inventoryHealth,
                    $lowStockSummary['count']
                )
                : [
                    'counts' => [
                        'overdue_invoices' => 0,
                        'pending_invoices' => 0,
                        'pending_cash_flows' => 0,
                        'po_pending' => 0,
                        'po_receivable' => 0,
                        'opname_pending' => 0,
                        'adjustment_pending' => 0,
                        'transfer_pending' => 0,
                        'conversion_pending' => 0,
                        'low_stock' => 0,
                        'out_of_stock' => 0,
                    ],
                    'total_pending' => 0,
                ];

            // 6. Multi-Outlet Performance Leaderboard (only when report_sales + multi_outlet & viewing >1 outlet)
            $outletPerformance = $canReportSales
                && $canMultiOutlet
                && $showOutletPerformance
                && empty($outletId)
                && count($resolvedModuleOutletIds) > 1
                ? $ops->getOutletPerformance($businessId, $outletIds, $startDate, $endDate, $this->completedStatuses())
                : [];

            // 7. Recent 5 Transactions scoped by user channel permissions
            $recentTransactions = $showRecentTransactions
                ? $ops->getRecentTransactions(
                    $businessId,
                    $outletIds,
                    $startDate,
                    $endDate,
                    $this->completedStatuses(),
                    $resolvedCapabilities
                )
                : [];

            return [
                'filters' => [
                    'period' => $period,
                    'outlet' => $outletId ?? '',
                    'start_date' => $startDate?->toDateString(),
                    'end_date' => $endDate?->toDateString(),
                    'period_label' => $periodLabel,
                ],
                'capabilities' => $resolvedCapabilities,
                'visibility' => $resolvedVisibility,
                'totalSales' => [
                    'now' => $nowNetSales,
                    'previous' => $prevNetSales,
                    'growth' => $this->calculateGrowth($nowNetSales, $prevNetSales),
                ],
                'totalTransactions' => [
                    'now' => $nowTotalTx,
                    'previous' => $prevTotalTx,
                    'growth' => $this->calculateGrowth($nowTotalTx, $prevTotalTx),
                ],
                'averageSales' => [
                    'now' => (float) round($nowAov, 2),
                    'previous' => (float) round($prevAov, 2),
                    'growth' => $this->calculateGrowth($nowAov, $prevAov),
                ],
                'flashSummary' => [
                    'gross_sales' => $nowGrossSales,
                    'total_discount' => $nowDiscount,
                    'total_tax' => $nowTax,
                    'total_service_charge' => $nowServiceCharge,
                    'net_sales' => $nowNetSales,
                    'can_view_cost' => $needCogs,
                    'total_cogs' => $nowCogs,
                    'gross_profit' => $grossProfit,
                    'gross_profit_margin' => $grossProfitMargin,
                ],
                'channelBreakdown' => $channelBreakdown,
                'lowStockCount' => $lowStockSummary['count'],
                'inventoryHealth' => $inventoryHealth,
                'financePulse' => $financePulse,
                'activeShifts' => $activeShifts,
                'actionCenter' => $actionCenter,
                'salesTrend' => $salesTrend,
                'peakHours' => $peakHours,
                'categorySalesTrend' => $itemAnalytics['categorySalesTrend'],
                'paymentMethodSummary' => $paymentMethodSummary,
                'outletPerformance' => $outletPerformance,
                'mostSoldProducts' => $itemAnalytics['mostSoldProducts'],
                'lowStockProduct' => $lowStockSummary['items'],
                'productNotSold' => ($canReportProduct && $showNotSold)
                    ? $this->getProductNotSold($businessId, $outletIds, $startDate, $endDate)
                    : [],
                'recentTransactions' => $recentTransactions,
            ];
        });
    }

    /**
     * Get summary metrics for the dashboard with growth percentages.
     *
     * @param  array<string>  $outletIds
     * @return array<string, mixed>
     */
    public function getMetrics(
        string $businessId,
        array $outletIds,
        ?Carbon $startDate,
        ?Carbon $endDate,
        ?Carbon $prevStartDate,
        ?Carbon $prevEndDate
    ): array {
        $consolidated = $this->queryConsolidatedSalesAndTrend(
            $businessId,
            $outletIds,
            $startDate,
            $endDate,
            $prevStartDate,
            $prevEndDate,
            true
        );

        $nowNetSales = (float) $consolidated['now']['net_sales'];
        $prevNetSales = (float) $consolidated['prev']['net_sales'];

        $nowTotalTx = (int) $consolidated['now']['total_transactions'];
        $prevTotalTx = (int) $consolidated['prev']['total_transactions'];

        $nowAov = $nowTotalTx > 0 ? $nowNetSales / $nowTotalTx : 0.0;
        $prevAov = $prevTotalTx > 0 ? $prevNetSales / $prevTotalTx : 0.0;

        $lowStockSummary = $this->queryLowStockSummary($businessId, $outletIds);

        return [
            'totalSales' => [
                'now' => $nowNetSales,
                'previous' => $prevNetSales,
                'growth' => $this->calculateGrowth($nowNetSales, $prevNetSales),
            ],
            'totalTransactions' => [
                'now' => $nowTotalTx,
                'previous' => $prevTotalTx,
                'growth' => $this->calculateGrowth($nowTotalTx, $prevTotalTx),
            ],
            'averageSales' => [
                'now' => (float) round($nowAov, 2),
                'previous' => (float) round($prevAov, 2),
                'growth' => $this->calculateGrowth($nowAov, $prevAov),
            ],
            'lowStockCount' => $lowStockSummary['count'],
        ];
    }

    /**
     * Get sales trend data for charting.
     *
     * @param  array<string>  $outletIds
     * @return array<string, mixed>
     */
    public function getSalesTrend(
        string $businessId,
        array $outletIds,
        ?Carbon $startDate,
        ?Carbon $endDate,
        ?Carbon $prevStartDate,
        ?Carbon $prevEndDate,
        bool $isHourly
    ): array {
        $consolidated = $this->queryConsolidatedSalesAndTrend(
            $businessId,
            $outletIds,
            $startDate,
            $endDate,
            $prevStartDate,
            $prevEndDate,
            $isHourly
        );

        return $this->buildSalesTrendSeries(
            $consolidated['nowTrend'],
            $consolidated['prevTrend'],
            $startDate,
            $endDate,
            $prevStartDate,
            $isHourly
        );
    }

    /**
     * Execute a single consolidated query for metrics (now & prev), trend buckets, channel mix, and peak hours.
     *
     * @param  array<string>  $outletIds
     * @return array{
     *     now: array{gross_sales: float, total_discount: float, total_tax: float, total_service_charge: float, net_sales: float, total_transactions: int},
     *     prev: array{gross_sales: float, total_discount: float, total_tax: float, total_service_charge: float, net_sales: float, total_transactions: int},
     *     nowTrend: array<string|int, float>,
     *     prevTrend: array<string|int, float>,
     *     channelBreakdown: array<string, mixed>,
     *     hourlyBuckets: array<int, array{net_sales: float, count: int}>
     * }
     */
    private function queryConsolidatedSalesAndTrend(
        string $businessId,
        array $outletIds,
        ?Carbon $startDate,
        ?Carbon $endDate,
        ?Carbon $prevStartDate,
        ?Carbon $prevEndDate,
        bool $isHourly
    ): array {
        $emptySummary = [
            'gross_sales' => 0.0,
            'total_discount' => 0.0,
            'total_tax' => 0.0,
            'total_service_charge' => 0.0,
            'net_sales' => 0.0,
            'total_transactions' => 0,
        ];

        $driver = DB::connection()->getDriverName();
        $hourExpr = match ($driver) {
            'sqlite' => "CAST(strftime('%H', transactions.transaction_date) AS INTEGER)",
            'pgsql' => 'EXTRACT(HOUR FROM transactions.transaction_date)::int',
            default => 'HOUR(transactions.transaction_date)',
        };

        $query = $this->baseTransactionsQuery($businessId, $outletIds);

        // All-time preset: single grouped query by channel + hour_key (bounded to 4*24 <= 96 rows)
        if (! $startDate || ! $endDate) {
            $rows = $query
                ->selectRaw(
                    "{$hourExpr} as hour_key, ".
                    'transactions.channel as channel_key, '.
                    'COALESCE(SUM(transactions.subtotal), 0) as gross_sales, '.
                    'COALESCE(SUM(transactions.discount_amount), 0) as total_discount, '.
                    'COALESCE(SUM(transactions.tax_amount), 0) as total_tax, '.
                    'COALESCE(SUM(transactions.service_charge_amount), 0) as total_service_charge, '.
                    'COALESCE(SUM(transactions.total), 0) as net_sales, '.
                    'COUNT(transactions.id) as total_transactions'
                )
                ->groupBy('hour_key', 'transactions.channel')
                ->get();

            $now = $emptySummary;
            $hourlyBuckets = [];
            $channelStats = ['pos' => ['net_sales' => 0.0, 'count' => 0], 'wholesale' => ['net_sales' => 0.0, 'count' => 0], 'other' => ['net_sales' => 0.0, 'count' => 0]];

            foreach ($rows as $row) {
                $netSales = (float) ($row->net_sales ?? 0);
                $txCount = (int) ($row->total_transactions ?? 0);

                $now['gross_sales'] += (float) ($row->gross_sales ?? 0);
                $now['total_discount'] += (float) ($row->total_discount ?? 0);
                $now['total_tax'] += (float) ($row->total_tax ?? 0);
                $now['total_service_charge'] += (float) ($row->total_service_charge ?? 0);
                $now['net_sales'] += $netSales;
                $now['total_transactions'] += $txCount;

                $hourKey = (int) $row->hour_key;
                $hourlyBuckets[$hourKey] ??= ['net_sales' => 0.0, 'count' => 0];
                $hourlyBuckets[$hourKey]['net_sales'] += $netSales;
                $hourlyBuckets[$hourKey]['count'] += $txCount;

                $chGroup = $this->normalizeChannelGroup((string) ($row->channel_key ?? SalesChannelEnum::POS->value));
                $channelStats[$chGroup]['net_sales'] += $netSales;
                $channelStats[$chGroup]['count'] += $txCount;
            }

            return [
                'now' => $now,
                'prev' => $emptySummary,
                'nowTrend' => [],
                'prevTrend' => [],
                'channelBreakdown' => $this->formatChannelBreakdown($channelStats, $now['net_sales']),
                'hourlyBuckets' => $hourlyBuckets,
            ];
        }

        $groupExpr = match ($driver) {
            'sqlite' => $isHourly
                ? "CAST(strftime('%H', transactions.transaction_date) AS INTEGER)"
                : 'date(transactions.transaction_date)',
            'pgsql' => $isHourly
                ? 'EXTRACT(HOUR FROM transactions.transaction_date)::int'
                : "to_char(transactions.transaction_date, 'YYYY-MM-DD')",
            default => $isHourly
                ? 'HOUR(transactions.transaction_date)'
                : 'DATE(transactions.transaction_date)',
        };

        $hasPrev = $prevStartDate !== null && $prevEndDate !== null;
        if ($hasPrev) {
            if ($prevEndDate->copy()->addSeconds(2)->gte($startDate)) {
                $query->whereBetween('transactions.transaction_date', [$prevStartDate, $endDate]);
            } else {
                $query->where(function ($sub) use ($startDate, $endDate, $prevStartDate, $prevEndDate) {
                    $sub->whereBetween('transactions.transaction_date', [$startDate, $endDate])
                        ->orWhereBetween('transactions.transaction_date', [$prevStartDate, $prevEndDate]);
                });
            }

            $startStr = $startDate->toDateTimeString();
            $bucketExpr = "CASE WHEN transactions.transaction_date >= ? THEN 'now' ELSE 'prev' END";

            $rows = $query
                ->selectRaw(
                    "{$bucketExpr} as period_bucket, {$groupExpr} as time_key, {$hourExpr} as hour_key, transactions.channel as channel_key, ".
                    'COALESCE(SUM(transactions.subtotal), 0) as gross_sales, '.
                    'COALESCE(SUM(transactions.discount_amount), 0) as total_discount, '.
                    'COALESCE(SUM(transactions.tax_amount), 0) as total_tax, '.
                    'COALESCE(SUM(transactions.service_charge_amount), 0) as total_service_charge, '.
                    'COALESCE(SUM(transactions.total), 0) as net_sales, '.
                    'COUNT(transactions.id) as total_transactions',
                    [$startStr]
                )
                ->groupBy('period_bucket', 'time_key', 'hour_key', 'transactions.channel')
                ->get();
        } else {
            $query->whereBetween('transactions.transaction_date', [$startDate, $endDate]);

            $rows = $query
                ->selectRaw(
                    "'now' as period_bucket, {$groupExpr} as time_key, {$hourExpr} as hour_key, transactions.channel as channel_key, ".
                    'COALESCE(SUM(transactions.subtotal), 0) as gross_sales, '.
                    'COALESCE(SUM(transactions.discount_amount), 0) as total_discount, '.
                    'COALESCE(SUM(transactions.tax_amount), 0) as total_tax, '.
                    'COALESCE(SUM(transactions.service_charge_amount), 0) as total_service_charge, '.
                    'COALESCE(SUM(transactions.total), 0) as net_sales, '.
                    'COUNT(transactions.id) as total_transactions'
                )
                ->groupBy('time_key', 'hour_key', 'transactions.channel')
                ->get();
        }

        $now = $emptySummary;
        $prev = $emptySummary;
        $nowTrend = [];
        $prevTrend = [];
        $hourlyBuckets = [];
        $channelStats = [
            'pos' => ['net_sales' => 0.0, 'count' => 0],
            'wholesale' => ['net_sales' => 0.0, 'count' => 0],
            'other' => ['net_sales' => 0.0, 'count' => 0],
        ];

        foreach ($rows as $row) {
            $bucket = $row->period_bucket === 'prev' ? 'prev' : 'now';
            $netSales = (float) $row->net_sales;
            $txCount = (int) $row->total_transactions;
            $key = $isHourly ? (int) $row->time_key : (string) $row->time_key;

            if ($bucket === 'now') {
                $now['gross_sales'] += (float) $row->gross_sales;
                $now['total_discount'] += (float) $row->total_discount;
                $now['total_tax'] += (float) $row->total_tax;
                $now['total_service_charge'] += (float) $row->total_service_charge;
                $now['net_sales'] += $netSales;
                $now['total_transactions'] += $txCount;

                $nowTrend[$key] = ($nowTrend[$key] ?? 0.0) + $netSales;

                $hourKey = (int) $row->hour_key;
                $hourlyBuckets[$hourKey] ??= ['net_sales' => 0.0, 'count' => 0];
                $hourlyBuckets[$hourKey]['net_sales'] += $netSales;
                $hourlyBuckets[$hourKey]['count'] += $txCount;

                $chGroup = $this->normalizeChannelGroup((string) ($row->channel_key ?? SalesChannelEnum::POS->value));
                $channelStats[$chGroup]['net_sales'] += $netSales;
                $channelStats[$chGroup]['count'] += $txCount;
            } else {
                $prev['gross_sales'] += (float) $row->gross_sales;
                $prev['total_discount'] += (float) $row->total_discount;
                $prev['total_tax'] += (float) $row->total_tax;
                $prev['total_service_charge'] += (float) $row->total_service_charge;
                $prev['net_sales'] += $netSales;
                $prev['total_transactions'] += $txCount;

                $prevTrend[$key] = ($prevTrend[$key] ?? 0.0) + $netSales;
            }
        }

        return [
            'now' => $now,
            'prev' => $prev,
            'nowTrend' => $nowTrend,
            'prevTrend' => $prevTrend,
            'channelBreakdown' => $this->formatChannelBreakdown($channelStats, $now['net_sales']),
            'hourlyBuckets' => $hourlyBuckets,
        ];
    }

    private function normalizeChannelGroup(string $channel): string
    {
        return match ($channel) {
            SalesChannelEnum::POS->value => 'pos',
            SalesChannelEnum::Wholesale->value => 'wholesale',
            default => 'other',
        };
    }

    /**
     * Format POS vs Wholesale vs Other channel share percentages.
     *
     * @param  array<string, array{net_sales: float, count: int}>  $channelStats
     * @return array<string, mixed>
     */
    private function formatChannelBreakdown(array $channelStats, float $totalNetSales): array
    {
        $formatEntry = static function (array $entry, string $key, string $label) use ($totalNetSales): array {
            $sales = (float) ($entry['net_sales'] ?? 0);

            return [
                'key' => $key,
                'label' => $label,
                'net_sales' => $sales,
                'count' => (int) ($entry['count'] ?? 0),
                'share_pct' => $totalNetSales > 0 ? round(($sales / $totalNetSales) * 100, 1) : 0.0,
            ];
        };

        return [
            'pos' => $formatEntry($channelStats['pos'] ?? [], 'pos', 'Kasir POS'),
            'wholesale' => $formatEntry($channelStats['wholesale'] ?? [], 'wholesale', 'Faktur B2B'),
            'other' => $formatEntry($channelStats['other'] ?? [], 'other', 'Online / Lainnya'),
        ];
    }

    /**
     * Build 24-hour distribution series and peak hour highlight.
     *
     * @param  array<int, array{net_sales: float, count: int}>  $hourlyBuckets
     * @return array<string, mixed>
     */
    private function buildPeakHoursSeries(array $hourlyBuckets): array
    {
        $labels = [];
        $sales = [];
        $counts = [];

        $peakHour = null;
        $peakSales = 0.0;
        $peakCount = 0;

        for ($h = 0; $h < 24; $h++) {
            $label = str_pad((string) $h, 2, '0', STR_PAD_LEFT).':00';
            $hourSales = (float) ($hourlyBuckets[$h]['net_sales'] ?? 0.0);
            $hourCount = (int) ($hourlyBuckets[$h]['count'] ?? 0);

            $labels[] = $label;
            $sales[] = $hourSales;
            $counts[] = $hourCount;

            if ($hourSales > $peakSales || ($hourSales === $peakSales && $hourCount > $peakCount && $hourCount > 0)) {
                $peakSales = $hourSales;
                $peakCount = $hourCount;
                $peakHour = $label;
            }
        }

        return [
            'label' => $labels,
            'sales' => $sales,
            'counts' => $counts,
            'peak_hour' => $peakHour,
            'peak_sales' => $peakSales,
            'peak_count' => $peakCount,
        ];
    }

    /**
     * Build formatted chart trend labels & series from aggregated buckets.
     *
     * @param  array<string|int, float>  $nowTrend
     * @param  array<string|int, float>  $prevTrend
     * @return array<string, mixed>
     */
    private function buildSalesTrendSeries(
        array $nowTrend,
        array $prevTrend,
        ?Carbon $startDate,
        ?Carbon $endDate,
        ?Carbon $prevStartDate,
        bool $isHourly
    ): array {
        $labels = [];
        $nowData = [];
        $prevData = [];

        if ($isHourly) {
            for ($i = 0; $i < 24; $i++) {
                $labels[] = str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00';
                $nowData[] = (float) ($nowTrend[$i] ?? 0);
                $prevData[] = (float) ($prevTrend[$i] ?? 0);
            }
        } elseif ($startDate && $endDate) {
            $periodDays = CarbonPeriod::create($startDate, $endDate);
            $prevCurrent = $prevStartDate ? $prevStartDate->copy() : null;

            foreach ($periodDays as $date) {
                $dateKeyNow = $date->format('Y-m-d');
                $dateKeyPrev = $prevCurrent ? $prevCurrent->format('Y-m-d') : null;

                $labels[] = $date->translatedFormat('d M');
                $nowData[] = (float) ($nowTrend[$dateKeyNow] ?? 0);
                $prevData[] = (float) ($dateKeyPrev && isset($prevTrend[$dateKeyPrev]) ? $prevTrend[$dateKeyPrev] : 0);

                if ($prevCurrent) {
                    $prevCurrent->addDay();
                }
            }
        }

        return [
            'label' => $labels,
            'value' => [
                ['title' => 'Periode Ini', 'data' => $nowData],
                ['title' => 'Periode Lalu', 'data' => $prevData],
            ],
        ];
    }

    /**
     * Query COGS, Top 5 Categories, and Top 5 Most Sold Products in a single CTE pass over transaction_items.
     *
     * @param  array<string>  $outletIds
     * @return array{
     *     totalCogs: float,
     *     categorySalesTrend: array{label: array<string>, value: array<float>},
     *     mostSoldProducts: array<int, array{name: string, total: float|int, revenue: float}>
     * }
     */
    private function queryConsolidatedItemAnalytics(
        string $businessId,
        array $outletIds,
        ?Carbon $startDate,
        ?Carbon $endDate,
        bool $needCogs,
        bool $needCategories,
        ?bool $needTopProducts = null
    ): array {
        $needTopProducts ??= $needCategories;
        $empty = [
            'totalCogs' => 0.0,
            'categorySalesTrend' => ['label' => ['Belum Ada Data'], 'value' => [0.0]],
            'mostSoldProducts' => [],
        ];

        if (! $needCogs && ! $needCategories && ! $needTopProducts) {
            return $empty;
        }

        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $statuses = $this->completedStatuses();
        $statusPlaceholders = implode(', ', array_fill(0, count($statuses), '?'));

        $joinSql = $isPgsql
            ? 'INNER JOIN transactions ON transaction_items.transaction_id = transactions.id AND transaction_items.transaction_date = transactions.transaction_date'
            : 'INNER JOIN transactions ON transaction_items.transaction_id = transactions.id INNER JOIN outlets ON transactions.outlet_id = outlets.id';

        $whereParts = ["transactions.status IN ({$statusPlaceholders})"];
        $bindings = [...$statuses];

        if ($isPgsql) {
            $whereParts[] = 'transactions.business_id = ?';
            $whereParts[] = 'transaction_items.business_id = ?';
            $bindings[] = $businessId;
            $bindings[] = $businessId;
        } else {
            $whereParts[] = 'outlets.business_id = ?';
            $bindings[] = $businessId;
        }

        if (! empty($outletIds)) {
            $outletPlaceholders = implode(', ', array_fill(0, count($outletIds), '?'));
            $whereParts[] = "transactions.outlet_id IN ({$outletPlaceholders})";
            array_push($bindings, ...array_values($outletIds));
        }

        if ($startDate && $endDate) {
            $startStr = $startDate->toDateTimeString();
            $endStr = $endDate->toDateTimeString();
            $whereParts[] = 'transactions.transaction_date BETWEEN ? AND ?';
            $bindings[] = $startStr;
            $bindings[] = $endStr;

            if ($isPgsql) {
                $whereParts[] = 'transaction_items.transaction_date BETWEEN ? AND ?';
                $bindings[] = $startStr;
                $bindings[] = $endStr;
            }
        }

        $whereSql = implode(' AND ', $whereParts);
        $cogsExpr = $needCogs ? 'SUM(transaction_items.cogs_amount)' : '0';

        $ctes = [
            "product_agg AS (
                SELECT
                    transaction_items.product_id,
                    SUM(transaction_items.qty) AS qty_sum,
                    SUM(transaction_items.subtotal) AS rev_sum,
                    {$cogsExpr} AS cogs_sum
                FROM transaction_items
                {$joinSql}
                WHERE {$whereSql}
                GROUP BY transaction_items.product_id
            )",
        ];

        $unionBranches = [];
        if ($needCogs) {
            $ctes[] = "cogs_row AS (
                SELECT
                    'cogs' AS section,
                    '' AS label,
                    COALESCE(SUM(cogs_sum), 0) AS metric_a,
                    0 AS metric_b
                FROM product_agg
            )";
            $unionBranches[] = 'SELECT * FROM cogs_row';
        }

        if ($needCategories) {
            $ctes[] = "top_categories AS (
                SELECT
                    'category' AS section,
                    COALESCE(product_categories.name, 'Tanpa Kategori') AS label,
                    SUM(product_agg.rev_sum) AS metric_a,
                    0 AS metric_b
                FROM product_agg
                INNER JOIN products ON product_agg.product_id = products.id
                LEFT JOIN product_categories ON products.product_category_id = product_categories.id
                GROUP BY COALESCE(product_categories.name, 'Tanpa Kategori')
                ORDER BY metric_a DESC
                LIMIT 5
            )";
            $unionBranches[] = 'SELECT * FROM top_categories';
        }

        if ($needTopProducts) {
            $ctes[] = "top_products AS (
                SELECT
                    'product' AS section,
                    products.name AS label,
                    SUM(product_agg.qty_sum) AS metric_a,
                    SUM(product_agg.rev_sum) AS metric_b
                FROM product_agg
                INNER JOIN products ON product_agg.product_id = products.id
                GROUP BY products.id, products.name
                ORDER BY metric_a DESC
                LIMIT 5
            )";
            $unionBranches[] = 'SELECT * FROM top_products';
        }

        $sql = 'WITH '.implode(', ', $ctes).' '.implode(' UNION ALL ', $unionBranches);
        $rows = DB::select($sql, $bindings);

        $totalCogs = 0.0;
        $categoryLabels = [];
        $categoryValues = [];
        $mostSold = [];

        foreach ($rows as $row) {
            match ($row->section ?? '') {
                'cogs' => $totalCogs = (float) ($row->metric_a ?? 0),
                'category' => (function () use ($row, &$categoryLabels, &$categoryValues): void {
                    $categoryLabels[] = (string) $row->label;
                    $categoryValues[] = (float) $row->metric_a;
                })(),
                'product' => (function () use ($row, &$mostSold): void {
                    $qty = (float) $row->metric_a;
                    $mostSold[] = [
                        'name' => (string) $row->label,
                        'total' => fmod($qty, 1.0) === 0.0 ? (int) $qty : round($qty, 2),
                        'revenue' => (float) $row->metric_b,
                    ];
                })(),
                default => null,
            };
        }

        return [
            'totalCogs' => $totalCogs,
            'categorySalesTrend' => empty($categoryLabels)
                ? ['label' => ['Belum Ada Data'], 'value' => [0.0]]
                : ['label' => $categoryLabels, 'value' => $categoryValues],
            'mostSoldProducts' => $mostSold,
        ];
    }

    /**
     * Query total COGS for completed transactions in the active period.
     *
     * @param  array<string>  $outletIds
     */
    private function queryConsolidatedCogs(
        string $businessId,
        array $outletIds,
        ?Carbon $startDate,
        ?Carbon $endDate
    ): float {
        $query = $this->baseTransactionItemsQuery($businessId, $outletIds, $startDate, $endDate);

        $row = $query
            ->selectRaw('COALESCE(SUM(transaction_items.cogs_amount), 0) as total_cogs')
            ->first();

        return (float) ($row->total_cogs ?? 0);
    }

    /**
     * Get Sales Category Trend (Top 5 categories).
     *
     * @param  array<string>  $outletIds
     * @return array{label: array<string>, value: array<float>}
     */
    public function getCategorySalesTrend(string $businessId, array $outletIds, ?Carbon $startDate, ?Carbon $endDate): array
    {
        $results = $this->baseTransactionItemsQuery($businessId, $outletIds, $startDate, $endDate)
            ->join('products', 'transaction_items.product_id', '=', 'products.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->selectRaw("COALESCE(product_categories.name, 'Tanpa Kategori') as category_name, SUM(transaction_items.subtotal) as total_sales")
            ->groupBy('category_name')
            ->orderByDesc('total_sales')
            ->limit(5)
            ->get();

        $labels = [];
        $values = [];
        foreach ($results as $row) {
            $labels[] = $row->category_name;
            $values[] = (float) $row->total_sales;
        }

        if (empty($labels)) {
            return [
                'label' => ['Belum Ada Data'],
                'value' => [0.0],
            ];
        }

        return [
            'label' => $labels,
            'value' => $values,
        ];
    }

    /**
     * Get Payment Method Summary (net collected amount excluding cash change).
     *
     * @param  array<string>  $outletIds
     * @return array{label: array<string>, value: array<int>, revenue: array<float>}
     */
    public function getPaymentMethodSummary(string $businessId, array $outletIds, ?Carbon $startDate, ?Carbon $endDate): array
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        $query = DB::table('transactions')
            ->join('transaction_payments', function ($join) use ($isPgsql) {
                $join->on('transaction_payments.transaction_id', '=', 'transactions.id');
                if ($isPgsql) {
                    $join->on('transaction_payments.transaction_date', '=', 'transactions.transaction_date');
                }
            })
            ->join('payment_methods', 'transaction_payments.payment_method_id', '=', 'payment_methods.id')
            ->whereIn('transactions.status', $this->completedStatuses());

        if ($isPgsql) {
            $query->where('transactions.business_id', $businessId);
        } else {
            $query->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
                ->where('outlets.business_id', $businessId);
        }

        if (! empty($outletIds)) {
            $query->whereIn('transactions.outlet_id', $outletIds);
        }

        if ($startDate && $endDate) {
            $query->whereBetween('transactions.transaction_date', [$startDate, $endDate]);
        }

        $netExpr = 'CASE WHEN transaction_payments.amount > COALESCE(transaction_payments.change_amount, 0) '
            .'THEN transaction_payments.amount - COALESCE(transaction_payments.change_amount, 0) ELSE 0 END';

        $results = $query
            ->selectRaw("payment_methods.id, payment_methods.name, COUNT(transaction_payments.id) as total_tx, COALESCE(SUM({$netExpr}), 0) as total_rev")
            ->groupBy('payment_methods.id', 'payment_methods.name')
            ->orderByDesc('total_rev')
            ->orderByDesc('total_tx')
            ->get();

        $totalRevenue = (float) $results->sum('total_rev');
        $totalCount = (int) $results->sum('total_tx');

        $labels = [];
        $percentages = [];
        $revenues = [];

        foreach ($results as $row) {
            $rev = (float) $row->total_rev;
            $txCount = (int) $row->total_tx;

            if ($totalRevenue > 0) {
                $percentage = (int) round(($rev / $totalRevenue) * 100);
            } else {
                $percentage = $totalCount > 0 ? (int) round(($txCount / $totalCount) * 100) : 0;
            }

            $labels[] = $row->name;
            $percentages[] = $percentage;
            $revenues[] = $rev;
        }

        return [
            'label' => $labels,
            'value' => $percentages,
            'revenue' => $revenues,
        ];
    }

    /**
     * Get Top 5 Most Sold Products.
     *
     * @param  array<string>  $outletIds
     * @return array<int, array{name: string, total: float|int, revenue: float}>
     */
    public function getMostSoldProducts(string $businessId, array $outletIds, ?Carbon $startDate, ?Carbon $endDate): array
    {
        $results = $this->baseTransactionItemsQuery($businessId, $outletIds, $startDate, $endDate)
            ->join('products', 'transaction_items.product_id', '=', 'products.id')
            ->selectRaw('products.name, SUM(transaction_items.qty) as total, SUM(transaction_items.subtotal) as revenue')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        return array_map(function ($row) {
            $qty = (float) $row->total;

            return [
                'name' => $row->name,
                'total' => fmod($qty, 1.0) === 0.0 ? (int) $qty : round($qty, 2),
                'revenue' => (float) $row->revenue,
            ];
        }, $results->toArray());
    }

    /**
     * Get Top 5 Low Stock Products using per-outlet minimum_stock and active tracked items.
     *
     * @param  array<string>  $outletIds
     * @return array<int, array{name: string, outlet_name: ?string, stock: float, min_stock: float}>
     */
    public function getLowStockProducts(string $businessId, array $outletIds): array
    {
        return $this->queryLowStockSummary($businessId, $outletIds)['items'];
    }

    /**
     * Query top 5 low-stock balances and total low-stock count in one round-trip.
     *
     * @param  array<string>  $outletIds
     * @return array{count: int, items: array<int, array{name: string, outlet_name: ?string, stock: float, min_stock: float}>}
     */
    private function queryLowStockSummary(string $businessId, array $outletIds): array
    {
        $query = DB::table('inventory_balances')
            ->join('inventory_items', 'inventory_balances.inventory_item_id', '=', 'inventory_items.id')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('outlets', 'inventory_balances.outlet_id', '=', 'outlets.id')
            ->where('inventory_balances.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->where('product_items.track_inventory', true)
            ->where('product_items.is_active', true)
            ->whereNull('product_items.deleted_at')
            ->where('inventory_balances.minimum_stock', '>', 0)
            ->whereColumn('inventory_balances.current_stock', '<=', 'inventory_balances.minimum_stock');

        if (! empty($outletIds)) {
            $query->whereIn('inventory_balances.outlet_id', $outletIds);
        }

        $rows = $query
            ->selectRaw(
                'product_items.name, '.
                'product_items.variant_combination, '.
                'outlets.name as outlet_name, '.
                'inventory_balances.current_stock as stock, '.
                'inventory_balances.minimum_stock as min_stock, '.
                'COUNT(*) OVER() as total_count'
            )
            ->orderByRaw('(inventory_balances.current_stock - inventory_balances.minimum_stock) ASC')
            ->limit(5)
            ->get();

        if ($rows->isEmpty()) {
            return [
                'count' => 0,
                'items' => [],
            ];
        }

        $totalCount = (int) $rows->first()->total_count;
        $showOutletName = empty($outletIds) || count($outletIds) > 1;

        $items = $rows->map(function ($row) use ($showOutletName) {
            $name = (string) $row->name;
            if (! empty($row->variant_combination) && ! str_contains($name, (string) $row->variant_combination)) {
                $name .= " ({$row->variant_combination})";
            }

            return [
                'name' => $name,
                'outlet_name' => $showOutletName ? $row->outlet_name : null,
                'stock' => (float) round((float) $row->stock, 2),
                'min_stock' => (float) round((float) $row->min_stock, 2),
            ];
        })->all();

        return [
            'count' => $totalCount,
            'items' => $items,
        ];
    }

    /**
     * Get Top 5 Sellable Products Not Sold in the period.
     *
     * @param  array<string>  $outletIds
     * @return array<int, array{name: string}>
     */
    public function getProductNotSold(string $businessId, array $outletIds, ?Carbon $startDate, ?Carbon $endDate): array
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        $results = DB::table('products')
            ->where('products.business_id', $businessId)
            ->whereNull('products.deleted_at')
            ->where('products.sellable', true)
            ->where('products.is_show', true)
            ->when(! empty($outletIds), function ($query) use ($outletIds) {
                $query->whereExists(function ($sub) use ($outletIds) {
                    $sub->select(DB::raw(1))
                        ->from('outlet_product')
                        ->whereColumn('outlet_product.product_id', 'products.id')
                        ->whereIn('outlet_product.outlet_id', $outletIds)
                        ->where('outlet_product.is_enabled', true);
                });
            })
            ->whereNotExists(function ($query) use ($businessId, $outletIds, $startDate, $endDate, $isPgsql) {
                $query->select(DB::raw(1))
                    ->from('transaction_items')
                    ->join('transactions', function ($join) use ($isPgsql) {
                        $join->on('transaction_items.transaction_id', '=', 'transactions.id');
                        if ($isPgsql) {
                            $join->on('transaction_items.transaction_date', '=', 'transactions.transaction_date');
                        }
                    })
                    ->whereColumn('transaction_items.product_id', 'products.id')
                    ->whereIn('transactions.status', $this->completedStatuses())
                    ->when($isPgsql, function ($sub) use ($businessId) {
                        $sub->where('transactions.business_id', $businessId)
                            ->where('transaction_items.business_id', $businessId);
                    }, function ($sub) use ($businessId) {
                        $sub->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
                            ->where('outlets.business_id', $businessId);
                    })
                    ->when(! empty($outletIds), function ($subQuery) use ($outletIds) {
                        $subQuery->whereIn('transactions.outlet_id', $outletIds);
                    })
                    ->when($startDate && $endDate, function ($subQuery) use ($startDate, $endDate, $isPgsql) {
                        $subQuery->whereBetween('transactions.transaction_date', [$startDate, $endDate]);
                        if ($isPgsql) {
                            $subQuery->whereBetween('transaction_items.transaction_date', [$startDate, $endDate]);
                        }
                    });
            })
            ->select('products.name')
            ->orderBy('products.name')
            ->limit(5)
            ->get();

        return array_map(function ($row) {
            return ['name' => $row->name];
        }, $results->toArray());
    }

    /**
     * Resolve start and end dates based on period preset.
     *
     * @return array{0: ?Carbon, 1: ?Carbon, 2: ?Carbon, 3: ?Carbon, 4: string}
     */
    public function resolveDateRanges(string $period, ?string $customStart = null, ?string $customEnd = null): array
    {
        return match ($period) {
            DatePresetEnum::YESTERDAY->value => [
                now()->subDay()->startOfDay(),
                now()->subDay()->endOfDay(),
                now()->subDays(2)->startOfDay(),
                now()->subDays(2)->endOfDay(),
                DatePresetEnum::YESTERDAY->label(),
            ],
            '7_days', DatePresetEnum::LAST_7_DAYS->value => [
                now()->subDays(6)->startOfDay(),
                now()->endOfDay(),
                now()->subDays(13)->startOfDay(),
                now()->subDays(7)->endOfDay(),
                DatePresetEnum::LAST_7_DAYS->label(),
            ],
            DatePresetEnum::LAST_30_DAYS->value => [
                now()->subDays(29)->startOfDay(),
                now()->endOfDay(),
                now()->subDays(59)->startOfDay(),
                now()->subDays(30)->endOfDay(),
                DatePresetEnum::LAST_30_DAYS->label(),
            ],
            DatePresetEnum::THIS_MONTH->value => [
                now()->startOfMonth(),
                now()->endOfMonth(),
                now()->subMonth()->startOfMonth(),
                now()->subMonth()->endOfMonth(),
                DatePresetEnum::THIS_MONTH->label(),
            ],
            DatePresetEnum::LAST_MONTH->value => [
                now()->subMonth()->startOfMonth(),
                now()->subMonth()->endOfMonth(),
                now()->subMonths(2)->startOfMonth(),
                now()->subMonths(2)->endOfMonth(),
                DatePresetEnum::LAST_MONTH->label(),
            ],
            DatePresetEnum::THIS_YEAR->value => [
                now()->startOfYear(),
                now()->endOfYear(),
                now()->subYear()->startOfYear(),
                now()->subYear()->endOfYear(),
                DatePresetEnum::THIS_YEAR->label(),
            ],
            'all_time' => [
                null,
                null,
                null,
                null,
                'Sepanjang Waktu',
            ],
            DatePresetEnum::CUSTOM->value => $this->resolveCustomRange($customStart, $customEnd),
            default => [
                now()->startOfDay(),
                now()->endOfDay(),
                now()->subDay()->startOfDay(),
                now()->subDay()->endOfDay(),
                DatePresetEnum::TODAY->label(),
            ],
        };
    }

    /**
     * Resolve custom date range.
     *
     * @return array{0: ?Carbon, 1: ?Carbon, 2: ?Carbon, 3: ?Carbon, 4: string}
     */
    protected function resolveCustomRange(?string $customStart, ?string $customEnd): array
    {
        $start = $customStart ? Carbon::parse($customStart)->startOfDay() : now()->startOfDay();
        $end = $customEnd ? Carbon::parse($customEnd)->endOfDay() : now()->endOfDay();

        $diffDays = max(1, (int) $start->diffInDays($end) + 1);
        $prevStart = $start->copy()->subDays($diffDays);
        $prevEnd = $start->copy()->subDay()->endOfDay();

        $label = $start->translatedFormat('d M Y').' - '.$end->translatedFormat('d M Y');

        return [$start, $end, $prevStart, $prevEnd, $label];
    }

    /**
     * Resolve outlet IDs array scoped to business and user accessibility.
     *
     * @param  array<string>  $accessibleOutletIds
     * @return array<string>
     */
    protected function resolveOutletIds(string $businessId, ?string $outletId, array $accessibleOutletIds = []): array
    {
        if (! empty($outletId)) {
            $query = Outlet::query()
                ->where('business_id', $businessId)
                ->where('id', $outletId);

            if (! empty($accessibleOutletIds)) {
                $query->whereIn('id', $accessibleOutletIds);
            }

            $exists = $query->exists();

            return $exists ? [$outletId] : [];
        }

        return $accessibleOutletIds;
    }

    /**
     * Calculate growth percentage between current and previous values.
     */
    protected function calculateGrowth(float|int $current, float|int $previous): float
    {
        if ($previous <= 0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return (float) round((($current - $previous) / $previous) * 100, 1);
    }

    /**
     * Base query builder for completed transactions scoped to business & outlets.
     *
     * @param  array<string>  $outletIds
     */
    private function baseTransactionsQuery(string $businessId, array $outletIds): Builder
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        $query = DB::table('transactions')
            ->whereIn('transactions.status', $this->completedStatuses());

        if ($isPgsql) {
            $query->where('transactions.business_id', $businessId);
        } else {
            $query->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
                ->where('outlets.business_id', $businessId);
        }

        if (! empty($outletIds)) {
            $query->whereIn('transactions.outlet_id', $outletIds);
        }

        return $query;
    }

    /**
     * Base query builder for transaction_items joined to completed transactions with partition pruning.
     *
     * @param  array<string>  $outletIds
     */
    private function baseTransactionItemsQuery(
        string $businessId,
        array $outletIds,
        ?Carbon $startDate,
        ?Carbon $endDate
    ): Builder {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        $query = DB::table('transaction_items')
            ->join('transactions', function ($join) use ($isPgsql) {
                $join->on('transaction_items.transaction_id', '=', 'transactions.id');
                if ($isPgsql) {
                    $join->on('transaction_items.transaction_date', '=', 'transactions.transaction_date');
                }
            })
            ->whereIn('transactions.status', $this->completedStatuses());

        if ($isPgsql) {
            $query->where('transactions.business_id', $businessId)
                ->where('transaction_items.business_id', $businessId);
        } else {
            $query->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
                ->where('outlets.business_id', $businessId);
        }

        if (! empty($outletIds)) {
            $query->whereIn('transactions.outlet_id', $outletIds);
        }

        if ($startDate && $endDate) {
            $query->whereBetween('transactions.transaction_date', [$startDate, $endDate]);
            if ($isPgsql) {
                $query->whereBetween('transaction_items.transaction_date', [$startDate, $endDate]);
            }
        }

        return $query;
    }

    /**
     * Return canonical completed transaction status values.
     *
     * @return array<int, string>
     */
    private function completedStatuses(): array
    {
        return [TransactionStatus::Completed->value, 'paid'];
    }

    /**
     * Resolve explicit capability flags with backward-compatible defaults for service-level callers.
     *
     * @param  array<string, bool>  $capabilities
     * @return array<string, bool>
     */
    private function resolveCapabilities(array $capabilities, bool $canViewCost): array
    {
        if (empty($capabilities)) {
            return [
                'view_cost' => $canViewCost,
                'report_sales' => true,
                'report_product' => true,
                'pos' => true,
                'sales_invoice' => true,
                'cash_flow' => true,
                'shift' => true,
                'inventory' => true,
                'purchase_order' => true,
                'stock_opname' => true,
                'stock_adjustment' => true,
                'stock_transfer' => true,
                'stock_conversion' => true,
                'multi_outlet' => true,
            ];
        }

        return array_merge($capabilities, ['view_cost' => $canViewCost]);
    }

    /**
     * Normalize visibility preferences for the 13 Dashboard Overview section keys.
     *
     * @param  array<string, bool>  $visibility
     * @return array<string, bool>
     */
    private function resolveVisibility(array $visibility): array
    {
        $resolved = [];
        foreach (ReportVisibilityKeyEnum::overviewCases() as $case) {
            $key = $case->value;
            $resolved[$key] = array_key_exists($key, $visibility)
                ? (bool) $visibility[$key]
                : true;
        }

        return $resolved;
    }

    /**
     * Return safe empty payload when user has no accessible outlets.
     *
     * @param  array<string, bool>  $capabilities
     * @param  array<string, bool>  $visibility
     * @return array<string, mixed>
     */
    private function emptyDashboardPayload(
        string $period,
        ?string $outletId,
        ?Carbon $startDate,
        ?Carbon $endDate,
        string $periodLabel,
        bool $canViewCost,
        array $capabilities = [],
        array $visibility = []
    ): array {
        return [
            'filters' => [
                'period' => $period,
                'outlet' => $outletId ?? '',
                'start_date' => $startDate?->toDateString(),
                'end_date' => $endDate?->toDateString(),
                'period_label' => $periodLabel,
            ],
            'capabilities' => $capabilities,
            'visibility' => $this->resolveVisibility($visibility),
            'totalSales' => ['now' => 0.0, 'previous' => 0.0, 'growth' => 0.0],
            'totalTransactions' => ['now' => 0, 'previous' => 0, 'growth' => 0.0],
            'averageSales' => ['now' => 0.0, 'previous' => 0.0, 'growth' => 0.0],
            'flashSummary' => [
                'gross_sales' => 0.0,
                'total_discount' => 0.0,
                'total_tax' => 0.0,
                'total_service_charge' => 0.0,
                'net_sales' => 0.0,
                'can_view_cost' => $canViewCost,
                'total_cogs' => $canViewCost ? 0.0 : null,
                'gross_profit' => $canViewCost ? 0.0 : null,
                'gross_profit_margin' => $canViewCost ? 0.0 : null,
            ],
            'channelBreakdown' => $this->formatChannelBreakdown([], 0.0),
            'lowStockCount' => 0,
            'inventoryHealth' => [
                'enabled' => $capabilities['inventory'] ?? false,
                'total_tracked_skus' => 0,
                'low_stock_count' => 0,
                'out_of_stock_count' => 0,
                'total_stock_value' => $canViewCost ? 0.0 : null,
            ],
            'financePulse' => [
                'cash_flow' => [
                    'enabled' => $capabilities['cash_flow'] ?? false,
                    'total_cash_in' => 0.0,
                    'total_cash_out' => 0.0,
                    'net_cash_flow' => 0.0,
                    'pending_count' => 0,
                ],
                'receivables' => [
                    'enabled' => $capabilities['sales_invoice'] ?? false,
                    'unpaid_amount' => 0.0,
                    'unpaid_count' => 0,
                    'overdue_amount' => 0.0,
                    'overdue_count' => 0,
                    'pending_approval_count' => 0,
                ],
            ],
            'activeShifts' => [
                'enabled' => $capabilities['shift'] ?? false,
                'open_count' => 0,
                'total_opening_cash' => 0.0,
                'total_live_sales' => 0.0,
                'items' => [],
            ],
            'actionCenter' => [
                'counts' => [
                    'overdue_invoices' => 0,
                    'pending_invoices' => 0,
                    'pending_cash_flows' => 0,
                    'po_pending' => 0,
                    'po_receivable' => 0,
                    'opname_pending' => 0,
                    'adjustment_pending' => 0,
                    'transfer_pending' => 0,
                    'conversion_pending' => 0,
                    'low_stock' => 0,
                    'out_of_stock' => 0,
                ],
                'total_pending' => 0,
            ],
            'salesTrend' => ['label' => [], 'value' => []],
            'peakHours' => $this->buildPeakHoursSeries([]),
            'categorySalesTrend' => ['label' => ['Belum Ada Data'], 'value' => [0.0]],
            'paymentMethodSummary' => ['label' => [], 'value' => [], 'revenue' => []],
            'outletPerformance' => [],
            'mostSoldProducts' => [],
            'lowStockProduct' => [],
            'productNotSold' => [],
            'recentTransactions' => [],
        ];
    }
}
