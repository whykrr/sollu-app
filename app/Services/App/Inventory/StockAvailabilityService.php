<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockCheckResult;
use App\DTOs\Inventory\StockDemandItem;
use App\DTOs\Inventory\StockShortage;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Models\Inventory\InventoryBalance;
use App\Models\Outlet;
use Illuminate\Support\Collection;

class StockAvailabilityService
{
    /**
     * Lock and fetch inventory balances for a single outlet in deterministic UUID order (anti-deadlock).
     *
     * @param  array<int, string>  $inventoryItemIds
     * @return Collection<string, InventoryBalance>
     */
    public function lockBalances(Outlet $outlet, array $inventoryItemIds): Collection
    {
        $ids = $this->normalizeSortedIds($inventoryItemIds);
        if ($ids === []) {
            return collect();
        }

        return InventoryBalance::query()
            ->where('outlet_id', $outlet->id)
            ->whereIn('inventory_item_id', $ids)
            ->orderBy('inventory_item_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('inventory_item_id');
    }

    /**
     * Lock and fetch inventory balances across multiple outlets in deterministic order (anti-deadlock).
     * Keyed by "{outlet_id}:{inventory_item_id}".
     *
     * @param  array<int, string>  $outletIds
     * @param  iterable<int|string, string>  $inventoryItemIds
     * @return Collection<string, InventoryBalance>
     */
    public function lockMultipleOutletBalances(array $outletIds, iterable $inventoryItemIds): Collection
    {
        $sortedOutlets = $this->normalizeSortedIds($outletIds);
        $sortedItems = $this->normalizeSortedIds(collect($inventoryItemIds)->all());

        if ($sortedOutlets === [] || $sortedItems === []) {
            return collect();
        }

        return InventoryBalance::query()
            ->whereIn('outlet_id', $sortedOutlets)
            ->whereIn('inventory_item_id', $sortedItems)
            ->orderBy('outlet_id')
            ->orderBy('inventory_item_id')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (InventoryBalance $balance): string => "{$balance->outlet_id}:{$balance->inventory_item_id}");
    }

    /**
     * Aggregate demands by inventory_item_id and evaluate available stock against outlet balance.
     *
     * @param  iterable<int|string, StockDemandItem>  $demands
     * @param  Collection<string, mixed>|null  $preloadedBalances
     */
    public function check(
        Outlet $outlet,
        iterable $demands,
        bool $lock = true,
        ?Collection $preloadedBalances = null,
        bool $respectNegativeSetting = true,
        float $epsilon = 0.0001,
    ): StockCheckResult {
        $aggregated = $this->aggregateDemands($demands);
        if ($aggregated === []) {
            return new StockCheckResult($preloadedBalances ?? collect());
        }

        $itemIds = array_keys($aggregated);

        $balances = $preloadedBalances;
        if ($balances === null) {
            $balances = $lock
                ? $this->lockBalances($outlet, $itemIds)
                : InventoryBalance::query()
                    ->where('outlet_id', $outlet->id)
                    ->whereIn('inventory_item_id', $itemIds)
                    ->get()
                    ->keyBy('inventory_item_id');
        }

        if ($respectNegativeSetting && $outlet->isNegativeStockAllowed()) {
            return new StockCheckResult($balances);
        }

        $shortages = [];
        foreach ($aggregated as $itemId => $demand) {
            $balance = $balances->get($itemId) ?? $balances->get("{$outlet->id}:{$itemId}");
            $available = (float) ($balance?->current_stock ?? 0.0);

            if ($available < $demand['qty'] - $epsilon) {
                $shortages[] = new StockShortage(
                    inventoryItemId: $itemId,
                    name: $demand['name'],
                    available: $available,
                    requested: $demand['qty'],
                    uomName: $demand['uom_name'],
                );
            }
        }

        return new StockCheckResult($balances, $shortages);
    }

    /**
     * Assert that all requested quantities are available; throws InsufficientStockException (422) otherwise.
     *
     * @param  iterable<int|string, StockDemandItem>  $demands
     * @param  Collection<string, mixed>|null  $preloadedBalances
     * @return Collection<string, InventoryBalance>
     *
     * @throws InsufficientStockException
     */
    public function assertAvailable(
        Outlet $outlet,
        iterable $demands,
        bool $lock = true,
        ?Collection $preloadedBalances = null,
        bool $respectNegativeSetting = true,
        ?string $errorPrefix = null,
        string $errorKey = 'items',
        float $epsilon = 0.0001,
    ): Collection {
        $result = $this->check(
            outlet: $outlet,
            demands: $demands,
            lock: $lock,
            preloadedBalances: $preloadedBalances,
            respectNegativeSetting: $respectNegativeSetting,
            epsilon: $epsilon,
        );

        if ($result->hasShortages()) {
            throw InsufficientStockException::forShortages(
                shortages: $result->shortages,
                prefix: $errorPrefix,
                errorKey: $errorKey,
            );
        }

        return $result->balances;
    }

    /**
     * @param  iterable<int|string, StockDemandItem>  $demands
     * @return array<string, array{qty: float, name: string, uom_name: ?string}>
     */
    protected function aggregateDemands(iterable $demands): array
    {
        $aggregated = [];

        foreach ($demands as $demand) {
            if (! $demand->trackInventory || $demand->inventoryItemId === '' || $demand->qty <= 0) {
                continue;
            }

            $itemId = $demand->inventoryItemId;
            if (! isset($aggregated[$itemId])) {
                $aggregated[$itemId] = [
                    'qty' => $demand->qty,
                    'name' => $demand->name !== '' ? $demand->name : 'Item',
                    'uom_name' => $demand->uomName,
                ];
            } else {
                $aggregated[$itemId]['qty'] += $demand->qty;
                if ($aggregated[$itemId]['uom_name'] === null && $demand->uomName !== null) {
                    $aggregated[$itemId]['uom_name'] = $demand->uomName;
                }
            }
        }

        return $aggregated;
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    protected function normalizeSortedIds(array $ids): array
    {
        $normalized = array_values(array_unique(array_filter(array_map(
            static fn ($id): string => (string) $id,
            $ids
        ))));

        sort($normalized, SORT_STRING);

        return $normalized;
    }
}
