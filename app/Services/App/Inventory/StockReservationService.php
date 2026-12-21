<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\StockConversionLineRole;
use App\Enums\StockConversionType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockReservation;
use App\Models\Inventory\StockTransfer;
use App\Models\Outlet;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Atomic, deadlock-safe Stock Reservation Engine backed by a denormalized
 * `inventory_balances.reserved_stock` column for O(1) hot-path availability checks.
 */
class StockReservationService
{
    public const TYPE_CONVERSION = 'stock_conversion';

    public const TYPE_TRANSFER = 'stock_transfer';

    public function __construct(
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {}

    /**
     * Atomically validate availability and lock reserved_stock for a document.
     * Always releases any prior reservations for the same document inside the same lock first.
     *
     * @param  array<int, StockDemandItem>  $demands
     * @param  Collection<string, InventoryBalance>|null  $preloadedBalances
     * @return Collection<string, InventoryBalance>
     */
    public function reserve(
        string $businessId,
        Outlet $outlet,
        string $reservableType,
        string $reservableId,
        array $demands,
        ?Collection $preloadedBalances = null,
        ?string $errorPrefix = null,
        string $errorKey = 'items',
    ): Collection {
        return DB::transaction(function () use (
            $businessId,
            $outlet,
            $reservableType,
            $reservableId,
            $demands,
            $preloadedBalances,
            $errorPrefix,
            $errorKey
        ): Collection {
            $aggregated = $this->aggregateDemands($demands);

            // Include previously reserved items in the lock set so order is strictly deterministic.
            $existingRows = StockReservation::query()
                ->where('reservable_type', $reservableType)
                ->where('reservable_id', $reservableId)
                ->get(['id', 'outlet_id', 'inventory_item_id', 'qty']);

            $allItemIds = array_values(array_unique(array_merge(
                array_keys($aggregated),
                $existingRows->pluck('inventory_item_id')->map(static fn ($id): string => (string) $id)->all(),
            )));
            sort($allItemIds, SORT_STRING);

            if ($allItemIds === []) {
                return $preloadedBalances ?? collect();
            }

            $balances = $preloadedBalances;
            if ($balances === null) {
                $outletIds = $existingRows
                    ->pluck('outlet_id')
                    ->map(static fn ($id): string => (string) $id)
                    ->push($outlet->id)
                    ->unique()
                    ->values()
                    ->all();

                $balances = count($outletIds) > 1
                    ? $this->stockAvailabilityService->lockMultipleOutletBalances($outletIds, $allItemIds)
                    : $this->stockAvailabilityService->lockBalances($outlet, $allItemIds);
            } elseif ($existingRows->isNotEmpty()) {
                $missingOutletIds = [];
                $missingItemIds = [];
                foreach ($existingRows as $row) {
                    if ($this->findBalance($balances, (string) $row->outlet_id, (string) $row->inventory_item_id) === null) {
                        $missingOutletIds[] = (string) $row->outlet_id;
                        $missingItemIds[] = (string) $row->inventory_item_id;
                    }
                }
                if ($missingItemIds !== []) {
                    $fetched = $this->stockAvailabilityService->lockMultipleOutletBalances($missingOutletIds, $missingItemIds);
                    foreach ($fetched as $key => $bal) {
                        $balances->put($key, $bal);
                    }
                }
            }

            // Step 1: Release prior reservations for this document (self-exclusion on revise).
            if ($existingRows->isNotEmpty()) {
                $this->releaseRows($existingRows, $balances, $outlet->id);
            }

            if ($aggregated === []) {
                return $balances;
            }

            // Step 2: Validate against (current_stock - reserved_stock) respecting negative stock policy.
            $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $demands,
                lock: false,
                preloadedBalances: $balances,
                respectNegativeSetting: true,
                errorPrefix: $errorPrefix,
                errorKey: $errorKey,
            );

            // Step 3: Insert new reservation rows and increment reserved_stock atomically.
            $now = now();
            $insertRows = [];

            foreach ($aggregated as $itemId => $demand) {
                $qty = round($demand['qty'], 4);
                if ($qty <= 0) {
                    continue;
                }

                $balance = $this->findBalance($balances, $outlet->id, $itemId);
                if ($balance === null) {
                    $balance = $this->createOrLockBalance($businessId, $outlet->id, $itemId);
                    $this->putBalance($balances, $outlet->id, $itemId, $balance);
                }

                $newReserved = max(0.0, round((float) ($balance->reserved_stock ?? 0.0) + $qty, 4));
                $balance->reserved_stock = $newReserved;
                $balance->updated_at = $now;
                $balance->save();

                $insertRows[] = [
                    'id' => (string) Str::uuid(),
                    'business_id' => $businessId,
                    'outlet_id' => $outlet->id,
                    'inventory_item_id' => $itemId,
                    'reservable_type' => $reservableType,
                    'reservable_id' => $reservableId,
                    'qty' => $qty,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($insertRows !== []) {
                StockReservation::insert($insertRows);
            }

            return $balances;
        });
    }

    /**
     * Release all active reservations owned by a document and decrement reserved_stock atomically.
     *
     * @param  Collection<string, InventoryBalance>|null  $preloadedBalances
     */
    public function release(
        string $reservableType,
        string $reservableId,
        ?Collection $preloadedBalances = null,
    ): void {
        DB::transaction(function () use ($reservableType, $reservableId, $preloadedBalances): void {
            $existingRows = StockReservation::query()
                ->where('reservable_type', $reservableType)
                ->where('reservable_id', $reservableId)
                ->orderBy('outlet_id')
                ->orderBy('inventory_item_id')
                ->lockForUpdate()
                ->get(['id', 'outlet_id', 'inventory_item_id', 'qty']);

            if ($existingRows->isEmpty()) {
                return;
            }

            $outletIds = $existingRows->pluck('outlet_id')->map(static fn ($id): string => (string) $id)->unique()->values()->all();
            $itemIds = $existingRows->pluck('inventory_item_id')->map(static fn ($id): string => (string) $id)->unique()->values()->all();

            $balances = $preloadedBalances;
            if ($balances === null) {
                $balances = $this->stockAvailabilityService->lockMultipleOutletBalances($outletIds, $itemIds);
            } else {
                // Ensure every outlet+item pair referenced by reservations is locked/loaded into memory.
                $missingOutletIds = [];
                $missingItemIds = [];
                foreach ($existingRows as $row) {
                    if ($this->findBalance($balances, (string) $row->outlet_id, (string) $row->inventory_item_id) === null) {
                        $missingOutletIds[] = (string) $row->outlet_id;
                        $missingItemIds[] = (string) $row->inventory_item_id;
                    }
                }
                if ($missingItemIds !== []) {
                    $fetched = $this->stockAvailabilityService->lockMultipleOutletBalances($missingOutletIds, $missingItemIds);
                    foreach ($fetched as $key => $bal) {
                        $balances->put($key, $bal);
                    }
                }
            }

            $this->releaseRows($existingRows, $balances);
        });
    }

    /**
     * Extract source StockDemandItem entries from a StockConversion document.
     *
     * @return array<int, StockDemandItem>
     */
    public function extractConversionSourceDemands(StockConversion $conversion): array
    {
        $type = $conversion->conversion_type instanceof StockConversionType
            ? $conversion->conversion_type
            : (StockConversionType::tryFrom((string) ($conversion->conversion_type ?? StockConversionType::ONE_TO_ONE->value))
                ?? StockConversionType::ONE_TO_ONE);

        $demands = [];

        if ($type === StockConversionType::ONE_TO_ONE) {
            $conversion->loadMissing('items.sourceInventoryItem.uom:id,name,code');
            foreach ($conversion->items as $item) {
                $qty = (float) $item->source_qty;
                if ($qty <= 0 || ! $item->source_inventory_item_id) {
                    continue;
                }
                $demands[] = new StockDemandItem(
                    inventoryItemId: (string) $item->source_inventory_item_id,
                    qty: $qty,
                    name: (string) ($item->sourceInventoryItem?->name ?? 'Barang Sumber'),
                    uomName: $item->sourceInventoryItem?->uom?->name,
                    trackInventory: true,
                );
            }

            return $demands;
        }

        $conversion->loadMissing('lines.inventoryItem.uom:id,name,code');
        foreach ($conversion->lines as $line) {
            $role = $line->role instanceof StockConversionLineRole
                ? $line->role
                : StockConversionLineRole::tryFrom((string) $line->role);
            if ($role !== StockConversionLineRole::SOURCE) {
                continue;
            }
            $qty = (float) $line->qty;
            if ($qty <= 0 || ! $line->inventory_item_id) {
                continue;
            }
            $demands[] = new StockDemandItem(
                inventoryItemId: (string) $line->inventory_item_id,
                qty: $qty,
                name: (string) ($line->inventoryItem?->name ?? 'Barang Sumber'),
                uomName: $line->inventoryItem?->uom?->name,
                trackInventory: true,
            );
        }

        return $demands;
    }

    /**
     * Extract source StockDemandItem entries from a StockTransfer document.
     *
     * @return array<int, StockDemandItem>
     */
    public function extractTransferDemands(StockTransfer $transfer): array
    {
        $transfer->loadMissing('items.inventoryItem.uom:id,name,code');
        $demands = [];

        foreach ($transfer->items as $item) {
            $qty = (float) $item->qty;
            if ($qty <= 0 || ! $item->inventory_item_id) {
                continue;
            }
            $demands[] = new StockDemandItem(
                inventoryItemId: (string) $item->inventory_item_id,
                qty: $qty,
                name: (string) ($item->inventoryItem?->name ?? 'Barang'),
                uomName: $item->inventoryItem?->uom?->name,
                trackInventory: true,
            );
        }

        return $demands;
    }

    /**
     * @param  Collection<int, StockReservation>  $rows
     * @param  Collection<string, InventoryBalance>  $balances
     */
    private function releaseRows(Collection $rows, Collection $balances, ?string $singleOutletId = null): void
    {
        $now = now();
        $idsToDelete = [];

        // Group deterministically by outlet_id:inventory_item_id to avoid duplicate saves on the same balance row.
        $grouped = [];
        foreach ($rows as $row) {
            $idsToDelete[] = $row->id;
            $key = "{$row->outlet_id}:{$row->inventory_item_id}";
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'outlet_id' => (string) $row->outlet_id,
                    'inventory_item_id' => (string) $row->inventory_item_id,
                    'qty' => (float) $row->qty,
                ];
            } else {
                $grouped[$key]['qty'] += (float) $row->qty;
            }
        }

        ksort($grouped, SORT_STRING);

        foreach ($grouped as $entry) {
            $balance = $this->findBalance($balances, $entry['outlet_id'], $entry['inventory_item_id']);
            if ($balance !== null) {
                $balance->reserved_stock = max(0.0, round((float) ($balance->reserved_stock ?? 0.0) - $entry['qty'], 4));
                $balance->updated_at = $now;
                $balance->save();
            }
        }

        if ($idsToDelete !== []) {
            StockReservation::query()->whereIn('id', $idsToDelete)->delete();
        }
    }

