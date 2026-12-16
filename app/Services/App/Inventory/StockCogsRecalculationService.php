<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Enums\InventoryMovementType;
use App\Enums\TransactionStatus;
use App\Models\Business;
use App\Models\Inventory\CogsRecalculationLog;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Controlled retroactive COGS snapshot recalculation for migration cost corrections.
 * Only touches transaction_items.unit_cogs and cogs_amount (never customer invoice totals).
 */
class StockCogsRecalculationService
{
    public const MAX_RANGE_DAYS = 90;

    public function __construct(
        protected InventorySodService $inventorySodService,
    ) {}

    public function assertAuthorizedAndValidRange(
        Business $business,
        User $user,
        Carbon $fromDate,
        Carbon $toDate,
    ): void {
        if (! $user->is_root_user && ! $this->inventorySodService->isOwnerCandidate($business, $user)) {
            throw new AuthorizationException('Rekalkulasi COGS retroaktif hanya dapat dilakukan oleh Pemilik Usaha (Owner) atau Root User.');
        }

        if ($fromDate->gt($toDate)) {
            throw new \InvalidArgumentException('Tanggal mulai rekalkulasi COGS tidak boleh lebih besar dari tanggal akhir.');
        }

        $days = (int) $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay()) + 1;
        if ($days > self::MAX_RANGE_DAYS) {
            throw new \InvalidArgumentException('Rentang tanggal rekalkulasi COGS retroaktif maksimal '.self::MAX_RANGE_DAYS.' hari.');
        }
    }

    /**
     * Recalculate COGS for completed transactions within the migration window.
     *
     * @param  array<string, array{old_cost: float, new_cost: float}>  $revaluedCostsByItemId
     * @return array{affected_items: int, affected_transactions: int, total_cogs_delta: float, from_date: string, to_date: string}
     */
    public function recalculateForOpeningBalance(
        StockOpeningBalance $openingBalance,
        Business $business,
        Outlet $outlet,
        array $revaluedCostsByItemId,
        Carbon $fromDate,
        Carbon $toDate,
        User $actor,
    ): array {
        $this->assertAuthorizedAndValidRange($business, $actor, $fromDate, $toDate);

        // Filter only items whose unit cost actually changed
        $changedCosts = [];
        foreach ($revaluedCostsByItemId as $itemId => $spec) {
            if (abs($spec['new_cost'] - $spec['old_cost']) >= 0.0001) {
                $changedCosts[(string) $itemId] = [
                    'old_cost' => (float) $spec['old_cost'],
                    'new_cost' => (float) $spec['new_cost'],
                ];
            }
        }

        if ($changedCosts === []) {
            return [
                'affected_items' => 0,
                'affected_transactions' => 0,
                'total_cogs_delta' => 0.0,
                'from_date' => $fromDate->toDateString(),
                'to_date' => $toDate->toDateString(),
            ];
        }

        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $startStr = $fromDate->copy()->startOfDay()->toDateTimeString();
        $endStr = $toDate->copy()->endOfDay()->toDateTimeString();
        $changedItemIds = array_keys($changedCosts);
        $now = now();

        $logRows = [];
        $txItemUpdates = [];
        $affectedTransactionIds = [];
        $totalCogsDelta = 0.0;

        // 1. Direct retail SKU transaction_items matching inventory_item_id (or via product_items)
        $directQuery = DB::table('transaction_items')
            ->join('transactions', function ($join) use ($isPgsql): void {
                $join->on('transaction_items.transaction_id', '=', 'transactions.id');
                if ($isPgsql) {
                    $join->on('transaction_items.transaction_date', '=', 'transactions.transaction_date');
                }
            })
            ->leftJoin('inventory_items as direct_inv', 'transaction_items.inventory_item_id', '=', 'direct_inv.id')
            ->leftJoin('inventory_items as prod_inv', 'transaction_items.product_item_id', '=', 'prod_inv.product_item_id')
            ->where('transactions.business_id', $business->id)
            ->where('transactions.outlet_id', $outlet->id)
            ->where('transactions.status', TransactionStatus::Completed->value)
            ->whereBetween('transactions.transaction_date', [$startStr, $endStr])
            ->when($isPgsql, function ($q) use ($business, $startStr, $endStr): void {
                $q->where('transaction_items.business_id', $business->id)
                    ->whereBetween('transaction_items.transaction_date', [$startStr, $endStr]);
            })
            ->where(function ($q) use ($changedItemIds): void {
                $q->whereIn('transaction_items.inventory_item_id', $changedItemIds)
                    ->orWhereIn('prod_inv.id', $changedItemIds);
            })
            ->select([
                'transaction_items.id',
                'transaction_items.transaction_id',
                'transaction_items.transaction_date',
                'transaction_items.qty',
                'transaction_items.unit_cogs',
                'transaction_items.cogs_amount',
                DB::raw('COALESCE(transaction_items.inventory_item_id, prod_inv.id) as resolved_inventory_item_id'),
            ]);

        foreach ($directQuery->get() as $row) {
            $itemId = (string) ($row->resolved_inventory_item_id ?? '');
            if (! isset($changedCosts[$itemId])) {
                continue;
            }

            $qty = (float) $row->qty;
            if ($qty <= 0) {
                continue;
            }

            $newUnitCogs = $changedCosts[$itemId]['new_cost'];
            $newCogsAmount = round($qty * $newUnitCogs, 4);
            $oldUnitCogs = (float) $row->unit_cogs;
            $oldCogsAmount = (float) $row->cogs_amount;

            if (abs($newUnitCogs - $oldUnitCogs) < 0.0001 && abs($newCogsAmount - $oldCogsAmount) < 0.0001) {
                continue;
            }

            $txItemUpdates[(string) $row->id] = [
                'id' => (string) $row->id,
                'business_id' => (string) $business->id,
                'transaction_date' => (string) $row->transaction_date,
                'unit_cogs' => $newUnitCogs,
                'cogs_amount' => $newCogsAmount,
            ];

            $logRows[] = [
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'stock_opening_balance_id' => $openingBalance->id,
                'transaction_id' => (string) $row->transaction_id,
                'transaction_item_id' => (string) $row->id,
                'transaction_date' => (string) $row->transaction_date,
                'inventory_item_id' => $itemId,
                'old_unit_cogs' => $oldUnitCogs,
                'new_unit_cogs' => $newUnitCogs,
                'old_cogs_amount' => $oldCogsAmount,
                'new_cogs_amount' => $newCogsAmount,
                'executed_by' => $actor->id,
                'created_at' => $now,
            ];

            $affectedTransactionIds[(string) $row->transaction_id] = true;
            $totalCogsDelta += ($newCogsAmount - $oldCogsAmount);
        }

        // 2. Apply recipe ingredient COGS adjustments via recipe_deduction ledger rows (F&B parity)
        $directTxItemIds = $txItemUpdates;
        $recipeMovements = DB::table('inventory_movements')
            ->join('transactions', 'inventory_movements.reference_id', '=', 'transactions.id')
            ->where('inventory_movements.business_id', $business->id)
            ->where('inventory_movements.outlet_id', $outlet->id)
            ->where('inventory_movements.reference_type', Transaction::class)
            ->where('inventory_movements.movement_type', InventoryMovementType::RecipeDeduction->value)
            ->whereIn('inventory_movements.inventory_item_id', $changedItemIds)
            ->where('transactions.business_id', $business->id)
            ->where('transactions.outlet_id', $outlet->id)
            ->where('transactions.status', TransactionStatus::Completed->value)
            ->whereBetween('transactions.transaction_date', [$startStr, $endStr])
            ->get([
                'inventory_movements.reference_id as transaction_id',
                'inventory_movements.inventory_item_id',
                'inventory_movements.qty_change',
                'inventory_movements.unit_cost',
            ]);

        if ($recipeMovements->isNotEmpty()) {
            $recipeTxIds = $recipeMovements->pluck('transaction_id')->unique()->values()->all();
            $recipeTxItemsByTx = DB::table('transaction_items')
                ->whereIn('transaction_id', $recipeTxIds)
                ->when($isPgsql, fn ($q) => $q->where('business_id', $business->id)->whereBetween('transaction_date', [$startStr, $endStr]))
                ->get(['id', 'transaction_id', 'transaction_date', 'qty', 'unit_cogs', 'cogs_amount'])
                ->groupBy('transaction_id');

            $deltaByTx = [];
            foreach ($recipeMovements as $mov) {
                $txId = (string) $mov->transaction_id;
                $invId = (string) $mov->inventory_item_id;
                $usedQty = abs((float) $mov->qty_change);
                $oldCost = (float) $mov->unit_cost;
                $newCost = $changedCosts[$invId]['new_cost'] ?? $oldCost;
                $delta = $usedQty * ($newCost - $oldCost);
                if (abs($delta) < 0.0001) {
                    continue;
                }

                $deltaByTx[$txId][] = [
                    'inventory_item_id' => $invId,
                    'delta' => $delta,
                ];
            }

            foreach ($deltaByTx as $txId => $entries) {
                $itemsInTx = ($recipeTxItemsByTx->get($txId) ?? collect())
                    ->filter(fn (object $item): bool => ! isset($directTxItemIds[(string) $item->id]))
                    ->values();

                if ($itemsInTx->isEmpty()) {
                    continue;
                }

                // Allocate recipe delta across the first non-direct line item (preserving exact transaction total COGS)
                $targetLine = $itemsInTx->first();
                $totalTxDelta = array_sum(array_column($entries, 'delta'));
                $qty = max(0.0001, (float) $targetLine->qty);
                $oldUnitCogs = (float) $targetLine->unit_cogs;
                $oldCogsAmount = (float) $targetLine->cogs_amount;
                $newCogsAmount = max(0.0, round($oldCogsAmount + $totalTxDelta, 4));
                $newUnitCogs = round($newCogsAmount / $qty, 4);

                $txItemUpdates[(string) $targetLine->id] = [
                    'id' => (string) $targetLine->id,
                    'business_id' => (string) $business->id,
                    'transaction_date' => (string) $targetLine->transaction_date,
                    'unit_cogs' => $newUnitCogs,
                    'cogs_amount' => $newCogsAmount,
                ];

                $logRows[] = [
                    'id' => (string) Str::uuid(),
                    'business_id' => $business->id,
                    'outlet_id' => $outlet->id,
                    'stock_opening_balance_id' => $openingBalance->id,
                    'transaction_id' => $txId,
                    'transaction_item_id' => (string) $targetLine->id,
                    'transaction_date' => (string) $targetLine->transaction_date,
                    'inventory_item_id' => (string) $entries[0]['inventory_item_id'],
                    'old_unit_cogs' => $oldUnitCogs,
                    'new_unit_cogs' => $newUnitCogs,
                    'old_cogs_amount' => $oldCogsAmount,
                    'new_cogs_amount' => $newCogsAmount,
                    'executed_by' => $actor->id,
                    'created_at' => $now,
                ];

                $affectedTransactionIds[$txId] = true;
                $totalCogsDelta += ($newCogsAmount - $oldCogsAmount);
            }
        }

        // 3. Apply updates & insert logs in bounded chunks
        $this->batchUpdateTransactionItemsCogs(array_values($txItemUpdates), $isPgsql);

        foreach (array_chunk($logRows, 500) as $chunk) {
            DB::table('cogs_recalculation_logs')->insert($chunk);
        }

        return [
            'affected_items' => count($txItemUpdates),
            'affected_transactions' => count($affectedTransactionIds),
            'total_cogs_delta' => round($totalCogsDelta, 2),
            'from_date' => $fromDate->toDateString(),
            'to_date' => $toDate->toDateString(),
        ];
    }

    /**
     * Roll back retroactive COGS updates recorded by a StockOpeningBalance document when voided.
     */
    public function rollbackForOpeningBalance(StockOpeningBalance $openingBalance): int
    {
        $logs = CogsRecalculationLog::query()
            ->where('stock_opening_balance_id', $openingBalance->id)
            ->orderByDesc('created_at')
            ->get([
                'id',
                'business_id',
                'transaction_item_id',
                'transaction_date',
                'old_unit_cogs',
                'old_cogs_amount',
            ]);

        if ($logs->isEmpty()) {
            return 0;
        }

        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $rollbackUpdates = [];

        foreach ($logs as $log) {
            $txDate = $log->transaction_date instanceof Carbon
                ? $log->transaction_date->format('Y-m-d H:i:s')
                : (string) $log->transaction_date;

            $rollbackUpdates[(string) $log->transaction_item_id] = [
                'id' => (string) $log->transaction_item_id,
                'business_id' => (string) $log->business_id,
                'transaction_date' => $txDate,
                'unit_cogs' => (float) $log->old_unit_cogs,
                'cogs_amount' => (float) $log->old_cogs_amount,
            ];
        }

        $this->batchUpdateTransactionItemsCogs(array_values($rollbackUpdates), $isPgsql);

        return $logs->count();
    }

    /**
     * Batch-update transaction_items.unit_cogs & cogs_amount in bounded chunks (single PG VALUES statement per 250 rows).
     *
     * @param  array<int, array{id: string, business_id: string, transaction_date: string, unit_cogs: float, cogs_amount: float}>  $updates
     */
    protected function batchUpdateTransactionItemsCogs(array $updates, bool $isPgsql): void
    {
        if ($updates === []) {
            return;
        }

        foreach (array_chunk($updates, 250) as $chunk) {
            if ($isPgsql) {
                $placeholders = [];
                $bindings = [];

                foreach ($chunk as $upd) {
                    $placeholders[] = '(?, ?, ?, ?, ?)';
                    $bindings[] = $upd['id'];
                    $bindings[] = $upd['business_id'];
                    $bindings[] = $upd['transaction_date'];
                    $bindings[] = $upd['unit_cogs'];
                    $bindings[] = $upd['cogs_amount'];
                }

                $valuesSql = implode(', ', $placeholders);
                DB::update(
                    "UPDATE transaction_items AS t
                     SET unit_cogs = v.unit_cogs::numeric,
                         cogs_amount = v.cogs_amount::numeric
                     FROM (VALUES {$valuesSql}) AS v(id, business_id, transaction_date, unit_cogs, cogs_amount)
                     WHERE t.id = v.id::uuid
                       AND t.business_id = v.business_id::uuid
                       AND t.transaction_date = v.transaction_date::timestamp",
                    $bindings
                );

                continue;
            }

            foreach ($chunk as $upd) {
                DB::table('transaction_items')
                    ->where('id', $upd['id'])
                    ->update([
                        'unit_cogs' => $upd['unit_cogs'],
                        'cogs_amount' => $upd['cogs_amount'],
                    ]);
            }
        }
    }

    /**
     * Preview how many completed sales exist for given items in an outlet within a date range (single query).
     *
     * @param  array<int, string>  $inventoryItemIds
     * @return array{transaction_count: int, item_line_count: int}
     */
    public function countAffectedSales(
        string $businessId,
        string $outletId,
        array $inventoryItemIds,
        Carbon $fromDate,
        Carbon $toDate,
    ): array {
        $ids = array_values(array_unique(array_filter($inventoryItemIds)));
        if ($ids === []) {
            return ['transaction_count' => 0, 'item_line_count' => 0];
        }

        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $startStr = $fromDate->copy()->startOfDay()->toDateTimeString();
        $endStr = $toDate->copy()->endOfDay()->toDateTimeString();

        $row = DB::table('transaction_items')
            ->join('transactions', function ($join) use ($isPgsql): void {
                $join->on('transaction_items.transaction_id', '=', 'transactions.id');
                if ($isPgsql) {
                    $join->on('transaction_items.transaction_date', '=', 'transactions.transaction_date');
                }
            })
            ->where('transactions.business_id', $businessId)
            ->where('transactions.outlet_id', $outletId)
            ->where('transactions.status', TransactionStatus::Completed->value)
            ->whereBetween('transactions.transaction_date', [$startStr, $endStr])
            ->when($isPgsql, fn ($q) => $q->where('transaction_items.business_id', $businessId)->whereBetween('transaction_items.transaction_date', [$startStr, $endStr]))
            ->whereIn('transaction_items.inventory_item_id', $ids)
            ->selectRaw('COUNT(DISTINCT transactions.id) as tx_count, COUNT(transaction_items.id) as line_count')
            ->first();

        return [
            'transaction_count' => (int) ($row?->tx_count ?? 0),
            'item_line_count' => (int) ($row?->line_count ?? 0),
        ];
    }
}
