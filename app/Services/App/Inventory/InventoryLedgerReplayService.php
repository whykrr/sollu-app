<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\LedgerState;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Outlet;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Batch-first chronological ledger replay engine for backdated stock movements.
 *
 * Ensures O(1) SQL queries regardless of item/row count by fetching anchor states and
 * forward movements in bulk, evaluating Moving Average & stock balances purely in memory,
 * and flushing only modified rows via chunked PostgreSQL VALUES updates.
 */
class InventoryLedgerReplayService
{
    private const EPSILON = 0.0001;

    private const ITEM_CHUNK_SIZE = 200;

    private const UPDATE_CHUNK_SIZE = 250;

    /**
     * Resolve historical stock & valuation states per inventory_item_id at a given timestamp.
     *
     * @param  array<int, string>  $inventoryItemIds
     * @param  Collection<string, InventoryBalance>|null  $preloadedBalances
     * @return array<string, LedgerState>
     */
    public function getStatesAt(
        string $businessId,
        string $outletId,
        array $inventoryItemIds,
        Carbon $effectiveAt,
        ?Collection $preloadedBalances = null,
        bool $inclusive = false,
    ): array {
        $itemIds = array_values(array_unique(array_filter(array_map('strval', $inventoryItemIds))));
        if ($itemIds === []) {
            return [];
        }

        $operator = $inclusive ? '<=' : '<';
        $cutoffStr = $effectiveAt->toDateTimeString();
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        $latestRows = collect();
        foreach (array_chunk($itemIds, self::ITEM_CHUNK_SIZE) as $chunkIds) {
            if ($isPgsql) {
                $chunkRows = DB::table('inventory_movements')
                    ->where('business_id', $businessId)
                    ->where('outlet_id', $outletId)
                    ->whereIn('inventory_item_id', $chunkIds)
                    ->where('effective_at', $operator, $cutoffStr)
                    ->selectRaw('DISTINCT ON (inventory_item_id) inventory_item_id, stock_after, unit_cost, balance_value_after')
                    ->orderBy('inventory_item_id')
                    ->orderByDesc('effective_at')
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->get();
            } else {
                $placeholders = implode(',', array_fill(0, count($chunkIds), '?'));
                $chunkRows = DB::table('inventory_movements as m1')
                    ->whereRaw(
                        "m1.business_id = ? AND m1.outlet_id = ? AND m1.inventory_item_id IN ({$placeholders}) AND m1.effective_at {$operator} ? AND NOT EXISTS ("
                        .'SELECT 1 FROM inventory_movements m2 '
                        .'WHERE m2.business_id = m1.business_id '
                        .'AND m2.outlet_id = m1.outlet_id '
                        .'AND m2.inventory_item_id = m1.inventory_item_id '
                        ."AND m2.effective_at {$operator} ? "
                        .'AND (m2.effective_at > m1.effective_at '
                        .'OR (m2.effective_at = m1.effective_at AND m2.created_at > m1.created_at) '
                        .'OR (m2.effective_at = m1.effective_at AND m2.created_at = m1.created_at AND m2.id > m1.id))'
                        .')',
                        [$businessId, $outletId, ...$chunkIds, $cutoffStr, $cutoffStr]
                    )
                    ->get(['m1.inventory_item_id', 'm1.stock_after', 'm1.unit_cost', 'm1.balance_value_after']);
            }

            $latestRows = $latestRows->merge($chunkRows);
        }

        $states = [];
        foreach ($latestRows as $row) {
            $states[(string) $row->inventory_item_id] = LedgerState::fromMovementRow($row);
        }

        // Preserve pre-ledger baseline for items that existed in InventoryBalance before movements were recorded
        $missingIds = array_values(array_diff($itemIds, array_keys($states)));
        if ($missingIds !== []) {
            $baselineStates = $this->resolvePreLedgerBaselineStates(
                $businessId,
                $outletId,
                $missingIds,
                $preloadedBalances,
            );
            foreach ($baselineStates as $itemId => $state) {
                $states[$itemId] = $state;
            }
        }

        return $states;
    }

