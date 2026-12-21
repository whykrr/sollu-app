<?php

namespace App\Services\App\Inventory;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\DTOs\Inventory\StockDemandItem;
use App\Enums\AuditModuleEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\StockInitiationType;
use App\Enums\StockTransferMode;
use App\Enums\StockTransferStatus;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockTransfer;
use App\Models\Inventory\StockTransferItem;
use App\Models\Outlet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockTransferService
{
    /**
     * Request-lifecycle cache of accessible active outlet IDs per user.
     *
     * @var array<string, array<int, string>>
     */
    protected array $accessibleOutletsCache = [];

    public function __construct(
        protected ActivityLoggerInterface $auditLogger,
        protected StockFreezeService $stockFreezeService,
        protected InventoryCostingService $costingService,
        protected InventorySodService $inventorySodService,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
        protected ?InterOutletWorkflowPolicy $workflowPolicy = null,
        protected ?InterOutletStockNotifier $stockNotifier = null,
        protected ?StockReservationService $stockReservationService = null,
    ) {
        $this->workflowPolicy ??= new InterOutletWorkflowPolicy;
        $this->stockReservationService ??= new StockReservationService($this->stockAvailabilityService);
    }

    protected function reservationService(): StockReservationService
    {
        return $this->stockReservationService ??= new StockReservationService($this->stockAvailabilityService);
    }

    protected function notifier(): InterOutletStockNotifier
    {
        return $this->stockNotifier ??= app(InterOutletStockNotifier::class);
    }

    public function createTransfer(array $data, User $creator): StockTransfer
    {
        return DB::transaction(function () use ($data, $creator) {
            $business = $this->resolveBusiness($creator);

            [$fromOutlet, $toOutlet] = $this->resolveOutlets(
                businessId: (string) $creator->business_id,
                fromOutletId: (string) ($data['from_outlet_id'] ?? ''),
                toOutletId: (string) ($data['to_outlet_id'] ?? ''),
            );

            $initiationType = $this->workflowPolicy->resolveInitiationType($data['initiation_type'] ?? null);
            $isPull = $initiationType === StockInitiationType::PULL;

            $this->workflowPolicy->assertRequestAllowed(
                $business,
                'stock_transfer',
                $initiationType,
                $fromOutlet->id !== $toOutlet->id
            );

            if ($isPull) {
                $this->assertUserHasOutletAccess(
                    $creator,
                    $business,
                    'Anda tidak memiliki akses ke outlet tujuan (peminta) yang dipilih.',
                    $toOutlet->id
                );
            } else {
                $this->assertUserHasOutletAccess(
                    $creator,
                    $business,
                    'Anda tidak memiliki akses ke outlet asal yang dipilih.',
                    $fromOutlet->id
                );
            }

            $submitAction = (string) ($data['submit_action'] ?? 'submit');
            $saveAsDraft = $submitAction === 'draft' || ! empty($data['is_draft']);

            $configuredMode = $business?->getStockTransferMode() ?? StockTransferMode::DIRECT;
            $hasCounterpartyAccess = $isPull
                ? $this->userHasOutletAccess($creator, $business, $fromOutlet->id)
                : $this->userHasOutletAccess($creator, $business, $toOutlet->id);
            $effectiveMode = (! $hasCounterpartyAccess && $configuredMode === StockTransferMode::DIRECT)
                ? StockTransferMode::TWO_STEP
                : $configuredMode;

            $requiresSupervision = $isPull
                ? ! $saveAsDraft
                : (! $saveAsDraft
                    && ! $this->inventorySodService->canBypass($business, $creator)
                    && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_transfer'));

            $initialStatus = match (true) {
                $saveAsDraft => StockTransferStatus::Draft,
                $isPull => StockTransferStatus::Requested,
                $requiresSupervision => StockTransferStatus::Pending,
                $effectiveMode === StockTransferMode::DIRECT => StockTransferStatus::Completed,
                default => StockTransferStatus::InTransit,
            };

            if ($initialStatus === StockTransferStatus::Completed) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                $this->stockFreezeService->assertNotFrozen($toOutlet);
            } elseif ($initialStatus === StockTransferStatus::InTransit) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
            }

            $timestamp = now();
            $transferNumber = $this->generateTransferNumber((string) $creator->business_id, $timestamp);

            $transfer = StockTransfer::create([
                'business_id' => $creator->business_id,
                'from_outlet_id' => $fromOutlet->id,
                'to_outlet_id' => $toOutlet->id,
                'transfer_number' => $transferNumber,
                'status' => $initialStatus,
                'transfer_mode' => $effectiveMode,
                'initiation_type' => $initiationType,
                'requires_approval' => $requiresSupervision,
                'notes' => filled($data['notes'] ?? null) ? $data['notes'] : null,
                'requested_by' => $creator->id,
                'approved_by' => in_array($initialStatus, [StockTransferStatus::Completed, StockTransferStatus::InTransit], true) ? $creator->id : null,
                'shipped_by' => $initialStatus === StockTransferStatus::InTransit ? $creator->id : null,
                'shipped_at' => $initialStatus === StockTransferStatus::InTransit ? $timestamp : null,
                'received_by' => $initialStatus === StockTransferStatus::Completed ? $creator->id : null,
                'received_at' => $initialStatus === StockTransferStatus::Completed ? $timestamp : null,
            ]);

            $itemsInput = $data['items'] ?? [];

            if ($initialStatus === StockTransferStatus::Completed) {
                $this->executeDirectTransfer($transfer, $business, $fromOutlet, $toOutlet, $itemsInput, $creator);
                $this->logAudit($transfer, 'stock_transfer.created_and_completed', 'Mutasi stok 1-langkah dibuat dan selesai seketika', $creator);
            } elseif ($initialStatus === StockTransferStatus::InTransit) {
                $this->executeTwoStepShipment($transfer, $business, $fromOutlet, $toOutlet, $itemsInput, $creator);
                $this->logAudit($transfer, 'stock_transfer.created_and_shipped', 'Mutasi stok 2-langkah dibuat dan barang dalam perjalanan', $creator);
            } else {
                $this->insertTransferItems($transfer, $itemsInput, snapshotRequestedQty: $isPull);
                $transfer->unsetRelation('items');

                if (in_array($initialStatus, [StockTransferStatus::Pending, StockTransferStatus::Requested], true)) {
                    $this->reservationService()->reserve(
                        businessId: (string) $transfer->business_id,
                        outlet: $fromOutlet,
                        reservableType: StockReservationService::TYPE_TRANSFER,
                        reservableId: (string) $transfer->id,
                        demands: $this->reservationService()->extractTransferDemands($transfer),
                        errorPrefix: $isPull
                            ? "Stok {$fromOutlet->name} tidak mencukupi untuk permintaan mutasi"
                            : "Stok {$fromOutlet->name} tidak mencukupi untuk pengajuan mutasi",
                    );
                }

                $action = match ($initialStatus) {
                    StockTransferStatus::Requested => 'stock_transfer.requested',
                    StockTransferStatus::Pending => 'stock_transfer.submitted',
                    default => 'stock_transfer.created',
                };
                $desc = match ($initialStatus) {
                    StockTransferStatus::Requested => 'Permintaan mutasi stok dikirim ke outlet penyedia (gudang)',
                    StockTransferStatus::Pending => 'Pengajuan mutasi stok dibuat dan menunggu persetujuan supervisi',
                    default => 'Draf mutasi stok disimpan',
                };
                $this->logAudit($transfer, $action, $desc, $creator);

                if ($initialStatus === StockTransferStatus::Requested) {
                    $this->notifier()->notifyTransferEvent($transfer, 'requested', $creator);
                }
            }

            return $transfer->load(['fromOutlet:id,name', 'toOutlet:id,name', 'items.inventoryItem.uom:id,name,code']);
        });
    }

    public function updateTransfer(StockTransfer $transfer, array $data, ?User $user = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $data, $user) {
            $isRejected = $transfer->status === StockTransferStatus::Rejected;
            $statusValue = $transfer->status instanceof StockTransferStatus
                ? $transfer->status->value
                : (string) $transfer->status;

            if (! $this->workflowPolicy->isDocumentEditable($statusValue)) {
                abort(403, 'Hanya mutasi stok berstatus Draf atau Ditolak yang dapat diubah.');
            }

            $initiationType = $this->workflowPolicy->resolveInitiationType($transfer->initiation_type);
            $isPull = $initiationType === StockInitiationType::PULL;

            $business = $transfer->relationLoaded('business') && $transfer->business
                ? $transfer->business
                : ($user ? $this->resolveBusiness($user) : Business::find($transfer->business_id));

            if ($isRejected && $user !== null) {
                $this->inventorySodService->assertCanEditRejectedDocument(
                    $user,
                    $transfer->requested_by,
                    PermissionEnum::INVENTORY_TRANSFER_CREATE,
                    PermissionEnum::INVENTORY_TRANSFER_UPDATE,
                    $business,
                );
            }

            $fromOutletId = (string) ($data['from_outlet_id'] ?? $transfer->from_outlet_id);
            $toOutletId = (string) ($data['to_outlet_id'] ?? $transfer->to_outlet_id);

            if ($user !== null) {
                if ($isPull) {
                    $this->assertUserHasOutletAccess(
                        $user,
                        $business,
                        'Anda tidak memiliki akses ke outlet tujuan (peminta) untuk mengubah permintaan mutasi stok ini.',
                        (string) $transfer->to_outlet_id,
                        $toOutletId
                    );
                } else {
                    $this->assertUserHasOutletAccess(
                        $user,
                        $business,
                        'Anda tidak memiliki akses ke outlet asal untuk mengubah mutasi stok ini.',
                        (string) $transfer->from_outlet_id,
                        $fromOutletId
                    );
                }
            }

            [$fromOutlet, $toOutlet] = $this->resolveOutlets(
                businessId: (string) $transfer->business_id,
                fromOutletId: $fromOutletId,
                toOutletId: $toOutletId,
            );

            $submitAction = $isRejected
                ? 'submit'
                : (string) ($data['submit_action'] ?? ($transfer->status === StockTransferStatus::Draft ? 'draft' : 'submit'));
            $saveAsDraft = ! $isRejected && ($submitAction === 'draft' || (isset($data['is_draft']) && (bool) $data['is_draft']));

            $configuredMode = $business?->getStockTransferMode() ?? StockTransferMode::DIRECT;
            $hasCounterpartyAccess = $user === null
                || ($isPull
                    ? $this->userHasOutletAccess($user, $business, $fromOutlet->id)
                    : $this->userHasOutletAccess($user, $business, $toOutlet->id));
            $effectiveMode = (! $hasCounterpartyAccess && $configuredMode === StockTransferMode::DIRECT)
                ? StockTransferMode::TWO_STEP
                : $configuredMode;

            $requiresSupervision = $isPull
                ? ! $saveAsDraft
                : (! $saveAsDraft
                    && $user !== null
                    && ! $this->inventorySodService->canBypass($business, $user)
                    && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_transfer'));

            $nextStatus = match (true) {
                $saveAsDraft && $transfer->status === StockTransferStatus::Draft => StockTransferStatus::Draft,
                $isPull => StockTransferStatus::Requested,
                $requiresSupervision => StockTransferStatus::Pending,
                $effectiveMode === StockTransferMode::DIRECT => StockTransferStatus::Completed,
                default => StockTransferStatus::InTransit,
            };

            if ($nextStatus === StockTransferStatus::Completed) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                $this->stockFreezeService->assertNotFrozen($toOutlet);
            } elseif ($nextStatus === StockTransferStatus::InTransit) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
            }

            $timestamp = now();
            $transfer->update([
                'from_outlet_id' => $fromOutlet->id,
                'to_outlet_id' => $toOutlet->id,
                'transfer_mode' => $effectiveMode,
                'status' => $nextStatus,
                'requires_approval' => $requiresSupervision,
                'notes' => array_key_exists('notes', $data) ? (filled($data['notes']) ? $data['notes'] : null) : $transfer->notes,
                'approved_by' => in_array($nextStatus, [StockTransferStatus::Completed, StockTransferStatus::InTransit], true) ? $user?->id : null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
                'shipped_by' => $nextStatus === StockTransferStatus::InTransit ? $user?->id : null,
                'shipped_at' => $nextStatus === StockTransferStatus::InTransit ? $timestamp : null,
                'received_by' => $nextStatus === StockTransferStatus::Completed ? $user?->id : null,
                'received_at' => $nextStatus === StockTransferStatus::Completed ? $timestamp : null,
            ]);

            if (isset($data['items'])) {
                $transfer->items()->delete();
                $itemsInput = $data['items'];
            } else {
                $transfer->load('items');
                $itemsInput = $transfer->items->map(fn (StockTransferItem $item) => [
                    'inventory_item_id' => $item->inventory_item_id,
                    'qty' => (float) $item->qty,
                ])->all();
                if (in_array($nextStatus, [StockTransferStatus::Completed, StockTransferStatus::InTransit], true)) {
                    $transfer->items()->delete();
                }
            }

            if ($nextStatus === StockTransferStatus::Completed && $user !== null) {
                $this->reservationService()->release(StockReservationService::TYPE_TRANSFER, (string) $transfer->id);
                $this->executeDirectTransfer($transfer, $business, $fromOutlet, $toOutlet, $itemsInput, $user);
                $this->logAudit($transfer, $isRejected ? 'stock_transfer.revised_and_completed' : 'stock_transfer.updated_and_completed', 'Mutasi stok diperbarui dan diselesaikan seketika', $user);
            } elseif ($nextStatus === StockTransferStatus::InTransit && $user !== null) {
                $this->reservationService()->release(StockReservationService::TYPE_TRANSFER, (string) $transfer->id);
                $this->executeTwoStepShipment($transfer, $business, $fromOutlet, $toOutlet, $itemsInput, $user);
                $this->logAudit($transfer, $isRejected ? 'stock_transfer.revised_and_shipped' : 'stock_transfer.updated_and_shipped', 'Mutasi stok diperbarui dan dikirim (dalam perjalanan)', $user);
            } else {
                if (isset($data['items'])) {
                    $this->insertTransferItems($transfer, $itemsInput, snapshotRequestedQty: $isPull);
                }
                $transfer->unsetRelation('items');

                if (in_array($nextStatus, [StockTransferStatus::Pending, StockTransferStatus::Requested], true)) {
                    $this->reservationService()->reserve(
                        businessId: (string) $transfer->business_id,
                        outlet: $fromOutlet,
                        reservableType: StockReservationService::TYPE_TRANSFER,
                        reservableId: (string) $transfer->id,
                        demands: $this->reservationService()->extractTransferDemands($transfer),
                        errorPrefix: $isPull
                            ? "Stok {$fromOutlet->name} tidak mencukupi untuk permintaan mutasi"
                            : "Stok {$fromOutlet->name} tidak mencukupi untuk pengajuan mutasi",
                    );
                } else {
                    $this->reservationService()->release(StockReservationService::TYPE_TRANSFER, (string) $transfer->id);
                }
                if ($user !== null) {
                    $this->logAudit(
                        $transfer,
                        $isRejected ? 'stock_transfer.revised_and_submitted' : 'stock_transfer.updated',
                        $isRejected
                            ? ($isPull ? 'Permintaan mutasi stok yang ditolak direvisi dan diajukan ulang' : 'Mutasi stok yang ditolak direvisi dan diajukan ulang')
                            : 'Mutasi stok diperbarui',
                        $user
                    );

                    if ($nextStatus === StockTransferStatus::Requested) {
                        $this->notifier()->notifyTransferEvent($transfer, 'requested', $user);
                    }
                }
            }

            return $transfer->fresh(['fromOutlet:id,name', 'toOutlet:id,name', 'items.inventoryItem.uom:id,name,code']);
        });
    }

    public function deleteDraft(StockTransfer $transfer, User $user): void
    {
        DB::transaction(function () use ($transfer, $user) {
            $isRejected = $transfer->status === StockTransferStatus::Rejected;
            if (! in_array($transfer->status, [StockTransferStatus::Draft, StockTransferStatus::Rejected], true)) {
                abort(403, 'Hanya mutasi stok berstatus Draf atau Ditolak yang dapat dihapus.');
            }

            $business = $transfer->relationLoaded('business') && $transfer->business
                ? $transfer->business
                : $this->resolveBusiness($user);

            if ($isRejected) {
                $this->inventorySodService->assertCanDeleteRejectedDocument(
                    $user,
                    $transfer->requested_by,
                    PermissionEnum::INVENTORY_TRANSFER_CREATE,
                    PermissionEnum::INVENTORY_TRANSFER_DELETE,
                    $business,
                );
            }

            $initiationType = $this->workflowPolicy->resolveInitiationType($transfer->initiation_type);
            $ownerOutletId = $this->workflowPolicy->resolveInitiatorOutletId(
                $initiationType,
                (string) $transfer->from_outlet_id,
                (string) $transfer->to_outlet_id,
            );
            $outletLabel = $initiationType === StockInitiationType::PULL ? 'tujuan (peminta)' : 'asal';

            $this->assertUserHasOutletAccess(
                $user,
                $business,
                $isRejected
                    ? "Anda tidak memiliki akses ke outlet {$outletLabel} untuk menghapus dokumen mutasi stok yang ditolak ini."
                    : "Anda tidak memiliki akses ke outlet {$outletLabel} untuk menghapus draf mutasi stok ini.",
                $ownerOutletId
            );

            $this->logAudit(
                $transfer,
                'stock_transfer.deleted',
                $isRejected ? 'Dokumen mutasi stok yang ditolak dihapus' : 'Draf mutasi stok dihapus',
                $user,
                [
                    'transfer_number' => $transfer->transfer_number,
                ]
            );

            $this->reservationService()->release(StockReservationService::TYPE_TRANSFER, (string) $transfer->id);
            $transfer->items()->delete();
            $transfer->delete();
        });
    }

    public function approveTransfer(StockTransfer $transfer, User $approver, array $fulfillmentData = []): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $approver, $fulfillmentData) {
            $statusValue = $transfer->status instanceof StockTransferStatus
                ? $transfer->status->value
                : (string) $transfer->status;
            $initiationType = $this->workflowPolicy->resolveInitiationType($transfer->initiation_type);
            $isPull = $initiationType === StockInitiationType::PULL;

            if (! $this->workflowPolicy->canApproveOrRejectStatus($statusValue, $initiationType)) {
                abort(403, $isPull
                    ? 'Hanya permintaan mutasi stok berstatus Diminta yang dapat divalidasi.'
                    : 'Hanya mutasi stok berstatus Pengajuan yang dapat disetujui.');
            }

            $transfer->load(['fromOutlet.business', 'toOutlet.business', 'items.inventoryItem.uom:id,name,code']);
            $business = $transfer->business ?? $transfer->fromOutlet?->business ?? $this->resolveBusiness($approver);

            $this->assertUserHasOutletAccess(
                $approver,
                $business,
                'Anda tidak memiliki akses ke outlet asal untuk menyetujui mutasi stok ini.',
                (string) $transfer->from_outlet_id
            );

            $this->inventorySodService->assertCanApproveTransfer($transfer, $approver);

            $isAdjusted = false;
            if ($isPull && ! empty($fulfillmentData['items']) && is_array($fulfillmentData['items'])) {
                $allowPartial = $business?->isTransferPartialFulfillmentEnabled() ?? false;
                $itemsMap = collect($fulfillmentData['items'])->keyBy('id');

                foreach ($transfer->items as $transferItem) {
                    $input = $itemsMap->get($transferItem->id);
                    if (! $input) {
                        continue;
                    }

                    $requestedQty = (float) ($transferItem->qty_requested ?? $transferItem->qty);
                    $fulfilledQty = (float) $input['qty'];
                    $itemName = (string) ($transferItem->inventoryItem?->name ?? 'Barang');

                    $this->workflowPolicy->assertFulfillmentQtyValid(
                        $requestedQty,
                        $fulfilledQty,
                        $allowPartial,
                        $itemName,
                    );

                    if (abs($fulfilledQty - $requestedQty) > InterOutletWorkflowPolicy::EPSILON) {
                        $isAdjusted = true;
                    }

                    $transferItem->qty = $fulfilledQty;
                    $transferItem->qty_requested = $requestedQty;
                    if (array_key_exists('fulfillment_note', $input)) {
                        $transferItem->fulfillment_note = filled($input['fulfillment_note']) ? (string) $input['fulfillment_note'] : null;
                    }
                    $transferItem->save();
                }
            }

            $fromOutlet = $transfer->fromOutlet;
            $toOutlet = $transfer->toOutlet;

            $effectiveMode = $transfer->transfer_mode;
            if ($effectiveMode === StockTransferMode::DIRECT && ! $this->userHasOutletAccess($approver, $business, (string) $transfer->to_outlet_id)) {
                $effectiveMode = StockTransferMode::TWO_STEP;
                $transfer->transfer_mode = StockTransferMode::TWO_STEP;
            }

            $itemIds = $transfer->items->pluck('inventory_item_id')->unique()->values();
            $balances = $this->preloadBalances([$fromOutlet->id, $toOutlet->id], $itemIds);
            $timestamp = now();

            // Release reservation held by this transfer before validating final source availability.
            $this->reservationService()->release(
                StockReservationService::TYPE_TRANSFER,
                (string) $transfer->id,
                $balances,
            );

            $this->assertTransferItemsAvailable(
                outlet: $fromOutlet,
                items: $transfer->items,
                balances: $balances,
                prefix: "Stok {$fromOutlet->name} tidak mencukupi untuk mutasi transfer",
            );

            if ($effectiveMode === StockTransferMode::DIRECT) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                $this->stockFreezeService->assertNotFrozen($toOutlet);

                foreach ($transfer->items as $transferItem) {
                    $invItem = $transferItem->inventoryItem;
                    $qty = (float) $transferItem->qty;

                    $fromKey = $this->balanceKey($fromOutlet->id, $invItem->id);
                    $fromBalance = $balances->get($fromKey);

                    $outResult = $this->costingService->recordOutgoingStock(
                        business: $business,
                        outlet: $fromOutlet,
                        item: $invItem,
                        qty: $qty,
                        movementType: InventoryMovementType::TransferOut,
                        reference: $transfer,
                        description: 'Transfer keluar ke '.$toOutlet->name.' (TF: '.$transfer->transfer_number.')',
                        user: $approver,
                        preloadedBalance: $fromBalance
                    );

                    $unitCost = $outResult['unit_cogs'] > 0
                        ? $outResult['unit_cogs']
                        : (float) ($fromBalance?->average_cost ?? 0);

                    $toKey = $this->balanceKey($toOutlet->id, $invItem->id);
                    $toBalance = $balances->get($toKey);

                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $toOutlet,
                        item: $invItem,
                        qty: $qty,
                        unitCost: $unitCost,
                        movementType: InventoryMovementType::TransferIn,
                        reference: $transfer,
                        description: 'Transfer masuk dari '.$fromOutlet->name.' (TF: '.$transfer->transfer_number.')',
                        user: $approver,
                        preloadedBalance: $toBalance
                    );

                    $transferItem->update([
                        'qty_received' => $qty,
                        'unit_cost' => $unitCost,
                        'qty_difference' => 0,
                    ]);
                }

                $transfer->update([
                    'status' => StockTransferStatus::Completed,
                    'transfer_mode' => $effectiveMode,
                    'approved_by' => $approver->id,
                    'received_by' => $approver->id,
                    'received_at' => $timestamp,
                ]);

                $this->logAudit($transfer, 'stock_transfer.approved_and_completed', 'Mutasi stok 1-langkah disetujui dan selesai seketika', $approver, [
                    'is_adjusted' => $isAdjusted,
                ]);

                if ($isPull) {
                    $this->notifier()->notifyTransferEvent($transfer, 'fulfilled', $approver, [
                        'is_adjusted' => $isAdjusted,
                        'is_completed_direct' => true,
                    ]);
                }

                return $transfer;
            }

            // Simplified 2-Step: Approval immediately deducts origin stock and enters InTransit
            $this->stockFreezeService->assertNotFrozen($fromOutlet);

            foreach ($transfer->items as $transferItem) {
                $invItem = $transferItem->inventoryItem;
                $qty = (float) $transferItem->qty;

                $fromKey = $this->balanceKey($fromOutlet->id, $invItem->id);
                $fromBalance = $balances->get($fromKey);

                $outResult = $this->costingService->recordOutgoingStock(
                    business: $business,
                    outlet: $fromOutlet,
                    item: $invItem,
                    qty: $qty,
                    movementType: InventoryMovementType::TransferOut,
                    reference: $transfer,
                    description: 'Pengiriman transfer keluar ke '.$toOutlet->name.' (TF: '.$transfer->transfer_number.')',
                    user: $approver,
                    preloadedBalance: $fromBalance
                );

                $unitCost = $outResult['unit_cogs'] > 0
                    ? $outResult['unit_cogs']
                    : (float) ($fromBalance?->average_cost ?? 0);

                $transferItem->update(['unit_cost' => $unitCost]);
            }

            $transfer->update([
                'status' => StockTransferStatus::InTransit,
                'transfer_mode' => $effectiveMode,
                'approved_by' => $approver->id,
                'shipped_by' => $approver->id,
                'shipped_at' => $timestamp,
            ]);

            $this->logAudit($transfer, 'stock_transfer.approved_and_shipped', 'Mutasi stok 2-langkah disetujui dan barang dalam perjalanan', $approver, [
                'is_adjusted' => $isAdjusted,
            ]);

            if ($isPull) {
                $this->notifier()->notifyTransferEvent($transfer, 'fulfilled', $approver, [
                    'is_adjusted' => $isAdjusted,
                    'is_completed_direct' => false,
                ]);
            }

            return $transfer;
        });
    }

    public function rejectTransfer(StockTransfer $transfer, array $data, User $rejecter): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $data, $rejecter) {
            $statusValue = $transfer->status instanceof StockTransferStatus
                ? $transfer->status->value
                : (string) $transfer->status;
            $initiationType = $this->workflowPolicy->resolveInitiationType($transfer->initiation_type);
            $isPull = $initiationType === StockInitiationType::PULL;

            if (! $this->workflowPolicy->canApproveOrRejectStatus($statusValue, $initiationType)) {
                abort(403, $isPull
                    ? 'Hanya permintaan mutasi stok berstatus Diminta yang dapat ditolak.'
                    : 'Hanya mutasi stok berstatus Pengajuan yang dapat ditolak.');
            }

            $transfer->loadMissing(['fromOutlet.business', 'toOutlet:id,business_id,name']);
            $business = $transfer->business ?? $transfer->fromOutlet?->business ?? $this->resolveBusiness($rejecter);

            $this->assertUserHasOutletAccess(
                $rejecter,
                $business,
                'Anda tidak memiliki akses ke outlet asal untuk menolak mutasi stok ini.',
                (string) $transfer->from_outlet_id
            );

            $this->inventorySodService->assertCanApproveTransfer($transfer, $rejecter);

            $reason = $data['rejection_reason'] ?? $data['notes'] ?? null;

            $this->reservationService()->release(StockReservationService::TYPE_TRANSFER, (string) $transfer->id);

            $transfer->update([
                'status' => StockTransferStatus::Rejected,
                'rejected_at' => now(),
                'rejected_by' => $rejecter->id,
                'rejection_reason' => $reason,
                'notes' => $isPull ? $transfer->notes : ($data['notes'] ?? $transfer->notes),
            ]);

            $this->logAudit($transfer, 'stock_transfer.rejected', $isPull ? 'Permintaan mutasi stok ditolak' : 'Pengajuan mutasi stok ditolak', $rejecter, [
                'reason' => $reason,
            ]);

            if ($isPull) {
                $this->notifier()->notifyTransferEvent($transfer, 'rejected', $rejecter, [
                    'reason' => (string) ($reason ?? ''),
                ]);
            }

            return $transfer;
        });
    }

    /**
     * Legacy compatibility for existing documents stuck in `Approved` status.
     */
    public function shipTransfer(StockTransfer $transfer, User $shipper): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $shipper) {
            if ($transfer->status !== StockTransferStatus::Approved) {
                abort(403, 'Hanya transfer berstatus Disetujui yang dapat dikirim.');
            }

            $transfer->load(['items.inventoryItem', 'fromOutlet.business', 'toOutlet']);
            $business = $transfer->business ?? $transfer->fromOutlet?->business ?? $this->resolveBusiness($shipper);

            $this->assertUserHasOutletAccess(
                $shipper,
                $business,
                'Anda tidak memiliki akses ke outlet asal untuk mengirim transfer stok ini.',
                (string) $transfer->from_outlet_id
            );

            $this->stockFreezeService->assertNotFrozen($transfer->fromOutlet);

            $itemIds = $transfer->items->pluck('inventory_item_id')->unique()->values();
            $balances = $this->preloadBalances([$transfer->fromOutlet->id], $itemIds);

            $this->reservationService()->release(
                StockReservationService::TYPE_TRANSFER,
                (string) $transfer->id,
                $balances,
            );

            $this->assertTransferItemsAvailable(
                outlet: $transfer->fromOutlet,
                items: $transfer->items,
                balances: $balances,
                prefix: "Stok {$transfer->fromOutlet->name} tidak mencukupi untuk mengirim mutasi transfer",
            );

            foreach ($transfer->items as $transferItem) {
                $invItem = $transferItem->inventoryItem;
                $qty = (float) $transferItem->qty;
                $fromBalance = $balances->get($this->balanceKey($transfer->fromOutlet->id, $invItem->id));

                $outResult = $this->costingService->recordOutgoingStock(
                    business: $business,
                    outlet: $transfer->fromOutlet,
                    item: $invItem,
                    qty: $qty,
                    movementType: InventoryMovementType::TransferOut,
                    reference: $transfer,
                    description: 'Pengiriman transfer keluar ke '.$transfer->toOutlet->name.' (TF: '.$transfer->transfer_number.')',
                    user: $shipper,
                    preloadedBalance: $fromBalance
                );

                $unitCost = $outResult['unit_cogs'] > 0
                    ? $outResult['unit_cogs']
                    : (float) ($fromBalance?->average_cost ?? 0);

                $transferItem->update(['unit_cost' => $unitCost]);
            }

            $transfer->update([
                'status' => StockTransferStatus::InTransit,
                'shipped_at' => now(),
                'shipped_by' => $shipper->id,
            ]);

            $this->logAudit($transfer, 'stock_transfer.shipped', 'Transfer dikirim dan dalam perjalanan', $shipper);

            return $transfer;
        });
    }

    public function completeTransfer(StockTransfer $transfer, array $receivedData, User $receiver): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $receivedData, $receiver) {
            if ($transfer->status !== StockTransferStatus::InTransit) {
                abort(403, 'Hanya mutasi stok berstatus Dalam Perjalanan yang dapat diterima.');
            }

            $transfer->load(['items.inventoryItem', 'fromOutlet.business', 'toOutlet.business']);
            $business = $transfer->business ?? $transfer->fromOutlet?->business ?? $this->resolveBusiness($receiver);

            $this->assertUserHasOutletAccess(
                $receiver,
                $business,
                'Anda tidak memiliki akses ke outlet tujuan untuk menerima mutasi stok ini.',
                (string) $transfer->to_outlet_id
            );

            $this->inventorySodService->assertCanReceiveTransfer($transfer, $receiver);

            $fromOutlet = $transfer->fromOutlet;
            $toOutlet = $transfer->toOutlet;
            $this->stockFreezeService->assertNotFrozen($toOutlet);

            $itemIds = $transfer->items->pluck('inventory_item_id')->unique()->values();
            $balances = $this->preloadBalances([$fromOutlet->id, $toOutlet->id], $itemIds);

            $itemsMap = collect($receivedData['items'] ?? [])->keyBy('id');
            $hasDiscrepancy = false;

            foreach ($transfer->items as $transferItem) {
                $itemInput = $itemsMap->get($transferItem->id);
                $qtyToReceive = $itemInput ? (float) $itemInput['qty_received'] : (float) $transferItem->qty;
                $qtyToReceive = max(0, min($qtyToReceive, (float) $transferItem->qty));
                $qtyDifference = (float) max(0, $transferItem->qty - $qtyToReceive);
                $diffReason = ($qtyDifference > 0 && $itemInput) ? ($itemInput['difference_reason'] ?? null) : null;
                if ($qtyDifference > InterOutletWorkflowPolicy::EPSILON) {
                    $hasDiscrepancy = true;
                }

                $transferItem->qty_received = $qtyToReceive;
                $transferItem->qty_difference = $qtyDifference;
                $transferItem->difference_reason = $diffReason;
                $transferItem->save();

                if ($qtyToReceive > 0) {
                    $invItem = $transferItem->inventoryItem;
                    $fromBalance = $balances->get($this->balanceKey($fromOutlet->id, $invItem->id));
                    $toBalance = $balances->get($this->balanceKey($toOutlet->id, $invItem->id));

                    $unitCost = ($transferItem->unit_cost && $transferItem->unit_cost > 0)
                        ? (float) $transferItem->unit_cost
                        : (float) ($fromBalance?->average_cost ?? 0);

                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $toOutlet,
                        item: $invItem,
                        qty: $qtyToReceive,
                        unitCost: $unitCost,
                        movementType: InventoryMovementType::TransferIn,
                        reference: $transfer,
                        description: 'Transfer masuk dari '.$fromOutlet->name.' (TF: '.$transfer->transfer_number.')',
                        user: $receiver,
                        preloadedBalance: $toBalance
                    );
                }

                // Book transit loss into Operating P&L ledger when destination receives less than shipped qty
                if ($qtyDifference > 0.0001) {
                    $invItem = $transferItem->inventoryItem;
                    $fromBalance = $balances->get($this->balanceKey($fromOutlet->id, $invItem->id));
                    $unitCost = ($transferItem->unit_cost && $transferItem->unit_cost > 0)
                        ? (float) $transferItem->unit_cost
                        : (float) ($fromBalance?->average_cost ?? 0);

                    $this->costingService->recordTransitLoss(
                        business: $business,
                        fromOutlet: $fromOutlet,
                        item: $invItem,
                        lostQty: $qtyDifference,
                        unitCost: $unitCost,
                        reference: $transfer,
                        description: 'Susut / Hilang Transit TF: '.$transfer->transfer_number.($diffReason ? ' ('.$diffReason.')' : ''),
                        user: $receiver,
                        isReversal: false,
                        preloadedBalance: $fromBalance,
                    );
                }
            }

            $transfer->status = StockTransferStatus::Completed;
            $transfer->received_by = $receiver->id;
            $transfer->received_at = now();
            $transfer->save();

            $this->logAudit($transfer, 'stock_transfer.received', 'Mutasi stok diterima di outlet tujuan', $receiver, [
                'items_received' => count($receivedData['items'] ?? []),
                'has_discrepancy' => $hasDiscrepancy,
            ]);

            if ($transfer->isPullRequest()) {
                $this->notifier()->notifyTransferEvent($transfer, 'received', $receiver, [
                    'has_discrepancy' => $hasDiscrepancy,
                ]);
            }

            return $transfer;
        });
    }

    public function voidTransfer(StockTransfer $transfer, array $data, User $user): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $data, $user) {
            if (in_array($transfer->status, [StockTransferStatus::Draft, StockTransferStatus::Void, StockTransferStatus::Rejected], true)) {
                abort(422, 'Mutasi stok dengan status ini tidak dapat dibatalkan.');
            }

            $transfer->load(['items.inventoryItem.uom:id,name,code', 'fromOutlet.business', 'toOutlet.business']);
            $business = $transfer->business ?? $transfer->fromOutlet?->business ?? $this->resolveBusiness($user);

            if ($transfer->status === StockTransferStatus::Completed) {
                $this->assertUserHasOutletAccess(
                    $user,
                    $business,
                    'Pembatalan (void) mutasi stok yang sudah selesai memerlukan akses ke outlet asal dan outlet tujuan.',
                    (string) $transfer->from_outlet_id,
                    (string) $transfer->to_outlet_id
                );
            } elseif ($transfer->status === StockTransferStatus::Requested) {
                $hasAny = $this->userHasOutletAccess($user, $business, (string) $transfer->from_outlet_id)
                    || $this->userHasOutletAccess($user, $business, (string) $transfer->to_outlet_id);
                if (! $hasAny) {
                    throw new AuthorizationException('Anda tidak memiliki akses ke outlet terkait untuk membatalkan permintaan mutasi stok ini.');
                }
            } else {
                $this->assertUserHasOutletAccess(
                    $user,
                    $business,
                    'Anda tidak memiliki akses ke outlet asal untuk membatalkan mutasi stok ini.',
                    (string) $transfer->from_outlet_id
                );
            }

            $fromOutlet = $transfer->fromOutlet;
            $toOutlet = $transfer->toOutlet;
            $itemIds = $transfer->items->pluck('inventory_item_id')->unique()->values();

            $this->reservationService()->release(StockReservationService::TYPE_TRANSFER, (string) $transfer->id);

            if ($transfer->status === StockTransferStatus::InTransit) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                $balances = $this->preloadBalances([$fromOutlet->id], $itemIds);

                foreach ($transfer->items as $transferItem) {
                    $qty = (float) $transferItem->qty;
                    if ($qty <= 0) {
                        continue;
                    }

                    $invItem = $transferItem->inventoryItem;
                    $fromBalance = $balances->get($this->balanceKey($fromOutlet->id, $invItem->id));
                    $unitCost = ($transferItem->unit_cost && $transferItem->unit_cost > 0)
                        ? (float) $transferItem->unit_cost
                        : (float) ($fromBalance?->average_cost ?? 0);

                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $fromOutlet,
                        item: $invItem,
                        qty: $qty,
                        unitCost: $unitCost,
                        movementType: InventoryMovementType::TransferIn,
                        reference: $transfer,
                        description: 'Pembatalan Pengiriman Transfer TF: '.$transfer->transfer_number,
                        user: $user,
                        preloadedBalance: $fromBalance
                    );
                }
            } elseif ($transfer->status === StockTransferStatus::Completed) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                $this->stockFreezeService->assertNotFrozen($toOutlet);
                $balances = $this->preloadBalances([$fromOutlet->id, $toOutlet->id], $itemIds);

                $voidDemands = [];
                foreach ($transfer->items as $transferItem) {
                    $qtyReceived = (float) $transferItem->qty_received;
                    if ($qtyReceived <= 0) {
                        continue;
                    }

                    $invItem = $transferItem->inventoryItem;
                    $voidDemands[] = new StockDemandItem(
                        inventoryItemId: (string) $invItem->id,
                        qty: $qtyReceived,
                        name: (string) ($invItem->name ?? 'Barang'),
                        uomName: $invItem->uom?->name,
                        trackInventory: true,
                    );
                }

                if ($voidDemands !== []) {
                    $this->stockAvailabilityService->assertAvailable(
                        outlet: $toOutlet,
                        demands: $voidDemands,
                        lock: true,
                        preloadedBalances: $balances,
                        respectNegativeSetting: true,
                        errorPrefix: "Mutasi transfer tidak dapat dibatalkan karena stok fisik di outlet tujuan ({$toOutlet->name}) tidak mencukupi",
                    );
                }

                foreach ($transfer->items as $transferItem) {
                    $qtyReceived = (float) $transferItem->qty_received;
                    $qtyDifference = (float) ($transferItem->qty_difference ?? 0.0);
                    $qtyToRestoreOrigin = $qtyReceived + max(0.0, $qtyDifference);

                    if ($qtyReceived <= 0 && $qtyDifference <= 0.0001) {
                        continue;
                    }

                    $invItem = $transferItem->inventoryItem;
                    $toBalance = $balances->get($this->balanceKey($toOutlet->id, $invItem->id));
                    $fromBalance = $balances->get($this->balanceKey($fromOutlet->id, $invItem->id));
                    $unitCost = ($transferItem->unit_cost && $transferItem->unit_cost > 0)
                        ? (float) $transferItem->unit_cost
                        : (float) ($fromBalance?->average_cost ?? 0);

                    if ($qtyReceived > 0) {
                        $outResult = $this->costingService->recordOutgoingStock(
                            business: $business,
                            outlet: $toOutlet,
                            item: $invItem,
                            qty: $qtyReceived,
                            movementType: InventoryMovementType::TransferOut,
                            reference: $transfer,
                            description: 'Void Transfer TF: '.$transfer->transfer_number,
                            user: $user,
                            preloadedBalance: $toBalance
                        );

                        $unitCost = $outResult['unit_cogs'] > 0 ? $outResult['unit_cogs'] : $unitCost;
                    }

                    if ($qtyToRestoreOrigin > 0) {
                        $this->costingService->recordIncomingStock(
                            business: $business,
                            outlet: $fromOutlet,
                            item: $invItem,
                            qty: $qtyToRestoreOrigin,
                            unitCost: $unitCost,
                            movementType: InventoryMovementType::TransferIn,
                            reference: $transfer,
                            description: 'Void Transfer TF: '.$transfer->transfer_number,
                            user: $user,
                            preloadedBalance: $fromBalance
                        );
                    }

                    if ($qtyDifference > 0.0001) {
                        $origUnitCost = ($transferItem->unit_cost && $transferItem->unit_cost > 0)
                            ? (float) $transferItem->unit_cost
                            : $unitCost;

                        $this->costingService->recordTransitLoss(
                            business: $business,
                            fromOutlet: $fromOutlet,
                            item: $invItem,
                            lostQty: $qtyDifference,
                            unitCost: $origUnitCost,
                            reference: $transfer,
                            description: 'Void Pembalikan Susut Transit TF: '.$transfer->transfer_number,
                            user: $user,
                            isReversal: true,
                            preloadedBalance: $fromBalance,
                        );
                    }
                }
            }

            $transfer->status = StockTransferStatus::Void;
            $transfer->voided_at = now();
            $transfer->voided_by = $user->id;
            $transfer->void_reason = $data['void_reason'] ?? $data['reason'] ?? null;
            $transfer->save();

            $this->logAudit($transfer, 'stock_transfer.voided', 'Mutasi stok dibatalkan (void)', $user, [
                'void_reason' => $transfer->void_reason,
            ]);

            return $transfer;
        });
    }

    public function canUserView(StockTransfer $transfer, User $user): bool
    {
        $business = $transfer->relationLoaded('business') && $transfer->business
            ? $transfer->business
            : $this->resolveBusiness($user);

        if (! $business || $transfer->business_id !== $business->id) {
            return false;
        }

        return $this->userHasOutletAccess($user, $business, (string) $transfer->from_outlet_id)
            || $this->userHasOutletAccess($user, $business, (string) $transfer->to_outlet_id);
    }

    /**
     * Resolve per-action capabilities for UI/API parity based on RBAC, outlet ownership, and SoD.
     *
     * @return array<string, bool>
     */
    public function resolveActionCapabilities(StockTransfer $transfer, User $user): array
    {
        $business = $transfer->relationLoaded('business') && $transfer->business
            ? $transfer->business
            : $this->resolveBusiness($user);

        $status = $transfer->status instanceof StockTransferStatus
            ? $transfer->status
            : StockTransferStatus::tryFrom((string) $transfer->status);

        $hasFromAccess = $business !== null && $this->userHasOutletAccess($user, $business, (string) $transfer->from_outlet_id);
        $hasToAccess = $business !== null && $this->userHasOutletAccess($user, $business, (string) $transfer->to_outlet_id);
        $initiationType = $this->workflowPolicy->resolveInitiationType($transfer->initiation_type);
        $isPull = $initiationType === StockInitiationType::PULL;
        $hasInitiatorAccess = $isPull ? $hasToAccess : $hasFromAccess;
        $statusValue = $status?->value ?? (string) $transfer->status;

        $canView = $user->can(PermissionEnum::INVENTORY_TRANSFER_VIEW->value) && ($hasFromAccess || $hasToAccess);

        $canEdit = match ($status) {
            StockTransferStatus::Draft => $user->can(PermissionEnum::INVENTORY_TRANSFER_UPDATE->value) && $hasInitiatorAccess,
            StockTransferStatus::Rejected => $hasInitiatorAccess && $this->inventorySodService->canEditRejectedDocument(
                $user,
                $transfer->requested_by,
                PermissionEnum::INVENTORY_TRANSFER_CREATE,
                PermissionEnum::INVENTORY_TRANSFER_UPDATE,
                $business,
            ),
            default => false,
        };

        $canDelete = match ($status) {
            StockTransferStatus::Draft => $user->can(PermissionEnum::INVENTORY_TRANSFER_DELETE->value) && $hasInitiatorAccess,
            StockTransferStatus::Rejected => $hasInitiatorAccess && $this->inventorySodService->canDeleteRejectedDocument(
                $user,
                $transfer->requested_by,
                PermissionEnum::INVENTORY_TRANSFER_CREATE,
                PermissionEnum::INVENTORY_TRANSFER_DELETE,
                $business,
            ),
            default => false,
        };

        $sodSupervision = $business !== null && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_transfer_approval');
        $canBypassSod = $business !== null && $this->inventorySodService->canBypass($business, $user);

        $hasApprovePerm = $this->workflowPolicy->hasValidationPermission(
            $user,
            $sodSupervision,
            PermissionEnum::INVENTORY_TRANSFER_VALIDATE,
            PermissionEnum::INVENTORY_TRANSFER_UPDATE,
        );

        $notSelfRequesterForApprove = ! $sodSupervision || $canBypassSod || $transfer->requested_by !== $user->id;
        $canValidateStatus = $this->workflowPolicy->canApproveOrRejectStatus($statusValue, $initiationType);

        $canApprove = $canValidateStatus
            && $hasFromAccess
            && $hasApprovePerm
            && $notSelfRequesterForApprove;

        $canReject = $canValidateStatus
            && $hasFromAccess
            && $hasApprovePerm
            && $notSelfRequesterForApprove;

        $canShip = $status === StockTransferStatus::Approved
            && $hasFromAccess
            && $user->can(PermissionEnum::INVENTORY_TRANSFER_UPDATE->value);

        $sodReceive = $business !== null && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_transfer_receive');
        $notSelfSenderForReceive = ! $sodReceive || $canBypassSod || ($isPull
            ? ($transfer->shipped_by !== $user->id && $transfer->approved_by !== $user->id)
            : ($transfer->shipped_by !== $user->id && $transfer->requested_by !== $user->id));
        $canReceive = $status === StockTransferStatus::InTransit
            && $hasToAccess
            && $user->can(PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value)
            && $notSelfSenderForReceive;

        $hasVoidPerm = $user->can(PermissionEnum::INVENTORY_TRANSFER_DELETE->value)
            || $user->can(PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value);
        $hasVoidOutletAccess = match ($status) {
            StockTransferStatus::Requested => $hasFromAccess || $hasToAccess,
            StockTransferStatus::Pending, StockTransferStatus::Approved, StockTransferStatus::InTransit => $hasFromAccess,
            StockTransferStatus::Completed => $hasFromAccess && $hasToAccess,
            default => false,
        };

        $allowPartial = $business?->isTransferPartialFulfillmentEnabled() ?? false;

        return [
            'has_from_access' => $hasFromAccess,
            'has_to_access' => $hasToAccess,
            'is_pull_request' => $isPull,
            'can_view' => $canView,
            'can_edit' => $canEdit,
            'can_delete' => $canDelete,
            'can_approve' => $canApprove,
            'can_reject' => $canReject,
            'can_adjust_fulfillment' => $canApprove && $isPull && $allowPartial,
            'can_ship' => $canShip,
            'can_receive' => $canReceive,
            'can_void' => $hasVoidPerm && $hasVoidOutletAccess,
        ];
    }

    /**
     * Get cached active outlet IDs accessible by the user in a single query per request.
     *
     * @return array<int, string>
     */
    public function getAccessibleOutletIds(User $user, ?Business $business): array
    {
        if (! $business) {
            return [];
        }

        $cacheKey = $user->id.':'.$business->id;
        if (array_key_exists($cacheKey, $this->accessibleOutletsCache)) {
            return $this->accessibleOutletsCache[$cacheKey];
        }

        if ($user->is_root_user) {
            return $this->accessibleOutletsCache[$cacheKey] = Outlet::query()
                ->where('business_id', $business->id)
                ->where('is_active', true)
                ->pluck('id')
                ->all();
        }

        return $this->accessibleOutletsCache[$cacheKey] = $user->outlets()
            ->where('outlets.business_id', $business->id)
            ->where('outlets.is_active', true)
            ->pluck('outlets.id')
            ->all();
    }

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

        $accessibleIds = $this->getAccessibleOutletIds($user, $business);

        return count(array_intersect($required, $accessibleIds)) === count($required);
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
     * @return array{0: Outlet, 1: Outlet}
     */
    protected function resolveOutlets(string $businessId, string $fromOutletId, string $toOutletId): array
    {
        $outlets = Outlet::query()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->whereIn('id', [$fromOutletId, $toOutletId])
            ->get()
            ->keyBy('id');

        $fromOutlet = $outlets->get($fromOutletId);
        $toOutlet = $outlets->get($toOutletId);

        if (! $fromOutlet) {
            abort(404, 'Outlet asal tidak ditemukan atau tidak aktif.');
        }
        if (! $toOutlet) {
            abort(404, 'Outlet tujuan tidak ditemukan atau tidak aktif.');
        }

        return [$fromOutlet, $toOutlet];
    }

    protected function executeDirectTransfer(
        StockTransfer $transfer,
        ?Business $business,
        Outlet $fromOutlet,
        Outlet $toOutlet,
        array $itemsInput,
        User $actor
    ): void {
        $itemIds = collect($itemsInput)->pluck('inventory_item_id')->unique()->values();
        $inventoryItems = $this->preloadInventoryItems((string) $transfer->business_id, $itemIds);
        $balances = $this->preloadBalances([$fromOutlet->id, $toOutlet->id], $itemIds);

        $this->assertRawTransferItemsAvailable(
            outlet: $fromOutlet,
            itemsInput: $itemsInput,
            inventoryItems: $inventoryItems,
            balances: $balances,
            prefix: "Stok {$fromOutlet->name} tidak mencukupi untuk mutasi transfer",
        );

        $rowsToInsert = [];

        foreach ($itemsInput as $itemData) {
            $invItem = $inventoryItems->get($itemData['inventory_item_id']);
            if (! $invItem) {
                throw new \InvalidArgumentException('Item inventori tidak valid.');
            }

            $qty = (float) $itemData['qty'];
            $fromBalance = $balances->get($this->balanceKey($fromOutlet->id, $invItem->id));
            $toBalance = $balances->get($this->balanceKey($toOutlet->id, $invItem->id));

            $outResult = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $fromOutlet,
                item: $invItem,
                qty: $qty,
                movementType: InventoryMovementType::TransferOut,
                reference: $transfer,
                description: 'Transfer langsung ke '.$toOutlet->name.' (TF: '.$transfer->transfer_number.')',
                user: $actor,
                preloadedBalance: $fromBalance
            );

            $unitCost = $outResult['unit_cogs'] > 0
                ? $outResult['unit_cogs']
                : (float) ($fromBalance?->average_cost ?? 0);

            $this->costingService->recordIncomingStock(
                business: $business,
                outlet: $toOutlet,
                item: $invItem,
                qty: $qty,
                unitCost: $unitCost,
                movementType: InventoryMovementType::TransferIn,
                reference: $transfer,
                description: 'Transfer langsung dari '.$fromOutlet->name.' (TF: '.$transfer->transfer_number.')',
                user: $actor,
                preloadedBalance: $toBalance
            );

            $rowsToInsert[] = [
                'id' => (string) Str::uuid(),
                'stock_transfer_id' => $transfer->id,
                'inventory_item_id' => $invItem->id,
                'qty' => $qty,
                'qty_received' => $qty,
                'unit_cost' => $unitCost,
                'qty_difference' => 0,
                'difference_reason' => null,
            ];
        }

        if ($rowsToInsert !== []) {
            StockTransferItem::insert($rowsToInsert);
        }
    }

    protected function executeTwoStepShipment(
        StockTransfer $transfer,
        ?Business $business,
        Outlet $fromOutlet,
        Outlet $toOutlet,
        array $itemsInput,
        User $actor
    ): void {
        $itemIds = collect($itemsInput)->pluck('inventory_item_id')->unique()->values();
        $inventoryItems = $this->preloadInventoryItems((string) $transfer->business_id, $itemIds);
        $balances = $this->preloadBalances([$fromOutlet->id], $itemIds);

        $this->assertRawTransferItemsAvailable(
            outlet: $fromOutlet,
            itemsInput: $itemsInput,
            inventoryItems: $inventoryItems,
            balances: $balances,
            prefix: "Stok {$fromOutlet->name} tidak mencukupi untuk mengirim mutasi transfer",
        );

        $rowsToInsert = [];

        foreach ($itemsInput as $itemData) {
            $invItem = $inventoryItems->get($itemData['inventory_item_id']);
            if (! $invItem) {
                throw new \InvalidArgumentException('Item inventori tidak valid.');
            }

            $qty = (float) $itemData['qty'];
            $fromBalance = $balances->get($this->balanceKey($fromOutlet->id, $invItem->id));

            $outResult = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $fromOutlet,
                item: $invItem,
                qty: $qty,
                movementType: InventoryMovementType::TransferOut,
                reference: $transfer,
                description: 'Pengiriman transfer ke '.$toOutlet->name.' (TF: '.$transfer->transfer_number.')',
                user: $actor,
                preloadedBalance: $fromBalance
            );

            $unitCost = $outResult['unit_cogs'] > 0
                ? $outResult['unit_cogs']
                : (float) ($fromBalance?->average_cost ?? 0);

            $rowsToInsert[] = [
                'id' => (string) Str::uuid(),
                'stock_transfer_id' => $transfer->id,
                'inventory_item_id' => $invItem->id,
                'qty' => $qty,
                'qty_received' => 0,
                'unit_cost' => $unitCost,
                'qty_difference' => 0,
                'difference_reason' => null,
            ];
        }

        if ($rowsToInsert !== []) {
            StockTransferItem::insert($rowsToInsert);
        }
    }

    protected function insertTransferItems(StockTransfer $transfer, array $itemsInput, bool $snapshotRequestedQty = false): void
    {
        $rows = [];
        foreach ($itemsInput as $itemData) {
            $qty = (float) $itemData['qty'];
            $rows[] = [
                'id' => (string) Str::uuid(),
                'stock_transfer_id' => $transfer->id,
                'inventory_item_id' => $itemData['inventory_item_id'],
                'qty' => $qty,
                'qty_requested' => $snapshotRequestedQty ? $qty : null,
                'qty_received' => 0,
                'unit_cost' => null,
                'qty_difference' => 0,
                'difference_reason' => null,
                'fulfillment_note' => null,
            ];
        }

        if ($rows !== []) {
            StockTransferItem::insert($rows);
        }
    }

    /**
     * @return Collection<string, InventoryItem>
     */
    protected function preloadInventoryItems(string $businessId, iterable $itemIds): Collection
    {
        $ids = collect($itemIds)->unique()->filter()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return InventoryItem::query()
            ->where('business_id', $businessId)
            ->whereIn('id', $ids)
            ->with('uom:id,name,code')
            ->get()
            ->keyBy('id');
    }

    /**
     * Preload and row-lock InventoryBalance rows across outlets in 1 query.
     *
     * @param  array<int, string>  $outletIds
     * @return Collection<string, InventoryBalance>
     */
    protected function preloadBalances(array $outletIds, iterable $itemIds): Collection
    {
        return $this->stockAvailabilityService->lockMultipleOutletBalances($outletIds, $itemIds);
    }

    /**
     * @param  iterable<int, StockTransferItem>  $items
     * @param  Collection<string, InventoryBalance>  $balances
     */
    protected function assertTransferItemsAvailable(
        Outlet $outlet,
        iterable $items,
        Collection $balances,
        string $prefix,
    ): void {
        $demands = [];
        foreach ($items as $transferItem) {
            $invItem = $transferItem->inventoryItem;
            if (! $invItem) {
                continue;
            }
            $demands[] = new StockDemandItem(
                inventoryItemId: (string) $invItem->id,
                qty: (float) $transferItem->qty,
                name: (string) ($invItem->name ?? 'Barang'),
                uomName: $invItem->uom?->name,
                trackInventory: true,
            );
        }

        if ($demands !== []) {
            $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $demands,
                lock: true,
                preloadedBalances: $balances,
                respectNegativeSetting: true,
                errorPrefix: $prefix,
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $itemsInput
     * @param  Collection<string, InventoryItem>  $inventoryItems
     * @param  Collection<string, InventoryBalance>  $balances
     */
    protected function assertRawTransferItemsAvailable(
        Outlet $outlet,
        array $itemsInput,
        Collection $inventoryItems,
        Collection $balances,
        string $prefix,
    ): void {
        $demands = [];
        foreach ($itemsInput as $itemData) {
            $invItem = $inventoryItems->get($itemData['inventory_item_id']);
            if (! $invItem) {
                throw new \InvalidArgumentException('Item inventori tidak valid.');
            }
            $demands[] = new StockDemandItem(
                inventoryItemId: (string) $invItem->id,
                qty: (float) $itemData['qty'],
                name: (string) ($invItem->name ?? 'Barang'),
                uomName: $invItem->uom?->name,
                trackInventory: true,
            );
        }

        if ($demands !== []) {
            $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $demands,
                lock: true,
                preloadedBalances: $balances,
                respectNegativeSetting: true,
                errorPrefix: $prefix,
            );
        }
    }

    protected function balanceKey(string $outletId, string $inventoryItemId): string
    {
        return "{$outletId}:{$inventoryItemId}";
    }

    protected function resolveBusiness(User $user): ?Business
    {
        return $user->relationLoaded('business') && $user->business
            ? $user->business
            : ($user->business_id ? Business::findCached($user->business_id) : null);
    }

    protected function generateTransferNumber(string $businessId, ?Carbon $referenceTime = null): string
    {
        $prefix = 'TF-'.($referenceTime ?? now())->format('Ym').'-';
        $latest = StockTransfer::query()
            ->where('business_id', $businessId)
            ->where('transfer_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->orderBy('transfer_number', 'desc')
            ->first(['id', 'transfer_number']);

        if ($latest) {
            $sequence = (int) str_replace($prefix, '', $latest->transfer_number);
            $nextSequence = str_pad((string) ($sequence + 1), 3, '0', STR_PAD_LEFT);
        } else {
            $nextSequence = '001';
        }

        return $prefix.$nextSequence;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    protected function logAudit(
        StockTransfer $transfer,
        string $action,
        string $description,
        User $causer,
        array $properties = []
    ): void {
        $this->auditLogger->log(
            module: AuditModuleEnum::INVENTORY->value,
            action: $action,
            description: $description." ({$transfer->transfer_number})",
            subject: $transfer,
            causer: $causer,
            businessId: $transfer->business_id,
            outletId: $transfer->from_outlet_id,
            properties: array_merge([
                'transfer_number' => $transfer->transfer_number,
                'from_outlet_id' => $transfer->from_outlet_id,
                'to_outlet_id' => $transfer->to_outlet_id,
                'status' => $transfer->status instanceof StockTransferStatus ? $transfer->status->value : $transfer->status,
                'initiation_type' => $transfer->initiation_type instanceof StockInitiationType ? $transfer->initiation_type->value : ($transfer->initiation_type ?? StockInitiationType::PUSH->value),
            ], $properties)
        );
    }
}
