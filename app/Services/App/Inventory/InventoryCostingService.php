<?php

namespace App\Services\App\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class InventoryCostingService
{
    /**
     * Catat mutasi stok masuk (+) dan perbarui biaya perolehan (Moving Average).
     */
    public function recordIncomingStock(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $qty,
        float $unitCost,
        InventoryMovementType $movementType,
        ?Model $reference = null,
        ?string $description = null,
        ?User $user = null,
        ?InventoryBalance $preloadedBalance = null,
    ): InventoryMovement {
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Kuantitas stok masuk harus lebih besar dari 0.');
        }

        return DB::transaction(function () use (
            $business,
            $outlet,
            $item,
            $qty,
            $unitCost,
            $movementType,
            $reference,
            $description,
            $user,
            $preloadedBalance
        ) {
            // 1. Ambil atau inisialisasi saldo stok berjalan secara atomik (row-locked)
            $balance = $this->resolveLockedBalance($business, $outlet, $item, $unitCost, $preloadedBalance);

            $stockBefore = (float) $balance->current_stock;
            $stockAfter = $stockBefore + $qty;

            // 2. Hitung Moving Average baru
            $newAverageCost = $this->calculateNewMovingAverage($balance, $qty, $unitCost);
            $totalValueAfter = max(0, $stockAfter * $newAverageCost);

            // 3. Update Balance
            $balance->current_stock = $stockAfter;
            $balance->average_cost = $newAverageCost;
            $balance->last_cost = $unitCost;
            $balance->total_value = $totalValueAfter;
            $balance->save();

            // 4. Catat Buku Besar Mutasi (Inventory Movement)
            $movement = InventoryMovement::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'inventory_item_id' => $item->id,
                'movement_type' => $movementType,
                'qty_change' => +$qty,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'cost' => $unitCost,
                'unit_cost' => $unitCost,
                'total_cost' => $qty * $unitCost,
                'balance_value_after' => $totalValueAfter,
                'reference_id' => $reference?->id,
                'reference_type' => $reference ? get_class($reference) : null,
                'description' => $description ?? ($movementType->label().' '.$item->name),
                'created_by' => $user?->id,
                'created_at' => now(),
            ]);

