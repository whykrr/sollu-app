<?php

namespace App\Services\App\Inventory;

use App\Enums\InventoryMovementType;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversion;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Master\ActivityLogService;
use Illuminate\Support\Facades\DB;

class StockConversionService
{
    public function __construct(
        protected ActivityLogService $activityLogService,
        protected StockFreezeService $stockFreezeService,
        protected InventoryCostingService $costingService,
        protected InventorySodService $inventorySodService,
        protected StockConversionTemplateService $templateService
    ) {}

    /**
     * Create a new stock conversion (draft, pending approval, waiting receipt, or completed).
     */
    public function create(array $data, User $user): StockConversion
    {
        return DB::transaction(function () use ($data, $user) {
            /** @var Business $business */
            $business = $user->business;

            [$fromOutlet, $toOutlet] = $this->resolveAndValidateOutlets(
                business: $business,
                fromOutletId: $data['from_outlet_id'],
                toOutletId: $data['to_outlet_id'] ?? $data['from_outlet_id'],
            );

            $this->assertValidLineItems($business, $fromOutlet, $toOutlet, $data['items']);

            $conversionMode = $business->getStockConversionMode();
            $saveAsDraft = (bool) ($data['is_draft'] ?? false);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->inventorySodService->canBypass($business, $user)
                && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_conversion');

            $initialStatus = match (true) {
                $saveAsDraft => StockConversionStatus::Draft,
                $requiresSupervision => StockConversionStatus::PendingApproval,
                $conversionMode === StockConversionMode::WITH_RECEIPT => StockConversionStatus::WaitingReceipt,
                default => StockConversionStatus::Completed,
            };

            if ($initialStatus === StockConversionStatus::Completed) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                if ($toOutlet->id !== $fromOutlet->id) {
                    $this->stockFreezeService->assertNotFrozen($toOutlet);
                }
            } elseif ($initialStatus === StockConversionStatus::WaitingReceipt) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
            }

            $conversion = StockConversion::create([
                'business_id' => $business->id,
                'from_outlet_id' => $fromOutlet->id,
                'to_outlet_id' => $toOutlet->id,
                'conversion_number' => $this->generateConversionNumber($business->id),
                'conversion_mode' => $conversionMode,
                'status' => $initialStatus,
                'requires_approval' => $requiresSupervision,
                'notes' => filled($data['notes'] ?? null) ? $data['notes'] : null,
                'created_by' => $user->id,
                'approved_by' => in_array($initialStatus, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt], true) ? $user->id : null,
                'approved_at' => in_array($initialStatus, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt], true) ? now() : null,
                'received_by' => $initialStatus === StockConversionStatus::Completed ? $user->id : null,
                'received_at' => $initialStatus === StockConversionStatus::Completed ? now() : null,
            ]);

            $this->syncItems($conversion, $data['items'], $user);

            if ($initialStatus === StockConversionStatus::Completed) {
                $this->applyDirectConversion($conversion, $user);
                $this->activityLogService->log($conversion, 'created_and_completed', $user, [
                    'message' => 'Konversi stok dibuat dan langsung selesai',
                ]);
            } elseif ($initialStatus === StockConversionStatus::WaitingReceipt) {
                $this->applySourceDeduction($conversion, $user);
                $this->activityLogService->log($conversion, 'created_and_applied', $user, [
                    'message' => 'Konversi stok diterapkan dan menunggu konfirmasi penerimaan',
                ]);
            } elseif ($initialStatus === StockConversionStatus::PendingApproval) {
                $this->activityLogService->log($conversion, 'submitted', $user, [
                    'message' => 'Konversi stok diajukan untuk persetujuan supervisi',
                ]);
            } else {
                $this->activityLogService->log($conversion, 'created', $user, [
                    'message' => 'Draf konversi stok dibuat',
                ]);
            }

            return $conversion->fresh(['fromOutlet', 'toOutlet', 'items']);
        });
    }

    /**
     * Update a draft stock conversion, optionally submitting or applying it immediately.
     */
    public function update(StockConversion $conversion, array $data, User $user): StockConversion
    {
        if ($conversion->status !== StockConversionStatus::Draft) {
            throw new \DomainException('Hanya konversi stok berstatus Draf yang dapat diubah.');
        }

        return DB::transaction(function () use ($conversion, $data, $user) {
            /** @var Business $business */
            $business = $conversion->business ?? $user->business;

            [$fromOutlet, $toOutlet] = $this->resolveAndValidateOutlets(
                business: $business,
                fromOutletId: $data['from_outlet_id'] ?? $conversion->from_outlet_id,
                toOutletId: $data['to_outlet_id'] ?? $data['from_outlet_id'] ?? $conversion->to_outlet_id,
            );

            $this->assertValidLineItems($business, $fromOutlet, $toOutlet, $data['items']);

            $conversionMode = $business->getStockConversionMode();
            $saveAsDraft = (bool) ($data['is_draft'] ?? true);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->inventorySodService->canBypass($business, $user)
                && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_conversion');

            $nextStatus = match (true) {
                $saveAsDraft => StockConversionStatus::Draft,
                $requiresSupervision => StockConversionStatus::PendingApproval,
                $conversionMode === StockConversionMode::WITH_RECEIPT => StockConversionStatus::WaitingReceipt,
                default => StockConversionStatus::Completed,
            };

            if ($nextStatus === StockConversionStatus::Completed) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                if ($toOutlet->id !== $fromOutlet->id) {
                    $this->stockFreezeService->assertNotFrozen($toOutlet);
                }
            } elseif ($nextStatus === StockConversionStatus::WaitingReceipt) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
            }

            $conversion->update([
                'from_outlet_id' => $fromOutlet->id,
                'to_outlet_id' => $toOutlet->id,
                'conversion_mode' => $conversionMode,
                'status' => $nextStatus,
                'requires_approval' => $requiresSupervision,
                'notes' => filled($data['notes'] ?? null) ? $data['notes'] : null,
                'approved_by' => in_array($nextStatus, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt], true) ? $user->id : null,
                'approved_at' => in_array($nextStatus, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt], true) ? now() : null,
                'received_by' => $nextStatus === StockConversionStatus::Completed ? $user->id : null,
                'received_at' => $nextStatus === StockConversionStatus::Completed ? now() : null,
            ]);

            $this->syncItems($conversion, $data['items'], $user, replace: true);

            if ($nextStatus === StockConversionStatus::Completed) {
                $this->applyDirectConversion($conversion, $user);
                $this->activityLogService->log($conversion, 'updated_and_completed', $user);
            } elseif ($nextStatus === StockConversionStatus::WaitingReceipt) {
                $this->applySourceDeduction($conversion, $user);
                $this->activityLogService->log($conversion, 'updated_and_applied', $user);
            } elseif ($nextStatus === StockConversionStatus::PendingApproval) {
                $this->activityLogService->log($conversion, 'submitted', $user);
            } else {
                $this->activityLogService->log($conversion, 'updated', $user);
            }

            return $conversion->fresh(['fromOutlet', 'toOutlet', 'items']);
        });
    }

    /**
     * Permanently delete a draft stock conversion.
     */
    public function delete(StockConversion $conversion, User $user): void
    {
        if ($conversion->status !== StockConversionStatus::Draft) {
            throw new \DomainException('Hanya konversi stok berstatus Draf yang dapat dihapus.');
        }

        DB::transaction(function () use ($conversion, $user) {
            $this->activityLogService->log($conversion, 'deleted', $user);
            $conversion->items()->delete();
            $conversion->delete();
        });
    }

    /**
     * Approve a pending-approval stock conversion.
     * - Opsi 1 (DIRECT): immediately deducts source & adds target -> Completed.
     * - Opsi 2 (WITH_RECEIPT): immediately deducts source -> WaitingReceipt.
     */
    public function approve(StockConversion $conversion, User $approver): StockConversion
    {
        if ($conversion->status !== StockConversionStatus::PendingApproval) {
            throw new \DomainException('Hanya konversi stok berstatus Pengajuan yang dapat disetujui.');
        }

        $this->inventorySodService->assertCanApproveConversion($conversion, $approver);

        return DB::transaction(function () use ($conversion, $approver) {
            $conversion->load(['fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem']);

            $this->stockFreezeService->assertNotFrozen($conversion->fromOutlet);

            if ($conversion->conversion_mode === StockConversionMode::DIRECT) {
                if ($conversion->toOutlet->id !== $conversion->fromOutlet->id) {
                    $this->stockFreezeService->assertNotFrozen($conversion->toOutlet);
                }

                $this->applyDirectConversion($conversion, $approver);

                $conversion->update([
                    'status' => StockConversionStatus::Completed,
                    'requires_approval' => true,
                    'approved_by' => $approver->id,
                    'approved_at' => now(),
                    'received_by' => $approver->id,
                    'received_at' => now(),
                ]);

                $this->activityLogService->log($conversion, 'approved_and_completed', $approver, [
                    'message' => 'Konversi stok disetujui dan langsung selesai',
                ]);

                return $conversion->fresh();
            }

            // Opsi 2 (WITH_RECEIPT): Potong stok sumber saat Approval -> WaitingReceipt
            $this->applySourceDeduction($conversion, $approver);

            $conversion->update([
                'status' => StockConversionStatus::WaitingReceipt,
                'requires_approval' => true,
                'approved_by' => $approver->id,
                'approved_at' => now(),
            ]);

            $this->activityLogService->log($conversion, 'approved', $approver, [
                'message' => 'Konversi stok disetujui, stok sumber dipotong dan menunggu penerimaan',
            ]);

            return $conversion->fresh();
        });
    }

    /**
     * Reject a pending-approval stock conversion.
     */
    public function reject(StockConversion $conversion, string $notes, User $rejecter): StockConversion
    {
        if ($conversion->status !== StockConversionStatus::PendingApproval) {
            throw new \DomainException('Hanya konversi stok berstatus Pengajuan yang dapat ditolak.');
        }

        return DB::transaction(function () use ($conversion, $notes, $rejecter) {
            $conversion->update([
                'status' => StockConversionStatus::Rejected,
                'requires_approval' => true,
                'notes' => $notes,
                'approved_by' => $rejecter->id,
                'approved_at' => now(),
            ]);

            $this->activityLogService->log($conversion, 'rejected', $rejecter, [
                'message' => 'Konversi stok ditolak',
                'notes' => $notes,
            ]);

            return $conversion->fresh();
        });
    }

    /**
     * Confirm physical receipt for Opsi 2 (WaitingReceipt -> Completed).
     */
    public function receive(StockConversion $conversion, array $receivedData, User $receiver): StockConversion
    {
        if ($conversion->status !== StockConversionStatus::WaitingReceipt) {
            throw new \DomainException('Hanya konversi stok berstatus Menunggu Penerimaan yang dapat dikonfirmasi.');
        }

        $this->inventorySodService->assertCanReceiveConversion($conversion, $receiver);

        return DB::transaction(function () use ($conversion, $receivedData, $receiver) {
            $conversion->load(['business', 'fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem']);

            $business = $conversion->business ?? $conversion->toOutlet?->business ?? $receiver->business;
            $fromOutlet = $conversion->fromOutlet;
            $toOutlet = $conversion->toOutlet;

            $this->stockFreezeService->assertNotFrozen($fromOutlet);
            if ($toOutlet->id !== $fromOutlet->id) {
                $this->stockFreezeService->assertNotFrozen($toOutlet);
            }

            $itemsMap = collect($receivedData['items'] ?? [])->keyBy('id');

            foreach ($conversion->items as $item) {
                $input = $itemsMap->get($item->id);
                $targetQty = (float) $item->target_qty;
                $qtyReceived = $input !== null ? (float) $input['qty_received'] : $targetQty;
                $qtyReceived = max(0, min($qtyReceived, $targetQty));
                $qtyDifference = max(0, $targetQty - $qtyReceived);
                $diffReason = ($qtyDifference > 0 && $input) ? ($input['difference_reason'] ?? null) : null;

                $targetStockBefore = (float) (InventoryBalance::query()
                    ->where('outlet_id', $toOutlet->id)
                    ->where('inventory_item_id', $item->target_inventory_item_id)
                    ->value('current_stock') ?? 0);

                $targetUnitCost = (float) ($item->target_unit_cost ?? 0);

                if ($qtyReceived > 0) {
                    $movement = $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $toOutlet,
                        item: $item->targetInventoryItem,
                        qty: $qtyReceived,
                        unitCost: $targetUnitCost,
                        movementType: InventoryMovementType::ConversionIn,
                        reference: $conversion,
                        description: $this->buildIncomingDescription($conversion, $item->sourceInventoryItem?->name),
                        user: $receiver
                    );
                    $targetStockAfter = (float) $movement->stock_after;
                } else {
                    $targetStockAfter = $targetStockBefore;
                }

                $item->update([
                    'qty_received' => $qtyReceived,
                    'qty_difference' => $qtyDifference,
                    'difference_reason' => $diffReason,
                    'target_stock_before' => $targetStockBefore,
                    'target_stock_after' => $targetStockAfter,
                ]);
            }

            $conversion->update([
                'status' => StockConversionStatus::Completed,
                'received_by' => $receiver->id,
                'received_at' => now(),
            ]);

            $this->activityLogService->log($conversion, 'received', $receiver, [
                'message' => 'Barang hasil konversi stok telah diterima',
            ]);

            return $conversion->fresh(['fromOutlet', 'toOutlet', 'items']);
        });
    }

    /**
     * Void a pending, waiting-receipt, or completed stock conversion with symmetric reversal.
     */
    public function void(StockConversion $conversion, User $user, ?string $reason = null): StockConversion
    {
        if (in_array($conversion->status, [StockConversionStatus::Draft, StockConversionStatus::Rejected, StockConversionStatus::Voided], true)) {
            throw new \DomainException('Konversi stok dengan status ini tidak dapat dibatalkan.');
        }

        return DB::transaction(function () use ($conversion, $user, $reason) {
            $conversion->load([
                'business',
                'fromOutlet',
                'toOutlet',
                'items.sourceInventoryItem.uom',
                'items.targetInventoryItem.uom',
            ]);

            $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $user->business;
            $fromOutlet = $conversion->fromOutlet;
            $toOutlet = $conversion->toOutlet;
            $reasonSuffix = $reason ? ' - Alasan: '.$reason : '';

            // WaitingReceipt: source already deducted, target not yet received -> return source stock
            if ($conversion->status === StockConversionStatus::WaitingReceipt) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);

                foreach ($conversion->items as $item) {
                    $sourceQty = (float) $item->source_qty;
                    if ($sourceQty > 0) {
                        $sourceUnitCost = (float) ($item->source_unit_cost ?? 0);
                        $this->costingService->recordIncomingStock(
                            business: $business,
                            outlet: $fromOutlet,
                            item: $item->sourceInventoryItem,
                            qty: $sourceQty,
                            unitCost: $sourceUnitCost,
                            movementType: InventoryMovementType::ConversionIn,
                            reference: $conversion,
                            description: 'Void Konversi Stok '.$conversion->conversion_number.$reasonSuffix,
                            user: $user
                        );
                    }
                }
            }

            // Completed: check anti-negative stock on target outlet, then symmetric reversal
            if ($conversion->status === StockConversionStatus::Completed) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                if ($toOutlet->id !== $fromOutlet->id) {
                    $this->stockFreezeService->assertNotFrozen($toOutlet);
                }

                if (! $toOutlet->isNegativeStockAllowed()) {
                    foreach ($conversion->items as $item) {
                        $qtyReceived = (float) $item->qty_received;
                        if ($qtyReceived > 0) {
                            $currentStock = (float) (InventoryBalance::query()
                                ->where('outlet_id', $toOutlet->id)
                                ->where('inventory_item_id', $item->target_inventory_item_id)
                                ->value('current_stock') ?? 0);

                            if ($currentStock < $qtyReceived - 0.0001) {
                                $name = $item->targetInventoryItem?->name ?? 'Barang';
                                $unitName = $item->targetInventoryItem?->uom?->name ?? 'unit';
                                throw new \DomainException("Konversi stok tidak dapat dibatalkan karena stok fisik {$name} di {$toOutlet->name} saat ini tersisa {$currentStock} {$unitName}, kurang dari kuantitas pembatalan {$qtyReceived} {$unitName} (sebagian barang telah terjual).");
                            }
                        }
                    }
                }

                foreach ($conversion->items as $item) {
                    $qtyReceived = (float) $item->qty_received;
                    $sourceQty = (float) $item->source_qty;

                    if ($qtyReceived > 0) {
                        $this->costingService->recordOutgoingStock(
                            business: $business,
                            outlet: $toOutlet,
                            item: $item->targetInventoryItem,
                            qty: $qtyReceived,
                            movementType: InventoryMovementType::ConversionOut,
                            reference: $conversion,
                            description: 'Void Konversi Masuk '.$conversion->conversion_number.$reasonSuffix,
                            user: $user
                        );
                    }

                    if ($sourceQty > 0) {
                        $sourceUnitCost = (float) ($item->source_unit_cost ?? 0);
                        $this->costingService->recordIncomingStock(
                            business: $business,
                            outlet: $fromOutlet,
                            item: $item->sourceInventoryItem,
                            qty: $sourceQty,
                            unitCost: $sourceUnitCost,
                            movementType: InventoryMovementType::ConversionIn,
                            reference: $conversion,
                            description: 'Void Konversi Keluar '.$conversion->conversion_number.$reasonSuffix,
                            user: $user
                        );
                    }
                }
            }

            $conversion->update([
                'status' => StockConversionStatus::Voided,
                'voided_at' => now(),
                'voided_by' => $user->id,
                'void_reason' => $reason,
            ]);

            $this->activityLogService->log($conversion, 'voided', $user, [
                'message' => 'Konversi stok dibatalkan (void)',
                'void_reason' => $reason,
            ]);

            return $conversion->fresh();
        });
    }

    /**
     * Execute Opsi 1 (DIRECT): deduct source SKU & add target SKU atomically with pure PSAK 14 cost conservation.
     */
    protected function applyDirectConversion(StockConversion $conversion, User $actor): void
    {
        $conversion->load(['business', 'fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem']);
        $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $actor->business;
        $fromOutlet = $conversion->fromOutlet;
        $toOutlet = $conversion->toOutlet;

        foreach ($conversion->items as $item) {
            $sourceQty = (float) $item->source_qty;
            $targetQty = (float) $item->target_qty;

            $this->assertSourceStockSufficient($fromOutlet, $item->sourceInventoryItem, $sourceQty);

            $outResult = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $fromOutlet,
                item: $item->sourceInventoryItem,
                qty: $sourceQty,
                movementType: InventoryMovementType::ConversionOut,
                reference: $conversion,
                description: $this->buildOutgoingDescription($conversion, $item->targetInventoryItem?->name),
                user: $actor
            );

            $sourceUnitCost = (float) $outResult['unit_cogs'];
            $totalSourceCost = (float) $outResult['total_cogs'];
            $targetUnitCost = $targetQty > 0 ? ($totalSourceCost / $targetQty) : 0.0;

            $inMovement = $this->costingService->recordIncomingStock(
                business: $business,
                outlet: $toOutlet,
                item: $item->targetInventoryItem,
                qty: $targetQty,
                unitCost: $targetUnitCost,
                movementType: InventoryMovementType::ConversionIn,
                reference: $conversion,
                description: $this->buildIncomingDescription($conversion, $item->sourceInventoryItem?->name),
                user: $actor
            );

            $item->update([
                'qty_received' => $targetQty,
                'qty_difference' => 0,
                'source_unit_cost' => $sourceUnitCost,
                'total_source_cost' => $totalSourceCost,
                'target_unit_cost' => $targetUnitCost,
                'source_stock_before' => (float) $outResult['movement']->stock_before,
                'source_stock_after' => (float) $outResult['movement']->stock_after,
                'target_stock_before' => (float) $inMovement->stock_before,
                'target_stock_after' => (float) $inMovement->stock_after,
            ]);
        }
    }

    /**
     * Execute Opsi 2 (WITH_RECEIPT) step 1: deduct source SKU & snapshot target_unit_cost.
     */
    protected function applySourceDeduction(StockConversion $conversion, User $actor): void
    {
        $conversion->load(['business', 'fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem']);
        $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $actor->business;
        $fromOutlet = $conversion->fromOutlet;

        foreach ($conversion->items as $item) {
            $sourceQty = (float) $item->source_qty;
            $targetQty = (float) $item->target_qty;

            $this->assertSourceStockSufficient($fromOutlet, $item->sourceInventoryItem, $sourceQty);

            $outResult = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $fromOutlet,
                item: $item->sourceInventoryItem,
                qty: $sourceQty,
                movementType: InventoryMovementType::ConversionOut,
                reference: $conversion,
                description: $this->buildOutgoingDescription($conversion, $item->targetInventoryItem?->name),
                user: $actor
            );

            $sourceUnitCost = (float) $outResult['unit_cogs'];
            $totalSourceCost = (float) $outResult['total_cogs'];
            $targetUnitCost = $targetQty > 0 ? ($totalSourceCost / $targetQty) : 0.0;

            $item->update([
                'qty_received' => 0,
                'qty_difference' => 0,
                'source_unit_cost' => $sourceUnitCost,
                'total_source_cost' => $totalSourceCost,
                'target_unit_cost' => $targetUnitCost,
                'source_stock_before' => (float) $outResult['movement']->stock_before,
                'source_stock_after' => (float) $outResult['movement']->stock_after,
            ]);
        }
    }

    protected function syncItems(StockConversion $conversion, array $items, User $user, bool $replace = false): void
    {
        if ($replace) {
            $conversion->items()->delete();
        }

        foreach ($items as $itemData) {
            $templateId = $itemData['template_id'] ?? null;

            if (! $templateId && ! empty($itemData['save_as_template'])) {
                $template = $this->templateService->findOrCreateFromLineItem(
                    businessId: $conversion->business_id,
                    sourceId: $itemData['source_inventory_item_id'],
                    targetId: $itemData['target_inventory_item_id'],
                    sourceQty: (float) $itemData['source_qty'],
                    targetQty: (float) $itemData['target_qty'],
                    user: $user
                );
                $templateId = $template?->id;
            }

            $conversion->items()->create([
                'template_id' => $templateId,
                'source_inventory_item_id' => $itemData['source_inventory_item_id'],
                'target_inventory_item_id' => $itemData['target_inventory_item_id'],
                'source_qty' => (float) $itemData['source_qty'],
                'target_qty' => (float) $itemData['target_qty'],
                'qty_received' => 0,
                'qty_difference' => 0,
                'notes' => filled($itemData['notes'] ?? null) ? $itemData['notes'] : null,
            ]);
        }
    }

    /**
     * @return array{0: Outlet, 1: Outlet}
     */
    protected function resolveAndValidateOutlets(Business $business, string $fromOutletId, string $toOutletId): array
    {
        $fromOutlet = Outlet::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->findOrFail($fromOutletId);

        $toOutlet = $toOutletId === $fromOutletId
            ? $fromOutlet
            : Outlet::query()
                ->where('business_id', $business->id)
                ->where('is_active', true)
                ->findOrFail($toOutletId);

        if ($fromOutlet->id !== $toOutlet->id && ! $business->isCrossOutletConversionEnabled()) {
            throw new \DomainException('Konversi stok lintas outlet belum diaktifkan. Aktifkan terlebih dahulu di Pengaturan Inventori.');
        }

        return [$fromOutlet, $toOutlet];
    }

    /**
     * Validate line items: anti-same-SKU, business ownership, and strict destination outlet catalog filter.
     */
    protected function assertValidLineItems(Business $business, Outlet $fromOutlet, Outlet $toOutlet, array $items): void
    {
        if (empty($items)) {
            throw new \InvalidArgumentException('Minimal harus ada 1 baris item konversi.');
        }

        $allItemIds = collect($items)
            ->flatMap(fn (array $row) => [$row['source_inventory_item_id'], $row['target_inventory_item_id']])
            ->unique()
            ->values();

        $inventoryItems = InventoryItem::query()
            ->where('business_id', $business->id)
            ->whereIn('id', $allItemIds)
            ->with('productItem:id,product_id,item_type,track_inventory')
            ->get()
            ->keyBy('id');

        $enabledTargetProductIds = DB::table('outlet_product')
            ->where('outlet_id', $toOutlet->id)
            ->where('is_enabled', true)
            ->pluck('product_id')
            ->flip();

        foreach ($items as $row) {
            $sourceId = $row['source_inventory_item_id'];
            $targetId = $row['target_inventory_item_id'];

            if ($sourceId === $targetId) {
                throw new \InvalidArgumentException('Barang sumber dan barang tujuan pada baris yang sama tidak boleh identik.');
            }

            if ((float) $row['source_qty'] <= 0 || (float) $row['target_qty'] <= 0) {
                throw new \InvalidArgumentException('Kuantitas sumber dan kuantitas hasil harus lebih besar dari 0.');
            }

            $sourceItem = $inventoryItems->get($sourceId);
            $targetItem = $inventoryItems->get($targetId);

            if (! $sourceItem || ! $targetItem) {
                throw new \InvalidArgumentException('Barang sumber atau barang tujuan tidak valid untuk bisnismu.');
            }

            // Strict destination catalog check: raw_material OR product enabled in toOutlet
            $targetProductItem = $targetItem->productItem;
            $isRawMaterial = $targetProductItem && $targetProductItem->item_type === 'raw_material';

            if (! $isRawMaterial) {
                $targetProductId = $targetProductItem?->product_id;
                if (! $targetProductId || ! $enabledTargetProductIds->has($targetProductId)) {
                    throw new \DomainException("Barang tujuan '{$targetItem->name}' belum diaktifkan pada katalog outlet {$toOutlet->name}.");
                }
            }
        }
    }

    protected function assertSourceStockSufficient(Outlet $fromOutlet, InventoryItem $sourceItem, float $qty): void
    {
        if ($fromOutlet->isNegativeStockAllowed()) {
            return;
        }

        $currentStock = (float) (InventoryBalance::query()
            ->where('outlet_id', $fromOutlet->id)
            ->where('inventory_item_id', $sourceItem->id)
            ->value('current_stock') ?? 0);

        if ($currentStock < $qty - 0.0001) {
            throw new \DomainException("Stok {$sourceItem->name} di {$fromOutlet->name} tidak mencukupi (tersedia: {$currentStock}, dibutuhkan: {$qty}).");
        }
    }

    protected function buildOutgoingDescription(StockConversion $conversion, ?string $targetName): string
    {
        $targetLabel = $targetName ? " → {$targetName}" : '';
        $outletSuffix = $conversion->isCrossOutletConversion()
            ? ' ke '.$conversion->toOutlet->name
            : '';

        return "Konversi Keluar{$outletSuffix}{$targetLabel} ({$conversion->conversion_number})";
    }

    protected function buildIncomingDescription(StockConversion $conversion, ?string $sourceName): string
    {
        $sourceLabel = $sourceName ? " dari {$sourceName}" : '';
        $outletSuffix = $conversion->isCrossOutletConversion()
            ? ' ('.$conversion->fromOutlet->name.')'
            : '';

        return "Konversi Masuk{$sourceLabel}{$outletSuffix} ({$conversion->conversion_number})";
    }

    protected function generateConversionNumber(string $businessId): string
    {
        $prefix = 'CNV-'.now()->format('Ymd').'-';
        $latest = StockConversion::query()
            ->where('business_id', $businessId)
            ->where('conversion_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->orderBy('conversion_number', 'desc')
            ->first();

        if ($latest) {
            $sequence = (int) str_replace($prefix, '', $latest->conversion_number);
            $nextSequence = str_pad((string) ($sequence + 1), 3, '0', STR_PAD_LEFT);
        } else {
            $nextSequence = '001';
        }

        return $prefix.$nextSequence;
    }
}
