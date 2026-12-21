<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\DTOs\Inventory\StockDemandItem;
use App\Enums\AuditModuleEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\StockConsumptionCategory;
use App\Enums\StockConsumptionStatus;
use App\Helpers\SelectedOutlet;
use App\Models\Business;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConsumption;
use App\Models\Outlet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class StockConsumptionService
{
    public function __construct(
        protected InventoryCostingService $costingService,
        protected InventorySodService $sodService,
        protected StockAvailabilityService $stockAvailabilityService,
        protected InventoryDocumentNumberService $numberService,
        protected StockFreezeService $stockFreezeService,
        protected ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): StockConsumption
    {
        return DB::transaction(function () use ($data, $actor): StockConsumption {
            $business = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $outlet = Outlet::query()->where('business_id', $actor->business_id)->findOrFail($data['outlet_id']);
            $this->assertOutletAccess($actor, (string) $outlet->id);

            $saveAsDraft = filter_var($data['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->sodService->canBypass($business, $actor)
                && $this->sodService->isSupervisionEnabledFor($business, 'stock_consumption');

            $status = match (true) {
                $saveAsDraft => StockConsumptionStatus::Draft,
                $requiresSupervision => StockConsumptionStatus::PendingApproval,
                default => StockConsumptionStatus::Approved,
            };

            $date = ! empty($data['consumption_date'])
                ? Carbon::parse((string) $data['consumption_date'])
                : now();

            $consumption = StockConsumption::create([
                'business_id' => $actor->business_id,
                'outlet_id' => $outlet->id,
                'consumption_number' => $this->numberService->generate('stock_consumptions', 'consumption_number', (string) $actor->business_id, 'ISS', timestamp: $date),
                'consumption_date' => $date,
                'category' => $data['category'] ?? StockConsumptionCategory::Operational->value,
                'recipient_name' => $data['recipient_name'] ?? null,
                'department_name' => $data['department_name'] ?? null,
                'status' => $status,
                'requires_approval' => $requiresSupervision,
                'total_cost' => 0,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'approved_by' => $status === StockConsumptionStatus::Approved ? $actor->id : null,
                'approved_at' => $status === StockConsumptionStatus::Approved ? now() : null,
            ]);

            $this->syncItems($consumption, $data['items'], (string) $actor->business_id);

            if ($status === StockConsumptionStatus::Approved) {
                $this->applyStockMutations($consumption, $outlet, $actor);
            } elseif ($status === StockConsumptionStatus::PendingApproval) {
                $this->assertConsumptionStockAvailable($consumption, $outlet);
            }

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: $status === StockConsumptionStatus::Approved ? 'stock_consumption.created_and_approved' : 'stock_consumption.created',
                description: "Pemakaian internal {$consumption->consumption_number} ({$consumption->category?->label()}) dibuat oleh {$actor->name}.",
                subject: $consumption,
                causer: $actor,
                businessId: (string) $actor->business_id,
                outletId: (string) $outlet->id,
                properties: ['status' => $status->value, 'total_cost' => $consumption->total_cost],
            );

            return $consumption->fresh(['items.inventoryItem.uom', 'outlet', 'creator', 'approver']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(StockConsumption $consumption, array $data, User $actor): StockConsumption
    {
        $this->assertOutletAccess($actor, (string) $consumption->outlet_id);

        $isRejected = $consumption->status === StockConsumptionStatus::Rejected;
        if (! in_array($consumption->status, [StockConsumptionStatus::Draft, StockConsumptionStatus::Rejected], true)) {
            throw new \DomainException('Hanya dokumen pemakaian internal berstatus Draf atau Ditolak yang dapat diubah.');
        }

        if ($isRejected) {
            $businessForAuth = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $this->sodService->assertCanEditRejectedDocument(
                $actor,
                $consumption->created_by,
                PermissionEnum::INVENTORY_CONSUMPTION_CREATE,
                PermissionEnum::INVENTORY_CONSUMPTION_UPDATE,
                $businessForAuth,
            );
        }

        return DB::transaction(function () use ($consumption, $data, $actor, $isRejected): StockConsumption {
            $locked = StockConsumption::query()->where('id', $consumption->id)->lockForUpdate()->firstOrFail();
            $business = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $outlet = Outlet::query()->where('business_id', $actor->business_id)->findOrFail($data['outlet_id'] ?? $locked->outlet_id);
            $this->assertOutletAccess($actor, (string) $outlet->id);

            $saveAsDraft = $isRejected ? false : filter_var($data['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->sodService->canBypass($business, $actor)
                && $this->sodService->isSupervisionEnabledFor($business, 'stock_consumption');

            $status = match (true) {
                $saveAsDraft => StockConsumptionStatus::Draft,
                $requiresSupervision => StockConsumptionStatus::PendingApproval,
                default => StockConsumptionStatus::Approved,
            };

            $locked->update([
                'outlet_id' => $outlet->id,
                'consumption_date' => ! empty($data['consumption_date']) ? Carbon::parse((string) $data['consumption_date']) : $locked->consumption_date,
                'category' => $data['category'] ?? $locked->category?->value,
                'recipient_name' => $data['recipient_name'] ?? null,
                'department_name' => $data['department_name'] ?? null,
                'status' => $status,
                'requires_approval' => $requiresSupervision,
                'notes' => $data['notes'] ?? null,
                'approved_by' => $status === StockConsumptionStatus::Approved ? $actor->id : null,
                'approved_at' => $status === StockConsumptionStatus::Approved ? now() : null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            $this->syncItems($locked, $data['items'], (string) $actor->business_id);

            if ($status === StockConsumptionStatus::Approved) {
                $this->applyStockMutations($locked, $outlet, $actor);
            } elseif ($status === StockConsumptionStatus::PendingApproval) {
                $this->assertConsumptionStockAvailable($locked, $outlet);
            }

            $action = match (true) {
                $isRejected && $status === StockConsumptionStatus::Approved => 'stock_consumption.revised_and_approved',
                $isRejected => 'stock_consumption.revised_and_submitted',
                $status === StockConsumptionStatus::Approved => 'stock_consumption.updated_and_approved',
                default => 'stock_consumption.updated',
            };

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: $action,
                description: "Memperbarui dokumen pemakaian internal {$locked->consumption_number}.",
                subject: $locked,
                causer: $actor,
                businessId: (string) $actor->business_id,
                outletId: (string) $outlet->id,
            );

            return $locked->fresh(['items.inventoryItem.uom', 'outlet', 'creator', 'approver']);
        });
    }

    public function delete(StockConsumption $consumption, User $actor): void
    {
        $this->assertOutletAccess($actor, (string) $consumption->outlet_id);

        if (! in_array($consumption->status, [StockConsumptionStatus::Draft, StockConsumptionStatus::Rejected], true)) {
            throw new \DomainException('Hanya dokumen pemakaian internal berstatus Draf atau Ditolak yang dapat dihapus.');
        }

        if ($consumption->status === StockConsumptionStatus::Rejected) {
            $businessForAuth = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $this->sodService->assertCanDeleteRejectedDocument(
                $actor,
                $consumption->created_by,
                PermissionEnum::INVENTORY_CONSUMPTION_CREATE,
                PermissionEnum::INVENTORY_CONSUMPTION_DELETE,
                $businessForAuth,
            );
        }

        DB::transaction(function () use ($consumption, $actor): void {
            $number = $consumption->consumption_number;
            $outletId = $consumption->outlet_id;
            $businessId = $consumption->business_id;
            $consumption->delete();

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'stock_consumption.deleted',
                description: "Menghapus dokumen pemakaian internal {$number}.",
                subject: null,
                causer: $actor,
                businessId: (string) $businessId,
                outletId: (string) $outletId,
                properties: ['consumption_number' => $number],
            );
        });
    }

    public function approve(StockConsumption $consumption, User $actor): StockConsumption
    {
        return DB::transaction(function () use ($consumption, $actor): StockConsumption {
            $locked = StockConsumption::query()->with(['outlet.business', 'items.inventoryItem.uom'])->where('id', $consumption->id)->lockForUpdate()->firstOrFail();
            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if (! in_array($locked->status, [StockConsumptionStatus::Draft, StockConsumptionStatus::PendingApproval], true)) {
                throw new \DomainException('Hanya dokumen berstatus Draf atau Pengajuan yang dapat disetujui.');
            }

            $this->sodService->assertCanApproveStockConsumption($locked, $actor);

            $locked->update([
                'status' => StockConsumptionStatus::Approved,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $this->applyStockMutations($locked, $locked->outlet, $actor);

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'stock_consumption.approved',
                description: "Menyetujui pemakaian internal {$locked->consumption_number} (Rp ".number_format($locked->total_cost, 0, ',', '.').').',
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
                properties: ['total_cost' => $locked->total_cost],
            );

            return $locked->fresh(['items.inventoryItem.uom', 'outlet', 'creator', 'approver']);
        });
    }

    public function reject(StockConsumption $consumption, User $actor, string $reason): StockConsumption
    {
        return DB::transaction(function () use ($consumption, $actor, $reason): StockConsumption {
            $locked = StockConsumption::query()->where('id', $consumption->id)->lockForUpdate()->firstOrFail();
            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if ($locked->status !== StockConsumptionStatus::PendingApproval) {
                throw new \DomainException('Hanya dokumen berstatus Pengajuan yang dapat ditolak.');
            }

            $this->sodService->assertCanApproveStockConsumption($locked, $actor);

            $locked->update([
                'status' => StockConsumptionStatus::Rejected,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => trim($reason),
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'stock_consumption.rejected',
                description: "Menolak pemakaian internal {$locked->consumption_number}. Alasan: {$reason}",
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
                properties: ['reason' => $reason],
            );

            return $locked->fresh(['items.inventoryItem.uom', 'outlet', 'creator', 'rejector']);
        });
    }

    public function void(StockConsumption $consumption, User $actor, string $reason): StockConsumption
    {
        return DB::transaction(function () use ($consumption, $actor, $reason): StockConsumption {
            $locked = StockConsumption::query()->with(['outlet.business', 'items.inventoryItem'])->where('id', $consumption->id)->lockForUpdate()->firstOrFail();
            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if ($locked->status !== StockConsumptionStatus::Approved) {
                throw new \DomainException('Hanya dokumen pemakaian internal berstatus Selesai yang dapat dibatalkan (Void).');
            }

            $outlet = $locked->outlet;
            $business = $outlet->business;
            $this->stockFreezeService->assertNotFrozen($outlet);

            $itemIds = $locked->items->pluck('inventory_item_id')->unique()->values()->all();
            $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);

            foreach ($locked->items as $item) {
                if ((float) $item->qty <= 0 || ! $item->inventoryItem) {
                    continue;
                }

                $this->costingService->recordIncomingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $item->inventoryItem,
                    qty: (float) $item->qty,
                    unitCost: (float) $item->unit_cost,
                    movementType: InventoryMovementType::InternalConsumptionVoid,
                    reference: $locked,
                    description: "Void pemakaian internal {$locked->consumption_number} - {$reason}",
                    user: $actor,
                    preloadedBalance: $lockedBalances->get($item->inventory_item_id),
                    accountingImpact: InventoryAccountingImpact::OperatingPnl,
                    pnlEffectAmount: -round((float) $item->total_cost, 4),
                );
            }

            $locked->update([
                'status' => StockConsumptionStatus::Voided,
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'void_reason' => trim($reason),
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'stock_consumption.voided',
                description: "Membatalkan (Void) pemakaian internal {$locked->consumption_number}. Alasan: {$reason}",
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
                properties: ['reason' => $reason],
            );

            return $locked->fresh(['items.inventoryItem.uom', 'outlet', 'creator', 'voider']);
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     */
    private function syncItems(StockConsumption $consumption, array $rawItems, string $businessId): void
    {
        $consumption->items()->delete();

        $itemIds = collect($rawItems)->pluck('inventory_item_id')->unique()->values()->all();
        $validItems = InventoryItem::query()
            ->where('business_id', $businessId)
            ->whereHas('productItem', fn ($q) => $q->where('track_inventory', true))
            ->whereIn('id', $itemIds)
            ->pluck('id')
            ->flip();

        $rows = [];
        foreach ($rawItems as $row) {
            $id = (string) ($row['inventory_item_id'] ?? '');
            $qty = round((float) ($row['qty'] ?? 0), 4);
            if ($qty <= 0 || ! $validItems->has($id)) {
                continue;
            }
            $rows[] = [
                'inventory_item_id' => $id,
                'qty' => $qty,
                'unit_cost' => 0,
                'total_cost' => 0,
                'notes' => $row['notes'] ?? null,
            ];
        }

        $consumption->items()->createMany($rows);
    }

    /**
     * Validate available stock (current_stock - reserved_stock) for pending approval submissions.
     */
    private function assertConsumptionStockAvailable(StockConsumption $consumption, Outlet $outlet): void
    {
        $consumption->loadMissing('items.inventoryItem.uom');

        $demands = [];
        foreach ($consumption->items as $item) {
            if ((float) $item->qty > 0 && $item->inventoryItem) {
                $demands[] = new StockDemandItem(
                    inventoryItemId: (string) $item->inventory_item_id,
                    qty: (float) $item->qty,
                    name: (string) $item->inventoryItem->name,
                    uomName: $item->inventoryItem->uom?->name,
                    trackInventory: true,
                );
            }
        }

        if ($demands !== []) {
            $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $demands,
                lock: true,
                respectNegativeSetting: true,
                errorPrefix: 'Stok tidak mencukupi untuk pemakaian internal',
            );
        }
    }

    private function applyStockMutations(StockConsumption $consumption, Outlet $outlet, User $actor): void
    {
        $this->stockFreezeService->assertNotFrozen($outlet);
        $consumption->loadMissing('items.inventoryItem.uom');

        $demands = [];
        foreach ($consumption->items as $item) {
            if ((float) $item->qty > 0 && $item->inventoryItem) {
                $demands[] = new StockDemandItem(
                    inventoryItemId: (string) $item->inventory_item_id,
                    qty: (float) $item->qty,
                    name: (string) $item->inventoryItem->name,
                    uomName: $item->inventoryItem->uom?->name,
                    trackInventory: true,
                );
            }
        }

        $lockedBalances = $this->stockAvailabilityService->assertAvailable(
            outlet: $outlet,
            demands: $demands,
            lock: true,
            respectNegativeSetting: true,
            errorPrefix: 'Stok tidak mencukupi untuk pemakaian internal',
        );

        $business = $outlet->business;
        $totalCost = 0.0;
        $categoryLabel = $consumption->category?->label() ?? 'Pemakaian Internal';

        foreach ($consumption->items as $item) {
            if ((float) $item->qty <= 0 || ! $item->inventoryItem) {
                continue;
            }

            $res = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $outlet,
                item: $item->inventoryItem,
                qty: (float) $item->qty,
                movementType: InventoryMovementType::InternalConsumption,
                reference: $consumption,
                description: "Pemakaian internal ({$categoryLabel}) {$consumption->consumption_number}".($consumption->recipient_name ? " - {$consumption->recipient_name}" : ''),
                user: $actor,
                preloadedBalance: $lockedBalances->get($item->inventory_item_id),
                accountingImpact: InventoryAccountingImpact::OperatingPnl,
            );

            $movement = $res['movement'];
            $item->update([
                'unit_cost' => $res['unit_cogs'],
                'total_cost' => $res['total_cogs'],
                'stock_before' => (float) $movement->stock_before,
                'stock_after' => (float) $movement->stock_after,
            ]);

            $totalCost += (float) $res['total_cogs'];
        }

        $consumption->update(['total_cost' => round($totalCost, 4)]);
    }

    private function assertOutletAccess(User $actor, string $outletId): void
    {
        if (! $actor->is_root_user && ! SelectedOutlet::make($actor)->findAccessibleOutlet($outletId)) {
            abort(403, 'Kamu tidak memiliki akses ke outlet ini.');
        }
    }
}
