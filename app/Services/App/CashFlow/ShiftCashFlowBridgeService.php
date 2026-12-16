<?php

declare(strict_types=1);

namespace App\Services\App\CashFlow;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\ShiftStatus;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

class ShiftCashFlowBridgeService
{
    public function __construct(
        private readonly CashFlowSettingResolver $settingResolver,
    ) {}

    /**
     * Build a single SQL UNION ALL query combining manual cash transactions and enabled shift cash logs/deposits.
     * Executes pagination, filtering, sorting, and KPI aggregation directly in the database with O(1) memory.
     *
     * @param  array<int, string>  $outletIds
     * @param  array<string, mixed>  $filters
     */
    public function buildLedgerQuery(string $businessId, array $outletIds, array $filters = []): Builder
    {
        return $this->buildSubquery($businessId, $outletIds, $filters, summaryOnly: false);
    }

    /**
     * Paginate ledger entries while avoiding display LEFT JOINs in the COUNT(*) query when search is empty.
     *
     * @param  array<int, string>  $outletIds
     * @param  array<string, mixed>  $filters
     */
    public function paginateLedger(
        string $businessId,
        array $outletIds,
        array $filters,
        string $sort,
        string $direction,
        int $perPage
    ): LengthAwarePaginator {
        $hasSearch = ! empty(trim((string) ($filters['search'] ?? '')));

        if ($hasSearch) {
            return $this->buildLedgerQuery($businessId, $outletIds, $filters)
                ->orderBy($sort, $direction)
                ->orderByDesc('created_at')
                ->paginate($perPage)
                ->withQueryString();
        }

        $page = Paginator::resolveCurrentPage('page');
        $total = $this->buildSubquery($businessId, $outletIds, $filters, summaryOnly: true)->count();
        $items = $total > 0
            ? $this->buildSubquery($businessId, $outletIds, $filters, summaryOnly: false)
                ->orderBy($sort, $direction)
                ->orderByDesc('created_at')
                ->forPage($page, $perPage)
                ->get()
            : collect();

        return (new ConcreteLengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]))->withQueryString();
    }

    /**
     * Compute all 4 KPI totals in a single SQL aggregate query without unnecessary display joins.
     *
     * @param  array<int, string>  $outletIds
     * @param  array<string, mixed>  $filters
     * @return array{total_cash_in: float, total_cash_out: float, net_cash_flow: float, pending_count: int}
     */
    public function getSummary(string $businessId, array $outletIds, array $filters = []): array
    {
        $summaryFilters = $filters;
        unset($summaryFilters['status'], $summaryFilters['type']);

        $summaryOnly = empty(trim((string) ($summaryFilters['search'] ?? '')));
        $query = $this->buildSubquery($businessId, $outletIds, $summaryFilters, summaryOnly: $summaryOnly);

        $row = $query->selectRaw("
            COALESCE(SUM(CASE WHEN status = 'posted' AND type = 'cash_in' THEN amount ELSE 0 END), 0) as total_cash_in,
            COALESCE(SUM(CASE WHEN status = 'posted' AND type = 'cash_out' THEN amount ELSE 0 END), 0) as total_cash_out,
            COALESCE(SUM(CASE WHEN status = 'pending_approval' THEN 1 ELSE 0 END), 0) as pending_count
        ")->first();

        $totalIn = (float) ($row->total_cash_in ?? 0);
        $totalOut = (float) ($row->total_cash_out ?? 0);

        return [
            'total_cash_in' => $totalIn,
            'total_cash_out' => $totalOut,
            'net_cash_flow' => round($totalIn - $totalOut, 4),
            'pending_count' => (int) ($row->pending_count ?? 0),
        ];
    }

    /**
     * @param  array<int, string>  $outletIds
     * @param  array<string, mixed>  $filters
     */
    private function buildSubquery(string $businessId, array $outletIds, array $filters, bool $summaryOnly): Builder
    {
        if (empty($outletIds)) {
            return DB::table('cash_transactions')->whereRaw('1 = 0');
        }

        $settingsByOutlet = $this->settingResolver->resolveMany($outletIds);
        $syncLogOutlets = [];
        $syncDepositOutlets = [];

        foreach ($outletIds as $oid) {
            if ($settingsByOutlet[$oid]['sync_shift_cash_logs'] ?? false) {
                $syncLogOutlets[] = $oid;
            }
            if ($settingsByOutlet[$oid]['sync_shift_deposits'] ?? false) {
                $syncDepositOutlets[] = $oid;
            }
        }

        $requestedSource = $filters['source'] ?? null;
        $hasCategoryFilter = ! empty($filters['cash_category_id']);
        $hasPaymentMethodFilter = ! empty($filters['payment_method_id']);
        $requestedStatus = $filters['status'] ?? null;
        $requestedType = $filters['type'] ?? null;

        $startAt = ! empty($filters['start_date'])
            ? Carbon::parse((string) $filters['start_date'])->startOfDay()->toDateTimeString()
            : null;
        $endAt = ! empty($filters['end_date'])
            ? Carbon::parse((string) $filters['end_date'])->endOfDay()->toDateTimeString()
            : null;

        // Branch 1: Manual Cash Transactions (push down predicates for index usage)
        $manualQuery = DB::table('cash_transactions as ct')
            ->where('ct.business_id', $businessId)
            ->whereIn('ct.outlet_id', $outletIds)
            ->where('ct.status', '!=', CashFlowStatusEnum::Draft->value)
            ->when($requestedSource, fn (Builder $q, $source) => $q->where('ct.source', $source))
            ->when($requestedType, fn (Builder $q, $type) => $q->where('ct.type', $type))
            ->when($requestedStatus, fn (Builder $q, $status) => $q->where('ct.status', $status))
            ->when($filters['cash_category_id'] ?? null, fn (Builder $q, $catId) => $q->where('ct.cash_category_id', $catId))
            ->when($filters['payment_method_id'] ?? null, fn (Builder $q, $pmId) => $q->where('ct.payment_method_id', $pmId))
            ->when($startAt, fn (Builder $q, $s) => $q->where('ct.transaction_date', '>=', $s))
            ->when($endAt, fn (Builder $q, $e) => $q->where('ct.transaction_date', '<=', $e));

        if ($summaryOnly) {
            $manualQuery->select([
                'ct.status as status',
                'ct.type as type',
                'ct.amount as amount',
            ]);
        } else {
            $manualQuery
                ->join('outlets as o', 'o.id', '=', 'ct.outlet_id')
                ->join('cash_categories as cc', 'cc.id', '=', 'ct.cash_category_id')
                ->leftJoin('payment_methods as pm', 'pm.id', '=', 'ct.payment_method_id')
                ->leftJoin('shifts as sh', 'sh.id', '=', 'ct.shift_id')
                ->leftJoin('users as u', 'u.id', '=', 'ct.created_by')
                ->select([
                    'ct.id as id',
                    'ct.source as source',
                    'ct.reference_number as reference_number',
                    'ct.type as type',
                    'ct.transaction_date as transaction_date',
                    'ct.amount as amount',
                    'ct.status as status',
                    'ct.requires_approval as requires_approval',
                    'ct.outlet_id as outlet_id',
                    'o.name as outlet_name',
                    'ct.cash_category_id as cash_category_id',
                    'cc.name as category_name',
                    'ct.payment_method_id as payment_method_id',
                    'pm.name as payment_method_name',
                    'ct.shift_id as shift_id',
                    'sh.shift_number as shift_number',
                    'ct.counterparty_name as counterparty_name',
                    'ct.description as description',
                    'ct.attachment_path as attachment_path',
                    'u.name as creator_name',
                    'ct.created_at as created_at',
                ]);
        }

        $unionQuery = $manualQuery;

        $canIncludeShiftLogs = ! empty($syncLogOutlets)
            && ! $hasCategoryFilter
            && ! $hasPaymentMethodFilter
            && in_array($requestedSource, [null, '', CashFlowSourceEnum::ShiftCashLog->value], true)
            && in_array($requestedStatus, [null, '', CashFlowStatusEnum::Posted->value], true);

        if ($canIncludeShiftLogs) {
            $shiftLogsQuery = DB::table('shift_cash_logs as scl')
                ->join('shifts as s', 's.id', '=', 'scl.shift_id')
                ->join('outlets as o', 'o.id', '=', 's.outlet_id')
                ->where('o.business_id', $businessId)
                ->whereIn('s.outlet_id', $syncLogOutlets)
                ->when($requestedType, fn (Builder $q, $type) => $q->where('scl.type', $type))
                ->when($startAt, fn (Builder $q, $s) => $q->where('scl.created_at', '>=', $s))
                ->when($endAt, fn (Builder $q, $e) => $q->where('scl.created_at', '<=', $e))
                ->whereNotExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from('cash_transactions as ct_link')
                        ->whereColumn('ct_link.shift_cash_log_id', 'scl.id');
                });

            if ($summaryOnly) {
                $shiftLogsQuery->selectRaw("
                    'posted' as status,
                    scl.type as type,
                    scl.amount as amount
                ");
            } else {
                $shiftLogsQuery
                    ->leftJoin('users as u', 'u.id', '=', 's.user_id')
                    ->selectRaw("
                        scl.id as id,
                        'shift_cash_log' as source,
                        s.shift_number as reference_number,
                        scl.type as type,
                        scl.created_at as transaction_date,
                        scl.amount as amount,
                        'posted' as status,
                        false as requires_approval,
                        s.outlet_id as outlet_id,
                        o.name as outlet_name,
                        NULL as cash_category_id,
                        'Kas Laci Shift POS' as category_name,
                        NULL as payment_method_id,
                        'Tunai (Laci POS)' as payment_method_name,
                        s.id as shift_id,
                        s.shift_number as shift_number,
                        u.name as counterparty_name,
                        scl.description as description,
                        NULL as attachment_path,
                        u.name as creator_name,
                        scl.created_at as created_at
                    ");
            }

            $unionQuery = $unionQuery->unionAll($shiftLogsQuery);
        }

        $canIncludeShiftDeposits = ! empty($syncDepositOutlets)
            && ! $hasCategoryFilter
            && ! $hasPaymentMethodFilter
            && in_array($requestedSource, [null, '', CashFlowSourceEnum::ShiftDeposit->value], true)
            && in_array($requestedStatus, [null, '', CashFlowStatusEnum::Posted->value], true)
            && in_array($requestedType, [null, '', CashFlowTypeEnum::CashIn->value], true);

        if ($canIncludeShiftDeposits) {
            $shiftDepositsQuery = DB::table('shifts as sd')
                ->join('outlets as o', 'o.id', '=', 'sd.outlet_id')
                ->where('o.business_id', $businessId)
                ->whereIn('sd.outlet_id', $syncDepositOutlets)
                ->where('sd.status', ShiftStatus::Closed->value)
                ->where('sd.deposited_cash', '>', 0)
                ->when($startAt, fn (Builder $q, $s) => $q->whereRaw('COALESCE(sd.closed_at, sd.updated_at) >= ?', [$s]))
                ->when($endAt, fn (Builder $q, $e) => $q->whereRaw('COALESCE(sd.closed_at, sd.updated_at) <= ?', [$e]));

            if ($summaryOnly) {
                $shiftDepositsQuery->selectRaw("
                    'posted' as status,
                    'cash_in' as type,
                    sd.deposited_cash as amount
                ");
            } else {
                $shiftDepositsQuery
                    ->leftJoin('users as u', 'u.id', '=', 'sd.closed_by')
                    ->selectRaw("
                        sd.id as id,
                        'shift_deposit' as source,
                        sd.shift_number as reference_number,
                        'cash_in' as type,
                        COALESCE(sd.closed_at, sd.updated_at) as transaction_date,
                        sd.deposited_cash as amount,
                        'posted' as status,
                        false as requires_approval,
                        sd.outlet_id as outlet_id,
                        o.name as outlet_name,
                        NULL as cash_category_id,
                        'Setoran Tutup Shift POS' as category_name,
                        NULL as payment_method_id,
                        'Tunai (Setoran Shift)' as payment_method_name,
                        sd.id as shift_id,
                        sd.shift_number as shift_number,
                        u.name as counterparty_name,
                        CONCAT('Setoran kas penutupan shift ', sd.shift_number) as description,
                        NULL as attachment_path,
                        u.name as creator_name,
                        COALESCE(sd.closed_at, sd.updated_at) as created_at
                    ");
            }

            $unionQuery = $unionQuery->unionAll($shiftDepositsQuery);
        }

        $wrapped = DB::query()->fromSub($unionQuery, 'ledger');

        if ($summaryOnly) {
            return $wrapped;
        }

        return $this->applySearchFilter($wrapped, $filters['search'] ?? null);
    }

    private function applySearchFilter(Builder $query, mixed $search): Builder
    {
        if (empty(trim((string) $search))) {
            return $query;
        }

        $driver = DB::connection()->getDriverName();
        $likeOp = $driver === 'pgsql' ? 'ilike' : 'like';
        $term = '%'.trim((string) $search).'%';

        return $query->where(function (Builder $sub) use ($term, $likeOp) {
            $sub->where('reference_number', $likeOp, $term)
                ->orWhere('counterparty_name', $likeOp, $term)
                ->orWhere('description', $likeOp, $term)
                ->orWhere('category_name', $likeOp, $term);
        });
    }
}
