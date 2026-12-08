<?php

namespace App\Services\App\Inventory;

use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockConversionItem;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Master\ActivityLogService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
    public function create(
        array $data,
        User $user,
        ?string $explicitId = null,
        ?Carbon $occurredAt = null,
    ): StockConversion {
        return DB::transaction(function () use ($data, $user, $explicitId, $occurredAt) {
            /** @var Business $business */
            $business = $this->resolveBusiness($user);

            [$fromOutlet, $toOutlet] = $this->resolveAndValidateOutlets(
                business: $business,
                fromOutletId: $data['from_outlet_id'],
                toOutletId: $data['to_outlet_id'] ?? $data['from_outlet_id'],
                user: $user,
            );

            $this->assertValidLineItems($business, $fromOutlet, $toOutlet, $data['items']);

            $conversionMode = $this->resolveEffectiveConversionMode($business, $fromOutlet, $toOutlet, $user);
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

            $timestamp = $occurredAt ?? now();

            $conversion = new StockConversion([
                'business_id' => $business->id,
                'from_outlet_id' => $fromOutlet->id,
                'to_outlet_id' => $toOutlet->id,
                'conversion_number' => $this->generateConversionNumber($business->id, $timestamp),
                'conversion_mode' => $conversionMode,
                'status' => $initialStatus,
                'requires_approval' => $requiresSupervision,
                'notes' => filled($data['notes'] ?? null) ? $data['notes'] : null,
                'created_by' => $user->id,
                'approved_by' => in_array($initialStatus, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt], true) ? $user->id : null,
                'approved_at' => in_array($initialStatus, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt], true) ? $timestamp : null,
                'received_by' => $initialStatus === StockConversionStatus::Completed ? $user->id : null,
                'received_at' => $initialStatus === StockConversionStatus::Completed ? $timestamp : null,
            ]);

            if ($explicitId !== null && Str::isUuid($explicitId)) {
                $conversion->id = $explicitId;
            }
            if ($occurredAt !== null) {
                $conversion->created_at = $occurredAt;
                $conversion->updated_at = $occurredAt;
            }
            $conversion->save();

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
            $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($user);

            $this->assertUserHasOutletAccess(
                $user,
                $business,
                'Anda tidak memiliki akses ke outlet asal untuk mengubah draf konversi stok ini.',
                (string) $conversion->from_outlet_id
            );

            [$fromOutlet, $toOutlet] = $this->resolveAndValidateOutlets(
                business: $business,
                fromOutletId: $data['from_outlet_id'] ?? $conversion->from_outlet_id,
                toOutletId: $data['to_outlet_id'] ?? $data['from_outlet_id'] ?? $conversion->to_outlet_id,
                user: $user,
            );

            $this->assertValidLineItems($business, $fromOutlet, $toOutlet, $data['items']);

            $conversionMode = $this->resolveEffectiveConversionMode($business, $fromOutlet, $toOutlet, $user);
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

        $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($user);
        $this->assertUserHasOutletAccess(
            $user,
            $business,
            'Anda tidak memiliki akses ke outlet asal untuk menghapus draf konversi stok ini.',
            (string) $conversion->from_outlet_id
        );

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

        $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($approver);
        $this->assertUserHasOutletAccess(
            $approver,
            $business,
            'Anda tidak memiliki akses ke outlet asal untuk menyetujui konversi stok ini.',
            (string) $conversion->from_outlet_id
        );

        $this->inventorySodService->assertCanApproveConversion($conversion, $approver);

        return DB::transaction(function () use ($conversion, $approver, $business) {
            $conversion->load(['fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem']);

            $this->stockFreezeService->assertNotFrozen($conversion->fromOutlet);

            $effectiveMode = $conversion->conversion_mode;
            if ($conversion->isCrossOutletConversion()
                && $effectiveMode === StockConversionMode::DIRECT
                && ! $this->userHasOutletAccess($approver, $business, (string) $conversion->to_outlet_id)) {
                $effectiveMode = StockConversionMode::WITH_RECEIPT;
            }

            if ($effectiveMode === StockConversionMode::DIRECT) {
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
                'conversion_mode' => StockConversionMode::WITH_RECEIPT,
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

        $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($rejecter);
        $this->assertUserHasOutletAccess(
            $rejecter,
            $business,
            'Anda tidak memiliki akses ke outlet asal untuk menolak pengajuan konversi stok ini.',
            (string) $conversion->from_outlet_id
        );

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

        $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($receiver);
        $this->assertUserHasOutletAccess(
            $receiver,
            $business,
            'Anda tidak memiliki akses ke outlet tujuan untuk mengonfirmasi penerimaan konversi stok ini.',
            (string) $conversion->to_outlet_id
        );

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
            $targetItemIds = $conversion->items->pluck('target_inventory_item_id')->unique()->values();
            $targetBalances = $this->preloadBalances($toOutlet, $targetItemIds);

            foreach ($conversion->items as $item) {
                $input = $itemsMap->get($item->id);
                $targetQty = (float) $item->target_qty;
                $qtyReceived = $input !== null ? (float) $input['qty_received'] : $targetQty;
                $qtyReceived = max(0, min($qtyReceived, $targetQty));
                $qtyDifference = max(0, $targetQty - $qtyReceived);
                $diffReason = ($qtyDifference > 0 && $input) ? ($input['difference_reason'] ?? null) : null;

                $preloadedTarget = $targetBalances->get($item->target_inventory_item_id);
                $targetStockBefore = (float) ($preloadedTarget?->current_stock ?? 0);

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
                        user: $receiver,
                        preloadedBalance: $preloadedTarget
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

        $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($user);
        if ($conversion->status === StockConversionStatus::Completed && $conversion->isCrossOutletConversion()) {
            $this->assertUserHasOutletAccess(
                $user,
                $business,
                'Pembatalan (void) konversi lintas outlet yang sudah selesai memerlukan akses ke outlet asal dan outlet tujuan.',
                (string) $conversion->from_outlet_id,
                (string) $conversion->to_outlet_id
            );
        } else {
            $this->assertUserHasOutletAccess(
                $user,
                $business,
                'Anda tidak memiliki akses ke outlet asal untuk membatalkan konversi stok ini.',
                (string) $conversion->from_outlet_id
            );
        }

        return DB::transaction(function () use ($conversion, $user, $reason) {
            $conversion->load([
                'business',
                'fromOutlet',
                'toOutlet',
                'items.sourceInventoryItem.uom:id,name,code',
                'items.sourceInventoryItem.productItem.uom:id,name,code',
                'items.targetInventoryItem.uom:id,name,code',
                'items.targetInventoryItem.productItem.uom:id,name,code',
            ]);

            $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $user->business;
            $fromOutlet = $conversion->fromOutlet;
            $toOutlet = $conversion->toOutlet;
            $reasonSuffix = $reason ? ' - Alasan: '.$reason : '';

            // WaitingReceipt: source already deducted, target not yet received -> return source stock
            if ($conversion->status === StockConversionStatus::WaitingReceipt) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                $sourceItemIds = $conversion->items->pluck('source_inventory_item_id')->unique()->values();
                $sourceBalances = $this->preloadBalances($fromOutlet, $sourceItemIds);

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
                            user: $user,
                            preloadedBalance: $sourceBalances->get($item->source_inventory_item_id)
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

                $sourceItemIds = $conversion->items->pluck('source_inventory_item_id')->unique()->values();
                $targetItemIds = $conversion->items->pluck('target_inventory_item_id')->unique()->values();

                if ($toOutlet->id === $fromOutlet->id) {
                    $allIds = $sourceItemIds->merge($targetItemIds)->unique()->values();
                    $sourceBalances = $this->preloadBalances($fromOutlet, $allIds);
                    $targetBalances = $sourceBalances;
                } else {
                    $sourceBalances = $this->preloadBalances($fromOutlet, $sourceItemIds);
                    $targetBalances = $this->preloadBalances($toOutlet, $targetItemIds);
                }

                if (! $toOutlet->isNegativeStockAllowed()) {
                    $cumulativeReversalQty = [];

                    foreach ($conversion->items as $item) {
                        $qtyReceived = (float) $item->qty_received;
                        if ($qtyReceived > 0) {
                            $targetId = $item->target_inventory_item_id;
                            $cumulativeReversalQty[$targetId] = ($cumulativeReversalQty[$targetId] ?? 0.0) + $qtyReceived;
                            $currentStock = (float) ($targetBalances->get($targetId)?->current_stock ?? 0);

                            if ($currentStock < $cumulativeReversalQty[$targetId] - 0.0001) {
                                $name = $item->targetInventoryItem?->name ?? 'Barang';
                                $unitName = $item->targetInventoryItem?->uom?->name ?? 'unit';
                                throw new \DomainException("Konversi stok tidak dapat dibatalkan karena stok fisik {$name} di {$toOutlet->name} saat ini tersisa {$currentStock} {$unitName}, kurang dari kuantitas pembatalan {$cumulativeReversalQty[$targetId]} {$unitName} (sebagian barang telah terjual).");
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
                            user: $user,
                            preloadedBalance: $targetBalances->get($item->target_inventory_item_id)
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
                            user: $user,
                            preloadedBalance: $sourceBalances->get($item->source_inventory_item_id)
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

        $sourceItemIds = $conversion->items->pluck('source_inventory_item_id')->unique()->values();
        $targetItemIds = $conversion->items->pluck('target_inventory_item_id')->unique()->values();

        if ($fromOutlet->id === $toOutlet->id) {
            $allIds = $sourceItemIds->merge($targetItemIds)->unique()->values();
            $sourceBalances = $this->preloadBalances($fromOutlet, $allIds);
            $targetBalances = $sourceBalances;
        } else {
            $sourceBalances = $this->preloadBalances($fromOutlet, $sourceItemIds);
            $targetBalances = $this->preloadBalances($toOutlet, $targetItemIds);
        }

        foreach ($conversion->items as $item) {
            $sourceQty = (float) $item->source_qty;
            $targetQty = (float) $item->target_qty;

            $preloadedSource = $sourceBalances->get($item->source_inventory_item_id);
            $this->assertSourceStockSufficientFromBalance($fromOutlet, $item->sourceInventoryItem, $sourceQty, $preloadedSource);

            $outResult = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $fromOutlet,
                item: $item->sourceInventoryItem,
                qty: $sourceQty,
                movementType: InventoryMovementType::ConversionOut,
                reference: $conversion,
                description: $this->buildOutgoingDescription($conversion, $item->targetInventoryItem?->name),
                user: $actor,
                preloadedBalance: $preloadedSource
            );

            $sourceUnitCost = (float) $outResult['unit_cogs'];
            $totalSourceCost = (float) $outResult['total_cogs'];
            $targetUnitCost = $targetQty > 0 ? ($totalSourceCost / $targetQty) : 0.0;

            $preloadedTarget = $targetBalances->get($item->target_inventory_item_id);
            $inMovement = $this->costingService->recordIncomingStock(
                business: $business,
                outlet: $toOutlet,
                item: $item->targetInventoryItem,
                qty: $targetQty,
                unitCost: $targetUnitCost,
                movementType: InventoryMovementType::ConversionIn,
                reference: $conversion,
                description: $this->buildIncomingDescription($conversion, $item->sourceInventoryItem?->name),
                user: $actor,
                preloadedBalance: $preloadedTarget
            );

            if ($preloadedTarget === null && $fromOutlet->id === $toOutlet->id && $sourceItemIds->contains($item->target_inventory_item_id)) {
                $createdBalance = InventoryBalance::query()
                    ->where('outlet_id', $toOutlet->id)
                    ->where('inventory_item_id', $item->target_inventory_item_id)
                    ->first();
                if ($createdBalance) {
                    $targetBalances->put($item->target_inventory_item_id, $createdBalance);
                }
            }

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
     * Execute Opsi 2 (WITH_RECEIPT) step 1: deduct source item & snapshot target_unit_cost.
     */
    protected function applySourceDeduction(StockConversion $conversion, User $actor): void
    {
        $conversion->load(['business', 'fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem']);
        $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $actor->business;
        $fromOutlet = $conversion->fromOutlet;

        $sourceItemIds = $conversion->items->pluck('source_inventory_item_id')->unique()->values();
        $sourceBalances = $this->preloadBalances($fromOutlet, $sourceItemIds);

        foreach ($conversion->items as $item) {
            $sourceQty = (float) $item->source_qty;
            $targetQty = (float) $item->target_qty;

            $preloadedSource = $sourceBalances->get($item->source_inventory_item_id);
            $this->assertSourceStockSufficientFromBalance($fromOutlet, $item->sourceInventoryItem, $sourceQty, $preloadedSource);

            $outResult = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $fromOutlet,
                item: $item->sourceInventoryItem,
                qty: $sourceQty,
                movementType: InventoryMovementType::ConversionOut,
                reference: $conversion,
                description: $this->buildOutgoingDescription($conversion, $item->targetInventoryItem?->name),
                user: $actor,
                preloadedBalance: $preloadedSource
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

        $rowsToInsert = [];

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

            $rowsToInsert[] = [
                'id' => (string) Str::uuid(),
                'stock_conversion_id' => $conversion->id,
                'template_id' => $templateId,
                'source_inventory_item_id' => $itemData['source_inventory_item_id'],
                'target_inventory_item_id' => $itemData['target_inventory_item_id'],
                'source_qty' => (float) $itemData['source_qty'],
                'target_qty' => (float) $itemData['target_qty'],
                'qty_received' => 0,
                'qty_difference' => 0,
                'notes' => filled($itemData['notes'] ?? null) ? $itemData['notes'] : null,
            ];
        }

        if ($rowsToInsert !== []) {
            StockConversionItem::insert($rowsToInsert);
        }
    }

    /**
     * Check whether the user is allowed to view a stock conversion document (root or involved outlet).
     */
    public function canUserView(StockConversion $conversion, User $user): bool
    {
        $business = $conversion->relationLoaded('business') && $conversion->business
            ? $conversion->business
            : $this->resolveBusiness($user);

        if (! $business || $conversion->business_id !== $business->id) {
            return false;
        }

        return $this->userHasOutletAccess($user, $business, (string) $conversion->from_outlet_id)
            || $this->userHasOutletAccess($user, $business, (string) $conversion->to_outlet_id);
    }

    /**
     * Resolve per-action capabilities for UI/API parity based on RBAC, outlet ownership, and SoD.
     *
     * @return array<string, bool>
     */
    public function resolveActionCapabilities(StockConversion $conversion, User $user): array
    {
        $business = $conversion->relationLoaded('business') && $conversion->business
            ? $conversion->business
            : $this->resolveBusiness($user);

        $status = $conversion->status instanceof StockConversionStatus
            ? $conversion->status
            : StockConversionStatus::tryFrom((string) $conversion->status);

        $hasFromAccess = $business !== null && $this->userHasOutletAccess($user, $business, (string) $conversion->from_outlet_id);
        $hasToAccess = $business !== null && $this->userHasOutletAccess($user, $business, (string) $conversion->to_outlet_id);
        $isCross = $conversion->isCrossOutletConversion();

        $canView = $user->can(PermissionEnum::INVENTORY_CONVERSION_VIEW->value) && ($hasFromAccess || $hasToAccess);

        $canEdit = $status === StockConversionStatus::Draft
            && $user->can(PermissionEnum::INVENTORY_CONVERSION_UPDATE->value)
            && $hasFromAccess;

        $canDelete = $status === StockConversionStatus::Draft
            && $user->can(PermissionEnum::INVENTORY_CONVERSION_DELETE->value)
            && $hasFromAccess;

        $sodSupervision = $business !== null && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_conversion');
        $canBypassSod = $business !== null && $this->inventorySodService->canBypass($business, $user);

        $hasApprovePerm = $sodSupervision
            ? $user->can(PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value)
            : ($user->can(PermissionEnum::INVENTORY_CONVERSION_UPDATE->value) || $user->can(PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value));

        $notSelfCreatorForApprove = ! $sodSupervision || $canBypassSod || $conversion->created_by !== $user->id;
        $canApprove = $status === StockConversionStatus::PendingApproval
            && $hasFromAccess
            && $hasApprovePerm
            && $notSelfCreatorForApprove;

        $canReject = $status === StockConversionStatus::PendingApproval
            && $hasFromAccess
            && $user->can(PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value)
            && $notSelfCreatorForApprove;

        $sodReceive = $business !== null && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_conversion_receive');
        $notSelfCreatorForReceive = ! $sodReceive || $canBypassSod || $conversion->created_by !== $user->id;
        $canReceive = $status === StockConversionStatus::WaitingReceipt
            && $hasToAccess
            && $user->can(PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value)
            && $notSelfCreatorForReceive;

        $hasVoidPerm = $user->can(PermissionEnum::INVENTORY_CONVERSION_DELETE->value)
            || $user->can(PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value);
        $hasVoidOutletAccess = match ($status) {
            StockConversionStatus::PendingApproval, StockConversionStatus::WaitingReceipt => $hasFromAccess,
            StockConversionStatus::Completed => $isCross ? ($hasFromAccess && $hasToAccess) : $hasFromAccess,
            default => false,
        };

        return [
            'has_from_access' => $hasFromAccess,
            'has_to_access' => $hasToAccess,
            'can_view' => $canView,
            'can_edit' => $canEdit,
            'can_delete' => $canDelete,
            'can_approve' => $canApprove,
            'can_reject' => $canReject,
            'can_receive' => $canReceive,
            'can_void' => $hasVoidPerm && $hasVoidOutletAccess,
        ];
    }

    /**
     * Check whether user has access to all specified active outlets in the business.
     */
    public function userHasOutletAccess(User $user, ?Business $business, string ...$outletIds): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        if (! $business) {
            return false;
        }

        $required = array_values(array_unique(array_filter($outletIds)));
        if ($required === []) {
            return true;
        }

        $accessibleCount = $user->outlets()
            ->where('outlets.business_id', $business->id)
            ->where('outlets.is_active', true)
            ->whereIn('outlets.id', $required)
            ->count();

        return $accessibleCount === count($required);
    }

    /**
     * @throws AuthorizationException
     */
    protected function assertUserHasOutletAccess(User $user, ?Business $business, string $message, string ...$outletIds): void
    {
        if (! $this->userHasOutletAccess($user, $business, ...$outletIds)) {
            throw new AuthorizationException($message);
        }
    }

    /**
     * Force WITH_RECEIPT whenever creator lacks access to destination outlet in a cross-outlet conversion.
     */
    protected function resolveEffectiveConversionMode(Business $business, Outlet $fromOutlet, Outlet $toOutlet, User $user): StockConversionMode
    {
        if ($fromOutlet->id !== $toOutlet->id && ! $this->userHasOutletAccess($user, $business, $toOutlet->id)) {
            return StockConversionMode::WITH_RECEIPT;
        }

        return $business->getStockConversionMode();
    }

    /**
     * @return array{0: Outlet, 1: Outlet}
     */
    protected function resolveAndValidateOutlets(Business $business, string $fromOutletId, string $toOutletId, User $user): array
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

        $this->assertUserHasOutletAccess(
            $user,
            $business,
            'Anda tidak memiliki akses ke outlet asal yang dipilih.',
            $fromOutlet->id
        );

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
            ->select(['id', 'business_id', 'product_item_id', 'uom_id', 'name'])
            ->where('business_id', $business->id)
            ->whereIn('id', $allItemIds)
            ->with('productItem:id,product_id,item_type,track_inventory')
            ->get()
            ->keyBy('id');

        $targetProductIds = collect($items)
            ->map(fn (array $row) => $inventoryItems->get($row['target_inventory_item_id'])?->productItem?->product_id)
            ->filter()
            ->unique()
            ->values();

        $enabledTargetProductIds = $targetProductIds->isNotEmpty()
            ? DB::table('outlet_product')
                ->where('outlet_id', $toOutlet->id)
                ->whereIn('product_id', $targetProductIds)
                ->where('is_enabled', true)
                ->pluck('product_id')
                ->flip()
            : collect();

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

    /**
     * Preload and row-lock InventoryBalance rows in one query for an outlet.
     *
     * @return Collection<string, InventoryBalance>
     */
    protected function preloadBalances(Outlet $outlet, iterable $itemIds): Collection
    {
        $ids = collect($itemIds)->unique()->filter()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return InventoryBalance::query()
            ->where('outlet_id', $outlet->id)
            ->whereIn('inventory_item_id', $ids)
            ->lockForUpdate()
            ->get()
            ->keyBy('inventory_item_id');
    }

    protected function resolveBusiness(User $user): ?Business
    {
        return $user->relationLoaded('business')
            ? $user->business
            : ($user->business_id ? Business::findCached($user->business_id) : null);
    }

    protected function assertSourceStockSufficientFromBalance(
        Outlet $fromOutlet,
        InventoryItem $sourceItem,
        float $qty,
        ?InventoryBalance $balance
    ): void {
        if ($fromOutlet->isNegativeStockAllowed()) {
            return;
        }

        $currentStock = (float) ($balance?->current_stock ?? 0);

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

    protected function generateConversionNumber(string $businessId, ?Carbon $referenceTime = null): string
    {
        $prefix = 'CNV-'.($referenceTime ?? now())->format('Ymd').'-';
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
