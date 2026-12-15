<?php

namespace App\Services\App\Inventory;

use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Outlet;
use App\Models\User;
use Carbon\Carbon;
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
        ?InventoryAccountingImpact $accountingImpact = null,
        ?float $pnlEffectAmount = null,
        ?Carbon $effectiveAt = null,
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
            $preloadedBalance,
            $accountingImpact,
            $pnlEffectAmount,
            $effectiveAt
        ) {
            // 1. Ambil atau inisialisasi saldo stok berjalan secara atomik (row-locked)
            $balance = $this->resolveLockedBalance($business, $outlet, $item, $unitCost, $preloadedBalance);

            $stockBefore = (float) $balance->current_stock;
            $stockAfter = $stockBefore + $qty;

            // 2. Hitung Moving Average baru
            $newAverageCost = $this->calculateNewMovingAverage($balance, $qty, $unitCost);
            $totalValueAfter = max(0, $stockAfter * $newAverageCost);
            $totalCost = $qty * $unitCost;

            $resolvedImpact = $accountingImpact ?? $movementType->defaultAccountingImpact();
            $resolvedPnlEffect = $pnlEffectAmount ?? self::computePnlEffect($movementType, $resolvedImpact, $totalCost);
            $now = now();

            // 3. Update Balance
            $balance->current_stock = $stockAfter;
            $balance->average_cost = $newAverageCost;
            $balance->last_cost = $unitCost;
            $balance->total_value = $totalValueAfter;
            $balance->save();

            // 4. Catat Buku Besar Mutasi (Inventory Movement)
            return InventoryMovement::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'inventory_item_id' => $item->id,
                'movement_type' => $movementType,
                'accounting_impact' => $resolvedImpact,
                'qty_change' => +$qty,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'cost' => $unitCost,
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
                'pnl_effect_amount' => $resolvedPnlEffect,
                'balance_value_after' => $totalValueAfter,
                'reference_id' => $reference?->id,
                'reference_type' => $reference ? get_class($reference) : null,
                'description' => $description ?? ($movementType->label().' '.$item->name),
                'created_by' => $user?->id,
                'created_at' => $now,
                'effective_at' => $effectiveAt ?? $now,
            ]);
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
        ?InventoryAccountingImpact $accountingImpact = null,
        ?float $pnlEffectAmount = null,
        ?Carbon $effectiveAt = null,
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
            $preloadedBalance,
            $accountingImpact,
            $pnlEffectAmount,
            $effectiveAt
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

            $resolvedImpact = $accountingImpact ?? $movementType->defaultAccountingImpact();
            $resolvedPnlEffect = $pnlEffectAmount ?? self::computePnlEffect($movementType, $resolvedImpact, $totalCogs);
            $now = now();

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
                'accounting_impact' => $resolvedImpact,
                'qty_change' => -$qty,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'cost' => $unitCogs,
                'unit_cost' => $unitCogs,
                'total_cost' => $totalCogs,
                'pnl_effect_amount' => $resolvedPnlEffect,
                'balance_value_after' => $totalValueAfter,
                'reference_id' => $reference?->id,
                'reference_type' => $reference ? get_class($reference) : null,
                'description' => $description ?? ($movementType->label().' '.$item->name),
                'created_by' => $user?->id,
                'created_at' => $now,
                'effective_at' => $effectiveAt ?? $now,
            ]);

            return [
                'unit_cogs' => $unitCogs,
                'total_cogs' => $totalCogs,
                'movement' => $movement,
            ];
        });
    }

    /**
     * Balik mutasi masuk (Void GR / Retur Pembelian) dengan exact Moving Average unwind
     * berdasarkan harga perolehan asli penerimaan agar HPP sisa stok tidak terdistorsi.
     *
     * @return array{unit_cogs: float, total_cogs: float, movement: InventoryMovement}
     */
    public function reverseIncomingAtOriginalCost(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $qty,
        float $originalUnitCost,
        InventoryMovementType $movementType,
        ?Model $reference = null,
        ?string $description = null,
        ?User $user = null,
        ?InventoryBalance $preloadedBalance = null,
    ): array {
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Kuantitas pembalikan stok harus lebih besar dari 0.');
        }

        return DB::transaction(function () use (
            $business,
            $outlet,
            $item,
            $qty,
            $originalUnitCost,
            $movementType,
            $reference,
            $description,
            $user,
            $preloadedBalance
        ) {
            $balance = $this->resolveLockedBalance($business, $outlet, $item, $originalUnitCost, $preloadedBalance);

            $stockBefore = (float) $balance->current_stock;
            $avgBefore = (float) $balance->average_cost > 0
                ? (float) $balance->average_cost
                : (float) $balance->last_cost;

            $unwound = self::computeOriginalCostUnwind($stockBefore, $avgBefore, $qty, $originalUnitCost);
            $stockAfter = $unwound['stock_after'];
            $unitCost = $unwound['unit_cost'];
            $totalCost = $unwound['total_cost'];
            $newAvgCost = $unwound['new_avg_cost'];
            $totalValueAfter = $unwound['total_value_after'];
            $now = now();

            $balance->current_stock = $stockAfter;
            $balance->average_cost = $newAvgCost;
            $balance->total_value = $totalValueAfter;
            $balance->save();

            $movement = InventoryMovement::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'inventory_item_id' => $item->id,
                'movement_type' => $movementType,
                'accounting_impact' => InventoryAccountingImpact::Neutral,
                'qty_change' => -$qty,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'cost' => $unitCost,
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
                'pnl_effect_amount' => 0.0,
                'balance_value_after' => $totalValueAfter,
                'reference_id' => $reference?->id,
                'reference_type' => $reference ? get_class($reference) : null,
                'description' => $description ?? ($movementType->label().' '.$item->name),
                'created_by' => $user?->id,
                'created_at' => $now,
                'effective_at' => $now,
            ]);

            return [
                'unit_cogs' => $unitCost,
                'total_cogs' => $totalCost,
                'movement' => $movement,
            ];
        });
    }

    /**
     * Revaluasi HPP (average_cost) tanpa mengubah kuantitas fisik stok (qty_change = 0).
     */
    public function recordCostRevaluation(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $newAverageCost,
        InventoryAccountingImpact $accountingImpact = InventoryAccountingImpact::OpeningEquity,
        ?Model $reference = null,
        ?string $description = null,
        ?User $user = null,
        ?InventoryBalance $preloadedBalance = null,
        bool $updateLastCost = false,
        ?InventoryMovementType $movementType = null,
        ?Carbon $effectiveAt = null,
    ): InventoryMovement {
        if ($newAverageCost < 0) {
            throw new \InvalidArgumentException('HPP baru tidak boleh bernilai negatif.');
        }

        return DB::transaction(function () use (
            $business,
            $outlet,
            $item,
            $newAverageCost,
            $accountingImpact,
            $reference,
            $description,
            $user,
            $preloadedBalance,
            $updateLastCost,
            $movementType,
            $effectiveAt
        ) {
            $balance = $this->resolveLockedBalance($business, $outlet, $item, $newAverageCost, $preloadedBalance);

            $currentStock = (float) $balance->current_stock;
            $oldAvgCost = (float) $balance->average_cost;
            $oldTotalValue = max(0.0, $currentStock * $oldAvgCost);
            $newTotalValue = max(0.0, $currentStock * $newAverageCost);
            $valueDelta = $newTotalValue - $oldTotalValue;

            $balance->average_cost = $newAverageCost;
            if ($updateLastCost) {
                $balance->last_cost = $newAverageCost;
            }
            $balance->total_value = $newTotalValue;
            $balance->save();

            $resolvedType = $movementType ?? InventoryMovementType::CostRevaluation;
            $pnlEffect = self::computePnlEffect($resolvedType, $accountingImpact, $valueDelta, $valueDelta);
            $now = now();

            return InventoryMovement::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'inventory_item_id' => $item->id,
                'movement_type' => $resolvedType,
                'accounting_impact' => $accountingImpact,
                'qty_change' => 0.0,
                'stock_before' => $currentStock,
                'stock_after' => $currentStock,
                'cost' => $newAverageCost,
                'unit_cost' => $newAverageCost,
                'total_cost' => $valueDelta,
                'pnl_effect_amount' => $pnlEffect,
                'balance_value_after' => $newTotalValue,
                'reference_id' => $reference?->id,
                'reference_type' => $reference ? get_class($reference) : null,
                'description' => $description ?? ($resolvedType->label().' '.$item->name.' ('.$oldAvgCost.' -> '.$newAverageCost.')'),
                'created_by' => $user?->id,
                'created_at' => $now,
                'effective_at' => $effectiveAt ?? $now,
            ]);
        });
    }

    /**
     * Catat mutasi non-fisik berdampak Laba Rugi (qty_change = 0) seperti Susut Transit,
     * Retur Penjualan Rusak (Scrap), atau Varians HPP Biaya Tambahan (Landed Cost Variance).
     * Menjaga invarian SUM(qty_change) == InventoryBalance.current_stock.
     */
    public function recordNonPhysicalPnlMovement(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $amount,
        InventoryMovementType $movementType,
        float $referenceQty = 0.0,
        float $unitCost = 0.0,
        ?Model $reference = null,
        ?string $description = null,
        ?User $user = null,
        bool $isReversal = false,
        ?InventoryBalance $preloadedBalance = null,
    ): InventoryMovement {
        if ($amount < 0) {
            throw new \InvalidArgumentException('Nominal dampak Laba Rugi tidak boleh negatif.');
        }

        $balance = $preloadedBalance ?? InventoryBalance::query()
            ->where('outlet_id', $outlet->id)
            ->where('inventory_item_id', $item->id)
            ->first();
        $currentStock = (float) ($balance?->current_stock ?? 0.0);
        $currentValue = (float) ($balance?->total_value ?? 0.0);
        $signedAmount = $isReversal ? -$amount : $amount;
        $resolvedUnitCost = $unitCost > 0
            ? $unitCost
            : ($referenceQty > 0 ? ($amount / $referenceQty) : (float) ($balance?->average_cost ?? 0.0));

        return InventoryMovement::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'inventory_item_id' => $item->id,
            'movement_type' => $movementType,
            'accounting_impact' => InventoryAccountingImpact::OperatingPnl,
            'qty_change' => 0.0,
            'stock_before' => $currentStock,
            'stock_after' => $currentStock,
            'cost' => $resolvedUnitCost,
            'unit_cost' => $resolvedUnitCost,
            'total_cost' => $signedAmount,
            'pnl_effect_amount' => $signedAmount,
            'balance_value_after' => $currentValue,
            'reference_id' => $reference?->id,
            'reference_type' => $reference ? get_class($reference) : null,
            'description' => $description ?? ($isReversal ? 'Pembalikan '.$movementType->label() : $movementType->label()),
            'created_by' => $user?->id,
            'created_at' => now(),
        ]);
    }

    /**
     * Catat kerugian barang hilang/rusak dalam perjalanan transfer 2-langkah.
     * qty_change bernilai 0 karena pengurangan stok asal sudah tercatat saat TransferOut,
     * sehingga SUM(qty_change) di kartu stok tetap 100% cocok dengan InventoryBalance.current_stock.
     */
    public function recordTransitLoss(
        Business $business,
        Outlet $fromOutlet,
        InventoryItem $item,
        float $lostQty,
        float $unitCost,
        ?Model $reference = null,
        ?string $description = null,
        ?User $user = null,
        bool $isReversal = false,
        ?InventoryBalance $preloadedBalance = null,
    ): InventoryMovement {
        if ($lostQty <= 0) {
            throw new \InvalidArgumentException('Kuantitas susut transit harus lebih besar dari 0.');
        }

        $lossCost = max(0.0, $lostQty * $unitCost);
        $balance = $preloadedBalance ?? InventoryBalance::query()
            ->where('outlet_id', $fromOutlet->id)
            ->where('inventory_item_id', $item->id)
            ->first();
        $currentStock = (float) ($balance?->current_stock ?? 0.0);
        $currentValue = (float) ($balance?->total_value ?? 0.0);

        return InventoryMovement::create([
            'business_id' => $business->id,
            'outlet_id' => $fromOutlet->id,
            'inventory_item_id' => $item->id,
            'movement_type' => InventoryMovementType::TransitLoss,
            'accounting_impact' => InventoryAccountingImpact::OperatingPnl,
            'qty_change' => 0.0,
            'stock_before' => $currentStock,
            'stock_after' => $currentStock,
            'cost' => $unitCost,
            'unit_cost' => $unitCost,
            'total_cost' => $isReversal ? -$lossCost : $lossCost,
            'pnl_effect_amount' => $isReversal ? -$lossCost : $lossCost,
            'balance_value_after' => $currentValue,
            'reference_id' => $reference?->id,
            'reference_type' => $reference ? get_class($reference) : null,
            'description' => $description ?? ($isReversal ? 'Pembalikan Susut Transit' : 'Susut / Hilang Transit').' ('.rtrim(rtrim(number_format($lostQty, 4, '.', ''), '0'), '.').' unit)',
            'created_by' => $user?->id,
            'created_at' => now(),
        ]);
    }

    /**
     * Memperbarui stok awal untuk barang yang belum memiliki mutasi operasional lanjutan.
     * Bersifat 100% append-only (immutable ledger): tidak pernah mengubah baris inventory_movements lama.
     */
    public function updateInitialStock(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $newQty,
        float $newUnitCost,
        ?User $user = null,
        ?Model $reference = null,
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
            $user,
            $reference
        ) {
            // Validasi: pastikan tidak ada mutasi operasional selain stok awal / koreksi saldo awal
            $hasOtherMovements = InventoryMovement::where('inventory_item_id', $item->id)
                ->where('outlet_id', $outlet->id)
                ->whereNotIn('movement_type', InventoryMovementType::initialStockValues())
                ->exists();

            if ($hasOtherMovements) {
                throw new \InvalidArgumentException("Stok awal '{$item->name}' tidak dapat diubah karena sudah memiliki riwayat mutasi operasional.");
            }

            $balance = $this->resolveLockedBalance($business, $outlet, $item, $newUnitCost);
            $oldQty = (float) $balance->current_stock;
            $oldCost = (float) $balance->average_cost;
            $qtyDelta = $newQty - $oldQty;

            if (abs($qtyDelta) < 0.0001) {
                if (abs($newUnitCost - $oldCost) < 0.0001) {
                    $existing = InventoryMovement::where('inventory_item_id', $item->id)
                        ->where('outlet_id', $outlet->id)
                        ->orderByDesc('created_at')
                        ->first();

                    if ($existing !== null) {
                        return $existing;
                    }
                }

                return $this->recordCostRevaluation(
                    business: $business,
                    outlet: $outlet,
                    item: $item,
                    newAverageCost: $newUnitCost,
                    accountingImpact: InventoryAccountingImpact::OpeningEquity,
                    reference: $reference,
                    description: 'Pembaruan HPP stok awal produk',
                    user: $user,
                    preloadedBalance: $balance,
                    updateLastCost: true,
                );
            }

            if ($qtyDelta > 0) {
                $movement = $this->recordIncomingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $item,
                    qty: $qtyDelta,
                    unitCost: $newUnitCost,
                    movementType: $oldQty <= 0.0001
                        ? InventoryMovementType::OpeningStock
                        : InventoryMovementType::OpeningCorrectionIn,
                    reference: $reference,
                    description: 'Pembaruan stok awal produk',
                    user: $user,
                    preloadedBalance: $balance,
                    accountingImpact: InventoryAccountingImpact::OpeningEquity,
                    pnlEffectAmount: 0.0,
                );
            } else {
                $movement = $this->recordOutgoingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $item,
                    qty: abs($qtyDelta),
                    movementType: InventoryMovementType::OpeningCorrectionOut,
                    reference: $reference,
                    description: 'Pembaruan stok awal produk',
                    user: $user,
                    preloadedBalance: $balance,
                    accountingImpact: InventoryAccountingImpact::OpeningEquity,
                    pnlEffectAmount: 0.0,
                )['movement'];
            }

            // Pastikan HPP akhir persis sama dengan $newUnitCost (append-only CostRevaluation jika berbeda)
            if (abs((float) $balance->average_cost - $newUnitCost) >= 0.0001) {
                $movement = $this->recordCostRevaluation(
                    business: $business,
                    outlet: $outlet,
                    item: $item,
                    newAverageCost: $newUnitCost,
                    accountingImpact: InventoryAccountingImpact::OpeningEquity,
                    reference: $reference,
                    description: 'Penyelarasan HPP stok awal produk',
                    user: $user,
                    preloadedBalance: $balance,
                    updateLastCost: true,
                );
            }

            return $movement;
        });
    }

    /**
     * Hitung harga rata-rata bergerak (Moving Average) baru setelah stok masuk.
     */
    public function calculateNewMovingAverage(InventoryBalance $balance, float $incomingQty, float $incomingCost): float
    {
        return self::computeMovingAverage(
            (float) $balance->current_stock,
            (float) $balance->average_cost,
            $incomingQty,
            $incomingCost,
        );
    }

    /**
     * Pure SSOT formula for Moving Average after incoming stock (shared by Costing & Replay engines).
     */
    public static function computeMovingAverage(
        float $currentStock,
        float $currentAvgCost,
        float $incomingQty,
        float $incomingCost,
    ): float {
        if ($currentStock <= 0) {
            return $incomingCost;
        }

        $newTotalStock = $currentStock + $incomingQty;
        if ($newTotalStock <= 0) {
            return $incomingCost;
        }

        return (($currentStock * $currentAvgCost) + ($incomingQty * $incomingCost)) / $newTotalStock;
    }

    /**
     * Pure SSOT formula for unwinding incoming purchase stock at original unit cost.
     *
     * @return array{unit_cost: float, total_cost: float, stock_after: float, new_avg_cost: float, total_value_after: float}
     */
    public static function computeOriginalCostUnwind(
        float $stockBefore,
        float $avgBefore,
        float $qty,
        float $originalUnitCost,
    ): array {
        $stockAfter = $stockBefore - $qty;
        $unitCost = max(0.0, $originalUnitCost > 0 ? $originalUnitCost : $avgBefore);
        $totalCost = $qty * $unitCost;

        $valueBefore = $stockBefore > 0 ? ($stockBefore * $avgBefore) : 0.0;
        $valueAfterRaw = $valueBefore - $totalCost;

        if ($stockAfter > 0.0001) {
            if ($valueAfterRaw >= 0) {
                $newAvgCost = $valueAfterRaw / $stockAfter;
                $totalValueAfter = $valueAfterRaw;
            } else {
                // Proteksi agar nilai sisa stok tidak menjadi negatif bila harga asli > nilai sisa
                $newAvgCost = $avgBefore;
                $totalValueAfter = max(0.0, $stockAfter * $newAvgCost);
            }
        } else {
            $newAvgCost = $avgBefore;
            $totalValueAfter = 0.0;
        }

        return [
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'stock_after' => $stockAfter,
            'new_avg_cost' => $newAvgCost,
            'total_value_after' => $totalValueAfter,
        ];
    }

    /**
     * Pure SSOT formula for signed P&L effect amount on a ledger movement row.
     */
    public static function computePnlEffect(
        InventoryMovementType $movementType,
        InventoryAccountingImpact $accountingImpact,
        float $totalCost,
        float $valueDelta = 0.0,
    ): float {
        if ($accountingImpact !== InventoryAccountingImpact::OperatingPnl) {
            return 0.0;
        }

        if ($movementType->isCostRevaluation()) {
            return -$valueDelta;
        }

        return $movementType->pnlMultiplier() * $totalCost;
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