            return $movement;
        });
    }

    /**
     * Catat mutasi stok keluar (-) dan alokasikan HPP/COGS menggunakan Moving Average.
     *
     * @return array{unit_cogs: float, total_cogs: float, movement: InventoryMovement}
     */
    public function recordOutgoingStock(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $qty,
        InventoryMovementType $movementType,
        ?Model $reference = null,
        ?string $description = null,
        ?User $user = null,
        ?InventoryBalance $preloadedBalance = null,
    ): array {
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Kuantitas stok keluar harus lebih besar dari 0.');
        }

        return DB::transaction(function () use (
            $business,
            $outlet,
            $item,
            $qty,
            $movementType,
            $reference,
            $description,
            $user,
            $preloadedBalance
        ) {
            $balance = $this->resolveLockedBalance($business, $outlet, $item, 0.0, $preloadedBalance);

            $stockBefore = (float) $balance->current_stock;
            $stockAfter = $stockBefore - $qty;

            // Moving Average: gunakan average_cost saat ini (fallback ke last_cost jika 0)
            $currentAvgCost = (float) $balance->average_cost;
            if ($currentAvgCost <= 0) {
                $currentAvgCost = (float) $balance->last_cost;
            }
            $unitCogs = $currentAvgCost;
            $totalCogs = $qty * $unitCogs;

            $totalValueAfter = max(0, $stockAfter * $currentAvgCost);
            $balance->current_stock = $stockAfter;
            $balance->total_value = $totalValueAfter;
            $balance->save();

            // Catat movement buku besar
            $movement = InventoryMovement::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'inventory_item_id' => $item->id,
                'movement_type' => $movementType,
                'qty_change' => -$qty,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'cost' => $unitCogs,
                'unit_cost' => $unitCogs,
                'total_cost' => $totalCogs,
                'balance_value_after' => $totalValueAfter,
                'reference_id' => $reference?->id,
                'reference_type' => $reference ? get_class($reference) : null,
                'description' => $description ?? ($movementType->label().' '.$item->name),
                'created_by' => $user?->id,
                'created_at' => now(),
            ]);

            return [
                'unit_cogs' => $unitCogs,
                'total_cogs' => $totalCogs,
                'movement' => $movement,
            ];
        });
    }

    /**
     * Memperbarui stok awal untuk barang yang belum memiliki mutasi operasional lanjutan.
     */
    public function updateInitialStock(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $newQty,
        float $newUnitCost,
        ?User $user = null
    ): InventoryMovement {
        if ($newQty <= 0) {
            throw new \InvalidArgumentException('Kuantitas stok awal harus lebih besar dari 0.');
        }
        if ($newUnitCost < 0) {
            throw new \InvalidArgumentException('Harga modal beli tidak boleh bernilai negatif.');
        }

        return DB::transaction(function () use (
            $business,
            $outlet,
            $item,
            $newQty,
            $newUnitCost,
            $user
        ) {
            // Validasi: pastikan tidak ada mutasi selain Adjustment (stok awal)
            $hasOtherMovements = InventoryMovement::where('inventory_item_id', $item->id)
                ->where('outlet_id', $outlet->id)
                ->where('movement_type', '!=', InventoryMovementType::Adjustment)
                ->exists();

            if ($hasOtherMovements) {
                throw new \InvalidArgumentException("Stok awal '{$item->name}' tidak dapat diubah karena sudah memiliki riwayat mutasi operasional.");
            }

            $balance = InventoryBalance::firstOrCreate([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'inventory_item_id' => $item->id,
            ], [
                'current_stock' => 0,
                'average_cost' => $newUnitCost,
                'last_cost' => $newUnitCost,
                'total_value' => 0,
            ]);

            $totalValueAfter = $newQty * $newUnitCost;
            $balance->current_stock = $newQty;
            $balance->average_cost = $newUnitCost;
            $balance->last_cost = $newUnitCost;
            $balance->total_value = $totalValueAfter;
            $balance->save();

            // Cari movement awal atau buat baru
            $movement = InventoryMovement::where('inventory_item_id', $item->id)
                ->where('outlet_id', $outlet->id)
                ->where('movement_type', InventoryMovementType::Adjustment)
                ->first();

            if ($movement) {
                $movement->qty_change = +$newQty;
                $movement->stock_before = 0;
                $movement->stock_after = $newQty;
                $movement->cost = $newUnitCost;
                $movement->unit_cost = $newUnitCost;
                $movement->total_cost = $totalValueAfter;
                $movement->balance_value_after = $totalValueAfter;
                $movement->description = 'Stok awal produk';
                $movement->created_by = $user?->id;
                $movement->save();
            } else {
                $movement = InventoryMovement::create([
                    'business_id' => $business->id,
                    'outlet_id' => $outlet->id,
                    'inventory_item_id' => $item->id,
                    'movement_type' => InventoryMovementType::Adjustment,
                    'qty_change' => +$newQty,
                    'stock_before' => 0,
                    'stock_after' => $newQty,
                    'cost' => $newUnitCost,
                    'unit_cost' => $newUnitCost,
                    'total_cost' => $totalValueAfter,
                    'balance_value_after' => $totalValueAfter,
                    'description' => 'Stok awal produk',
                    'created_by' => $user?->id,
                    'created_at' => now(),
                ]);
            }

            return $movement;
        });
    }

    /**
     * Hitung harga rata-rata bergerak (Moving Average) baru setelah stok masuk.
     */
    public function calculateNewMovingAverage(InventoryBalance $balance, float $incomingQty, float $incomingCost): float
    {
        $currentStock = (float) $balance->current_stock;
        $currentAvgCost = (float) $balance->average_cost;

        if ($currentStock <= 0) {
            return $incomingCost;
        }

        $currentTotalValue = $currentStock * $currentAvgCost;
        $incomingTotalValue = $incomingQty * $incomingCost;
        $newTotalStock = $currentStock + $incomingQty;

        if ($newTotalStock <= 0) {
            return $incomingCost;
        }

        return ($currentTotalValue + $incomingTotalValue) / $newTotalStock;
    }

    /**
     * Ambil atau buat row InventoryBalance dengan row lock (FOR UPDATE) yang aman terhadap race condition & Postgres savepoint.
     */
    protected function resolveLockedBalance(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $defaultCost,
        ?InventoryBalance $preloadedBalance = null,
    ): InventoryBalance {
        if ($preloadedBalance !== null) {
            return $preloadedBalance;
        }

        $existing = InventoryBalance::query()
            ->where('outlet_id', $outlet->id)
            ->where('inventory_item_id', $item->id)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(static fn (): InventoryBalance => InventoryBalance::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'inventory_item_id' => $item->id,
                'current_stock' => 0,
                'average_cost' => $defaultCost,
                'last_cost' => $defaultCost,
                'total_value' => 0,
            ]));
        } catch (UniqueConstraintViolationException|QueryException) {
            return InventoryBalance::query()
                ->where('outlet_id', $outlet->id)
                ->where('inventory_item_id', $item->id)
                ->lockForUpdate()
                ->firstOrFail();
        }
    }
}
