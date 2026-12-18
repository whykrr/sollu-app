<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\LandedCostAllocationMethod;
use App\Enums\LandedCostStatus;
use App\Enums\PermissionEnum;
use App\Helpers\SelectedOutlet;
use App\Models\Business;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\LandedCost;
use App\Models\Outlet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LandedCostService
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
     * Hitung pratinjau alokasi biaya tambahan lintas GR tanpa menyimpan ke database.
     *
     * @param  array<int, string>  $goodsReceiptIds
     * @param  array<int, array<string, mixed>>  $charges
     * @param  array<string, float>  $manualAllocations
     * @return array{total_charge_amount: float, total_capitalized_amount: float, total_expensed_variance_amount: float, allocations: array<int, array<string, mixed>>}
     */
    public function previewAllocations(
        string $businessId,
        string $outletId,
        array $goodsReceiptIds,
        array $charges,
        string $allocationMethod,
        array $manualAllocations = [],
    ): array {
        $grItems = $this->loadValidatedReceiptItems($businessId, $outletId, $goodsReceiptIds);
        $totalCharge = round((float) collect($charges)->sum(fn ($c) => max(0.0, (float) ($c['amount'] ?? 0))), 4);

        if ($totalCharge <= 0) {
            throw ValidationException::withMessages([
                'charges' => 'Total biaya tambahan harus lebih besar dari 0.',
            ]);
        }

        $method = LandedCostAllocationMethod::tryFrom($allocationMethod) ?? LandedCostAllocationMethod::ByValue;
        $allocatedByItemId = $this->allocateAmounts($grItems, $totalCharge, $method, $manualAllocations);

        $itemIds = $grItems->pluck('inventory_item_id')->unique()->values()->all();
        $balances = InventoryBalance::query()
            ->where('outlet_id', $outletId)
            ->whereIn('inventory_item_id', $itemIds)
            ->get(['inventory_item_id', 'current_stock', 'average_cost'])
            ->keyBy('inventory_item_id');

        $remainingPool = [];
        $rows = [];
        $totalCap = 0.0;
        $totalExp = 0.0;

        foreach ($grItems as $grItem) {
            $invId = (string) $grItem->inventory_item_id;
            $balance = $balances->get($invId);
            $currentStock = max(0.0, (float) ($balance?->current_stock ?? 0.0));
            $oldAvg = (float) ($balance?->average_cost ?? 0.0);

            if (! array_key_exists($invId, $remainingPool)) {
                $remainingPool[$invId] = $currentStock;
            }

            $receivedQty = (float) $grItem->received_inventory_qty;
            $allocated = (float) ($allocatedByItemId[$grItem->id] ?? 0.0);
            $qtyCap = min($receivedQty, $remainingPool[$invId]);
            $remainingPool[$invId] = max(0.0, $remainingPool[$invId] - $qtyCap);
            $qtyExp = max(0.0, $receivedQty - $qtyCap);

            $capAmount = $receivedQty > 0 ? round($allocated * ($qtyCap / $receivedQty), 4) : 0.0;
            $expAmount = round($allocated - $capAmount, 4);
            $unitLanded = $receivedQty > 0 ? round($allocated / $receivedQty, 4) : 0.0;
            $estNewAvg = $currentStock > 0
                ? round((($currentStock * $oldAvg) + $capAmount) / $currentStock, 4)
                : $oldAvg;

            $totalCap += $capAmount;
            $totalExp += $expAmount;

            $rows[] = [
                'goods_receipt_id' => $grItem->goods_receipt_id,
                'receipt_number' => $grItem->goodsReceipt?->receipt_number,
                'goods_receipt_item_id' => $grItem->id,
                'inventory_item_id' => $invId,
                'item_name' => $grItem->inventoryItem?->name,
                'uom_name' => $grItem->inventoryItem?->uom?->name ?? 'Pcs',
                'received_inventory_qty' => $receivedQty,
                'original_item_total_cost' => (float) $grItem->total_cost,
                'allocated_amount' => $allocated,
                'unit_landed_cost' => $unitLanded,
                'qty_on_hand_snapshot' => $currentStock,
                'qty_capitalized' => round($qtyCap, 4),
                'qty_expensed' => round($qtyExp, 4),
                'capitalized_amount' => $capAmount,
                'expensed_variance_amount' => $expAmount,
                'old_average_cost' => $oldAvg,
                'new_average_cost' => $estNewAvg,
            ];
        }

        return [
            'total_charge_amount' => $totalCharge,
            'total_capitalized_amount' => round($totalCap, 4),
            'total_expensed_variance_amount' => round($totalExp, 4),
            'allocations' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): LandedCost
    {
        return DB::transaction(function () use ($data, $actor): LandedCost {
            $business = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $outlet = Outlet::query()->where('business_id', $actor->business_id)->findOrFail($data['outlet_id']);
            $this->assertOutletAccess($actor, (string) $outlet->id);

            $saveAsDraft = filter_var($data['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->sodService->canBypass($business, $actor)
                && $this->sodService->isSupervisionEnabledFor($business, 'landed_cost');

            $status = match (true) {
                $saveAsDraft => LandedCostStatus::Draft,
                $requiresSupervision => LandedCostStatus::PendingApproval,
                default => LandedCostStatus::Approved,
            };

            $effectiveDate = ! empty($data['effective_date'])
                ? Carbon::parse((string) $data['effective_date'])
                : now();

            $receiptIds = array_values(array_unique(array_filter((array) ($data['goods_receipt_ids'] ?? []))));
            $charges = array_values((array) ($data['charges'] ?? []));
            $manualAllocations = $this->normalizeManualAllocations($data['manual_allocations'] ?? []);
            $method = (string) ($data['allocation_method'] ?? LandedCostAllocationMethod::ByValue->value);

            $preview = $this->previewAllocations(
                businessId: (string) $actor->business_id,
                outletId: (string) $outlet->id,
                goodsReceiptIds: $receiptIds,
                charges: $charges,
                allocationMethod: $method,
                manualAllocations: $manualAllocations,
            );

            $landedCost = LandedCost::create([
                'business_id' => $actor->business_id,
                'outlet_id' => $outlet->id,
                'landed_cost_number' => $this->numberService->generate('landed_costs', 'landed_cost_number', (string) $actor->business_id, 'LC', timestamp: $effectiveDate),
                'effective_date' => $effectiveDate,
                'allocation_method' => $method,
                'status' => $status,
                'requires_approval' => $requiresSupervision,
                'vendor_name' => $data['vendor_name'] ?? null,
                'reference_number' => $data['reference_number'] ?? null,
                'total_charge_amount' => $preview['total_charge_amount'],
                'total_capitalized_amount' => $preview['total_capitalized_amount'],
                'total_expensed_variance_amount' => $preview['total_expensed_variance_amount'],
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'approved_by' => $status === LandedCostStatus::Approved ? $actor->id : null,
                'approved_at' => $status === LandedCostStatus::Approved ? now() : null,
            ]);

            $this->syncChildren($landedCost, $receiptIds, $charges, $preview['allocations']);

            if ($status === LandedCostStatus::Approved) {
                $this->applyLandedCost($landedCost, $outlet, $actor);
            }

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: $status === LandedCostStatus::Approved ? 'landed_cost.created_and_approved' : 'landed_cost.created',
                description: "Biaya tambahan pembelian {$landedCost->landed_cost_number} (Rp ".number_format($landedCost->total_charge_amount, 0, ',', '.').') dibuat.',
                subject: $landedCost,
                causer: $actor,
                businessId: (string) $actor->business_id,
                outletId: (string) $outlet->id,
                properties: [
                    'status' => $status->value,
                    'total_charge_amount' => $landedCost->total_charge_amount,
                    'total_capitalized_amount' => $landedCost->total_capitalized_amount,
                    'total_expensed_variance_amount' => $landedCost->total_expensed_variance_amount,
                ],
            );

            return $landedCost->fresh(['receipts.goodsReceipt', 'charges', 'allocations.inventoryItem', 'outlet', 'creator', 'approver']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(LandedCost $landedCost, array $data, User $actor): LandedCost
    {
        $this->assertOutletAccess($actor, (string) $landedCost->outlet_id);

        $isRejected = $landedCost->status === LandedCostStatus::Rejected;
        if (! in_array($landedCost->status, [LandedCostStatus::Draft, LandedCostStatus::Rejected], true)) {
            throw new \DomainException('Hanya dokumen biaya tambahan berstatus Draf atau Ditolak yang dapat diubah.');
        }

        if ($isRejected) {
            $businessForAuth = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $this->sodService->assertCanEditRejectedDocument(
                $actor,
                $landedCost->created_by,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE,
                PermissionEnum::PURCHASE_LANDED_COST_UPDATE,
                $businessForAuth,
            );
        }

        return DB::transaction(function () use ($landedCost, $data, $actor, $isRejected): LandedCost {
            $locked = LandedCost::query()->where('id', $landedCost->id)->lockForUpdate()->firstOrFail();
            $business = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $outlet = Outlet::query()->where('business_id', $actor->business_id)->findOrFail($data['outlet_id'] ?? $locked->outlet_id);
            $this->assertOutletAccess($actor, (string) $outlet->id);

            $saveAsDraft = $isRejected ? false : filter_var($data['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->sodService->canBypass($business, $actor)
                && $this->sodService->isSupervisionEnabledFor($business, 'landed_cost');

            $status = match (true) {
                $saveAsDraft => LandedCostStatus::Draft,
                $requiresSupervision => LandedCostStatus::PendingApproval,
                default => LandedCostStatus::Approved,
            };

            $receiptIds = array_values(array_unique(array_filter((array) ($data['goods_receipt_ids'] ?? []))));
            $charges = array_values((array) ($data['charges'] ?? []));
            $manualAllocations = $this->normalizeManualAllocations($data['manual_allocations'] ?? []);
            $method = (string) ($data['allocation_method'] ?? $locked->allocation_method?->value);

            $preview = $this->previewAllocations(
                businessId: (string) $actor->business_id,
                outletId: (string) $outlet->id,
                goodsReceiptIds: $receiptIds,
                charges: $charges,
                allocationMethod: $method,
                manualAllocations: $manualAllocations,
            );

            $locked->update([
                'outlet_id' => $outlet->id,
                'effective_date' => ! empty($data['effective_date']) ? Carbon::parse((string) $data['effective_date']) : $locked->effective_date,
                'allocation_method' => $method,
                'status' => $status,
                'requires_approval' => $requiresSupervision,
                'vendor_name' => $data['vendor_name'] ?? null,
                'reference_number' => $data['reference_number'] ?? null,
                'total_charge_amount' => $preview['total_charge_amount'],
                'total_capitalized_amount' => $preview['total_capitalized_amount'],
                'total_expensed_variance_amount' => $preview['total_expensed_variance_amount'],
                'notes' => $data['notes'] ?? null,
                'approved_by' => $status === LandedCostStatus::Approved ? $actor->id : null,
                'approved_at' => $status === LandedCostStatus::Approved ? now() : null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            $this->syncChildren($locked, $receiptIds, $charges, $preview['allocations']);

            if ($status === LandedCostStatus::Approved) {
                $this->applyLandedCost($locked, $outlet, $actor);
            }

            $action = match (true) {
                $isRejected && $status === LandedCostStatus::Approved => 'landed_cost.revised_and_approved',
                $isRejected => 'landed_cost.revised_and_submitted',
                $status === LandedCostStatus::Approved => 'landed_cost.updated_and_approved',
                default => 'landed_cost.updated',
            };

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: $action,
                description: "Memperbarui dokumen biaya tambahan pembelian {$locked->landed_cost_number}.",
                subject: $locked,
                causer: $actor,
                businessId: (string) $actor->business_id,
                outletId: (string) $outlet->id,
            );

            return $locked->fresh(['receipts.goodsReceipt', 'charges', 'allocations.inventoryItem', 'outlet', 'creator', 'approver']);
        });
    }

    public function delete(LandedCost $landedCost, User $actor): void
    {
        $this->assertOutletAccess($actor, (string) $landedCost->outlet_id);

        if (! in_array($landedCost->status, [LandedCostStatus::Draft, LandedCostStatus::Rejected], true)) {
            throw new \DomainException('Hanya dokumen biaya tambahan berstatus Draf atau Ditolak yang dapat dihapus.');
        }

        if ($landedCost->status === LandedCostStatus::Rejected) {
            $businessForAuth = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $this->sodService->assertCanDeleteRejectedDocument(
                $actor,
                $landedCost->created_by,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE,
                PermissionEnum::PURCHASE_LANDED_COST_DELETE,
                $businessForAuth,
            );
        }

        DB::transaction(function () use ($landedCost, $actor): void {
            $number = $landedCost->landed_cost_number;
            $outletId = $landedCost->outlet_id;
            $businessId = $landedCost->business_id;
            $landedCost->delete();

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'landed_cost.deleted',
                description: "Menghapus dokumen biaya tambahan pembelian {$number}.",
                subject: null,
                causer: $actor,
                businessId: (string) $businessId,
                outletId: (string) $outletId,
                properties: ['landed_cost_number' => $number],
            );
        });
    }

    public function approve(LandedCost $landedCost, User $actor): LandedCost
    {
        return DB::transaction(function () use ($landedCost, $actor): LandedCost {
            $locked = LandedCost::query()
                ->with(['outlet.business', 'receipts.goodsReceipt', 'allocations.inventoryItem'])
                ->where('id', $landedCost->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if (! in_array($locked->status, [LandedCostStatus::Draft, LandedCostStatus::PendingApproval], true)) {
                throw new \DomainException('Hanya dokumen berstatus Draf atau Pengajuan yang dapat disetujui.');
            }

            $this->sodService->assertCanApproveLandedCost($locked, $actor);

            // Pastikan seluruh GR masih berstatus Completed saat approval
            foreach ($locked->receipts as $pivot) {
                if (! $pivot->goodsReceipt || $pivot->goodsReceipt->status !== GoodsReceiptStatus::Completed) {
                    throw new \DomainException('Salah satu surat jalan (GR) terkait sudah tidak berstatus Selesai.');
                }
            }

            $locked->update([
                'status' => LandedCostStatus::Approved,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $this->applyLandedCost($locked, $locked->outlet, $actor);

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'landed_cost.approved',
                description: "Menyetujui biaya tambahan pembelian {$locked->landed_cost_number} (Kapitalisasi: Rp ".number_format($locked->total_capitalized_amount, 0, ',', '.').', Varians HPP: Rp '.number_format($locked->total_expensed_variance_amount, 0, ',', '.').').',
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
            );

            return $locked->fresh(['receipts.goodsReceipt', 'charges', 'allocations.inventoryItem', 'outlet', 'creator', 'approver']);
        });
    }

    public function reject(LandedCost $landedCost, User $actor, string $reason): LandedCost
    {
        return DB::transaction(function () use ($landedCost, $actor, $reason): LandedCost {
            $locked = LandedCost::query()->where('id', $landedCost->id)->lockForUpdate()->firstOrFail();
            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if ($locked->status !== LandedCostStatus::PendingApproval) {
                throw new \DomainException('Hanya dokumen berstatus Pengajuan yang dapat ditolak.');
            }

            $this->sodService->assertCanApproveLandedCost($locked, $actor);

            $locked->update([
                'status' => LandedCostStatus::Rejected,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => trim($reason),
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'landed_cost.rejected',
                description: "Menolak biaya tambahan pembelian {$locked->landed_cost_number}. Alasan: {$reason}",
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
                properties: ['reason' => $reason],
            );

            return $locked->fresh(['receipts.goodsReceipt', 'charges', 'allocations.inventoryItem', 'outlet', 'creator', 'rejector']);
        });
    }

    public function void(LandedCost $landedCost, User $actor, string $reason): LandedCost
    {
        return DB::transaction(function () use ($landedCost, $actor, $reason): LandedCost {
            $locked = LandedCost::query()
                ->with(['outlet.business', 'allocations.inventoryItem'])
                ->where('id', $landedCost->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if ($locked->status !== LandedCostStatus::Approved) {
                throw new \DomainException('Hanya dokumen biaya tambahan berstatus Selesai yang dapat dibatalkan (Void).');
            }

            $outlet = $locked->outlet;
            $business = $outlet->business;
            $this->stockFreezeService->assertNotFrozen($outlet);

            $itemIds = $locked->allocations->pluck('inventory_item_id')->unique()->values()->all();
            $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);

            foreach ($locked->allocations as $alloc) {
                if (! $alloc->inventoryItem) {
                    continue;
                }

                $balance = $lockedBalances->get($alloc->inventory_item_id);
                $capAmount = (float) $alloc->capitalized_amount;
                $expAmount = (float) $alloc->expensed_variance_amount;

                if ($capAmount > 0.0001 && $balance && (float) $balance->current_stock > 0.0001) {
                    $currentStock = (float) $balance->current_stock;
                    $currentAvg = (float) $balance->average_cost;
                    $newAvg = max(0.0, (($currentStock * $currentAvg) - $capAmount) / $currentStock);

                    $this->costingService->recordCostRevaluation(
                        business: $business,
                        outlet: $outlet,
                        item: $alloc->inventoryItem,
                        newAverageCost: $newAvg,
                        accountingImpact: InventoryAccountingImpact::Neutral,
                        reference: $locked,
                        description: "Void kapitalisasi biaya tambahan {$locked->landed_cost_number} - {$reason}",
                        user: $actor,
                        preloadedBalance: $balance,
                        movementType: InventoryMovementType::LandedCostVoid,
                    );
                }

                if ($expAmount > 0.0001) {
                    $this->costingService->recordNonPhysicalPnlMovement(
                        business: $business,
                        outlet: $outlet,
                        item: $alloc->inventoryItem,
                        amount: $expAmount,
                        movementType: InventoryMovementType::LandedCostVariance,
                        referenceQty: (float) $alloc->qty_expensed,
                        unitCost: (float) $alloc->unit_landed_cost,
                        reference: $locked,
                        description: "Void varians HPP biaya tambahan {$locked->landed_cost_number} - {$reason}",
                        user: $actor,
                        isReversal: true,
                        preloadedBalance: $balance,
                    );
                }
            }

            $locked->update([
                'status' => LandedCostStatus::Voided,
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'void_reason' => trim($reason),
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::INVENTORY->value,
                action: 'landed_cost.voided',
                description: "Membatalkan (Void) biaya tambahan pembelian {$locked->landed_cost_number}. Alasan: {$reason}",
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
                properties: ['reason' => $reason],
            );

            return $locked->fresh(['receipts.goodsReceipt', 'charges', 'allocations.inventoryItem', 'outlet', 'creator', 'voider']);
        });
    }

    /**
     * Terapkan pemisahan Kapitalisasi (Neutral) vs Varians HPP (OperatingPnl) pada saldo ter-lock.
     */
    private function applyLandedCost(LandedCost $landedCost, Outlet $outlet, User $actor): void
    {
        $this->stockFreezeService->assertNotFrozen($outlet);
        $landedCost->loadMissing('allocations.inventoryItem');

        $itemIds = $landedCost->allocations->pluck('inventory_item_id')->unique()->values()->all();
        $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $itemIds);
        $business = $outlet->business;

        $remainingPool = [];
        $totalCap = 0.0;
        $totalExp = 0.0;

        foreach ($landedCost->allocations as $alloc) {
            if (! $alloc->inventoryItem) {
                continue;
            }

            $invId = (string) $alloc->inventory_item_id;
            $balance = $lockedBalances->get($invId);
            $currentStock = max(0.0, (float) ($balance?->current_stock ?? 0.0));
            $oldAvg = (float) ($balance?->average_cost ?? 0.0);

            if (! array_key_exists($invId, $remainingPool)) {
                $remainingPool[$invId] = $currentStock;
            }

            $receivedQty = (float) $alloc->received_inventory_qty;
            $allocatedAmount = (float) $alloc->allocated_amount;
            $qtyCap = min($receivedQty, $remainingPool[$invId]);
            $remainingPool[$invId] = max(0.0, $remainingPool[$invId] - $qtyCap);
            $qtyExp = max(0.0, $receivedQty - $qtyCap);

            $capAmount = $receivedQty > 0 ? round($allocatedAmount * ($qtyCap / $receivedQty), 4) : 0.0;
            $expAmount = round($allocatedAmount - $capAmount, 4);
            $newAvg = $oldAvg;

            if ($capAmount > 0.0001 && $balance && $currentStock > 0.0001) {
                $newAvg = (($currentStock * $oldAvg) + $capAmount) / $currentStock;
                $this->costingService->recordCostRevaluation(
                    business: $business,
                    outlet: $outlet,
                    item: $alloc->inventoryItem,
                    newAverageCost: $newAvg,
                    accountingImpact: InventoryAccountingImpact::Neutral,
                    reference: $landedCost,
                    description: "Kapitalisasi biaya tambahan {$landedCost->landed_cost_number} ({$alloc->inventoryItem->name})",
                    user: $actor,
                    preloadedBalance: $balance,
                    movementType: InventoryMovementType::LandedCostCapitalization,
                );
            }

            if ($expAmount > 0.0001) {
                $this->costingService->recordNonPhysicalPnlMovement(
                    business: $business,
                    outlet: $outlet,
                    item: $alloc->inventoryItem,
                    amount: $expAmount,
                    movementType: InventoryMovementType::LandedCostVariance,
                    referenceQty: $qtyExp,
                    unitCost: (float) $alloc->unit_landed_cost,
                    reference: $landedCost,
                    description: "Varians HPP biaya tambahan {$landedCost->landed_cost_number} (stok sudah terjual/keluar)",
                    user: $actor,
                    isReversal: false,
                    preloadedBalance: $balance,
                );
            }

            $alloc->update([
                'qty_on_hand_snapshot' => $currentStock,
                'qty_capitalized' => round($qtyCap, 4),
                'qty_expensed' => round($qtyExp, 4),
                'capitalized_amount' => $capAmount,
                'expensed_variance_amount' => $expAmount,
                'old_average_cost' => $oldAvg,
                'new_average_cost' => $newAvg,
            ]);

            $totalCap += $capAmount;
            $totalExp += $expAmount;
        }

        $landedCost->update([
            'total_capitalized_amount' => round($totalCap, 4),
            'total_expensed_variance_amount' => round($totalExp, 4),
        ]);
    }

    /**
     * @param  array<int, string>  $goodsReceiptIds
     * @return Collection<int, GoodsReceiptItem>
     */
    private function loadValidatedReceiptItems(string $businessId, string $outletId, array $goodsReceiptIds): Collection
    {
        $ids = array_values(array_unique(array_filter($goodsReceiptIds)));
        if (empty($ids)) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => 'Pilih minimal 1 dokumen penerimaan barang (GR).',
            ]);
        }

        $receipts = GoodsReceipt::query()
            ->where('business_id', $businessId)
            ->where('outlet_id', $outletId)
            ->where('status', GoodsReceiptStatus::Completed->value)
            ->whereIn('id', $ids)
            ->get(['id', 'receipt_number']);

        if ($receipts->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => 'Seluruh surat jalan (GR) harus berstatus Selesai dan berada di outlet yang sama.',
            ]);
        }

        $items = GoodsReceiptItem::query()
            ->whereIn('goods_receipt_id', $ids)
            ->where('received_inventory_qty', '>', 0)
            ->with([
                'goodsReceipt:id,receipt_number',
                'inventoryItem:id,name,uom_id',
                'inventoryItem.uom:id,name',
            ])
            ->get();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => 'Surat jalan yang dipilih tidak memiliki item stok yang diterima.',
            ]);
        }

        return $items;
    }

    /**
     * Alokasi biaya eksak menggunakan largest-remainder rounding (SUM === totalCharge hingga 4 desimal).
     *
     * @param  Collection<int, GoodsReceiptItem>  $grItems
     * @param  array<string, float>  $manualAllocations
     * @return array<string, float>
     */
    private function allocateAmounts(
        Collection $grItems,
        float $totalCharge,
        LandedCostAllocationMethod $method,
        array $manualAllocations,
    ): array {
        if ($method === LandedCostAllocationMethod::Manual) {
            $result = [];
            $sum = 0.0;
            foreach ($grItems as $item) {
                $val = round(max(0.0, (float) ($manualAllocations[$item->id] ?? 0.0)), 4);
                $result[$item->id] = $val;
                $sum += $val;
            }

            if (abs($sum - $totalCharge) > 0.01) {
                throw ValidationException::withMessages([
                    'manual_allocations' => 'Total alokasi manual ('.number_format($sum, 2, ',', '.').') harus sama dengan total biaya tambahan ('.number_format($totalCharge, 2, ',', '.').').',
                ]);
            }

            return $result;
        }

        $weights = [];
        $totalWeight = 0.0;
        foreach ($grItems as $item) {
            $w = $method === LandedCostAllocationMethod::ByQty
                ? max(0.0, (float) $item->received_inventory_qty)
                : max(0.0, (float) $item->total_cost);
            $weights[$item->id] = $w;
            $totalWeight += $w;
        }

        if ($totalWeight <= 0) {
            // Fallback ke proporsi qty jika nilai seluruh item Rp 0
            $totalWeight = 0.0;
            foreach ($grItems as $item) {
                $w = max(0.0, (float) $item->received_inventory_qty);
                $weights[$item->id] = $w;
                $totalWeight += $w;
            }
        }

        $scale = 10000;
        $targetInt = (int) round($totalCharge * $scale);
        $floors = [];
        $remainders = [];
        $assignedSum = 0;

        foreach ($weights as $id => $w) {
            $raw = $totalWeight > 0 ? ($targetInt * ($w / $totalWeight)) : 0.0;
            $floor = (int) floor($raw);
            $floors[$id] = $floor;
            $remainders[$id] = $raw - $floor;
            $assignedSum += $floor;
        }

        $diff = $targetInt - $assignedSum;
        if ($diff > 0) {
            arsort($remainders);
            foreach (array_keys($remainders) as $id) {
                if ($diff <= 0) {
                    break;
                }
                $floors[$id]++;
                $diff--;
            }
        }

        $result = [];
        foreach ($floors as $id => $intVal) {
            $result[$id] = $intVal / $scale;
        }

        return $result;
    }

    /**
     * @return array<string, float>
     */
    private function normalizeManualAllocations(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $key => $val) {
            if (is_array($val) && isset($val['goods_receipt_item_id'])) {
                $result[(string) $val['goods_receipt_item_id']] = (float) ($val['amount'] ?? 0);
            } else {
                $result[(string) $key] = (float) $val;
            }
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $receiptIds
     * @param  array<int, array<string, mixed>>  $charges
     * @param  array<int, array<string, mixed>>  $allocations
     */
    private function syncChildren(LandedCost $landedCost, array $receiptIds, array $charges, array $allocations): void
    {
        $landedCost->receipts()->delete();
        $landedCost->charges()->delete();
        $landedCost->allocations()->delete();

        $landedCost->receipts()->createMany(
            array_map(fn (string $grId) => ['goods_receipt_id' => $grId], $receiptIds)
        );

        $landedCost->charges()->createMany(
            array_map(fn (array $c) => [
                'charge_type' => $c['charge_type'],
                'description' => trim((string) $c['description']),
                'amount' => round(max(0.0, (float) $c['amount']), 4),
            ], $charges)
        );

        $landedCost->allocations()->createMany(
            array_map(fn (array $a) => [
                'goods_receipt_id' => $a['goods_receipt_id'],
                'goods_receipt_item_id' => $a['goods_receipt_item_id'],
                'inventory_item_id' => $a['inventory_item_id'],
                'received_inventory_qty' => $a['received_inventory_qty'],
                'original_item_total_cost' => $a['original_item_total_cost'],
                'allocated_amount' => $a['allocated_amount'],
                'unit_landed_cost' => $a['unit_landed_cost'],
                'qty_on_hand_snapshot' => $a['qty_on_hand_snapshot'],
                'qty_capitalized' => $a['qty_capitalized'],
                'qty_expensed' => $a['qty_expensed'],
                'capitalized_amount' => $a['capitalized_amount'],
                'expensed_variance_amount' => $a['expensed_variance_amount'],
                'old_average_cost' => $a['old_average_cost'],
                'new_average_cost' => $a['new_average_cost'],
            ], $allocations)
        );
    }

    private function assertOutletAccess(User $actor, string $outletId): void
    {
        if (! $actor->is_root_user && ! SelectedOutlet::make($actor)->findAccessibleOutlet($outletId)) {
            abort(403, 'Kamu tidak memiliki akses ke outlet ini.');
        }
    }
}
