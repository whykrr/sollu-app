<?php

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\StockOpnameStatus;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockOpname;
use App\Models\User;
use App\Services\App\Master\ActivityLogService;
use Illuminate\Support\Facades\DB;

class StockOpnameService
{
    protected StockFreezeService $stockFreezeService;

    public function __construct(
        protected ActivityLogService $activityLog,
        protected InventoryCostingService $costingService,
        protected InventorySodService $inventorySodService,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
        protected InventoryDocumentNumberService $numberService = new InventoryDocumentNumberService,
        ?StockFreezeService $stockFreezeService = null,
    ) {
        $this->stockFreezeService = $stockFreezeService ?? app(StockFreezeService::class);
    }

    public function createOpname(array $data, User $creator): StockOpname
    {
        return DB::transaction(function () use ($data, $creator) {
            $data['business_id'] = $creator->business_id;
            $data['created_by'] = $creator->id;
            $data['opname_number'] = $this->numberService->generate(
                table: 'stock_opnames',
                column: 'opname_number',
                businessId: (string) $creator->business_id,
                prefix: 'OP',
                dateFormat: 'Ym',
                padLength: 3,
            );
            $data['status'] = StockOpnameStatus::InProgress;
            $data['is_blind_count'] = (bool) ($data['is_blind_count'] ?? false);
            $data['snapshot_at'] = now();

            $itemsInput = $data['items'] ?? [];
            $itemIds = collect($itemsInput)->pluck('inventory_item_id')->filter()->unique()->values()->all();

            // Server-authoritative system_qty snapshot (single query, never trust client snapshot)
            $serverBalances = InventoryBalance::query()
                ->where('business_id', $creator->business_id)
                ->where('outlet_id', $data['outlet_id'])
                ->whereIn('inventory_item_id', $itemIds)
                ->pluck('current_stock', 'inventory_item_id');

            $opname = StockOpname::create($data);

            foreach ($itemsInput as $itemData) {
                $invItemId = (string) $itemData['inventory_item_id'];
                $systemQty = (float) ($serverBalances[$invItemId] ?? $itemData['system_qty'] ?? 0.0);
                $actualQty = isset($itemData['actual_qty']) && $itemData['actual_qty'] !== '' && $itemData['actual_qty'] !== null
                    ? (float) $itemData['actual_qty']
                    : $systemQty;

                $opname->items()->create([
                    'inventory_item_id' => $invItemId,
                    'system_qty' => $systemQty,
                    'actual_qty' => $actualQty,
                    'difference_qty' => $actualQty - $systemQty,
                ]);
            }

            $this->activityLog->log($opname, 'created', $creator);

            return $opname;
        });
    }

    public function updateOpname(StockOpname $opname, array $data, User $updater, ?bool $isFinalSubmission = null): StockOpname
    {
        return DB::transaction(function () use ($opname, $data, $updater, $isFinalSubmission) {
            if ($opname->status !== StockOpnameStatus::InProgress) {
                abort(403, 'Hanya opname berstatus In Progress yang dapat diubah.');
            }

            $isFinal = $isFinalSubmission ?? (isset($data['is_final']) ? (bool) $data['is_final'] : true);

            $opname->update(['notes' => $data['notes'] ?? $opname->notes]);

            if ($isFinal && ! $this->inventorySodService->isSupervisionEnabled($updater->business)) {
                return $this->completeOpname($opname, $data, $updater);
            }

            if (isset($data['items'])) {
                $existingSnapshots = $opname->items()->pluck('system_qty', 'inventory_item_id');
                $opname->items()->delete();

                foreach ($data['items'] as $itemData) {
                    $invItemId = (string) $itemData['inventory_item_id'];
                    $systemQty = (float) ($existingSnapshots[$invItemId] ?? $itemData['system_qty'] ?? 0.0);
                    $actualQty = (float) $itemData['actual_qty'];

                    $opname->items()->create([
                        'inventory_item_id' => $invItemId,
                        'system_qty' => $systemQty,
                        'actual_qty' => $actualQty,
                        'difference_qty' => $actualQty - $systemQty,
                    ]);
                }
            }

            if ($isFinal) {
                $opname->update(['status' => StockOpnameStatus::PendingApproval]);
                $this->activityLog->log($opname, 'submitted', $updater);

                return $opname;
            }

            $this->activityLog->log($opname, 'progress_saved', $updater);

            return $opname;
        });
    }

