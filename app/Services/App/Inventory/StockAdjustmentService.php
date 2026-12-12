<?php

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockAdjustment;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Master\ActivityLogService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockAdjustmentService
{
    public function __construct(
        protected ActivityLogService $activityLogService,
        protected InventoryCostingService $costingService,
        protected InventorySodService $inventorySodService,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {}

    /**
     * Create a new draft, pending-approval, or auto-approved stock adjustment.
     */
    public function create(
        array $data,
        User $user,
        ?string $explicitId = null,
        ?Carbon $occurredAt = null,
    ): StockAdjustment {
        return DB::transaction(function () use ($data, $user, $explicitId, $occurredAt) {
            $outlet = Outlet::where('business_id', $user->business_id)->findOrFail($data['outlet_id']);

            $saveAsDraft = (bool) ($data['is_draft'] ?? true);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->inventorySodService->canBypass($user->business, $user)
                && $this->inventorySodService->isSupervisionEnabledFor($user->business, 'adjustment');

            $status = match (true) {
                $saveAsDraft => AdjustmentStatus::Draft,
                $requiresSupervision => AdjustmentStatus::PendingApproval,
                default => AdjustmentStatus::Approved,
            };

            $adjustment = new StockAdjustment([
                'business_id' => $user->business_id,
                'outlet_id' => $outlet->id,
                'adjustment_number' => $this->generateAdjustmentNumber(),
                'status' => $status,
                'requires_approval' => $requiresSupervision,
                'notes' => $data['notes'] ?? null,
                'created_by' => $user->id,
                'approved_by' => $status === AdjustmentStatus::Approved ? $user->id : null,
                'approved_at' => $status === AdjustmentStatus::Approved ? ($occurredAt ?? now()) : null,
            ]);

            if ($explicitId !== null && Str::isUuid($explicitId)) {
                $adjustment->id = $explicitId;
            }
            if ($occurredAt !== null) {
                $adjustment->created_at = $occurredAt;
                $adjustment->updated_at = $occurredAt;
            }
            $adjustment->save();

            $this->syncItems($adjustment, $data['items']);

            match ($status) {
                AdjustmentStatus::Draft => $this->activityLogService->log($adjustment, 'created', $user),
                AdjustmentStatus::PendingApproval => $this->activityLogService->log($adjustment, 'submitted', $user),
                AdjustmentStatus::Approved => (function () use ($adjustment, $user) {
                    $this->applyStockMutations($adjustment, $user);
                    $this->activityLogService->log($adjustment, 'created_and_approved', $user);
                })(),
                default => null,
            };

            return $adjustment;
        });
    }

    /**
     * Update a draft stock adjustment, and optionally submit for approval or apply immediately.
     */
    public function update(StockAdjustment $adjustment, array $data, User $user): StockAdjustment
    {
        if ($adjustment->status !== AdjustmentStatus::Draft) {
            throw new \DomainException('Hanya penyesuaian berstatus Draf yang dapat diubah.');
        }

        return DB::transaction(function () use ($adjustment, $data, $user) {
            $outlet = Outlet::where('business_id', $user->business_id)->findOrFail($data['outlet_id']);

            $saveAsDraft = (bool) ($data['is_draft'] ?? true);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->inventorySodService->canBypass($user->business, $user)
                && $this->inventorySodService->isSupervisionEnabledFor($user->business, 'adjustment');

            $status = match (true) {
                $saveAsDraft => AdjustmentStatus::Draft,
                $requiresSupervision => AdjustmentStatus::PendingApproval,
                default => AdjustmentStatus::Approved,
            };

            $adjustment->update([
                'outlet_id' => $outlet->id,
                'status' => $status,
                'requires_approval' => $requiresSupervision,
                'notes' => $data['notes'] ?? null,
                'approved_by' => $status === AdjustmentStatus::Approved ? $user->id : null,
                'approved_at' => $status === AdjustmentStatus::Approved ? now() : null,
            ]);

            $this->syncItems($adjustment, $data['items'], replace: true);

            match ($status) {
                AdjustmentStatus::Draft => $this->activityLogService->log($adjustment, 'updated', $user),
                AdjustmentStatus::PendingApproval => $this->activityLogService->log($adjustment, 'submitted', $user),
                AdjustmentStatus::Approved => (function () use ($adjustment, $user) {
                    $this->applyStockMutations($adjustment, $user);
                    $this->activityLogService->log($adjustment, 'updated_and_approved', $user);
                })(),
                default => null,
            };

            return $adjustment->fresh();
        });
    }

    /**
     * Delete a draft stock adjustment permanently.
     */
    public function delete(StockAdjustment $adjustment, User $user): void
    {
        if ($adjustment->status !== AdjustmentStatus::Draft) {
            throw new \DomainException('Hanya penyesuaian berstatus Draf yang dapat dihapus.');
        }

        DB::transaction(function () use ($adjustment, $user) {
            $this->activityLogService->log($adjustment, 'deleted', $user);
            $adjustment->items()->delete();
            $adjustment->delete();
        });
    }

    /**
     * Validate and persist adjustment line items.
     */
    protected function syncItems(StockAdjustment $adjustment, array $items, bool $replace = false): void
    {
        if ($replace) {
            $adjustment->items()->delete();
        }

        foreach ($items as $itemData) {
            $reasonEnum = AdjustmentReason::from($itemData['reason']);
            if ($reasonEnum === AdjustmentReason::InitialStock) {
                throw new \InvalidArgumentException('Alasan Stok Awal tidak tersedia untuk penyesuaian stok manual.');
            }

            $movementType = in_array($reasonEnum, [AdjustmentReason::Waste, AdjustmentReason::Expired], true)
                ? InventoryMovementType::Waste
                : InventoryMovementType::Adjustment;

            $adjustment->items()->create([
                'inventory_item_id' => $itemData['inventory_item_id'],
                'reason' => $reasonEnum,
                'movement_type' => $movementType,
                'qty_change' => $itemData['qty_change'],
                'unit_cost' => (isset($itemData['unit_cost']) && $itemData['qty_change'] > 0)
                    ? $itemData['unit_cost']
                    : null,
                'description' => filled($itemData['description'] ?? null) ? $itemData['description'] : null,
            ]);
        }
    }

    /**
     * Create a single approved StockAdjustment header for bulk system initial stock imports.
     */
    public function createSystemBulkAdjustmentHeader(
        Business $business,
        Outlet $outlet,
        ?User $user = null,
        ?string $notes = null
    ): StockAdjustment {
        return DB::transaction(function () use ($business, $outlet, $user, $notes) {
            $actorId = $user?->id ?? User::where('business_id', $business->id)->value('id');
            $description = $notes ?: 'Stok awal impor produk';
            $now = now();

            $adjustment = new StockAdjustment([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'adjustment_number' => $this->generateAdjustmentNumber(),
                'status' => AdjustmentStatus::Approved,
                'requires_approval' => false,
                'notes' => $description,
                'created_by' => $actorId,
                'approved_by' => $actorId,
                'approved_at' => $now,
            ]);
            $adjustment->id = (string) Str::uuid();
            $adjustment->created_at = $now;
            $adjustment->updated_at = $now;

            DB::table('stock_adjustments')->insert([
                'id' => $adjustment->id,
                'business_id' => $adjustment->business_id,
                'outlet_id' => $adjustment->outlet_id,
                'adjustment_number' => $adjustment->adjustment_number,
                'status' => AdjustmentStatus::Approved->value,
                'requires_approval' => false,
                'notes' => $adjustment->notes,
                'created_by' => $adjustment->created_by,
                'approved_by' => $adjustment->approved_by,
                'approved_at' => $adjustment->approved_at,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $adjustment;
        });
    }

    /**
     * Record an auto-approved initial stock adjustment originated from Product Wizard / Product Import.
     */
    public function recordSystemInitialStockAdjustment(
        Business $business,
        Outlet $outlet,
        InventoryItem $item,
        float $qty,
        float $unitCost,
        ?User $user = null,
        ?string $notes = null
    ): StockAdjustment {
        return DB::transaction(function () use ($business, $outlet, $item, $qty, $unitCost, $user, $notes) {
            $actorId = $user?->id ?? User::where('business_id', $business->id)->value('id');
            $description = $notes ?: 'Stok awal produk';

            $adjustment = StockAdjustment::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'adjustment_number' => $this->generateAdjustmentNumber(),
                'status' => AdjustmentStatus::Approved,
                'requires_approval' => false,
                'notes' => $description,
                'created_by' => $actorId,
                'approved_by' => $actorId,
                'approved_at' => now(),
            ]);

            $adjustment->items()->create([
                'inventory_item_id' => $item->id,
                'reason' => AdjustmentReason::InitialStock,
                'movement_type' => InventoryMovementType::Adjustment,
                'qty_change' => $qty,
                'unit_cost' => $unitCost,
                'stock_before' => 0,
                'stock_after' => $qty,
                'description' => $description,
            ]);

            $this->costingService->recordIncomingStock(
                business: $business,
                outlet: $outlet,
                item: $item,
                qty: $qty,
                unitCost: $unitCost,
                movementType: InventoryMovementType::Adjustment,
                reference: $adjustment,
                description: $description,
                user: $user
            );

            return $adjustment;
        });
    }

    /**
     * Mutate stock and record costing ledger for approved stock adjustment.
     */
    protected function applyStockMutations(StockAdjustment $adjustment, User $user): void
    {
        $adjustment->load(['outlet.business', 'items.inventoryItem.uom']);
        $outlet = $adjustment->outlet;
        $business = $outlet?->business ?? $user->business;

        $allItemIds = $adjustment->items->pluck('inventory_item_id')->filter()->values()->all();
        $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $allItemIds);

        $outgoingDemands = [];
        foreach ($adjustment->items as $item) {
            $qtyChange = (float) $item->qty_change;
            if ($qtyChange < 0 && $item->inventory_item_id) {
                $invItem = $item->inventoryItem;
                $outgoingDemands[] = new StockDemandItem(
                    inventoryItemId: (string) $item->inventory_item_id,
                    qty: abs($qtyChange),
                    name: (string) ($invItem?->name ?? 'Barang'),
                    uomName: $invItem?->uom?->name,
                    trackInventory: true,
                );
            }
        }

        if ($outgoingDemands !== []) {
            $lockedBalances = $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $outgoingDemands,
                lock: true,
                preloadedBalances: $lockedBalances,
                respectNegativeSetting: true,
                errorPrefix: 'Stok tidak mencukupi untuk penyesuaian stok',
            );
        }

        foreach ($adjustment->items as $item) {
            $qtyChange = (float) $item->qty_change;
            $invItem = $item->inventoryItem;

            $balance = $lockedBalances->get($item->inventory_item_id);
            $stockBefore = (float) ($balance?->current_stock ?? 0.0);
            $stockAfter = $stockBefore + $qtyChange;

            $item->update([
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
            ]);

            if ($qtyChange > 0) {
                $unitCost = (float) ($item->unit_cost ?? $balance?->average_cost ?? $balance?->last_cost ?? 0);
                $movementType = match (true) {
                    $item->reason === AdjustmentReason::InitialStock => InventoryMovementType::Adjustment,
                    $item->movement_type === InventoryMovementType::Waste => InventoryMovementType::Waste,
                    default => InventoryMovementType::AdjustmentIn,
                };

                $defaultDescription = $item->reason === AdjustmentReason::InitialStock
                    ? 'Stok awal produk'
                    : 'Penyesuaian Masuk ('.$adjustment->adjustment_number.')';

                $this->costingService->recordIncomingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $invItem,
                    qty: $qtyChange,
                    unitCost: $unitCost,
                    movementType: $movementType,
                    reference: $adjustment,
                    description: $item->description ?: $defaultDescription,
                    user: $user,
                    preloadedBalance: $balance,
                );

                if ($balance === null && $item->inventory_item_id) {
                    $createdBalance = InventoryBalance::query()
                        ->where('outlet_id', $adjustment->outlet_id)
                        ->where('inventory_item_id', $item->inventory_item_id)
                        ->lockForUpdate()
                        ->first();
                    if ($createdBalance !== null) {
                        $lockedBalances->put($item->inventory_item_id, $createdBalance);
                    }
                }
            } elseif ($qtyChange < 0) {
                $movementType = $item->movement_type instanceof InventoryMovementType
                    ? ($item->movement_type === InventoryMovementType::Waste ? InventoryMovementType::Waste : InventoryMovementType::AdjustmentOut)
                    : InventoryMovementType::AdjustmentOut;

                $this->costingService->recordOutgoingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $invItem,
                    qty: abs($qtyChange),
                    movementType: $movementType,
                    reference: $adjustment,
                    description: $item->description ?: ('Penyesuaian Keluar ('.$adjustment->adjustment_number.')'),
                    user: $user,
                    preloadedBalance: $balance,
                );

                if ($balance === null && $item->inventory_item_id) {
                    $createdBalance = InventoryBalance::query()
                        ->where('outlet_id', $adjustment->outlet_id)
                        ->where('inventory_item_id', $item->inventory_item_id)
                        ->lockForUpdate()
                        ->first();
                    if ($createdBalance !== null) {
                        $lockedBalances->put($item->inventory_item_id, $createdBalance);
                    }
                }
            }
        }
    }

    /**
     * Approve a pending-approval stock adjustment.
     */
    public function approve(StockAdjustment $adjustment, User $user): StockAdjustment
    {
        if ($adjustment->status !== AdjustmentStatus::PendingApproval) {
            throw new \Exception('Hanya penyesuaian berstatus Pengajuan yang dapat disetujui.');
        }

        $this->inventorySodService->assertCanApproveAdjustment($adjustment, $user);

        return DB::transaction(function () use ($adjustment, $user) {
            $this->applyStockMutations($adjustment, $user);

            $adjustment->update([
                'status' => AdjustmentStatus::Approved,
                'requires_approval' => true,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $this->activityLogService->log($adjustment, 'approved', $user);

            return $adjustment;
        });
    }

    /**
     * Reject a pending-approval stock adjustment.
     */
    public function reject(StockAdjustment $adjustment, string $notes, User $user): StockAdjustment
    {
        if ($adjustment->status !== AdjustmentStatus::PendingApproval) {
            throw new \Exception('Hanya penyesuaian berstatus Pengajuan yang dapat ditolak.');
        }

        return DB::transaction(function () use ($adjustment, $notes, $user) {
            $adjustment->update([
                'status' => AdjustmentStatus::Rejected,
                'requires_approval' => true,
                'notes' => $notes,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $this->activityLogService->log($adjustment, 'rejected', $user);

            return $adjustment;
        });
    }

    /**
     * Void an approved stock adjustment.
     */
    public function void(StockAdjustment $adjustment, User $user, ?string $reason = null): StockAdjustment
    {
        if ($adjustment->status !== AdjustmentStatus::Approved) {
            throw new \Exception('Hanya penyesuaian berstatus Disetujui yang dapat dibatalkan.');
        }

        return DB::transaction(function () use ($adjustment, $user, $reason) {
            $adjustment->load(['outlet.business', 'items.inventoryItem.uom']);
            $outlet = $adjustment->outlet;
            $business = $outlet?->business ?? $user->business;

            // Anti-Negative Stock Guard & Row Locking for positive adjustments being reversed (outgoing)
            $allItemIds = $adjustment->items->pluck('inventory_item_id')->filter()->values()->all();
            $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $allItemIds);

            $voidDemands = [];
            foreach ($adjustment->items as $item) {
                $qtyChange = (float) $item->qty_change;
                if ($qtyChange > 0 && $item->inventory_item_id) {
                    $voidDemands[] = new StockDemandItem(
                        inventoryItemId: (string) $item->inventory_item_id,
                        qty: $qtyChange,
                        name: (string) ($item->inventoryItem?->name ?? 'Barang'),
                        uomName: $item->inventoryItem?->uom?->name,
                        trackInventory: true,
                    );
                }
            }

            if ($voidDemands !== []) {
                $lockedBalances = $this->stockAvailabilityService->assertAvailable(
                    outlet: $outlet,
                    demands: $voidDemands,
                    lock: true,
                    preloadedBalances: $lockedBalances,
                    respectNegativeSetting: true,
                    errorPrefix: 'Penyesuaian stok tidak dapat dibatalkan karena stok fisik tidak mencukupi',
                );
            }

            foreach ($adjustment->items as $item) {
                $qtyChange = (float) $item->qty_change;
                $invItem = $item->inventoryItem;
                $balance = $lockedBalances->get($item->inventory_item_id);

                // Reversal movement: opposite of original qty_change
                if ($qtyChange > 0) {
                    $this->costingService->recordOutgoingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: $qtyChange,
                        movementType: InventoryMovementType::AdjustmentOut,
                        reference: $adjustment,
                        description: 'Void Penyesuaian Masuk ('.$adjustment->adjustment_number.')'.($reason ? ' - Alasan: '.$reason : ''),
                        user: $user,
                        preloadedBalance: $balance,
                    );
                } elseif ($qtyChange < 0) {
                    $unitCost = (float) ($item->unit_cost ?? $balance?->average_cost ?? 0);
                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: abs($qtyChange),
                        unitCost: $unitCost,
                        movementType: InventoryMovementType::AdjustmentIn,
                        reference: $adjustment,
                        description: 'Void Penyesuaian Keluar ('.$adjustment->adjustment_number.')'.($reason ? ' - Alasan: '.$reason : ''),
                        user: $user,
                        preloadedBalance: $balance,
                    );
                }
            }

            $adjustment->update([
                'status' => AdjustmentStatus::Voided,
                'voided_at' => now(),
                'voided_by' => $user->id,
                'void_reason' => $reason,
            ]);

            $this->activityLogService->log($adjustment, 'voided', $user);

            return $adjustment;
        });
    }

    /**
     * Generate unique adjustment number.
     */
    protected function generateAdjustmentNumber(): string
    {
        $prefix = 'ADJ-'.now()->format('Ymd').'-';
        $latest = StockAdjustment::where('adjustment_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->orderBy('adjustment_number', 'desc')
            ->first();

        if ($latest) {
            $sequence = (int) str_replace($prefix, '', $latest->adjustment_number);
            $nextSequence = str_pad($sequence + 1, 3, '0', STR_PAD_LEFT);
        } else {
            $nextSequence = '001';
        }

        return $prefix.$nextSequence;
    }
}
