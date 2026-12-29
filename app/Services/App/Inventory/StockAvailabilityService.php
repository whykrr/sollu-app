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
use Illuminate\Support\Facades\DB;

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
        bool $ignoreReserved = false,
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
            $currentStock = (float) ($balance?->current_stock ?? 0.0);
            $reservedStock = max(0.0, (float) ($balance?->reserved_stock ?? 0.0));
            $available = $ignoreReserved ? $currentStock : ($currentStock - $reservedStock);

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
        bool $ignoreReserved = false,
    ): Collection {
        $result = $this->check(
            outlet: $outlet,
            demands: $demands,
            lock: $lock,
            preloadedBalances: $preloadedBalances,
            respectNegativeSetting: $respectNegativeSetting,
            epsilon: $epsilon,
            ignoreReserved: $ignoreReserved,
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
     * Expand active recipe BOM ingredients for the given lines into StockDemandItem entries
     * and per-unit ingredient COGS using bounded O(1) queries.
     *
     * Variant-level active recipe (recipe_versions.product_item_id = line.product_item_id)
     * takes precedence over product-level active recipe (recipe_versions.product_item_id IS NULL).
     *
     * @param  array<int, array{key: string|int, product_id: string, product_item_id: ?string, qty: float}>  $recipeLines
     * @return array<string|int, array{has_tracked_ingredients: bool, unit_cogs: float, demands: array<int, StockDemandItem>}>
     */
    public function resolveRecipeDemands(Outlet $outlet, array $recipeLines): array
    {
        if ($recipeLines === []) {
            return [];
        }

        $results = [];
        $productIds = [];
        $variantIds = [];

        foreach ($recipeLines as $line) {
            $results[$line['key']] = [
                'has_tracked_ingredients' => false,
                'unit_cogs' => 0.0,
                'demands' => [],
            ];
            $productIds[] = $line['product_id'];
            if (! empty($line['product_item_id'])) {
                $variantIds[] = $line['product_item_id'];
            }
        }

        $productIds = array_values(array_unique(array_filter($productIds)));
        $variantIds = array_values(array_unique(array_filter($variantIds)));

        if ($productIds === []) {
            return $results;
        }

        $recipeVersions = DB::table('recipe_versions')
            ->whereIn('product_id', $productIds)
            ->where('is_active', true)
            ->where(function ($q) use ($variantIds): void {
                $q->whereNull('product_item_id');
                if ($variantIds !== []) {
                    $q->orWhereIn('product_item_id', $variantIds);
                }
            })
            ->orderByDesc('version_number')
            ->get(['id', 'product_id', 'product_item_id']);

        $variantRecipeMap = [];
        $productRecipeMap = [];

        foreach ($recipeVersions as $rv) {
            if ($rv->product_item_id !== null) {
                $mapKey = "{$rv->product_id}:{$rv->product_item_id}";
                if (! isset($variantRecipeMap[$mapKey])) {
                    $variantRecipeMap[$mapKey] = (string) $rv->id;
                }
            } elseif (! isset($productRecipeMap[(string) $rv->product_id])) {
                $productRecipeMap[(string) $rv->product_id] = (string) $rv->id;
            }
        }

        $lineVersionMap = [];
        $resolvedVersionIds = [];

        foreach ($recipeLines as $line) {
            $variantId = ! empty($line['product_item_id']) ? (string) $line['product_item_id'] : null;
            $versionId = ($variantId !== null ? ($variantRecipeMap["{$line['product_id']}:{$variantId}"] ?? null) : null)
                ?? ($productRecipeMap[$line['product_id']] ?? null);

            if ($versionId !== null) {
                $lineVersionMap[$line['key']] = $versionId;
                $resolvedVersionIds[] = $versionId;
            }
        }

        $resolvedVersionIds = array_values(array_unique($resolvedVersionIds));
        if ($resolvedVersionIds === []) {
            return $results;
        }

        $rawRows = DB::table('product_recipe_items as pri')
            ->join('product_items as pi', 'pi.id', '=', 'pri.product_item_id')
            ->leftJoin('inventory_items as ii', 'ii.product_item_id', '=', 'pi.id')
            ->leftJoin('uoms as u', 'u.id', '=', 'pi.uom_id')
            ->leftJoin('inventory_balances as ib', function ($join) use ($outlet): void {
                $join->on('ib.inventory_item_id', '=', 'ii.id')
                    ->where('ib.outlet_id', '=', $outlet->id);
            })
            ->whereIn('pri.recipe_version_id', $resolvedVersionIds)
            ->where('pi.is_active', true)
            ->where('pi.track_inventory', true)
            ->whereNull('pi.deleted_at')
            ->where('ii.business_id', $outlet->business_id)
            ->where('ii.is_active', true)
            ->select([
                'pri.recipe_version_id',
                'pri.qty as recipe_qty',
                'pri.uom as recipe_uom',
                'ii.id as inventory_item_id',
                DB::raw('COALESCE(ii.name, pi.name) as item_name'),
                'u.name as uom_name',
                DB::raw('COALESCE(ib.average_cost, 0) as average_cost'),
            ])
            ->get()
            ->groupBy('recipe_version_id');

        foreach ($recipeLines as $line) {
            $versionId = $lineVersionMap[$line['key']] ?? null;
            if ($versionId === null) {
                continue;
            }

            $ingredients = $rawRows->get($versionId);
            if (! $ingredients || $ingredients->isEmpty()) {
                continue;
            }

            $lineQty = (float) $line['qty'];
            $demands = [];
            $unitCogs = 0.0;

            foreach ($ingredients as $row) {
                $recipeQty = (float) $row->recipe_qty;
                if ($recipeQty <= 0) {
                    continue;
                }

                $unitCogs += $recipeQty * (float) $row->average_cost;

                $demands[] = new StockDemandItem(
                    inventoryItemId: (string) $row->inventory_item_id,
                    qty: $recipeQty * $lineQty,
                    name: (string) ($row->item_name ?: 'Bahan Baku'),
                    uomName: $row->uom_name ?: ($row->recipe_uom ?: null),
                    trackInventory: true,
                );
            }

            $results[$line['key']] = [
                'has_tracked_ingredients' => $demands !== [],
                'unit_cogs' => round($unitCogs, 4),
                'demands' => $demands,
            ];
        }

        return $results;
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