    /**
     * Chronologically replay all movements at or after $fromEffectiveAt for a batch of items
     * and synchronize their InventoryBalance rows.
     *
     * @param  array<int, string>  $inventoryItemIds
     * @param  Collection<string, InventoryBalance>  $lockedBalances
     * @param  array<string, LedgerState>|null  $precomputedAnchorStates
     * @param  array<int, string>  $lastCostUpdatedItemIds
     * @return array<string, LedgerState>
     */
    public function replayManyFrom(
        Business $business,
        Outlet $outlet,
        array $inventoryItemIds,
        Carbon $fromEffectiveAt,
        Collection $lockedBalances,
        ?array $precomputedAnchorStates = null,
        array $lastCostUpdatedItemIds = [],
    ): array {
        $itemIds = array_values(array_unique(array_filter(array_map('strval', $inventoryItemIds))));
        if ($itemIds === []) {
            return [];
        }

        $anchorStates = $precomputedAnchorStates ?? $this->getStatesAt(
            $business->id,
            $outlet->id,
            $itemIds,
            $fromEffectiveAt,
            $lockedBalances,
            inclusive: false,
        );

        $fromStr = $fromEffectiveAt->toDateTimeString();
        $movementsByItem = collect();

        foreach (array_chunk($itemIds, self::ITEM_CHUNK_SIZE) as $chunkIds) {
            $chunkMovements = DB::table('inventory_movements')
                ->where('business_id', $business->id)
                ->where('outlet_id', $outlet->id)
                ->whereIn('inventory_item_id', $chunkIds)
                ->where('effective_at', '>=', $fromStr)
                ->orderBy('inventory_item_id')
                ->orderBy('effective_at')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get([
                    'id',
                    'inventory_item_id',
                    'movement_type',
                    'accounting_impact',
                    'qty_change',
                    'stock_before',
                    'stock_after',
                    'cost',
                    'unit_cost',
                    'total_cost',
                    'pnl_effect_amount',
                    'balance_value_after',
                ]);

            foreach ($chunkMovements->groupBy('inventory_item_id') as $itemId => $rows) {
                $movementsByItem->put((string) $itemId, $rows);
            }
        }

        $dirtyUpdates = [];
        $dirtyBalanceUpdates = [];
        $finalStates = [];
        $lastCostLookup = array_flip($lastCostUpdatedItemIds);

        foreach ($itemIds as $itemId) {
            $state = $anchorStates[$itemId] ?? LedgerState::zero();
            $rows = $movementsByItem->get($itemId);

            if ($rows !== null) {
                foreach ($rows as $row) {
                    $step = $this->applyMovementStep($state, $row);
                    $state = $step['state'];

                    if ($step['changes'] !== null) {
                        $dirtyUpdates[] = [
                            'id' => (string) $row->id,
                            ...$step['changes'],
                        ];
                    }
                }
            }

            $finalStates[$itemId] = $state;

            $balance = $lockedBalances->get($itemId);
            if ($balance !== null) {
                $balancePatch = $this->syncBalanceIfDirty($balance, $state, isset($lastCostLookup[$itemId]));
                if ($balancePatch !== null) {
                    $dirtyBalanceUpdates[] = $balancePatch;
                }
            }
        }

        if ($dirtyUpdates !== []) {
            $this->batchUpdateMovements($dirtyUpdates);
        }

        if ($dirtyBalanceUpdates !== []) {
            self::batchUpdateNumericColumns(
                table: 'inventory_balances',
                columns: ['current_stock', 'average_cost', 'last_cost', 'total_value'],
                rows: $dirtyBalanceUpdates,
                chunkSize: self::UPDATE_CHUNK_SIZE,
            );
        }

        return $finalStates;
    }

