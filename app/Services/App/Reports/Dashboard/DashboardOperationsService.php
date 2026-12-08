<?php

declare(strict_types=1);

namespace App\Services\App\Reports\Dashboard;

use App\Enums\AdjustmentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesChannelEnum;
use App\Enums\ShiftStatus;
use App\Enums\StockConversionStatus;
use App\Enums\StockOpnameStatus;
use App\Enums\StockTransferStatus;
use App\Enums\TransactionStatus;
use App\Services\App\CashFlow\ShiftCashFlowBridgeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardOperationsService
{
    public function __construct(
        private readonly ShiftCashFlowBridgeService $cashFlowBridge,
    ) {}

    /**
     * Query Cash Flow summary and B2B Wholesale Accounts Receivable snapshot.
     *
     * @param  array<int, string>  $outletIds
     * @param  array<int, string>  $resolvedModuleOutletIds
     * @param  array<string, bool>  $capabilities
     * @return array<string, mixed>
     */
    public function getFinancePulse(
        string $businessId,
        array $outletIds,
        array $resolvedModuleOutletIds,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $capabilities
    ): array {
        $cashFlow = [
            'enabled' => false,
            'total_cash_in' => 0.0,
            'total_cash_out' => 0.0,
            'net_cash_flow' => 0.0,
            'pending_count' => 0,
        ];

        if ($capabilities['cash_flow'] ?? false) {
            $summary = $this->cashFlowBridge->getSummary($businessId, $resolvedModuleOutletIds, [
                'start_date' => $startDate?->toDateString(),
                'end_date' => $endDate?->toDateString(),
            ]);

            $cashFlow = [
                'enabled' => true,
                'total_cash_in' => (float) $summary['total_cash_in'],
                'total_cash_out' => (float) $summary['total_cash_out'],
                'net_cash_flow' => (float) $summary['net_cash_flow'],
                'pending_count' => (int) $summary['pending_count'],
            ];
        }

        $receivables = [
            'enabled' => false,
            'unpaid_amount' => 0.0,
            'unpaid_count' => 0,
            'overdue_amount' => 0.0,
            'overdue_count' => 0,
            'pending_approval_count' => 0,
        ];

        if ($capabilities['sales_invoice'] ?? false) {
            $isPgsql = DB::connection()->getDriverName() === 'pgsql';
            $todayStr = now()->toDateString();
            $completed = TransactionStatus::Completed->value;
            $pendingApproval = TransactionStatus::PendingApproval->value;

            $query = DB::table('transactions')
                ->leftJoin('transaction_invoices', function ($join) use ($isPgsql) {
                    $join->on('transaction_invoices.transaction_id', '=', 'transactions.id');
                    if ($isPgsql) {
                        $join->on('transaction_invoices.transaction_date', '=', 'transactions.transaction_date');
                    }
                })
                ->where('transactions.channel', SalesChannelEnum::Wholesale->value)
                ->where(function ($sub) use ($completed, $pendingApproval) {
                    $sub->where(function ($open) use ($completed) {
                        $open->where('transactions.status', $completed)
                            ->where('transactions.balance_due', '>', 0);
                    })->orWhere('transactions.status', $pendingApproval);
                });

            if ($isPgsql) {
                $query->where('transactions.business_id', $businessId);
            } else {
                $query->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
                    ->where('outlets.business_id', $businessId);
            }

            if (! empty($outletIds)) {
                $query->whereIn('transactions.outlet_id', $outletIds);
            }

            $arRow = $query->selectRaw(
                'COALESCE(SUM(CASE WHEN transactions.status = ? AND transactions.balance_due > 0 THEN transactions.balance_due ELSE 0 END), 0) as unpaid_amount, '.
                'COALESCE(SUM(CASE WHEN transactions.status = ? AND transactions.balance_due > 0 THEN 1 ELSE 0 END), 0) as unpaid_count, '.
                'COALESCE(SUM(CASE WHEN transactions.status = ? AND transactions.balance_due > 0 AND transaction_invoices.due_date < ? THEN transactions.balance_due ELSE 0 END), 0) as overdue_amount, '.
                'COALESCE(SUM(CASE WHEN transactions.status = ? AND transactions.balance_due > 0 AND transaction_invoices.due_date < ? THEN 1 ELSE 0 END), 0) as overdue_count, '.
                'COALESCE(SUM(CASE WHEN transactions.status = ? THEN 1 ELSE 0 END), 0) as pending_approval_count',
                [
                    $completed,
                    $completed,
                    $completed,
                    $todayStr,
                    $completed,
                    $todayStr,
                    $pendingApproval,
                ]
            )->first();

            $receivables = [
                'enabled' => true,
                'unpaid_amount' => (float) ($arRow->unpaid_amount ?? 0),
                'unpaid_count' => (int) ($arRow->unpaid_count ?? 0),
                'overdue_amount' => (float) ($arRow->overdue_amount ?? 0),
                'overdue_count' => (int) ($arRow->overdue_count ?? 0),
                'pending_approval_count' => (int) ($arRow->pending_approval_count ?? 0),
            ];
        }

        return [
            'cash_flow' => $cashFlow,
            'receivables' => $receivables,
        ];
    }

    /**
     * Query currently open cashier shifts scoped to business & outlets in a single round-trip.
     *
     * @param  array<int, string>  $outletIds
     * @return array<string, mixed>
     */
    public function getActiveShifts(string $businessId, array $outletIds, bool $enabled): array
    {
        if (! $enabled) {
            return [
                'enabled' => false,
                'open_count' => 0,
                'total_opening_cash' => 0.0,
                'total_live_sales' => 0.0,
                'items' => [],
            ];
        }

        $query = DB::table('shifts')
            ->join('outlets', 'shifts.outlet_id', '=', 'outlets.id')
            ->leftJoin('users', 'shifts.user_id', '=', 'users.id')
            ->leftJoin('outlet_devices', 'shifts.outlet_device_id', '=', 'outlet_devices.id')
            ->where('outlets.business_id', $businessId)
            ->where('shifts.status', ShiftStatus::Open->value);

        if (! empty($outletIds)) {
            $query->whereIn('shifts.outlet_id', $outletIds);
        }

        $rows = $query
            ->selectRaw(
                'shifts.id, '.
                'shifts.shift_number, '.
                'shifts.opening_cash, '.
                'shifts.total_sales, '.
                'shifts.created_at, '.
                'outlets.name as outlet_name, '.
                'users.name as cashier_name, '.
                'outlet_devices.device_name, '.
                'COUNT(*) OVER() as total_open_count, '.
                'COALESCE(SUM(shifts.opening_cash) OVER(), 0) as sum_opening_cash, '.
                'COALESCE(SUM(shifts.total_sales) OVER(), 0) as sum_live_sales'
            )
            ->orderByDesc('shifts.created_at')
            ->limit(5)
            ->get();

        if ($rows->isEmpty()) {
            return [
                'enabled' => true,
                'open_count' => 0,
                'total_opening_cash' => 0.0,
                'total_live_sales' => 0.0,
                'items' => [],
            ];
        }

        $first = $rows->first();

        return [
            'enabled' => true,
            'open_count' => (int) ($first->total_open_count ?? 0),
            'total_opening_cash' => (float) ($first->sum_opening_cash ?? 0),
            'total_live_sales' => (float) ($first->sum_live_sales ?? 0),
            'items' => $rows->map(function ($row) {
                $openedAt = $row->created_at ? Carbon::parse((string) $row->created_at) : null;

                return [
                    'id' => (string) $row->id,
                    'shift_number' => (string) $row->shift_number,
                    'cashier_name' => (string) ($row->cashier_name ?: 'Kasir'),
                    'outlet_name' => (string) ($row->outlet_name ?: '-'),
                    'device_name' => $row->device_name ? (string) $row->device_name : null,
                    'opening_cash' => (float) ($row->opening_cash ?? 0),
                    'total_sales' => (float) ($row->total_sales ?? 0),
                    'opened_time' => $openedAt ? $openedAt->format('H:i') : '-',
                    'opened_human' => $openedAt ? $openedAt->diffForHumans() : '-',
                ];
            })->all(),
        ];
    }

    /**
     * Query overall active tracked inventory health and optional asset valuation.
     *
     * @param  array<int, string>  $outletIds
     * @return array<string, mixed>
     */
    public function getInventoryHealth(string $businessId, array $outletIds, bool $canViewCost, bool $enabled): array
    {
        if (! $enabled) {
            return [
                'enabled' => false,
                'total_tracked_skus' => 0,
                'low_stock_count' => 0,
                'out_of_stock_count' => 0,
                'total_stock_value' => null,
            ];
        }

        $query = DB::table('inventory_balances')
            ->join('inventory_items', 'inventory_balances.inventory_item_id', '=', 'inventory_items.id')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->where('inventory_balances.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->where('product_items.track_inventory', true)
            ->where('product_items.is_active', true)
            ->whereNull('product_items.deleted_at');

        if (! empty($outletIds)) {
            $query->whereIn('inventory_balances.outlet_id', $outletIds);
        }

        $valueSelect = $canViewCost
            ? ', COALESCE(SUM(inventory_balances.total_value), 0) as total_stock_value'
            : '';

        $row = $query->selectRaw(
            'COUNT(*) as total_tracked_skus, '.
            'COALESCE(SUM(CASE WHEN inventory_balances.minimum_stock > 0 AND inventory_balances.current_stock > 0 AND inventory_balances.current_stock <= inventory_balances.minimum_stock THEN 1 ELSE 0 END), 0) as low_stock_count, '.
            'COALESCE(SUM(CASE WHEN inventory_balances.current_stock <= 0 THEN 1 ELSE 0 END), 0) as out_of_stock_count'.
            $valueSelect
        )->first();

        return [
            'enabled' => true,
            'total_tracked_skus' => (int) ($row->total_tracked_skus ?? 0),
            'low_stock_count' => (int) ($row->low_stock_count ?? 0),
            'out_of_stock_count' => (int) ($row->out_of_stock_count ?? 0),
            'total_stock_value' => $canViewCost ? (float) ($row->total_stock_value ?? 0) : null,
        ];
    }

    /**
     * Query tracked inventory health and top 5 critical low-stock items in a single CTE scan.
     *
     * @param  array<int, string>  $outletIds
     * @return array{
     *     health: array<string, mixed>,
     *     lowStockCount: int,
     *     lowStockItems: array<int, array{name: string, outlet_name: ?string, stock: float, min_stock: float}>
     * }
     */
    public function getConsolidatedInventory(string $businessId, array $outletIds, bool $canViewCost, bool $enabled): array
    {
        if (! $enabled) {
            return [
                'health' => [
                    'enabled' => false,
                    'total_tracked_skus' => 0,
                    'low_stock_count' => 0,
                    'out_of_stock_count' => 0,
                    'total_stock_value' => null,
                ],
                'lowStockCount' => 0,
                'lowStockItems' => [],
            ];
        }

        [$outletInSql, $outletBindings] = $this->outletInSql('inventory_balances.outlet_id', $outletIds);
        $valueSelect = $canViewCost
            ? 'COALESCE(SUM(total_value), 0) as stock_value'
            : '0 as stock_value';

        $sql = "
            WITH tracked_inv AS (
                SELECT
                    inventory_balances.outlet_id,
                    inventory_balances.current_stock,
                    inventory_balances.minimum_stock,
                    inventory_balances.total_value,
                    product_items.name AS item_name,
                    product_items.variant_combination
                FROM inventory_balances
                INNER JOIN inventory_items ON inventory_balances.inventory_item_id = inventory_items.id
                INNER JOIN product_items ON inventory_items.product_item_id = product_items.id
                WHERE inventory_balances.business_id = ?
                  AND inventory_items.is_active = true
                  AND product_items.track_inventory = true
                  AND product_items.is_active = true
                  AND product_items.deleted_at IS NULL
                  {$outletInSql}
            ),
            summary_row AS (
                SELECT
                    'summary' AS row_type,
                    '' AS item_name,
                    '' AS variant_combination,
                    '' AS outlet_name,
                    COUNT(*) AS stock_or_sku_count,
                    COALESCE(SUM(CASE WHEN minimum_stock > 0 AND current_stock <= minimum_stock THEN 1 ELSE 0 END), 0) AS critical_count,
                    COALESCE(SUM(CASE WHEN minimum_stock > 0 AND current_stock > 0 AND current_stock <= minimum_stock THEN 1 ELSE 0 END), 0) AS low_count,
                    COALESCE(SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END), 0) AS out_count,
                    {$valueSelect}
                FROM tracked_inv
            ),
            low_items AS (
                SELECT
                    'item' AS row_type,
                    tracked_inv.item_name,
                    COALESCE(tracked_inv.variant_combination, '') AS variant_combination,
                    COALESCE(outlets.name, '') AS outlet_name,
                    tracked_inv.current_stock AS stock_or_sku_count,
                    tracked_inv.minimum_stock AS critical_count,
                    0 AS low_count,
                    0 AS out_count,
                    0 AS stock_value
                FROM tracked_inv
                LEFT JOIN outlets ON tracked_inv.outlet_id = outlets.id
                WHERE tracked_inv.minimum_stock > 0
                  AND tracked_inv.current_stock <= tracked_inv.minimum_stock
                ORDER BY (tracked_inv.current_stock - tracked_inv.minimum_stock) ASC
                LIMIT 5
            )
            SELECT * FROM summary_row
            UNION ALL
            SELECT * FROM low_items
        ";

        $rows = DB::select($sql, [$businessId, ...$outletBindings]);

        $summary = null;
        $rawItems = [];
        foreach ($rows as $row) {
            if (($row->row_type ?? '') === 'summary') {
                $summary = $row;
            } else {
                $rawItems[] = $row;
            }
        }

        $showOutletName = empty($outletIds) || count($outletIds) > 1;
        $items = array_map(static function ($row) use ($showOutletName): array {
            $name = (string) $row->item_name;
            $variant = (string) ($row->variant_combination ?? '');
            if ($variant !== '' && ! str_contains($name, $variant)) {
                $name .= " ({$variant})";
            }

            return [
                'name' => $name,
                'outlet_name' => $showOutletName && ($row->outlet_name ?? '') !== '' ? (string) $row->outlet_name : null,
                'stock' => (float) round((float) $row->stock_or_sku_count, 2),
                'min_stock' => (float) round((float) $row->critical_count, 2),
            ];
        }, $rawItems);

        return [
            'health' => [
                'enabled' => true,
                'total_tracked_skus' => (int) ($summary->stock_or_sku_count ?? 0),
                'low_stock_count' => (int) ($summary->low_count ?? 0),
                'out_of_stock_count' => (int) ($summary->out_count ?? 0),
                'total_stock_value' => $canViewCost ? (float) ($summary->stock_value ?? 0) : null,
            ],
            'lowStockCount' => (int) ($summary->critical_count ?? 0),
            'lowStockItems' => $items,
        ];
    }

    /**
     * Evaluate all operational pending queue counts in a single scalar-subquery SQL round-trip
     * and assemble the prioritized Action Center payload.
     *
     * @param  array<int, string>  $outletIds
     * @param  array<string, bool>  $capabilities
     * @param  array<string, mixed>  $financePulse
     * @param  array<string, mixed>  $inventoryHealth
     * @return array<string, mixed>
     */
    public function getActionCenter(
        string $businessId,
        array $outletIds,
        array $capabilities,
        array $financePulse,
        array $inventoryHealth,
        int $activeLowStockAlerts
    ): array {
        $selectParts = [];
        $bindings = [];

        if ($capabilities['purchase_order'] ?? false) {
            [$inSql, $inBindings] = $this->outletInSql('outlet_id', $outletIds);
            $selectParts[] = "(SELECT COUNT(*) FROM purchase_orders WHERE business_id = ? AND status = ?{$inSql}) as po_pending";
            $bindings[] = $businessId;
            $bindings[] = PurchaseOrderStatus::PendingApproval->value;
            array_push($bindings, ...$inBindings);

            $selectParts[] = "(SELECT COUNT(*) FROM purchase_orders WHERE business_id = ? AND status IN (?, ?){$inSql}) as po_receivable";
            $bindings[] = $businessId;
            $bindings[] = PurchaseOrderStatus::Ordered->value;
            $bindings[] = PurchaseOrderStatus::PartialReceived->value;
            array_push($bindings, ...$inBindings);
        }

        if ($capabilities['stock_opname'] ?? false) {
            [$inSql, $inBindings] = $this->outletInSql('outlet_id', $outletIds);
            $selectParts[] = "(SELECT COUNT(*) FROM stock_opnames WHERE business_id = ? AND status IN (?, ?){$inSql}) as opname_pending";
            $bindings[] = $businessId;
            $bindings[] = StockOpnameStatus::InProgress->value;
            $bindings[] = StockOpnameStatus::PendingApproval->value;
            array_push($bindings, ...$inBindings);
        }

        if ($capabilities['stock_adjustment'] ?? false) {
            [$inSql, $inBindings] = $this->outletInSql('outlet_id', $outletIds);
            $selectParts[] = "(SELECT COUNT(*) FROM stock_adjustments WHERE business_id = ? AND status = ?{$inSql}) as adjustment_pending";
            $bindings[] = $businessId;
            $bindings[] = AdjustmentStatus::PendingApproval->value;
            array_push($bindings, ...$inBindings);
        }

        if ($capabilities['stock_transfer'] ?? false) {
            [$inSql, $inBindings] = $this->dualOutletInSql('from_outlet_id', 'to_outlet_id', $outletIds);
            $selectParts[] = "(SELECT COUNT(*) FROM stock_transfers WHERE business_id = ? AND status IN (?, ?){$inSql}) as transfer_pending";
            $bindings[] = $businessId;
            $bindings[] = StockTransferStatus::Pending->value;
            $bindings[] = StockTransferStatus::InTransit->value;
            array_push($bindings, ...$inBindings);
        }

        if ($capabilities['stock_conversion'] ?? false) {
            [$inSql, $inBindings] = $this->dualOutletInSql('from_outlet_id', 'to_outlet_id', $outletIds);
            $selectParts[] = "(SELECT COUNT(*) FROM stock_conversions WHERE business_id = ? AND status IN (?, ?){$inSql}) as conversion_pending";
            $bindings[] = $businessId;
            $bindings[] = StockConversionStatus::PendingApproval->value;
            $bindings[] = StockConversionStatus::WaitingReceipt->value;
            array_push($bindings, ...$inBindings);
        }

        $countsRow = ! empty($selectParts)
            ? DB::selectOne('SELECT '.implode(', ', $selectParts), $bindings)
            : (object) [];

        $counts = [
            'overdue_invoices' => (int) ($financePulse['receivables']['overdue_count'] ?? 0),
            'pending_invoices' => (int) ($financePulse['receivables']['pending_approval_count'] ?? 0),
            'pending_cash_flows' => (int) ($financePulse['cash_flow']['pending_count'] ?? 0),
            'po_pending' => (int) ($countsRow->po_pending ?? 0),
            'po_receivable' => (int) ($countsRow->po_receivable ?? 0),
            'opname_pending' => (int) ($countsRow->opname_pending ?? 0),
            'adjustment_pending' => (int) ($countsRow->adjustment_pending ?? 0),
            'transfer_pending' => (int) ($countsRow->transfer_pending ?? 0),
            'conversion_pending' => (int) ($countsRow->conversion_pending ?? 0),
            'low_stock' => ($inventoryHealth['enabled'] ?? false)
                ? (int) ($inventoryHealth['low_stock_count'] ?? 0)
                : $activeLowStockAlerts,
            'out_of_stock' => (int) ($inventoryHealth['out_of_stock_count'] ?? 0),
        ];

        $totalPending = array_sum($counts);

        return [
            'counts' => $counts,
            'total_pending' => $totalPending,
        ];
    }

    /**
     * Query top outlets by Net Sales when viewing multiple outlets simultaneously.
     *
     * @param  array<int, string>  $outletIds
     * @param  array<int, string>  $completedStatuses
     * @return array<int, array<string, mixed>>
     */
    public function getOutletPerformance(
        string $businessId,
        array $outletIds,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $completedStatuses
    ): array {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        $query = DB::table('transactions')
            ->join('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->where('outlets.business_id', $businessId)
            ->whereIn('transactions.status', $completedStatuses);

        if ($isPgsql) {
            $query->where('transactions.business_id', $businessId);
        }

        if (! empty($outletIds)) {
            $query->whereIn('transactions.outlet_id', $outletIds);
        }

        if ($startDate && $endDate) {
            $query->whereBetween('transactions.transaction_date', [$startDate, $endDate]);
        }

        $rows = $query
            ->selectRaw(
                'outlets.id as outlet_id, '.
                'outlets.name as outlet_name, '.
                'COALESCE(SUM(transactions.total), 0) as net_sales, '.
                'COUNT(transactions.id) as total_transactions'
            )
            ->groupBy('outlets.id', 'outlets.name')
            ->orderByDesc('net_sales')
            ->limit(10)
            ->get();

        $grandTotal = (float) $rows->sum('net_sales');

        return $rows->map(function ($row) use ($grandTotal) {
            $netSales = (float) $row->net_sales;
            $txCount = (int) $row->total_transactions;

            return [
                'outlet_id' => (string) $row->outlet_id,
                'outlet_name' => (string) $row->outlet_name,
                'net_sales' => $netSales,
                'total_transactions' => $txCount,
                'aov' => $txCount > 0 ? round($netSales / $txCount, 2) : 0.0,
                'contribution_pct' => $grandTotal > 0 ? round(($netSales / $grandTotal) * 100, 1) : 0.0,
            ];
        })->all();
    }

    /**
     * Query top 5 recent transactions scoped by user channel permissions and active filters.
     *
     * @param  array<int, string>  $outletIds
     * @param  array<int, string>  $completedStatuses
     * @param  array<string, bool>  $capabilities
     * @return array<int, array<string, mixed>>
     */
    public function getRecentTransactions(
        string $businessId,
        array $outletIds,
        ?Carbon $startDate,
        ?Carbon $endDate,
        array $completedStatuses,
        array $capabilities
    ): array {
        $allowedChannels = [];
        if ($capabilities['pos'] ?? false) {
            $allowedChannels[] = SalesChannelEnum::POS->value;
            $allowedChannels[] = SalesChannelEnum::Online->value;
            $allowedChannels[] = SalesChannelEnum::Marketplace->value;
        }
        if ($capabilities['sales_invoice'] ?? false) {
            $allowedChannels[] = SalesChannelEnum::Wholesale->value;
        }

        if (empty($allowedChannels)) {
            return [];
        }

        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $statuses = array_values(array_unique([...$completedStatuses, TransactionStatus::PendingApproval->value]));

        $query = DB::table('transactions')
            ->leftJoin('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->leftJoin('customers', 'transactions.customer_id', '=', 'customers.id')
            ->leftJoin('users', 'transactions.created_by', '=', 'users.id')
            ->whereIn('transactions.status', $statuses)
            ->whereIn('transactions.channel', $allowedChannels);

        if ($isPgsql) {
            $query->where('transactions.business_id', $businessId);
        } else {
            $query->where('outlets.business_id', $businessId);
        }

        if (! empty($outletIds)) {
            $query->whereIn('transactions.outlet_id', $outletIds);
        }

        if ($startDate && $endDate) {
            $query->whereBetween('transactions.transaction_date', [$startDate, $endDate]);
        }

        $rows = $query
            ->select([
                'transactions.id',
                'transactions.transaction_number',
                'transactions.channel',
                'transactions.type',
                'transactions.status',
                'transactions.payment_status',
                'transactions.total',
                'transactions.transaction_date',
                'transactions.created_at',
                'outlets.name as outlet_name',
                'customers.name as customer_name',
                'users.name as cashier_name',
            ])
            ->orderByDesc('transactions.transaction_date')
            ->orderByDesc('transactions.created_at')
            ->limit(5)
            ->get();

        return $rows->map(function ($row) {
            $date = $row->transaction_date
                ? Carbon::parse((string) $row->transaction_date)
                : ($row->created_at ? Carbon::parse((string) $row->created_at) : null);

            $channel = (string) ($row->channel ?: SalesChannelEnum::POS->value);

            return [
                'id' => (string) $row->id,
                'transaction_number' => (string) $row->transaction_number,
                'channel' => $channel,
                'channel_label' => SalesChannelEnum::tryFrom($channel)?->initial() ?? strtoupper($channel),
                'status' => (string) $row->status,
                'payment_status' => $row->payment_status ? (string) $row->payment_status : null,
                'total' => (float) ($row->total ?? 0),
                'outlet_name' => (string) ($row->outlet_name ?: '-'),
                'customer_name' => $row->customer_name ? (string) $row->customer_name : null,
                'cashier_name' => $row->cashier_name ? (string) $row->cashier_name : null,
                'time_label' => $date ? $date->format('d M, H:i') : '-',
            ];
        })->all();
    }

    /**
     * Build SQL `AND column IN (...)` snippet safely with bound placeholders.
     *
     * @param  array<int, string>  $outletIds
     * @return array{0: string, 1: array<int, string>}
     */
    private function outletInSql(string $column, array $outletIds): array
    {
        if (empty($outletIds)) {
            return ['', []];
        }

        $placeholders = implode(', ', array_fill(0, count($outletIds), '?'));

        return [" AND {$column} IN ({$placeholders})", array_values($outletIds)];
    }

    /**
     * Build SQL `AND (colA IN (...) OR colB IN (...))` snippet for transfers/conversions.
     *
     * @param  array<int, string>  $outletIds
     * @return array{0: string, 1: array<int, string>}
     */
    private function dualOutletInSql(string $colA, string $colB, array $outletIds): array
    {
        if (empty($outletIds)) {
            return ['', []];
        }

        $placeholders = implode(', ', array_fill(0, count($outletIds), '?'));
        $bindings = [...array_values($outletIds), ...array_values($outletIds)];

        return [" AND ({$colA} IN ({$placeholders}) OR {$colB} IN ({$placeholders}))", $bindings];
    }
}