    /**
     * @param  Collection<string, InventoryBalance>  $balances
     */
    private function findBalance(Collection $balances, string $outletId, string $itemId): ?InventoryBalance
    {
        $composite = $balances->get("{$outletId}:{$itemId}");
        if ($composite instanceof InventoryBalance) {
            return $composite;
        }

        $plain = $balances->get($itemId);
        if ($plain instanceof InventoryBalance && (string) $plain->outlet_id === $outletId) {
            return $plain;
        }

        return null;
    }

    /**
     * @param  Collection<string, InventoryBalance>  $balances
     */
    private function putBalance(Collection $balances, string $outletId, string $itemId, InventoryBalance $balance): void
    {
        $balances->put("{$outletId}:{$itemId}", $balance);
        $balances->put($itemId, $balance);
    }

    private function createOrLockBalance(string $businessId, string $outletId, string $itemId): InventoryBalance
    {
        $existing = InventoryBalance::query()
            ->where('outlet_id', $outletId)
            ->where('inventory_item_id', $itemId)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(static fn (): InventoryBalance => InventoryBalance::create([
                'business_id' => $businessId,
                'outlet_id' => $outletId,
                'inventory_item_id' => $itemId,
                'current_stock' => 0,
                'reserved_stock' => 0,
                'average_cost' => 0,
                'last_cost' => 0,
                'total_value' => 0,
            ]));
        } catch (UniqueConstraintViolationException|QueryException) {
            return InventoryBalance::query()
                ->where('outlet_id', $outletId)
                ->where('inventory_item_id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();
        }
    }

    /**
     * @param  array<int, StockDemandItem>  $demands
     * @return array<string, array{qty: float, name: string, uom_name: ?string}>
     */
    private function aggregateDemands(array $demands): array
    {
        $aggregated = [];

        foreach ($demands as $demand) {
            if (! $demand->trackInventory || $demand->inventoryItemId === '' || $demand->qty <= 0) {
                continue;
            }
            $id = $demand->inventoryItemId;
            if (! isset($aggregated[$id])) {
                $aggregated[$id] = [
                    'qty' => $demand->qty,
                    'name' => $demand->name,
                    'uom_name' => $demand->uomName,
                ];
            } else {
                $aggregated[$id]['qty'] += $demand->qty;
            }
        }

        ksort($aggregated, SORT_STRING);

        return $aggregated;
    }
}