    /**
     * Pure stateless transition function for one chronological ledger row.
     *
     * @return array{state: LedgerState, changes: ?array<string, float>}
     */
    public function applyMovementStep(LedgerState $state, object $row): array
    {
        $type = InventoryMovementType::tryFrom((string) $row->movement_type);
        $impact = InventoryAccountingImpact::tryFrom((string) ($row->accounting_impact ?? ''))
            ?? $type?->defaultAccountingImpact()
            ?? InventoryAccountingImpact::Neutral;

        $qtyChange = (float) $row->qty_change;
        $stockBefore = $state->stock;

        if ($qtyChange > self::EPSILON) {
            $incomingUnitCost = max(0.0, (float) $row->unit_cost);
            $stockAfter = $stockBefore + $qtyChange;
            $newAvgCost = InventoryCostingService::computeMovingAverage(
                $stockBefore,
                $state->averageCost,
                $qtyChange,
                $incomingUnitCost,
            );
            $totalCost = $qtyChange * $incomingUnitCost;
            $totalValueAfter = max(0.0, $stockAfter * $newAvgCost);
            $pnlEffect = $type ? InventoryCostingService::computePnlEffect($type, $impact, $totalCost) : 0.0;

            $newCost = $incomingUnitCost;
            $newUnitCost = $incomingUnitCost;
            $nextState = new LedgerState($stockAfter, $newAvgCost, $incomingUnitCost, $totalValueAfter);
        } elseif ($qtyChange < -self::EPSILON) {
            $qty = abs($qtyChange);

            if ($type?->isOriginalCostUnwind()) {
                $unwound = InventoryCostingService::computeOriginalCostUnwind(
                    $stockBefore,
                    $state->averageCost,
                    $qty,
                    (float) $row->unit_cost,
                );
                $stockAfter = $unwound['stock_after'];
                $newCost = $unwound['unit_cost'];
                $newUnitCost = $unwound['unit_cost'];
                $totalCost = $unwound['total_cost'];
                $totalValueAfter = $unwound['total_value_after'];
                $pnlEffect = 0.0;

                $nextState = new LedgerState($stockAfter, $unwound['new_avg_cost'], $state->lastCost, $totalValueAfter);
            } else {
                $unitCogs = $state->averageCost > self::EPSILON ? $state->averageCost : $state->lastCost;
                $stockAfter = $stockBefore - $qty;
                $totalCost = $qty * $unitCogs;
                $totalValueAfter = max(0.0, $stockAfter * $unitCogs);
                $pnlEffect = $type ? InventoryCostingService::computePnlEffect($type, $impact, $totalCost) : 0.0;

                $newCost = $unitCogs;
                $newUnitCost = $unitCogs;
                $nextState = new LedgerState($stockAfter, $state->averageCost, $state->lastCost, $totalValueAfter);
            }
        } else {
            $stockAfter = $stockBefore;

            if ($type?->isCostRevaluation()) {
                $targetAvg = max(0.0, (float) $row->unit_cost);
                $oldValue = max(0.0, $stockBefore * $state->averageCost);
                $totalValueAfter = max(0.0, $stockBefore * $targetAvg);
                $valueDelta = $totalValueAfter - $oldValue;
                $totalCost = $valueDelta;
                $newCost = $targetAvg;
                $newUnitCost = $targetAvg;
                $pnlEffect = InventoryCostingService::computePnlEffect($type, $impact, $valueDelta, $valueDelta);
                $nextLastCost = $state->lastCost > self::EPSILON ? $state->lastCost : $targetAvg;

                $nextState = new LedgerState($stockAfter, $targetAvg, $nextLastCost, $totalValueAfter);
            } elseif ($type?->isLandedCostCapitalization()) {
                $valueDelta = (float) $row->total_cost;
                $oldValue = max(0.0, $stockBefore * $state->averageCost);
                $totalValueAfter = max(0.0, $oldValue + $valueDelta);
                $newAvg = $stockBefore > self::EPSILON ? ($totalValueAfter / $stockBefore) : $state->averageCost;
                $totalCost = $valueDelta;
                $newCost = $newAvg;
                $newUnitCost = $newAvg;
                $pnlEffect = 0.0;

                $nextState = new LedgerState($stockAfter, $newAvg, $state->lastCost, $totalValueAfter);
            } else {
                $newCost = (float) $row->cost;
                $newUnitCost = (float) $row->unit_cost;
                $totalCost = (float) $row->total_cost;
                $pnlEffect = (float) ($row->pnl_effect_amount ?? 0.0);
                $totalValueAfter = $state->totalValue;

                $nextState = new LedgerState($stockAfter, $state->averageCost, $state->lastCost, $totalValueAfter);
            }
        }

        $isDirty = abs((float) $row->stock_before - $stockBefore) >= self::EPSILON
            || abs((float) $row->stock_after - $stockAfter) >= self::EPSILON
            || abs((float) $row->cost - $newCost) >= self::EPSILON
            || abs((float) $row->unit_cost - $newUnitCost) >= self::EPSILON
            || abs((float) $row->total_cost - $totalCost) >= self::EPSILON
            || abs((float) ($row->pnl_effect_amount ?? 0.0) - $pnlEffect) >= self::EPSILON
            || abs((float) ($row->balance_value_after ?? 0.0) - $totalValueAfter) >= self::EPSILON;

        return [
            'state' => $nextState,
            'changes' => $isDirty ? [
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'cost' => $newCost,
                'unit_cost' => $newUnitCost,
                'total_cost' => $totalCost,
                'pnl_effect_amount' => $pnlEffect,
                'balance_value_after' => $totalValueAfter,
            ] : null,
        ];
    }

