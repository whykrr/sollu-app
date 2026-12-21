<?php

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionLineRole;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Enums\StockConversionType;
use App\Enums\StockInitiationType;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockConversionItem;
use App\Models\Inventory\StockConversionLine;
use App\Models\Master\ProductPrice;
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
        protected StockConversionTemplateService $templateService,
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

            $initiationType = $this->workflowPolicy->resolveInitiationType($data['initiation_type'] ?? null);
            $isPull = $initiationType === StockInitiationType::PULL;

            [$fromOutlet, $toOutlet] = $this->resolveAndValidateOutlets(
                business: $business,
                fromOutletId: $data['from_outlet_id'],
                toOutletId: $data['to_outlet_id'] ?? $data['from_outlet_id'],
                user: $user,
                initiationType: $initiationType,
            );

            $conversionType = StockConversionType::tryFrom((string) ($data['conversion_type'] ?? StockConversionType::ONE_TO_ONE->value))
                ?? StockConversionType::ONE_TO_ONE;
            $allocationMethod = $conversionType === StockConversionType::ONE_TO_MANY
                ? (StockConversionAllocationMethod::tryFrom((string) ($data['allocation_method'] ?? StockConversionAllocationMethod::CONVERSION_FACTOR->value))
                    ?? StockConversionAllocationMethod::CONVERSION_FACTOR)
                : null;

            if ($conversionType === StockConversionType::ONE_TO_ONE) {
                $this->assertValidLineItems($business, $fromOutlet, $toOutlet, $data['items'] ?? []);
            } else {
                $this->assertValidMultiTypeLines(
                    business: $business,
                    fromOutlet: $fromOutlet,
                    toOutlet: $toOutlet,
                    conversionType: $conversionType,
                    allocationMethod: $allocationMethod,
                    sources: $data['sources'] ?? [],
                    targets: $data['targets'] ?? [],
                );
            }

            $conversionMode = $this->resolveEffectiveConversionMode($business, $fromOutlet, $toOutlet, $user, $initiationType);
            $saveAsDraft = (bool) ($data['is_draft'] ?? false);
            $requiresSupervision = $isPull
                ? ! $saveAsDraft
                : (! $saveAsDraft
                    && ! $this->inventorySodService->canBypass($business, $user)
                    && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_conversion'));

            $initialStatus = match (true) {
                $saveAsDraft => StockConversionStatus::Draft,
                $isPull => StockConversionStatus::Requested,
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

            $templateId = $data['template_id'] ?? null;
            if ($conversionType !== StockConversionType::ONE_TO_ONE && ! $templateId && ! empty($data['save_as_template'])) {
                $createdTemplate = $this->templateService->createMultiTypeFromConversion(
                    businessId: $business->id,
                    type: $conversionType,
                    allocationMethod: $allocationMethod,
                    sources: $data['sources'] ?? [],
                    targets: $data['targets'] ?? [],
                    templateName: $data['template_name'] ?? null,
                    user: $user,
                );
                $templateId = $createdTemplate?->id;
            }

            $yieldPercentage = $conversionType === StockConversionType::ONE_TO_MANY
                ? $this->computePreviewYieldPercentage($allocationMethod, $data['sources'] ?? [], $data['targets'] ?? [])
                : null;

            $conversion = new StockConversion([
                'business_id' => $business->id,
                'from_outlet_id' => $fromOutlet->id,
                'to_outlet_id' => $toOutlet->id,
                'conversion_number' => $this->generateConversionNumber($business->id, $timestamp),
                'conversion_type' => $conversionType,
                'conversion_mode' => $conversionMode,
                'initiation_type' => $initiationType,
                'allocation_method' => $allocationMethod,
                'template_id' => $templateId,
                'status' => $initialStatus,
                'requires_approval' => $requiresSupervision,
                'yield_percentage' => $yieldPercentage,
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

            if ($conversionType === StockConversionType::ONE_TO_ONE) {
                $this->syncItems($conversion, $data['items'], $user, snapshotRequestedQty: $isPull);
            } else {
                $this->syncLines($conversion, $data['sources'] ?? [], $data['targets'] ?? [], snapshotRequestedQty: $isPull);
            }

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
            } elseif ($initialStatus === StockConversionStatus::Requested) {
                $this->reservationService()->reserve(
                    businessId: (string) $business->id,
                    outlet: $fromOutlet,
                    reservableType: StockReservationService::TYPE_CONVERSION,
                    reservableId: (string) $conversion->id,
                    demands: $this->reservationService()->extractConversionSourceDemands($conversion),
                    errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk permintaan konversi",
                );
                $this->activityLogService->log($conversion, 'requested', $user, [
                    'message' => 'Permintaan konversi stok dikirim ke outlet penyedia (gudang)',
                ]);
                $this->notifier()->notifyConversionEvent($conversion, 'requested', $user);
            } elseif ($initialStatus === StockConversionStatus::PendingApproval) {
                $this->reservationService()->reserve(
                    businessId: (string) $business->id,
                    outlet: $fromOutlet,
                    reservableType: StockReservationService::TYPE_CONVERSION,
                    reservableId: (string) $conversion->id,
                    demands: $this->reservationService()->extractConversionSourceDemands($conversion),
                    errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk pengajuan konversi",
                );
                $this->activityLogService->log($conversion, 'submitted', $user, [
                    'message' => 'Konversi stok diajukan untuk persetujuan supervisi',
                ]);
            } else {
                $this->activityLogService->log($conversion, 'created', $user, [
                    'message' => 'Draf konversi stok dibuat',
                ]);
            }

            return $conversion->fresh(['fromOutlet', 'toOutlet', 'items', 'lines']);
        });
    }

    /**
     * Update a draft or rejected stock conversion, optionally submitting or applying it immediately.
     * Rejected documents are always resubmitted (never reverted to hidden Draft).
     */
    public function update(StockConversion $conversion, array $data, User $user): StockConversion
    {
        $isRejected = $conversion->status === StockConversionStatus::Rejected;
        if (! in_array($conversion->status, [StockConversionStatus::Draft, StockConversionStatus::Rejected], true)) {
            throw new \DomainException('Hanya konversi stok berstatus Draf atau Ditolak yang dapat diubah.');
        }

        if ($isRejected) {
            $businessForAuth = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($user);
            $this->inventorySodService->assertCanEditRejectedDocument(
                $user,
                $conversion->created_by,
                PermissionEnum::INVENTORY_CONVERSION_CREATE,
                PermissionEnum::INVENTORY_CONVERSION_UPDATE,
                $businessForAuth,
            );
        }

        return DB::transaction(function () use ($conversion, $data, $user, $isRejected) {
            /** @var Business $business */
            $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($user);
            $initiationType = $this->workflowPolicy->resolveInitiationType($conversion->initiation_type);
            $isPull = $initiationType === StockInitiationType::PULL;
            $ownerOutletId = $this->workflowPolicy->resolveInitiatorOutletId(
                $initiationType,
                (string) $conversion->from_outlet_id,
                (string) $conversion->to_outlet_id,
            );
            $ownerLabel = $isPull ? 'tujuan (peminta)' : 'asal';

            $this->assertUserHasOutletAccess(
                $user,
                $business,
                "Anda tidak memiliki akses ke outlet {$ownerLabel} untuk mengubah dokumen konversi stok ini.",
                $ownerOutletId
            );

            [$fromOutlet, $toOutlet] = $this->resolveAndValidateOutlets(
                business: $business,
                fromOutletId: $data['from_outlet_id'] ?? $conversion->from_outlet_id,
                toOutletId: $data['to_outlet_id'] ?? $data['from_outlet_id'] ?? $conversion->to_outlet_id,
                user: $user,
                initiationType: $initiationType,
            );

            $currentType = $conversion->conversion_type instanceof StockConversionType
                ? $conversion->conversion_type
                : (StockConversionType::tryFrom((string) ($conversion->conversion_type ?? 'one_to_one')) ?? StockConversionType::ONE_TO_ONE);
            $conversionType = StockConversionType::tryFrom((string) ($data['conversion_type'] ?? $currentType->value))
                ?? $currentType;
            $allocationMethod = $conversionType === StockConversionType::ONE_TO_MANY
                ? (StockConversionAllocationMethod::tryFrom((string) ($data['allocation_method'] ?? $conversion->allocation_method?->value ?? StockConversionAllocationMethod::CONVERSION_FACTOR->value))
                    ?? StockConversionAllocationMethod::CONVERSION_FACTOR)
                : null;

            if ($conversionType === StockConversionType::ONE_TO_ONE) {
                $this->assertValidLineItems($business, $fromOutlet, $toOutlet, $data['items'] ?? []);
            } else {
                $this->assertValidMultiTypeLines(
                    business: $business,
                    fromOutlet: $fromOutlet,
                    toOutlet: $toOutlet,
                    conversionType: $conversionType,
                    allocationMethod: $allocationMethod,
                    sources: $data['sources'] ?? [],
                    targets: $data['targets'] ?? [],
                );
            }

            $conversionMode = $this->resolveEffectiveConversionMode($business, $fromOutlet, $toOutlet, $user, $initiationType);
            $saveAsDraft = $isRejected ? false : (bool) ($data['is_draft'] ?? true);
            $requiresSupervision = $isPull
                ? ! $saveAsDraft
                : (! $saveAsDraft
                    && ! $this->inventorySodService->canBypass($business, $user)
                    && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_conversion'));

            $nextStatus = match (true) {
                $saveAsDraft => StockConversionStatus::Draft,
                $isPull => StockConversionStatus::Requested,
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

            $templateId = array_key_exists('template_id', $data) ? $data['template_id'] : $conversion->template_id;
            if ($conversionType !== StockConversionType::ONE_TO_ONE && ! $templateId && ! empty($data['save_as_template'])) {
                $createdTemplate = $this->templateService->createMultiTypeFromConversion(
                    businessId: $business->id,
                    type: $conversionType,
                    allocationMethod: $allocationMethod,
                    sources: $data['sources'] ?? [],
                    targets: $data['targets'] ?? [],
                    templateName: $data['template_name'] ?? null,
                    user: $user,
                );
                $templateId = $createdTemplate?->id;
            }

            $yieldPercentage = $conversionType === StockConversionType::ONE_TO_MANY
                ? $this->computePreviewYieldPercentage($allocationMethod, $data['sources'] ?? [], $data['targets'] ?? [])
                : null;

            $conversion->update([
                'from_outlet_id' => $fromOutlet->id,
                'to_outlet_id' => $toOutlet->id,
                'conversion_type' => $conversionType,
                'conversion_mode' => $conversionMode,
                'initiation_type' => $initiationType,
                'allocation_method' => $allocationMethod,
                'template_id' => $conversionType === StockConversionType::ONE_TO_ONE ? null : $templateId,
                'status' => $nextStatus,
                'requires_approval' => $requiresSupervision,
                'yield_percentage' => $yieldPercentage,
                'notes' => filled($data['notes'] ?? null) ? $data['notes'] : null,
                'approved_by' => in_array($nextStatus, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt], true) ? $user->id : null,
                'approved_at' => in_array($nextStatus, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt], true) ? now() : null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
                'received_by' => $nextStatus === StockConversionStatus::Completed ? $user->id : null,
                'received_at' => $nextStatus === StockConversionStatus::Completed ? now() : null,
            ]);

            if ($conversionType === StockConversionType::ONE_TO_ONE) {
                $conversion->lines()->delete();
                $this->syncItems($conversion, $data['items'] ?? [], $user, replace: true, snapshotRequestedQty: $isPull);
            } else {
                $conversion->items()->delete();
                $this->syncLines($conversion, $data['sources'] ?? [], $data['targets'] ?? [], replace: true, snapshotRequestedQty: $isPull);
            }

            // Refresh relations so reservation extraction sees updated line items.
            $conversion->unsetRelation('items')->unsetRelation('lines');

            if ($nextStatus === StockConversionStatus::Completed) {
                $this->applyDirectConversion($conversion, $user);
                $this->activityLogService->log($conversion, $isRejected ? 'revised_and_completed' : 'updated_and_completed', $user);
            } elseif ($nextStatus === StockConversionStatus::WaitingReceipt) {
                $this->applySourceDeduction($conversion, $user);
                $this->activityLogService->log($conversion, $isRejected ? 'revised_and_applied' : 'updated_and_applied', $user);
            } elseif ($nextStatus === StockConversionStatus::Requested) {
                $this->reservationService()->reserve(
                    businessId: (string) $business->id,
                    outlet: $fromOutlet,
                    reservableType: StockReservationService::TYPE_CONVERSION,
                    reservableId: (string) $conversion->id,
                    demands: $this->reservationService()->extractConversionSourceDemands($conversion),
                    errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk permintaan konversi",
                );
                $this->activityLogService->log($conversion, $isRejected ? 'revised_and_requested' : 'requested', $user);
                $this->notifier()->notifyConversionEvent($conversion, 'requested', $user);
            } elseif ($nextStatus === StockConversionStatus::PendingApproval) {
                $this->reservationService()->reserve(
                    businessId: (string) $business->id,
                    outlet: $fromOutlet,
                    reservableType: StockReservationService::TYPE_CONVERSION,
                    reservableId: (string) $conversion->id,
                    demands: $this->reservationService()->extractConversionSourceDemands($conversion),
                    errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk pengajuan konversi",
                );
                $this->activityLogService->log($conversion, $isRejected ? 'revised_and_submitted' : 'submitted', $user);
            } else {
                $this->reservationService()->release(
                    StockReservationService::TYPE_CONVERSION,
                    (string) $conversion->id,
                );
                $this->activityLogService->log($conversion, 'updated', $user);
            }

            return $conversion->fresh(['fromOutlet', 'toOutlet', 'items', 'lines']);
        });
    }

    /**
     * Permanently delete a draft or rejected stock conversion.
     */
    public function delete(StockConversion $conversion, User $user): void
    {
        $isRejected = $conversion->status === StockConversionStatus::Rejected;
        if (! in_array($conversion->status, [StockConversionStatus::Draft, StockConversionStatus::Rejected], true)) {
            throw new \DomainException('Hanya konversi stok berstatus Draf atau Ditolak yang dapat dihapus.');
        }

        $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($user);
        if ($isRejected) {
            $this->inventorySodService->assertCanDeleteRejectedDocument(
                $user,
                $conversion->created_by,
                PermissionEnum::INVENTORY_CONVERSION_CREATE,
                PermissionEnum::INVENTORY_CONVERSION_DELETE,
                $business,
            );
        }

        $initiationType = $this->workflowPolicy->resolveInitiationType($conversion->initiation_type);
        $ownerOutletId = $this->workflowPolicy->resolveInitiatorOutletId(
            $initiationType,
            (string) $conversion->from_outlet_id,
            (string) $conversion->to_outlet_id,
        );
        $ownerLabel = $initiationType === StockInitiationType::PULL ? 'tujuan (peminta)' : 'asal';

        $this->assertUserHasOutletAccess(
            $user,
            $business,
            $isRejected
                ? "Anda tidak memiliki akses ke outlet {$ownerLabel} untuk menghapus dokumen konversi stok yang ditolak ini."
                : "Anda tidak memiliki akses ke outlet {$ownerLabel} untuk menghapus draf konversi stok ini.",
            $ownerOutletId
        );

        DB::transaction(function () use ($conversion, $user) {
            $this->reservationService()->release(
                StockReservationService::TYPE_CONVERSION,
                (string) $conversion->id,
            );
            $this->activityLogService->log($conversion, 'deleted', $user);
            $conversion->items()->delete();
            $conversion->lines()->delete();
            $conversion->delete();
        });
    }

    /**
     * Approve a pending-approval stock conversion.
     * - Opsi 1 (DIRECT): immediately deducts source & adds target -> Completed.
     * - Opsi 2 (WITH_RECEIPT): immediately deducts source -> WaitingReceipt.
     */
    public function approve(StockConversion $conversion, User $approver, array $fulfillmentData = []): StockConversion
    {
        $statusValue = $conversion->status instanceof StockConversionStatus
            ? $conversion->status->value
            : (string) $conversion->status;
        $initiationType = $this->workflowPolicy->resolveInitiationType($conversion->initiation_type);
        $isPull = $initiationType === StockInitiationType::PULL;

        if (! $this->workflowPolicy->canApproveOrRejectStatus($statusValue, $initiationType)) {
            throw new \DomainException($isPull
                ? 'Hanya permintaan konversi stok berstatus Diminta yang dapat divalidasi.'
                : 'Hanya konversi stok berstatus Pengajuan yang dapat disetujui.');
        }

        $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($approver);
        $this->assertUserHasOutletAccess(
            $approver,
            $business,
            'Anda tidak memiliki akses ke outlet asal untuk menyetujui konversi stok ini.',
            (string) $conversion->from_outlet_id
        );

        $this->inventorySodService->assertCanApproveConversion($conversion, $approver);

        return DB::transaction(function () use ($conversion, $approver, $business, $fulfillmentData, $isPull) {
            $conversion->load(['fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem', 'lines.inventoryItem']);

            $this->stockFreezeService->assertNotFrozen($conversion->fromOutlet);

            $isAdjusted = false;
            if ($isPull) {
                $isAdjusted = $this->applyConversionFulfillmentAdjustments($conversion, $business, $fulfillmentData);
            }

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
                    'is_adjusted' => $isAdjusted,
                ]);

                if ($isPull) {
                    $this->notifier()->notifyConversionEvent($conversion, 'fulfilled', $approver, [
                        'is_adjusted' => $isAdjusted,
                        'is_completed_direct' => true,
                    ]);
                }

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
                'is_adjusted' => $isAdjusted,
            ]);

            if ($isPull) {
                $this->notifier()->notifyConversionEvent($conversion, 'fulfilled', $approver, [
                    'is_adjusted' => $isAdjusted,
                    'is_completed_direct' => false,
                ]);
            }

            return $conversion->fresh();
        });
    }

    /**
     * Reject a pending-approval or requested stock conversion.
     */
    public function reject(StockConversion $conversion, string $notes, User $rejecter): StockConversion
    {
        $statusValue = $conversion->status instanceof StockConversionStatus
            ? $conversion->status->value
            : (string) $conversion->status;
        $initiationType = $this->workflowPolicy->resolveInitiationType($conversion->initiation_type);
        $isPull = $initiationType === StockInitiationType::PULL;

        if (! $this->workflowPolicy->canApproveOrRejectStatus($statusValue, $initiationType)) {
            throw new \DomainException($isPull
                ? 'Hanya permintaan konversi stok berstatus Diminta yang dapat ditolak.'
                : 'Hanya konversi stok berstatus Pengajuan yang dapat ditolak.');
        }

        $business = $conversion->relationLoaded('business') ? $conversion->business : $this->resolveBusiness($rejecter);
        $this->assertUserHasOutletAccess(
            $rejecter,
            $business,
            'Anda tidak memiliki akses ke outlet asal untuk menolak pengajuan konversi stok ini.',
            (string) $conversion->from_outlet_id
        );

        $this->inventorySodService->assertCanApproveConversion($conversion, $rejecter);

        return DB::transaction(function () use ($conversion, $notes, $rejecter, $isPull) {
            $this->reservationService()->release(
                StockReservationService::TYPE_CONVERSION,
                (string) $conversion->id,
            );

            $conversion->update([
                'status' => StockConversionStatus::Rejected,
                'requires_approval' => true,
                'rejected_by' => $rejecter->id,
                'rejected_at' => now(),
                'rejection_reason' => $notes,
                'approved_by' => null,
                'approved_at' => null,
            ]);

            $this->activityLogService->log($conversion, 'rejected', $rejecter, [
                'message' => $isPull ? 'Permintaan konversi stok ditolak' : 'Konversi stok ditolak',
                'notes' => $notes,
            ]);

            if ($isPull) {
                $this->notifier()->notifyConversionEvent($conversion, 'rejected', $rejecter, [
                    'reason' => $notes,
                ]);
            }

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
            $conversion->load(['business', 'fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem', 'lines.inventoryItem']);

            $business = $conversion->business ?? $conversion->toOutlet?->business ?? $receiver->business;
            $fromOutlet = $conversion->fromOutlet;
            $toOutlet = $conversion->toOutlet;

            $this->stockFreezeService->assertNotFrozen($fromOutlet);
            if ($toOutlet->id !== $fromOutlet->id) {
                $this->stockFreezeService->assertNotFrozen($toOutlet);
            }

            $hasDiscrepancy = false;

            if ($this->resolveConversionType($conversion) === StockConversionType::ONE_TO_ONE) {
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
                    if ($qtyDifference > InterOutletWorkflowPolicy::EPSILON) {
                        $hasDiscrepancy = true;
                    }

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
            } else {
                $linesMap = collect($receivedData['lines'] ?? [])->keyBy('id');
                $targetLines = $conversion->lines->where('role', StockConversionLineRole::TARGET)->values();
                $sourceNames = $conversion->lines
                    ->where('role', StockConversionLineRole::SOURCE)
                    ->map(fn (StockConversionLine $l) => $l->inventoryItem?->name)
                    ->filter()
                    ->implode(', ');
                $targetItemIds = $targetLines->pluck('inventory_item_id')->unique()->values();
                $targetBalances = $this->preloadBalances($toOutlet, $targetItemIds);

                foreach ($targetLines as $line) {
                    $input = $linesMap->get($line->id);
                    $targetQty = (float) $line->qty;
                    $qtyReceived = $input !== null ? (float) $input['qty_received'] : $targetQty;
                    $qtyReceived = max(0, min($qtyReceived, $targetQty));
                    $qtyDifference = max(0, $targetQty - $qtyReceived);
                    $diffReason = ($qtyDifference > 0 && $input) ? ($input['difference_reason'] ?? null) : null;
                    if ($qtyDifference > InterOutletWorkflowPolicy::EPSILON) {
                        $hasDiscrepancy = true;
                    }

                    $preloadedTarget = $targetBalances->get($line->inventory_item_id);
                    $targetStockBefore = (float) ($preloadedTarget?->current_stock ?? 0);
                    $targetUnitCost = (float) ($line->unit_cost ?? 0);

                    if ($qtyReceived > 0) {
                        $movement = $this->costingService->recordIncomingStock(
                            business: $business,
                            outlet: $toOutlet,
                            item: $line->inventoryItem,
                            qty: $qtyReceived,
                            unitCost: $targetUnitCost,
                            movementType: InventoryMovementType::ConversionIn,
                            reference: $conversion,
                            description: $this->buildIncomingDescription($conversion, $sourceNames ?: null),
                            user: $receiver,
                            preloadedBalance: $preloadedTarget
                        );
                        $targetStockAfter = (float) $movement->stock_after;
                    } else {
                        $targetStockAfter = $targetStockBefore;
                    }

                    $line->update([
                        'qty_received' => $qtyReceived,
                        'qty_difference' => $qtyDifference,
                        'difference_reason' => $diffReason,
                        'stock_before' => $targetStockBefore,
                        'stock_after' => $targetStockAfter,
                    ]);
                }
            }

            $conversion->update([
                'status' => StockConversionStatus::Completed,
                'received_by' => $receiver->id,
                'received_at' => now(),
            ]);

            $this->activityLogService->log($conversion, 'received', $receiver, [
                'message' => 'Barang hasil konversi stok telah diterima',
                'has_discrepancy' => $hasDiscrepancy,
            ]);

            if ($conversion->isPullRequest()) {
                $this->notifier()->notifyConversionEvent($conversion, 'received', $receiver, [
                    'has_discrepancy' => $hasDiscrepancy,
                ]);
            }

            return $conversion->fresh(['fromOutlet', 'toOutlet', 'items', 'lines']);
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
        } elseif ($conversion->status === StockConversionStatus::Requested) {
            $hasAny = $this->userHasOutletAccess($user, $business, (string) $conversion->from_outlet_id)
                || $this->userHasOutletAccess($user, $business, (string) $conversion->to_outlet_id);
            if (! $hasAny) {
                throw new AuthorizationException('Anda tidak memiliki akses ke outlet terkait untuk membatalkan permintaan konversi stok ini.');
            }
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
                'lines.inventoryItem.uom:id,name,code',
                'lines.inventoryItem.productItem.uom:id,name,code',
            ]);

            $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $user->business;
            $fromOutlet = $conversion->fromOutlet;
            $toOutlet = $conversion->toOutlet;
            $reasonSuffix = $reason ? ' - Alasan: '.$reason : '';
            $isOneToOne = $this->resolveConversionType($conversion) === StockConversionType::ONE_TO_ONE;

            // Release any active reservations (e.g. Requested / PendingApproval) inside the same transaction.
            $this->reservationService()->release(
                StockReservationService::TYPE_CONVERSION,
                (string) $conversion->id,
            );

            // WaitingReceipt: source already deducted, target not yet received -> return source stock
            if ($conversion->status === StockConversionStatus::WaitingReceipt) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);

                if ($isOneToOne) {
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
                } else {
                    $sourceLines = $conversion->lines->where('role', StockConversionLineRole::SOURCE);
                    $sourceItemIds = $sourceLines->pluck('inventory_item_id')->unique()->values();
                    $sourceBalances = $this->preloadBalances($fromOutlet, $sourceItemIds);

                    foreach ($sourceLines as $line) {
                        $sourceQty = (float) $line->qty;
                        if ($sourceQty > 0) {
                            $this->costingService->recordIncomingStock(
                                business: $business,
                                outlet: $fromOutlet,
                                item: $line->inventoryItem,
                                qty: $sourceQty,
                                unitCost: (float) ($line->unit_cost ?? 0),
                                movementType: InventoryMovementType::ConversionIn,
                                reference: $conversion,
                                description: 'Void Konversi Stok '.$conversion->conversion_number.$reasonSuffix,
                                user: $user,
                                preloadedBalance: $sourceBalances->get($line->inventory_item_id)
                            );
                        }
                    }
                }
            }

            // Completed: check anti-negative stock on target outlet, then symmetric reversal
            if ($conversion->status === StockConversionStatus::Completed) {
                $this->stockFreezeService->assertNotFrozen($fromOutlet);
                if ($toOutlet->id !== $fromOutlet->id) {
                    $this->stockFreezeService->assertNotFrozen($toOutlet);
                }

                if ($isOneToOne) {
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

                    $voidDemands = [];
                    foreach ($conversion->items as $item) {
                        $qtyReceived = (float) $item->qty_received;
                        if ($qtyReceived > 0 && $item->target_inventory_item_id) {
                            $voidDemands[] = new StockDemandItem(
                                inventoryItemId: (string) $item->target_inventory_item_id,
                                qty: $qtyReceived,
                                name: (string) ($item->targetInventoryItem?->name ?? 'Barang'),
                                uomName: $item->targetInventoryItem?->uom?->name,
                                trackInventory: true,
                            );
                        }
                    }

                    if ($voidDemands !== []) {
                        $this->stockAvailabilityService->assertAvailable(
                            outlet: $toOutlet,
                            demands: $voidDemands,
                            lock: true,
                            preloadedBalances: $targetBalances,
                            respectNegativeSetting: true,
                            errorPrefix: "Konversi stok tidak dapat dibatalkan karena stok fisik di {$toOutlet->name} tidak mencukupi",
                        );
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
                } else {
                    $sourceLines = $conversion->lines->where('role', StockConversionLineRole::SOURCE);
                    $targetLines = $conversion->lines->where('role', StockConversionLineRole::TARGET);
                    $sourceItemIds = $sourceLines->pluck('inventory_item_id')->unique()->values();
                    $targetItemIds = $targetLines->pluck('inventory_item_id')->unique()->values();

                    if ($toOutlet->id === $fromOutlet->id) {
                        $allIds = $sourceItemIds->merge($targetItemIds)->unique()->values();
                        $sourceBalances = $this->preloadBalances($fromOutlet, $allIds);
                        $targetBalances = $sourceBalances;
                    } else {
                        $sourceBalances = $this->preloadBalances($fromOutlet, $sourceItemIds);
                        $targetBalances = $this->preloadBalances($toOutlet, $targetItemIds);
                    }

                    $voidDemands = [];
                    foreach ($targetLines as $line) {
                        $qtyReceived = (float) $line->qty_received;
                        if ($qtyReceived > 0 && $line->inventory_item_id) {
                            $voidDemands[] = new StockDemandItem(
                                inventoryItemId: (string) $line->inventory_item_id,
                                qty: $qtyReceived,
                                name: (string) ($line->inventoryItem?->name ?? 'Barang'),
                                uomName: $line->inventoryItem?->uom?->name,
                                trackInventory: true,
                            );
                        }
                    }

                    if ($voidDemands !== []) {
                        $this->stockAvailabilityService->assertAvailable(
                            outlet: $toOutlet,
                            demands: $voidDemands,
                            lock: true,
                            preloadedBalances: $targetBalances,
                            respectNegativeSetting: true,
                            errorPrefix: "Konversi stok tidak dapat dibatalkan karena stok fisik di {$toOutlet->name} tidak mencukupi",
                        );
                    }

                    foreach ($targetLines as $line) {
                        $qtyReceived = (float) $line->qty_received;
                        if ($qtyReceived > 0) {
                            $this->costingService->recordOutgoingStock(
                                business: $business,
                                outlet: $toOutlet,
                                item: $line->inventoryItem,
                                qty: $qtyReceived,
                                movementType: InventoryMovementType::ConversionOut,
                                reference: $conversion,
                                description: 'Void Konversi Masuk '.$conversion->conversion_number.$reasonSuffix,
                                user: $user,
                                preloadedBalance: $targetBalances->get($line->inventory_item_id)
                            );
                        }
                    }

                    foreach ($sourceLines as $line) {
                        $sourceQty = (float) $line->qty;
                        if ($sourceQty > 0) {
                            $this->costingService->recordIncomingStock(
                                business: $business,
                                outlet: $fromOutlet,
                                item: $line->inventoryItem,
                                qty: $sourceQty,
                                unitCost: (float) ($line->unit_cost ?? 0),
                                movementType: InventoryMovementType::ConversionIn,
                                reference: $conversion,
                                description: 'Void Konversi Keluar '.$conversion->conversion_number.$reasonSuffix,
                                user: $user,
                                preloadedBalance: $sourceBalances->get($line->inventory_item_id)
                            );
                        }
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
        $conversionType = $this->resolveConversionType($conversion);

        if ($conversionType === StockConversionType::ONE_TO_ONE) {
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
                $allIds = $sourceItemIds->merge($targetItemIds)->unique()->values();
                $multiBalances = $this->stockAvailabilityService->lockMultipleOutletBalances(
                    [$fromOutlet->id, $toOutlet->id],
                    $allIds,
                );
                $sourceBalances = $sourceItemIds->mapWithKeys(fn ($id) => [$id => $multiBalances->get("{$fromOutlet->id}:{$id}")])->filter();
                $targetBalances = $targetItemIds->mapWithKeys(fn ($id) => [$id => $multiBalances->get("{$toOutlet->id}:{$id}")])->filter();
            }

            // Release any reservation held by this document before validating final source stock.
            $this->reservationService()->release(
                StockReservationService::TYPE_CONVERSION,
                (string) $conversion->id,
                $sourceBalances,
            );

            // Aggregate and validate ALL source demands upfront (single 422 with all shortages).
            $this->stockAvailabilityService->assertAvailable(
                outlet: $fromOutlet,
                demands: $this->reservationService()->extractConversionSourceDemands($conversion),
                lock: false,
                preloadedBalances: $sourceBalances,
                respectNegativeSetting: true,
                errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk konversi",
            );

            foreach ($conversion->items as $item) {
                $sourceQty = (float) $item->source_qty;
                $targetQty = (float) $item->target_qty;

                $preloadedSource = $sourceBalances->get($item->source_inventory_item_id);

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

            return;
        }

        $conversion->load(['business', 'fromOutlet', 'toOutlet', 'lines.inventoryItem.productItem']);
        $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $actor->business;
        $fromOutlet = $conversion->fromOutlet;
        $toOutlet = $conversion->toOutlet;

        $sourceLines = $conversion->lines->where('role', StockConversionLineRole::SOURCE)->values();
        $targetLines = $conversion->lines->where('role', StockConversionLineRole::TARGET)->values();

        $sourceItemIds = $sourceLines->pluck('inventory_item_id')->unique()->values();
        $targetItemIds = $targetLines->pluck('inventory_item_id')->unique()->values();

        if ($fromOutlet->id === $toOutlet->id) {
            $allIds = $sourceItemIds->merge($targetItemIds)->unique()->values();
            $sourceBalances = $this->preloadBalances($fromOutlet, $allIds);
            $targetBalances = $sourceBalances;
        } else {
            $allIds = $sourceItemIds->merge($targetItemIds)->unique()->values();
            $multiBalances = $this->stockAvailabilityService->lockMultipleOutletBalances(
                [$fromOutlet->id, $toOutlet->id],
                $allIds,
            );
            $sourceBalances = $sourceItemIds->mapWithKeys(fn ($id) => [$id => $multiBalances->get("{$fromOutlet->id}:{$id}")])->filter();
            $targetBalances = $targetItemIds->mapWithKeys(fn ($id) => [$id => $multiBalances->get("{$toOutlet->id}:{$id}")])->filter();
        }

        // Release any reservation held by this document before validating final source stock.
        $this->reservationService()->release(
            StockReservationService::TYPE_CONVERSION,
            (string) $conversion->id,
            $sourceBalances,
        );

        $this->stockAvailabilityService->assertAvailable(
            outlet: $fromOutlet,
            demands: $this->reservationService()->extractConversionSourceDemands($conversion),
            lock: false,
            preloadedBalances: $sourceBalances,
            respectNegativeSetting: true,
            errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk konversi",
        );

        $targetNames = $targetLines->map(fn (StockConversionLine $l) => $l->inventoryItem?->name)->filter()->implode(', ');
        $sourceNames = $sourceLines->map(fn (StockConversionLine $l) => $l->inventoryItem?->name)->filter()->implode(', ');

        $totalSourceCost = 0.0;
        foreach ($sourceLines as $sourceLine) {
            $sourceQty = (float) $sourceLine->qty;
            $preloadedSource = $sourceBalances->get($sourceLine->inventory_item_id);

            $outResult = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $fromOutlet,
                item: $sourceLine->inventoryItem,
                qty: $sourceQty,
                movementType: InventoryMovementType::ConversionOut,
                reference: $conversion,
                description: $this->buildOutgoingDescription($conversion, $targetNames ?: null),
                user: $actor,
                preloadedBalance: $preloadedSource
            );

            $lineTotalCost = (float) $outResult['total_cogs'];
            $totalSourceCost += $lineTotalCost;

            $sourceLine->update([
                'unit_cost' => (float) $outResult['unit_cogs'],
                'total_cost' => $lineTotalCost,
                'stock_before' => (float) $outResult['movement']->stock_before,
                'stock_after' => (float) $outResult['movement']->stock_after,
            ]);
        }

        if ($conversionType === StockConversionType::MANY_TO_ONE) {
            /** @var StockConversionLine $targetLine */
            $targetLine = $targetLines->first();
            $targetQty = (float) $targetLine->qty;
            $targetUnitCost = $targetQty > 0 ? ($totalSourceCost / $targetQty) : 0.0;
            $preloadedTarget = $targetBalances->get($targetLine->inventory_item_id);

            $inMovement = $this->costingService->recordIncomingStock(
                business: $business,
                outlet: $toOutlet,
                item: $targetLine->inventoryItem,
                qty: $targetQty,
                unitCost: $targetUnitCost,
                movementType: InventoryMovementType::ConversionIn,
                reference: $conversion,
                description: $this->buildIncomingDescription($conversion, $sourceNames ?: null),
                user: $actor,
                preloadedBalance: $preloadedTarget
            );

            $targetLine->update([
                'cost_allocation_ratio' => 1.0,
                'unit_cost' => $targetUnitCost,
                'total_cost' => $totalSourceCost,
                'qty_received' => $targetQty,
                'qty_difference' => 0,
                'stock_before' => (float) $inMovement->stock_before,
                'stock_after' => (float) $inMovement->stock_after,
            ]);

            return;
        }

        // ONE_TO_MANY: allocate totalSourceCost across target lines using PSAK 14 weights
        /** @var StockConversionLine $singleSource */
        $singleSource = $sourceLines->first();
        $allocResult = $this->computeOneToManyAllocations($conversion, $singleSource, $targetLines, $toOutlet, $totalSourceCost);

        if ($allocResult['yield_percentage'] !== null) {
            $conversion->update(['yield_percentage' => $allocResult['yield_percentage']]);
        }

        foreach ($targetLines as $targetLine) {
            $alloc = $allocResult['allocations'][$targetLine->id];
            $targetQty = (float) $targetLine->qty;
            $preloadedTarget = $targetBalances->get($targetLine->inventory_item_id);

            $inMovement = $this->costingService->recordIncomingStock(
                business: $business,
                outlet: $toOutlet,
                item: $targetLine->inventoryItem,
                qty: $targetQty,
                unitCost: $alloc['unit_cost'],
                movementType: InventoryMovementType::ConversionIn,
                reference: $conversion,
                description: $this->buildIncomingDescription($conversion, $singleSource->inventoryItem?->name),
                user: $actor,
                preloadedBalance: $preloadedTarget
            );

            $targetLine->update([
                'reference_price' => $alloc['reference_price'],
                'cost_allocation_ratio' => $alloc['ratio'],
                'unit_cost' => $alloc['unit_cost'],
                'total_cost' => $alloc['total_cost'],
                'qty_received' => $targetQty,
                'qty_difference' => 0,
                'stock_before' => (float) $inMovement->stock_before,
                'stock_after' => (float) $inMovement->stock_after,
            ]);
        }
    }

    /**
     * Execute Opsi 2 (WITH_RECEIPT) step 1: deduct source item & snapshot target_unit_cost.
     */
    protected function applySourceDeduction(StockConversion $conversion, User $actor): void
    {
        $conversionType = $this->resolveConversionType($conversion);

        if ($conversionType === StockConversionType::ONE_TO_ONE) {
            $conversion->load(['business', 'fromOutlet', 'toOutlet', 'items.sourceInventoryItem', 'items.targetInventoryItem']);
            $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $actor->business;
            $fromOutlet = $conversion->fromOutlet;

            $sourceItemIds = $conversion->items->pluck('source_inventory_item_id')->unique()->values();
            $sourceBalances = $this->preloadBalances($fromOutlet, $sourceItemIds);

            $this->reservationService()->release(
                StockReservationService::TYPE_CONVERSION,
                (string) $conversion->id,
                $sourceBalances,
            );

            $this->stockAvailabilityService->assertAvailable(
                outlet: $fromOutlet,
                demands: $this->reservationService()->extractConversionSourceDemands($conversion),
                lock: false,
                preloadedBalances: $sourceBalances,
                respectNegativeSetting: true,
                errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk konversi",
            );

            foreach ($conversion->items as $item) {
                $sourceQty = (float) $item->source_qty;
                $targetQty = (float) $item->target_qty;

                $preloadedSource = $sourceBalances->get($item->source_inventory_item_id);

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

            return;
        }

        $conversion->load(['business', 'fromOutlet', 'toOutlet', 'lines.inventoryItem.productItem']);
        $business = $conversion->business ?? $conversion->fromOutlet?->business ?? $actor->business;
        $fromOutlet = $conversion->fromOutlet;
        $toOutlet = $conversion->toOutlet;

        $sourceLines = $conversion->lines->where('role', StockConversionLineRole::SOURCE)->values();
        $targetLines = $conversion->lines->where('role', StockConversionLineRole::TARGET)->values();
        $sourceItemIds = $sourceLines->pluck('inventory_item_id')->unique()->values();
        $sourceBalances = $this->preloadBalances($fromOutlet, $sourceItemIds);

        $this->reservationService()->release(
            StockReservationService::TYPE_CONVERSION,
            (string) $conversion->id,
            $sourceBalances,
        );

        $this->stockAvailabilityService->assertAvailable(
            outlet: $fromOutlet,
            demands: $this->reservationService()->extractConversionSourceDemands($conversion),
            lock: false,
            preloadedBalances: $sourceBalances,
            respectNegativeSetting: true,
            errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk konversi",
        );

        $targetNames = $targetLines->map(fn (StockConversionLine $l) => $l->inventoryItem?->name)->filter()->implode(', ');

        $totalSourceCost = 0.0;
        foreach ($sourceLines as $sourceLine) {
            $sourceQty = (float) $sourceLine->qty;
            $preloadedSource = $sourceBalances->get($sourceLine->inventory_item_id);

            $outResult = $this->costingService->recordOutgoingStock(
                business: $business,
                outlet: $fromOutlet,
                item: $sourceLine->inventoryItem,
                qty: $sourceQty,
                movementType: InventoryMovementType::ConversionOut,
                reference: $conversion,
                description: $this->buildOutgoingDescription($conversion, $targetNames ?: null),
                user: $actor,
                preloadedBalance: $preloadedSource
            );

            $lineTotalCost = (float) $outResult['total_cogs'];
            $totalSourceCost += $lineTotalCost;

            $sourceLine->update([
                'unit_cost' => (float) $outResult['unit_cogs'],
                'total_cost' => $lineTotalCost,
                'stock_before' => (float) $outResult['movement']->stock_before,
                'stock_after' => (float) $outResult['movement']->stock_after,
            ]);
        }

        if ($conversionType === StockConversionType::MANY_TO_ONE) {
            /** @var StockConversionLine $targetLine */
            $targetLine = $targetLines->first();
            $targetQty = (float) $targetLine->qty;
            $targetUnitCost = $targetQty > 0 ? ($totalSourceCost / $targetQty) : 0.0;

            $targetLine->update([
                'cost_allocation_ratio' => 1.0,
                'unit_cost' => $targetUnitCost,
                'total_cost' => $totalSourceCost,
                'qty_received' => 0,
                'qty_difference' => 0,
            ]);

            return;
        }

        /** @var StockConversionLine $singleSource */
        $singleSource = $sourceLines->first();
        $allocResult = $this->computeOneToManyAllocations($conversion, $singleSource, $targetLines, $toOutlet, $totalSourceCost);

        if ($allocResult['yield_percentage'] !== null) {
            $conversion->update(['yield_percentage' => $allocResult['yield_percentage']]);
        }

        foreach ($targetLines as $targetLine) {
            $alloc = $allocResult['allocations'][$targetLine->id];
            $targetLine->update([
                'reference_price' => $alloc['reference_price'],
                'cost_allocation_ratio' => $alloc['ratio'],
                'unit_cost' => $alloc['unit_cost'],
                'total_cost' => $alloc['total_cost'],
                'qty_received' => 0,
                'qty_difference' => 0,
            ]);
        }
    }

    protected function syncLines(StockConversion $conversion, array $sources, array $targets, bool $replace = false, bool $snapshotRequestedQty = false): void
    {
        if ($replace) {
            $conversion->lines()->delete();
        }

        $rows = [];
        $order = 0;

        foreach ($sources as $line) {
            $qty = (float) $line['qty'];
            $rows[] = [
                'id' => (string) Str::uuid(),
                'stock_conversion_id' => $conversion->id,
                'role' => StockConversionLineRole::SOURCE->value,
                'sort_order' => $order++,
                'inventory_item_id' => $line['inventory_item_id'],
                'qty' => $qty,
                'qty_requested' => $snapshotRequestedQty ? $qty : null,
                'conversion_factor' => null,
                'qty_received' => 0,
                'qty_difference' => 0,
                'notes' => filled($line['notes'] ?? null) ? $line['notes'] : null,
                'fulfillment_note' => null,
            ];
        }

        $order = 0;
        foreach ($targets as $line) {
            $qty = (float) $line['qty'];
            $rows[] = [
                'id' => (string) Str::uuid(),
                'stock_conversion_id' => $conversion->id,
                'role' => StockConversionLineRole::TARGET->value,
                'sort_order' => $order++,
                'inventory_item_id' => $line['inventory_item_id'],
                'qty' => $qty,
                'qty_requested' => $snapshotRequestedQty ? $qty : null,
                'conversion_factor' => isset($line['conversion_factor']) && (float) $line['conversion_factor'] > 0
                    ? (float) $line['conversion_factor']
                    : null,
                'qty_received' => 0,
                'qty_difference' => 0,
                'notes' => filled($line['notes'] ?? null) ? $line['notes'] : null,
                'fulfillment_note' => null,
            ];
        }

        if ($rows !== []) {
            StockConversionLine::insert($rows);
        }
    }

    protected function syncItems(StockConversion $conversion, array $items, User $user, bool $replace = false, bool $snapshotRequestedQty = false): void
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

            $sourceQty = (float) $itemData['source_qty'];
            $targetQty = (float) $itemData['target_qty'];

            $rowsToInsert[] = [
                'id' => (string) Str::uuid(),
                'stock_conversion_id' => $conversion->id,
                'template_id' => $templateId,
                'source_inventory_item_id' => $itemData['source_inventory_item_id'],
                'target_inventory_item_id' => $itemData['target_inventory_item_id'],
                'source_qty' => $sourceQty,
                'requested_source_qty' => $snapshotRequestedQty ? $sourceQty : null,
                'target_qty' => $targetQty,
                'requested_target_qty' => $snapshotRequestedQty ? $targetQty : null,
                'qty_received' => 0,
                'qty_difference' => 0,
                'notes' => filled($itemData['notes'] ?? null) ? $itemData['notes'] : null,
                'fulfillment_note' => null,
            ];
        }

        if ($rowsToInsert !== []) {
            StockConversionItem::insert($rowsToInsert);
        }
    }

    /**
     * Apply optional warehouse quantity adjustments for Pull stock conversion requests.
     *
     * @param  array<string, mixed>  $fulfillmentData
     */
    protected function applyConversionFulfillmentAdjustments(
        StockConversion $conversion,
        ?Business $business,
        array $fulfillmentData,
    ): bool {
        $allowPartial = $business?->isConversionPartialFulfillmentEnabled() ?? false;
        $isAdjusted = false;

        if ($this->resolveConversionType($conversion) === StockConversionType::ONE_TO_ONE) {
            if (empty($fulfillmentData['items']) || ! is_array($fulfillmentData['items'])) {
                return false;
            }

            $itemsMap = collect($fulfillmentData['items'])->keyBy('id');
            foreach ($conversion->items as $item) {
                $input = $itemsMap->get($item->id);
                if (! $input) {
                    continue;
                }

                $reqSrc = (float) ($item->requested_source_qty ?? $item->source_qty);
                $reqTgt = (float) ($item->requested_target_qty ?? $item->target_qty);
                $newSrc = (float) $input['source_qty'];
                $newTgt = (float) $input['target_qty'];

                $this->workflowPolicy->assertFulfillmentQtyValid($reqSrc, $newSrc, $allowPartial, (string) ($item->sourceInventoryItem?->name ?? 'Barang Sumber'));
                $this->workflowPolicy->assertFulfillmentQtyValid($reqTgt, $newTgt, $allowPartial, (string) ($item->targetInventoryItem?->name ?? 'Barang Tujuan'));

                if (abs($newSrc - $reqSrc) > InterOutletWorkflowPolicy::EPSILON || abs($newTgt - $reqTgt) > InterOutletWorkflowPolicy::EPSILON) {
                    $isAdjusted = true;
                }

                $item->source_qty = $newSrc;
                $item->target_qty = $newTgt;
                $item->requested_source_qty = $reqSrc;
                $item->requested_target_qty = $reqTgt;
                if (array_key_exists('fulfillment_note', $input)) {
                    $item->fulfillment_note = filled($input['fulfillment_note']) ? (string) $input['fulfillment_note'] : null;
                }
                $item->save();
            }

            return $isAdjusted;
        }

        if (empty($fulfillmentData['lines']) || ! is_array($fulfillmentData['lines'])) {
            return false;
        }

        $linesMap = collect($fulfillmentData['lines'])->keyBy('id');
        foreach ($conversion->lines as $line) {
            $input = $linesMap->get($line->id);
            if (! $input) {
                continue;
            }

            $reqQty = (float) ($line->qty_requested ?? $line->qty);
            $newQty = (float) $input['qty'];

            $this->workflowPolicy->assertFulfillmentQtyValid($reqQty, $newQty, $allowPartial, (string) ($line->inventoryItem?->name ?? 'Barang'));

            if (abs($newQty - $reqQty) > InterOutletWorkflowPolicy::EPSILON) {
                $isAdjusted = true;
            }

            $line->qty = $newQty;
            $line->qty_requested = $reqQty;
            if (array_key_exists('fulfillment_note', $input)) {
                $line->fulfillment_note = filled($input['fulfillment_note']) ? (string) $input['fulfillment_note'] : null;
            }
            $line->save();
        }

        return $isAdjusted;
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
        $initiationType = $this->workflowPolicy->resolveInitiationType($conversion->initiation_type);
        $isPull = $initiationType === StockInitiationType::PULL;
        $hasInitiatorAccess = $isPull ? $hasToAccess : $hasFromAccess;
        $statusValue = $status?->value ?? (string) $conversion->status;

        $canView = $user->can(PermissionEnum::INVENTORY_CONVERSION_VIEW->value) && ($hasFromAccess || $hasToAccess);

        $canEdit = match ($status) {
            StockConversionStatus::Draft => $user->can(PermissionEnum::INVENTORY_CONVERSION_UPDATE->value) && $hasInitiatorAccess,
            StockConversionStatus::Rejected => $hasInitiatorAccess && $this->inventorySodService->canEditRejectedDocument(
                $user,
                $conversion->created_by,
                PermissionEnum::INVENTORY_CONVERSION_CREATE,
                PermissionEnum::INVENTORY_CONVERSION_UPDATE,
                $business,
            ),
            default => false,
        };

        $canDelete = match ($status) {
            StockConversionStatus::Draft => $user->can(PermissionEnum::INVENTORY_CONVERSION_DELETE->value) && $hasInitiatorAccess,
            StockConversionStatus::Rejected => $hasInitiatorAccess && $this->inventorySodService->canDeleteRejectedDocument(
                $user,
                $conversion->created_by,
                PermissionEnum::INVENTORY_CONVERSION_CREATE,
                PermissionEnum::INVENTORY_CONVERSION_DELETE,
                $business,
            ),
            default => false,
        };

        $sodSupervision = $business !== null && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_conversion');
        $canBypassSod = $business !== null && $this->inventorySodService->canBypass($business, $user);

        $hasApprovePerm = $this->workflowPolicy->hasValidationPermission(
            $user,
            $sodSupervision,
            PermissionEnum::INVENTORY_CONVERSION_VALIDATE,
            PermissionEnum::INVENTORY_CONVERSION_UPDATE,
        );

        $notSelfCreatorForApprove = ! $sodSupervision || $canBypassSod || $conversion->created_by !== $user->id;
        $canValidateStatus = $this->workflowPolicy->canApproveOrRejectStatus($statusValue, $initiationType);

        $canApprove = $canValidateStatus
            && $hasFromAccess
            && $hasApprovePerm
            && $notSelfCreatorForApprove;

        $canReject = $canValidateStatus
            && $hasFromAccess
            && $hasApprovePerm
            && $notSelfCreatorForApprove;

        $sodReceive = $business !== null && $this->inventorySodService->isSupervisionEnabledFor($business, 'stock_conversion_receive');
        $notSelfCreatorForReceive = ! $sodReceive || $canBypassSod || ($isPull
            ? $conversion->approved_by !== $user->id
            : $conversion->created_by !== $user->id);
        $canReceive = $status === StockConversionStatus::WaitingReceipt
            && $hasToAccess
            && $user->can(PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value)
            && $notSelfCreatorForReceive;

        $hasVoidPerm = $user->can(PermissionEnum::INVENTORY_CONVERSION_DELETE->value)
            || $user->can(PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value);
        $hasVoidOutletAccess = match ($status) {
            StockConversionStatus::Requested => $hasFromAccess || $hasToAccess,
            StockConversionStatus::PendingApproval, StockConversionStatus::WaitingReceipt => $hasFromAccess,
            StockConversionStatus::Completed => $isCross ? ($hasFromAccess && $hasToAccess) : $hasFromAccess,
            default => false,
        };

        $allowPartial = $business?->isConversionPartialFulfillmentEnabled() ?? false;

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
     * Force WITH_RECEIPT whenever initiator lacks access to counterparty outlet in a cross-outlet conversion.
     */
    protected function resolveEffectiveConversionMode(
        Business $business,
        Outlet $fromOutlet,
        Outlet $toOutlet,
        User $user,
        StockInitiationType $initiationType = StockInitiationType::PUSH,
    ): StockConversionMode {
        if ($fromOutlet->id !== $toOutlet->id) {
            $counterpartyId = $initiationType === StockInitiationType::PULL ? $fromOutlet->id : $toOutlet->id;
            if (! $this->userHasOutletAccess($user, $business, $counterpartyId)) {
                return StockConversionMode::WITH_RECEIPT;
            }
        }

        return $business->getStockConversionMode();
    }

    /**
     * @return array{0: Outlet, 1: Outlet}
     */
    protected function resolveAndValidateOutlets(
        Business $business,
        string $fromOutletId,
        string $toOutletId,
        User $user,
        StockInitiationType $initiationType = StockInitiationType::PUSH,
    ): array {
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

        $this->workflowPolicy->assertRequestAllowed(
            $business,
            'stock_conversion',
            $initiationType,
            $fromOutlet->id !== $toOutlet->id,
        );

        if ($initiationType === StockInitiationType::PULL) {
            $this->assertUserHasOutletAccess(
                $user,
                $business,
                'Anda tidak memiliki akses ke outlet tujuan (peminta) yang dipilih.',
                $toOutlet->id
            );
        } else {
            $this->assertUserHasOutletAccess(
                $user,
                $business,
                'Anda tidak memiliki akses ke outlet asal yang dipilih.',
                $fromOutlet->id
            );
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
     * Validate multi-type (Many-to-One / One-to-Many) source & target lines.
     */
    protected function assertValidMultiTypeLines(
        Business $business,
        Outlet $fromOutlet,
        Outlet $toOutlet,
        StockConversionType $conversionType,
        ?StockConversionAllocationMethod $allocationMethod,
        array $sources,
        array $targets,
    ): void {
        if ($conversionType === StockConversionType::MANY_TO_ONE) {
            if (count($sources) < 2 || count($targets) !== 1) {
                throw new \InvalidArgumentException('Konversi Banyak-ke-1 membutuhkan minimal 2 barang sumber dan tepat 1 barang tujuan.');
            }
        } elseif ($conversionType === StockConversionType::ONE_TO_MANY) {
            if (count($sources) !== 1 || count($targets) < 2) {
                throw new \InvalidArgumentException('Konversi 1-ke-Banyak membutuhkan tepat 1 barang sumber dan minimal 2 barang tujuan.');
            }
        }

        $sourceIds = array_map(fn (array $row) => (string) ($row['inventory_item_id'] ?? ''), $sources);
        $targetIds = array_map(fn (array $row) => (string) ($row['inventory_item_id'] ?? ''), $targets);

        if (count($sourceIds) !== count(array_unique($sourceIds))) {
            throw new \InvalidArgumentException('Barang sumber tidak boleh duplikat dalam satu dokumen.');
        }
        if (count($targetIds) !== count(array_unique($targetIds))) {
            throw new \InvalidArgumentException('Barang tujuan tidak boleh duplikat dalam satu dokumen.');
        }
        if (array_intersect($sourceIds, $targetIds) !== []) {
            throw new \InvalidArgumentException('Barang sumber dan barang tujuan tidak boleh sama.');
        }

        foreach ($sources as $row) {
            if ((float) ($row['qty'] ?? 0) <= 0) {
                throw new \InvalidArgumentException('Kuantitas barang sumber harus lebih besar dari 0.');
            }
        }

        foreach ($targets as $row) {
            if ((float) ($row['qty'] ?? 0) <= 0) {
                throw new \InvalidArgumentException('Kuantitas barang tujuan harus lebih besar dari 0.');
            }
            if ($conversionType === StockConversionType::ONE_TO_MANY
                && $allocationMethod === StockConversionAllocationMethod::CONVERSION_FACTOR
                && (float) ($row['conversion_factor'] ?? 0) <= 0) {
                throw new \InvalidArgumentException('Faktor rasio (1 : X) wajib diisi dan lebih besar dari 0 untuk setiap barang tujuan.');
            }
        }

        $allItemIds = collect(array_merge($sourceIds, $targetIds))->unique()->values();
        $inventoryItems = InventoryItem::query()
            ->select(['id', 'business_id', 'product_item_id', 'uom_id', 'name'])
            ->where('business_id', $business->id)
            ->whereIn('id', $allItemIds)
            ->with('productItem:id,product_id,item_type,track_inventory')
            ->get()
            ->keyBy('id');

        if ($inventoryItems->count() < $allItemIds->count()) {
            throw new \InvalidArgumentException('Ada barang sumber atau barang tujuan yang tidak valid untuk bisnismu.');
        }

        $targetProductIds = collect($targetIds)
            ->map(fn (string $id) => $inventoryItems->get($id)?->productItem?->product_id)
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

        foreach ($targetIds as $targetId) {
            $targetItem = $inventoryItems->get($targetId);
            $targetProductItem = $targetItem?->productItem;
            $isRawMaterial = $targetProductItem && $targetProductItem->item_type === 'raw_material';

            if (! $isRawMaterial) {
                $targetProductId = $targetProductItem?->product_id;
                if (! $targetProductId || ! $enabledTargetProductIds->has($targetProductId)) {
                    throw new \DomainException("Barang tujuan '{$targetItem->name}' belum diaktifkan pada katalog outlet {$toOutlet->name}.");
                }
            }
        }
    }

    protected function resolveConversionType(StockConversion $conversion): StockConversionType
    {
        if ($conversion->conversion_type instanceof StockConversionType) {
            return $conversion->conversion_type;
        }

        return StockConversionType::tryFrom((string) ($conversion->conversion_type ?? StockConversionType::ONE_TO_ONE->value))
            ?? StockConversionType::ONE_TO_ONE;
    }

    protected function computePreviewYieldPercentage(
        ?StockConversionAllocationMethod $allocationMethod,
        array $sources,
        array $targets,
    ): ?float {
        if ($allocationMethod !== StockConversionAllocationMethod::CONVERSION_FACTOR) {
            return null;
        }

        $sourceQty = (float) ($sources[0]['qty'] ?? 0);
        if ($sourceQty <= 0) {
            return null;
        }

        $totalEquivalent = 0.0;
        foreach ($targets as $target) {
            $qty = (float) ($target['qty'] ?? 0);
            $factor = (float) ($target['conversion_factor'] ?? 0);
            if ($qty > 0 && $factor > 0) {
                $totalEquivalent += ($qty / $factor);
            }
        }

        return round(($totalEquivalent / $sourceQty) * 100, 2);
    }

    /**
     * Compute PSAK 14 cost allocation across One-to-Many target lines with exact residual absorption.
     *
     * @param  Collection<int, StockConversionLine>  $targetLines
     * @return array{yield_percentage: ?float, allocations: array<string, array{ratio: float, total_cost: float, unit_cost: float, reference_price: ?float}>}
     */
    protected function computeOneToManyAllocations(
        StockConversion $conversion,
        StockConversionLine $sourceLine,
        Collection $targetLines,
        Outlet $toOutlet,
        float $totalSourceCost,
    ): array {
        $method = $conversion->allocation_method instanceof StockConversionAllocationMethod
            ? $conversion->allocation_method
            : (StockConversionAllocationMethod::tryFrom((string) ($conversion->allocation_method ?? '')) ?? StockConversionAllocationMethod::CONVERSION_FACTOR);

        $weights = [];
        $referencePrices = [];
        $yieldPercentage = null;

        if ($method === StockConversionAllocationMethod::CONVERSION_FACTOR) {
            $totalEquivalent = 0.0;
            foreach ($targetLines as $line) {
                $qty = (float) $line->qty;
                $factor = (float) ($line->conversion_factor ?? 0);
                $eq = ($qty > 0 && $factor > 0) ? ($qty / $factor) : $qty;
                $weights[$line->id] = $eq;
                $referencePrices[$line->id] = null;
                $totalEquivalent += $eq;
            }

            if ((float) $sourceLine->qty > 0) {
                $yieldPercentage = round(($totalEquivalent / (float) $sourceLine->qty) * 100, 2);
            }
        } else {
            $pricesByItemId = $this->resolveOutletSellingPricesForLines($targetLines, $toOutlet->id);
            $totalSalesValue = 0.0;

            foreach ($targetLines as $line) {
                $price = (float) ($pricesByItemId[$line->inventory_item_id] ?? 0.0);
                $referencePrices[$line->id] = $price > 0 ? $price : null;
                $salesVal = (float) $line->qty * $price;
                $weights[$line->id] = $salesVal;
                $totalSalesValue += $salesVal;
            }

            // Fallback to proportional qty when all targets have no selling price (e.g. raw materials)
            if ($totalSalesValue <= 0) {
                foreach ($targetLines as $line) {
                    $weights[$line->id] = (float) $line->qty;
                }
            }
        }

        $totalWeight = array_sum($weights);
        if ($totalWeight <= 0) {
            $count = max(1, $targetLines->count());
            foreach ($targetLines as $line) {
                $weights[$line->id] = 1.0;
            }
            $totalWeight = (float) $count;
        }

        // Largest-weight line absorbs rounding residual so sum(target total_cost) === totalSourceCost
        $maxLineId = $targetLines->first()->id;
        $maxWeight = -1.0;
        foreach ($weights as $lineId => $weight) {
            if ($weight > $maxWeight) {
                $maxWeight = $weight;
                $maxLineId = $lineId;
            }
        }

        $allocations = [];
        $allocatedSum = 0.0;

        foreach ($targetLines as $line) {
            if ($line->id === $maxLineId) {
                continue;
            }
            $ratio = $weights[$line->id] / $totalWeight;
            $cost = round($totalSourceCost * $ratio, 4);
            $allocatedSum += $cost;
            $qty = (float) $line->qty;
            $allocations[$line->id] = [
                'ratio' => round($ratio, 6),
                'total_cost' => $cost,
                'unit_cost' => $qty > 0 ? ($cost / $qty) : 0.0,
                'reference_price' => $referencePrices[$line->id],
            ];
        }

        $maxLine = $targetLines->firstWhere('id', $maxLineId);
        $maxRatio = $weights[$maxLineId] / $totalWeight;
        $maxCost = max(0.0, round($totalSourceCost - $allocatedSum, 4));
        $maxQty = (float) $maxLine->qty;

        $allocations[$maxLineId] = [
            'ratio' => round($maxRatio, 6),
            'total_cost' => $maxCost,
            'unit_cost' => $maxQty > 0 ? ($maxCost / $maxQty) : 0.0,
            'reference_price' => $referencePrices[$maxLineId],
        ];

        return [
            'yield_percentage' => $yieldPercentage,
            'allocations' => $allocations,
        ];
    }

    /**
     * Resolve effective selling prices in a single batch query for PSAK 14 sales_value allocation.
     *
     * @param  Collection<int, StockConversionLine>  $targetLines
     * @return array<string, float>
     */
    protected function resolveOutletSellingPricesForLines(Collection $targetLines, string $outletId): array
    {
        $productIds = $targetLines
            ->map(fn (StockConversionLine $line) => $line->inventoryItem?->productItem?->product_id)
            ->filter()
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return [];
        }

        $prices = ProductPrice::query()
            ->whereIn('product_id', $productIds)
            ->where(function ($q) use ($outletId) {
                $q->where('outlet_id', $outletId)->orWhereNull('outlet_id');
            })
            ->get(['product_id', 'product_item_id', 'outlet_id', 'amount']);

        $byProduct = $prices->groupBy('product_id');
        $resolved = [];

        foreach ($targetLines as $line) {
            $productItem = $line->inventoryItem?->productItem;
            if (! $productItem || ! $productItem->product_id) {
                $resolved[$line->inventory_item_id] = 0.0;

                continue;
            }

            $productPrices = $byProduct->get($productItem->product_id, collect());
            $itemPrices = $productPrices->where('product_item_id', $productItem->id);
            $basePrices = $productPrices->whereNull('product_item_id');

            $winning = $itemPrices->firstWhere('outlet_id', $outletId)
                ?? $itemPrices->firstWhere('outlet_id', null)
                ?? $basePrices->firstWhere('outlet_id', $outletId)
                ?? $basePrices->firstWhere('outlet_id', null);

            $resolved[$line->inventory_item_id] = (float) ($winning?->amount ?? 0.0);
        }

        return $resolved;
    }

    /**
     * Preload and row-lock InventoryBalance rows in one query for an outlet.
     *
     * @return Collection<string, InventoryBalance>
     */
    protected function preloadBalances(Outlet $outlet, iterable $itemIds): Collection
    {
        return $this->stockAvailabilityService->lockBalances($outlet, collect($itemIds)->all());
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
        $this->stockAvailabilityService->assertAvailable(
            outlet: $fromOutlet,
            demands: [
                new StockDemandItem(
                    inventoryItemId: (string) $sourceItem->id,
                    qty: $qty,
                    name: (string) $sourceItem->name,
                    uomName: $sourceItem->uom?->name,
                    trackInventory: true,
                ),
            ],
            lock: false,
            preloadedBalances: $balance ? collect([$sourceItem->id => $balance]) : collect(),
            respectNegativeSetting: true,
            errorPrefix: "Stok {$fromOutlet->name} tidak mencukupi untuk konversi",
        );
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