    public function completeOpname(StockOpname $opname, array $data, User $approver): StockOpname
    {
        return DB::transaction(function () use ($opname, $data, $approver) {
            if (! in_array($opname->status, [StockOpnameStatus::PendingApproval, StockOpnameStatus::InProgress], true)) {
                abort(403, 'Opname harus dalam status Menunggu Persetujuan atau Sedang Berjalan.');
            }

            $this->inventorySodService->assertCanApproveOpname($opname, $approver);

            $opname->load(['outlet.business', 'items.inventoryItem.uom']);
            $outlet = $opname->outlet;
            $business = $outlet?->business ?? $approver->business;

            // Optional: Re-update items if adjusted during approval while preserving original server snapshot
            if (isset($data['items'])) {
                $existingSnapshots = $opname->items->pluck('system_qty', 'inventory_item_id');
                $opname->items()->delete();

                foreach ($data['items'] as $itemData) {
                    $invItemId = (string) $itemData['inventory_item_id'];
                    $systemQty = (float) ($existingSnapshots[$invItemId] ?? $itemData['system_qty'] ?? 0.0);
                    $actualQty = (float) $itemData['actual_qty'];

                    $opname->items()->create([
                        'inventory_item_id' => $invItemId,
                        'system_qty' => $systemQty,
                        'actual_qty' => $actualQty,
                        'difference_qty' => $actualQty - $systemQty,
                    ]);
                }

                $opname->load('items.inventoryItem.uom');
            }

            $itemIds = $opname->items->pluck('inventory_item_id')->filter()->unique()->values()->all();
            $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);

            // Live reconciliation: compute concurrent movements after snapshot_at in 1 single query
            $concurrentDeltas = [];
            if ($opname->snapshot_at !== null && $itemIds !== []) {
                $concurrentDeltas = InventoryMovement::query()
                    ->where('business_id', $business->id)
                    ->where('outlet_id', $outlet->id)
                    ->whereIn('inventory_item_id', $itemIds)
                    ->where('created_at', '>', $opname->snapshot_at)
                    ->selectRaw('inventory_item_id, COALESCE(SUM(qty_change), 0) as net_delta')
                    ->groupBy('inventory_item_id')
                    ->pluck('net_delta', 'inventory_item_id')
                    ->all();
            }

            $resolvedDiffs = [];
            $outgoingDemands = [];

            foreach ($opname->items as $opnameItem) {
                $invItemId = (string) $opnameItem->inventory_item_id;
                $balance = $lockedBalances->get($invItemId);
                $liveSystemQty = (float) ($balance?->current_stock ?? 0.0);

                if ($opname->snapshot_at !== null) {
                    $concurrentDelta = (float) ($concurrentDeltas[$invItemId] ?? 0.0);
                    $expectedActualNow = (float) $opnameItem->actual_qty + $concurrentDelta;
                    $effectiveDiff = $expectedActualNow - $liveSystemQty;
                } else {
                    $concurrentDelta = 0.0;
                    $effectiveDiff = (float) $opnameItem->difference_qty;
                }

                $resolvedDiffs[$opnameItem->id] = [
                    'live_system_qty' => $liveSystemQty,
                    'concurrent_delta' => $concurrentDelta,
                    'effective_diff' => $effectiveDiff,
                ];

                if ($effectiveDiff < -0.0001) {
                    $outgoingDemands[] = new StockDemandItem(
                        inventoryItemId: $invItemId,
                        qty: abs($effectiveDiff),
                        name: (string) ($opnameItem->inventoryItem?->name ?? 'Barang'),
                        uomName: $opnameItem->inventoryItem?->uom?->name,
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
                    errorPrefix: 'Stok tidak mencukupi untuk menyelesaikan rekonsiliasi stock opname',
                );
            }

            foreach ($opname->items as $opnameItem) {
                $invItem = $opnameItem->inventoryItem;
                $balance = $lockedBalances->get($opnameItem->inventory_item_id);
                $meta = $resolvedDiffs[$opnameItem->id];
                $diffQty = (float) $meta['effective_diff'];
                $unitCostApplied = null;

                if ($diffQty > 0.0001) {
                    // Fallback chain: average_cost -> last_cost -> last_purchase_cost
                    $unitCostApplied = (float) ($balance?->average_cost ?? 0.0);
                    if ($unitCostApplied <= 0.0) {
                        $unitCostApplied = (float) ($balance?->last_cost ?? 0.0);
                    }
                    if ($unitCostApplied <= 0.0) {
                        $unitCostApplied = (float) ($balance?->last_purchase_cost ?? 0.0);
                    }

                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: $diffQty,
                        unitCost: $unitCostApplied,
                        movementType: InventoryMovementType::OpnameSurplus,
                        reference: $opname,
                        description: 'Selisih Lebih Opname: '.$opname->opname_number,
                        user: $approver,
                        preloadedBalance: $balance,
                        accountingImpact: InventoryAccountingImpact::OperatingPnl,
                    );
                } elseif ($diffQty < -0.0001) {
                    $outResult = $this->costingService->recordOutgoingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: abs($diffQty),
                        movementType: InventoryMovementType::OpnameDeficit,
                        reference: $opname,
                        description: 'Selisih Kurang Opname: '.$opname->opname_number,
                        user: $approver,
                        preloadedBalance: $balance,
                        accountingImpact: InventoryAccountingImpact::OperatingPnl,
                    );
                    $unitCostApplied = $outResult['unit_cogs'];
                }

                $opnameItem->update([
                    'difference_qty' => $diffQty,
                    'live_system_qty_at_approval' => $meta['live_system_qty'],
                    'concurrent_movement_delta' => $meta['concurrent_delta'],
                    'unit_cost_applied' => $unitCostApplied,
                ]);
            }

            $opname->status = StockOpnameStatus::Approved;
            $opname->approved_by = $approver->id;
            $opname->save();

            $this->activityLog->log($opname, 'approved', $approver);

            return $opname;
        });
    }

    public function rejectOpname(StockOpname $opname, array $data, User $rejecter): StockOpname
    {
        return DB::transaction(function () use ($opname, $data, $rejecter) {
            if ($opname->status !== StockOpnameStatus::PendingApproval) {
                abort(403, 'Opname harus dalam status Menunggu Persetujuan untuk ditolak.');
            }

            $this->inventorySodService->assertCanApproveOpname($opname, $rejecter);

            $opname->status = StockOpnameStatus::Rejected;
            $opname->rejected_by = $rejecter->id;
            $opname->rejected_at = now();
            $opname->rejection_reason = $data['notes'] ?? null;
            $opname->approved_by = null;
            $opname->save();

            $this->activityLog->log($opname, 'rejected', $rejecter, ['notes' => $data['notes'] ?? null]);

            return $opname;
        });
    }

    /**
     * Reopen a rejected stock opname back to InProgress so the owner (or authorized user) can recount and resubmit.
     */
    public function reopenRejectedOpname(StockOpname $opname, User $actor): StockOpname
    {
        return DB::transaction(function () use ($opname, $actor) {
            if ($opname->status !== StockOpnameStatus::Rejected) {
                abort(403, 'Hanya stock opname berstatus Ditolak yang dapat dibuka ulang untuk revisi.');
            }

            $this->inventorySodService->assertCanEditRejectedDocument(
                $actor,
                $opname->created_by,
                PermissionEnum::INVENTORY_OPNAME_CREATE,
                PermissionEnum::INVENTORY_OPNAME_UPDATE,
                $opname->business ?? $actor->business,
            );

            $opname->status = StockOpnameStatus::InProgress;
            $opname->rejected_by = null;
            $opname->rejected_at = null;
            $opname->rejection_reason = null;
            $opname->approved_by = null;
            $opname->save();

            $this->activityLog->log($opname, 'reopened_for_revision', $actor);

            return $opname->fresh();
        });
    }

    /**
     * Permanently delete an InProgress or Rejected stock opname.
     */
    public function deleteOpname(StockOpname $opname, User $actor): void
    {
        DB::transaction(function () use ($opname, $actor) {
            $isRejected = $opname->status === StockOpnameStatus::Rejected;
            if (! in_array($opname->status, [StockOpnameStatus::InProgress, StockOpnameStatus::Rejected], true)) {
                throw new \DomainException('Hanya sesi opname yang sedang berjalan atau ditolak yang dapat dihapus.');
            }

            if ($isRejected) {
                $this->inventorySodService->assertCanDeleteRejectedDocument(
                    $actor,
                    $opname->created_by,
                    PermissionEnum::INVENTORY_OPNAME_CREATE,
                    PermissionEnum::INVENTORY_OPNAME_DELETE,
                    $opname->business ?? $actor->business,
                );
            }

            $this->activityLog->log($opname, 'deleted', $actor);
            $opname->items()->delete();
            $opname->delete();
        });
    }

    /**
     * Symmetric reversal (void) of an approved stock opname (restores both qty and P&L net to 0).
     */
    public function voidOpname(StockOpname $opname, User $voider, ?string $reason = null): StockOpname
    {
        return DB::transaction(function () use ($opname, $voider, $reason) {
            if ($opname->status !== StockOpnameStatus::Approved) {
                throw new \DomainException('Hanya stock opname berstatus Disetujui yang dapat dibatalkan (void).');
            }

            $opname->load(['outlet.business', 'items.inventoryItem.uom']);
            $outlet = $opname->outlet;
            $business = $outlet?->business ?? $voider->business;

            $this->stockFreezeService->assertNotFrozen($outlet);

            $originalMovements = InventoryMovement::query()
                ->where('business_id', $business->id)
                ->where('reference_type', StockOpname::class)
                ->where('reference_id', $opname->id)
                ->get(['inventory_item_id', 'movement_type', 'qty_change', 'unit_cost', 'total_cost', 'pnl_effect_amount'])
                ->groupBy('inventory_item_id');

            $allItemIds = $opname->items->pluck('inventory_item_id')->filter()->values()->all();
            $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $allItemIds);

            $voidDemands = [];
            foreach ($opname->items as $opnameItem) {
                $diffQty = (float) $opnameItem->difference_qty;
                if ($diffQty > 0.0001 && $opnameItem->inventory_item_id) {
                    $voidDemands[] = new StockDemandItem(
                        inventoryItemId: (string) $opnameItem->inventory_item_id,
                        qty: $diffQty,
                        name: (string) ($opnameItem->inventoryItem?->name ?? 'Barang'),
                        uomName: $opnameItem->inventoryItem?->uom?->name,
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
                    errorPrefix: 'Stock opname tidak dapat dibatalkan karena stok fisik tidak mencukupi',
                );
            }

            $reasonSuffix = $reason ? ' - Alasan: '.$reason : '';

            foreach ($opname->items as $opnameItem) {
                $invItem = $opnameItem->inventoryItem;
                $diffQty = (float) $opnameItem->difference_qty;
                $balance = $lockedBalances->get($opnameItem->inventory_item_id);
                $origMov = ($originalMovements->get($opnameItem->inventory_item_id) ?? collect())->first();
                $origPnl = (float) ($origMov?->pnl_effect_amount ?? 0.0);

                if ($diffQty > 0.0001) {
                    $this->costingService->recordOutgoingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: $diffQty,
                        movementType: InventoryMovementType::OpnameVoidSurplus,
                        reference: $opname,
                        description: 'Void Surplus Opname: '.$opname->opname_number.$reasonSuffix,
                        user: $voider,
                        preloadedBalance: $balance,
                        accountingImpact: InventoryAccountingImpact::OperatingPnl,
                        pnlEffectAmount: -$origPnl,
                    );
                } elseif ($diffQty < -0.0001) {
                    $unitCost = (float) ($origMov?->unit_cost ?? $opnameItem->unit_cost_applied ?? $balance?->average_cost ?? 0.0);
                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $invItem,
                        qty: abs($diffQty),
                        unitCost: $unitCost,
                        movementType: InventoryMovementType::OpnameVoidDeficit,
                        reference: $opname,
                        description: 'Void Defisit Opname: '.$opname->opname_number.$reasonSuffix,
                        user: $voider,
                        preloadedBalance: $balance,
                        accountingImpact: InventoryAccountingImpact::OperatingPnl,
                        pnlEffectAmount: -$origPnl,
                    );
                }
            }

            $opname->update([
                'status' => StockOpnameStatus::Voided,
                'voided_at' => now(),
                'voided_by' => $voider->id,
                'void_reason' => $reason,
            ]);

            $this->activityLog->log($opname, 'voided', $voider, ['reason' => $reason]);

            return $opname->fresh();
        });
    }
}