    /**
     * Resolve pre-ledger baseline for items with no movements prior to cutoff (e.g. seeded balances).
     *
     * @param  array<int, string>  $missingIds
     * @param  Collection<string, InventoryBalance>|null  $preloadedBalances
     * @return array<string, LedgerState>
     */
    protected function resolvePreLedgerBaselineStates(
        string $businessId,
        string $outletId,
        array $missingIds,
        ?Collection $preloadedBalances = null,
    ): array {
        $balances = $preloadedBalances !== null
            ? $preloadedBalances->only($missingIds)
            : InventoryBalance::query()
                ->where('business_id', $businessId)
                ->where('outlet_id', $outletId)
                ->whereIn('inventory_item_id', $missingIds)
                ->get(['inventory_item_id', 'current_stock', 'average_cost', 'last_cost', 'total_value'])
                ->keyBy('inventory_item_id');

        if ($balances->isEmpty()) {
            return array_fill_keys($missingIds, LedgerState::zero());
        }

        $netMovementsByItem = DB::table('inventory_movements')
            ->where('business_id', $businessId)
            ->where('outlet_id', $outletId)
            ->whereIn('inventory_item_id', $missingIds)
            ->groupBy('inventory_item_id')
            ->select('inventory_item_id', DB::raw('COALESCE(SUM(qty_change), 0) as net_qty'))
            ->pluck('net_qty', 'inventory_item_id')
            ->all();

        $states = [];
        foreach ($missingIds as $itemId) {
            $bal = $balances->get($itemId);
            if ($bal === null) {
                $states[$itemId] = LedgerState::zero();

                continue;
            }

            $netSum = (float) ($netMovementsByItem[$itemId] ?? 0.0);
            $baselineStock = (float) $bal->current_stock - $netSum;

            if (abs($baselineStock) < self::EPSILON) {
                $states[$itemId] = LedgerState::zero();

                continue;
            }

            $avgCost = (float) ($bal->average_cost > 0 ? $bal->average_cost : ($bal->last_cost ?? 0.0));
            $lastCost = (float) ($bal->last_cost ?? $avgCost);
            $totalValue = abs($netSum) < self::EPSILON
                ? max(0.0, (float) $bal->total_value)
                : max(0.0, $baselineStock * $avgCost);

            $states[$itemId] = new LedgerState($baselineStock, $avgCost, $lastCost, $totalValue);
        }

        return $states;
    }

    /**
     * Synchronize InventoryBalance in memory and return dirty column patch for batch SQL flush.
     *
     * @return ?array{id: string, current_stock: float, average_cost: float, last_cost: float, total_value: float}
     */
    protected function syncBalanceIfDirty(
        InventoryBalance $balance,
        LedgerState $finalState,
        bool $forceUpdateLastCost = false,
    ): ?array {
        $nextLastCost = ($forceUpdateLastCost && $finalState->averageCost >= 0)
            ? $finalState->averageCost
            : ($finalState->lastCost > self::EPSILON ? $finalState->lastCost : (float) $balance->last_cost);

        $dirty = abs((float) $balance->current_stock - $finalState->stock) >= self::EPSILON
            || abs((float) $balance->average_cost - $finalState->averageCost) >= self::EPSILON
            || abs((float) $balance->total_value - $finalState->totalValue) >= self::EPSILON
            || abs((float) $balance->last_cost - $nextLastCost) >= self::EPSILON;

        if (! $dirty) {
            return null;
        }

        $balance->current_stock = $finalState->stock;
        $balance->average_cost = $finalState->averageCost;
        $balance->last_cost = $nextLastCost;
        $balance->total_value = $finalState->totalValue;

        return [
            'id' => (string) $balance->id,
            'current_stock' => $finalState->stock,
            'average_cost' => $finalState->averageCost,
            'last_cost' => $nextLastCost,
            'total_value' => $finalState->totalValue,
        ];
    }

    /**
     * Flush modified movement rows in bounded chunks (single PG VALUES statement per 250 rows).
     *
     * @param  array<int, array<string, mixed>>  $updates
     */
    protected function batchUpdateMovements(array $updates): void
    {
        self::batchUpdateNumericColumns(
            table: 'inventory_movements',
            columns: [
                'stock_before',
                'stock_after',
                'cost',
                'unit_cost',
                'total_cost',
                'pnl_effect_amount',
                'balance_value_after',
            ],
            rows: $updates,
            chunkSize: self::UPDATE_CHUNK_SIZE,
        );
    }

    /**
     * Generic, SQL-injection-safe batch numeric UPDATE using PostgreSQL VALUES or SQLite fallback.
     *
     * @param  array<int, string>  $columns
     * @param  array<int, array<string, mixed>>  $rows  Each row must contain 'id' plus all $columns.
     */
    public static function batchUpdateNumericColumns(
        string $table,
        array $columns,
        array $rows,
        int $chunkSize = self::UPDATE_CHUNK_SIZE,
    ): void {
        if ($rows === [] || $columns === []) {
            return;
        }

        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        $setSql = implode(', ', array_map(
            static fn (string $col): string => "{$col} = v.{$col}::numeric",
            $columns
        ));
        $colList = implode(', ', ['id', ...$columns]);
        $rowPlaceholder = '('.implode(', ', array_fill(0, count($columns) + 1, '?')).')';

        if ($isPgsql) {
            foreach (array_chunk($rows, $chunkSize) as $chunk) {
                $placeholders = [];
                $bindings = [];

                foreach ($chunk as $row) {
                    $placeholders[] = $rowPlaceholder;
                    $bindings[] = $row['id'];
                    foreach ($columns as $col) {
                        $bindings[] = $row[$col];
                    }
                }

                $valuesSql = implode(', ', $placeholders);
                DB::update(
                    "UPDATE {$table} AS t SET {$setSql} FROM (VALUES {$valuesSql}) AS v({$colList}) WHERE t.id = v.id::uuid",
                    $bindings
                );
            }

            return;
        }

        // Single-statement CASE update for SQLite/MySQL (bounded under SQLite's 999 parameter limit)
        $safeChunkSize = max(1, min($chunkSize, (int) floor(800 / (count($columns) * 2 + 1))));
        foreach (array_chunk($rows, $safeChunkSize) as $chunk) {
            $ids = array_column($chunk, 'id');
            $setClauses = [];
            $bindings = [];

            foreach ($columns as $col) {
                $cases = [];
                foreach ($chunk as $row) {
                    $cases[] = 'WHEN ? THEN ?';
                    $bindings[] = $row['id'];
                    $bindings[] = $row[$col];
                }
                $setClauses[] = "{$col} = CASE id ".implode(' ', $cases).' END';
            }

            $idPlaceholders = implode(', ', array_fill(0, count($ids), '?'));
            foreach ($ids as $id) {
                $bindings[] = $id;
            }

            DB::update(
                "UPDATE {$table} SET ".implode(', ', $setClauses)." WHERE id IN ({$idPlaceholders})",
                $bindings
            );
        }
    }
}
