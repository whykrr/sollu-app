<?php

declare(strict_types=1);

namespace App\Services\Pos\SyncV2;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\StockAdjustment;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\User;
use App\Services\App\Draft\DocumentDraftService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockAdjustmentService;
use App\Services\App\Inventory\StockFreezeService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PosStockAdjustmentService
{
    public function __construct(
        private readonly StockAdjustmentService $adjustmentService,
        private readonly InventorySodService $sodService,
        private readonly StockFreezeService $freezeService,
    ) {}

    /**
     * Paginate stock adjustments for the authenticated POS device's outlet.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginateForDevice(OutletDevice $device, array $filters): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = ! empty($filters['actor_id']) ? $this->resolveActor($device, (string) $filters['actor_id']) : null;
        if ($actor !== null) {
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_ADJUST_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat penyesuaian stok.');
            }
        }

        $sort = (string) ($filters['sort'] ?? 'created_at');
        $direction = (string) ($filters['direction'] ?? 'desc');
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        $filterData = [
            'search' => $filters['search'] ?? null,
            'status' => $filters['status'] ?? null,
            'outlet_id' => $outlet->id,
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
        ];

        $excludeDrafts = filter_var($filters['exclude_drafts'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $paginator = StockAdjustment::query()
            ->where('business_id', $outlet->business_id)
            ->where('outlet_id', $outlet->id)
            ->when($excludeDrafts, fn ($q) => $q->where('status', '!=', AdjustmentStatus::Draft->value))
            ->with(['outlet:id,name', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'items.inventoryItem.uom'])
            ->withCount('items')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate($perPage, ['*'], 'page', $page);

        $itemIds = collect($paginator->items())
            ->flatMap(fn (StockAdjustment $adj) => $adj->items->pluck('inventory_item_id'))
            ->unique()
            ->values();

        $balances = $itemIds->isNotEmpty()
            ? InventoryBalance::query()
                ->where('business_id', $outlet->business_id)
                ->where('outlet_id', $outlet->id)
                ->whereIn('inventory_item_id', $itemIds)
                ->pluck('current_stock', 'inventory_item_id')
            : collect();

        $adjustments = collect($paginator->items())
            ->map(fn (StockAdjustment $adj): array => $this->serializeAdjustment($adj, $balances, $actor))
            ->values()
            ->all();

        return [
            'adjustments' => $adjustments,
            'policy' => $this->buildPolicySnapshot($outlet),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ];
    }

    /**
     * Fetch a single stock adjustment detail scoped to the device's outlet.
     *
     * @return array<string, mixed>
     */
    public function showForDevice(OutletDevice $device, string $id, ?string $actorId = null): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = null;
        if ($actorId !== null && $actorId !== '') {
            $actor = $this->resolveActor($device, $actorId);
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_ADJUST_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat rincian penyesuaian stok.');
            }
        }

        $adjustment = StockAdjustment::query()
            ->with(['outlet:id,name', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'items.inventoryItem.uom'])
            ->withCount('items')
            ->where('business_id', $outlet->business_id)
            ->where('outlet_id', $outlet->id)
            ->findOrFail($id);

        $itemIds = $adjustment->items->pluck('inventory_item_id')->unique()->values();
        $balances = $itemIds->isNotEmpty()
            ? InventoryBalance::query()
                ->where('business_id', $outlet->business_id)
                ->where('outlet_id', $outlet->id)
                ->whereIn('inventory_item_id', $itemIds)
                ->pluck('current_stock', 'inventory_item_id')
            : collect();

        return [
            'adjustment' => $this->serializeAdjustment($adjustment, $balances, $actor),
            'policy' => $this->buildPolicySnapshot($outlet),
        ];
    }

    /**
     * Create a stock adjustment (draft, pending approval, or auto-approved).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createForDevice(OutletDevice $device, array $data): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);
        $this->freezeService->assertNotFrozen($outlet);

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_ADJUST_CREATE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk membuat penyesuaian stok.');
        }

        $payload = [
            'outlet_id' => $outlet->id,
            'notes' => $data['notes'] ?? null,
            'is_draft' => (bool) ($data['is_draft'] ?? false),
            'items' => $data['items'],
        ];

        $explicitId = isset($data['id']) && is_string($data['id']) ? $data['id'] : null;
        $occurredAt = ! empty($data['occurred_at']) ? Carbon::parse((string) $data['occurred_at']) : null;

        try {
            $adjustment = $this->adjustmentService->create($payload, $actor, $explicitId, $occurredAt);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        if (! $payload['is_draft'] && ! empty($data['draft_id'])) {
            app(DocumentDraftService::class)->consumeOnPublish(
                (string) $data['draft_id'],
                $actor,
                DraftDocumentTypeEnum::StockAdjustment,
            );
        }

        $adjustment->load(['outlet:id,name', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'items.inventoryItem.uom'])
            ->loadCount('items');

        $itemIds = $adjustment->items->pluck('inventory_item_id')->unique()->values()->all();
        $balances = $this->fetchBalancesMap($outlet, $itemIds);

        return [
            'adjustment' => $this->serializeAdjustment($adjustment, $balances, $actor),
            'updated_inventory_balances' => $adjustment->status === AdjustmentStatus::Approved
                ? $this->collectUpdatedBalances($outlet->id, $itemIds)
                : [],
            'policy' => $this->buildPolicySnapshot($outlet),
        ];
    }

    /**
     * Update an existing draft or rejected stock adjustment.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);
        $this->freezeService->assertNotFrozen($outlet);

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        $adjustment = $this->findOutletAdjustment($outlet, $id);
        $isRejected = $adjustment->status === AdjustmentStatus::Rejected;

        if ($isRejected) {
            if (! $this->sodService->canEditRejectedDocument(
                $actor,
                $adjustment->created_by,
                PermissionEnum::INVENTORY_ADJUST_CREATE,
                PermissionEnum::INVENTORY_ADJUST_UPDATE,
                $outlet->business,
            )) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk merevisi penyesuaian stok yang ditolak ini.');
            }
        } elseif (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_ADJUST_UPDATE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mengubah draf penyesuaian stok.');
        }

        $payload = [
            'outlet_id' => $outlet->id,
            'notes' => $data['notes'] ?? null,
            'is_draft' => $isRejected ? false : (bool) ($data['is_draft'] ?? false),
            'items' => $data['items'],
        ];

        try {
            $updated = $this->adjustmentService->update($adjustment, $payload, $actor);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        $updated->load(['outlet:id,name', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'items.inventoryItem.uom'])
            ->loadCount('items');

        $itemIds = $updated->items->pluck('inventory_item_id')->unique()->values()->all();
        $balances = $this->fetchBalancesMap($outlet, $itemIds);

        return [
            'adjustment' => $this->serializeAdjustment($updated, $balances, $actor),
            'updated_inventory_balances' => $updated->status === AdjustmentStatus::Approved
                ? $this->collectUpdatedBalances($outlet->id, $itemIds)
                : [],
            'policy' => $this->buildPolicySnapshot($outlet),
        ];
    }

    /**
     * Delete a draft or rejected stock adjustment.
     *
     * @return array<string, mixed>
     */
    public function deleteForDevice(OutletDevice $device, string $id, string $actorId): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = $this->resolveActor($device, $actorId);
        $adjustment = $this->findOutletAdjustment($outlet, $id);
        $isRejected = $adjustment->status === AdjustmentStatus::Rejected;

        if ($isRejected) {
            if (! $this->sodService->canDeleteRejectedDocument(
                $actor,
                $adjustment->created_by,
                PermissionEnum::INVENTORY_ADJUST_CREATE,
                PermissionEnum::INVENTORY_ADJUST_DELETE,
                $outlet->business,
            )) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk menghapus penyesuaian stok yang ditolak ini.');
            }
        } elseif (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_ADJUST_DELETE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk menghapus draf penyesuaian stok.');
        }

        $this->adjustmentService->delete($adjustment, $actor);

        return [
            'deleted_id' => $id,
            'policy' => $this->buildPolicySnapshot($outlet),
        ];
    }

    /**
     * Approve a pending-approval stock adjustment (enforcing RBAC + SoD + optional Supervisor PIN fallback).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function approveForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);
        $this->freezeService->assertNotFrozen($outlet);

        $adjustment = $this->findOutletAdjustment($outlet, $id);
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $effectiveApprover = $this->resolveApprovalAuthorizer(
            device: $device,
            actor: $actor,
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
        );

        $approved = $this->adjustmentService->approve($adjustment, $effectiveApprover);
        $approved->load(['outlet:id,name', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'items.inventoryItem.uom'])
            ->loadCount('items');

        $itemIds = $approved->items->pluck('inventory_item_id')->unique()->values()->all();
        $balances = $this->fetchBalancesMap($outlet, $itemIds);

        return [
            'adjustment' => $this->serializeAdjustment($approved, $balances, $actor),
            'updated_inventory_balances' => $this->collectUpdatedBalances($outlet->id, $itemIds),
            'policy' => $this->buildPolicySnapshot($outlet),
        ];
    }

    /**
     * Reject a pending-approval stock adjustment.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function rejectForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $adjustment = $this->findOutletAdjustment($outlet, $id);
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $effectiveReviewer = $this->resolveApprovalAuthorizer(
            device: $device,
            actor: $actor,
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
        );

        $rejected = $this->adjustmentService->reject($adjustment, (string) $data['notes'], $effectiveReviewer);
        $rejected->load(['outlet:id,name', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'items.inventoryItem.uom'])
            ->loadCount('items');

        $itemIds = $rejected->items->pluck('inventory_item_id')->unique()->values()->all();
        $balances = $this->fetchBalancesMap($outlet, $itemIds);

        return [
            'adjustment' => $this->serializeAdjustment($rejected, $balances, $actor),
            'policy' => $this->buildPolicySnapshot($outlet),
        ];
    }

    /**
     * Void an approved stock adjustment (direct if actor has permission; PIN fallback if enabled in Cloud).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function voidForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);
        $this->freezeService->assertNotFrozen($outlet);

        $adjustment = $this->findOutletAdjustment($outlet, $id);
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $effectiveUser = $this->resolveSensitiveActionAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: [PermissionEnum::INVENTORY_ADJUST_DELETE->value],
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
        );

        $voided = $this->adjustmentService->void($adjustment, $effectiveUser, (string) ($data['reason'] ?? ''));
        $voided->load(['outlet:id,name', 'creator:id,name', 'approver:id,name', 'voidedBy:id,name', 'items.inventoryItem.uom'])
            ->loadCount('items');

        $itemIds = $voided->items->pluck('inventory_item_id')->unique()->values()->all();
        $balances = $this->fetchBalancesMap($outlet, $itemIds);

        return [
            'adjustment' => $this->serializeAdjustment($voided, $balances),
            'updated_inventory_balances' => $this->collectUpdatedBalances($outlet->id, $itemIds),
            'policy' => $this->buildPolicySnapshot($outlet),
        ];
    }

    /**
     * Freeze or unfreeze stock for the authenticated POS device's outlet.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function toggleFreezeForDevice(OutletDevice $device, bool $freeze, array $data): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        $effectiveUser = $this->resolveSensitiveActionAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: [
                PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
                PermissionEnum::INVENTORY_OPNAME_VALIDATE->value,
            ],
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
        );

        $updatedOutlet = $freeze
            ? $this->freezeService->freeze($outlet, $effectiveUser)
            : $this->freezeService->unfreeze($outlet, $effectiveUser);

        return [
            'outlet' => [
                'id' => $updatedOutlet->id,
                'name' => $updatedOutlet->name,
                'is_stock_frozen' => (bool) $updatedOutlet->is_stock_frozen,
            ],
            'policy' => $this->buildPolicySnapshot($updatedOutlet),
        ];
    }

    /**
     * Build the current outlet verification & SoD policy snapshot for POS Client sync.
     *
     * @return array<string, mixed>
     */
    public function buildPolicySnapshot(Outlet $outlet): array
    {
        $freshOutlet = Outlet::with('business')->find($outlet->id) ?? $outlet;
        $business = $freshOutlet->business;
        $rawSupervisorPin = OutletSetting::where('outlet_id', $freshOutlet->id)
            ->where('category', 'pos')
            ->where('key', 'enable_supervisor_pin')
            ->value('value');

        $enableSupervisorPin = false;
        if ($business?->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)) {
            $enableSupervisorPin = filter_var($rawSupervisorPin, FILTER_VALIDATE_BOOLEAN);
        }

        return [
            'is_stock_frozen' => (bool) $freshOutlet->is_stock_frozen,
            'enable_supervisor_pin' => $enableSupervisorPin,
            'inventory_sod' => $this->sodService->getSettings($business),
        ];
    }

    /**
     * Serialize a StockAdjustment model into a canonical JSON-safe array for POS Client.
     *
     * @param  Collection<string, mixed>|null  $balances
     * @return array<string, mixed>
     */
    public function serializeAdjustment(StockAdjustment $adjustment, ?Collection $balances = null, ?User $actor = null): array
    {
        $statusValue = $adjustment->status instanceof AdjustmentStatus
            ? $adjustment->status->value
            : (string) $adjustment->status;

        $items = [];
        if ($adjustment->relationLoaded('items')) {
            foreach ($adjustment->items as $item) {
                $invItem = $item->inventoryItem;
                $reasonVal = $item->reason instanceof AdjustmentReason
                    ? $item->reason->value
                    : (string) ($item->reason ?? '');
                $movementVal = $item->movement_type instanceof \BackedEnum
                    ? (string) $item->movement_type->value
                    : (string) $item->movement_type;

                $items[] = [
                    'id' => $item->id,
                    'stock_adjustment_id' => $item->stock_adjustment_id,
                    'inventory_item_id' => $item->inventory_item_id,
                    'name' => $invItem?->name ?? '-',
                    'sku' => $invItem?->sku,
                    'uom' => $invItem?->uom?->name ?? ($invItem?->unit ?? 'Pcs'),
                    'reason' => $reasonVal,
                    'movement_type' => $movementVal,
                    'qty_change' => (float) $item->qty_change,
                    'unit_cost' => $item->unit_cost !== null ? (float) $item->unit_cost : null,
                    'stock_before' => $item->stock_before !== null ? (float) $item->stock_before : null,
                    'stock_after' => $item->stock_after !== null ? (float) $item->stock_after : null,
                    'current_stock' => $balances !== null
                        ? (float) ($balances[$item->inventory_item_id] ?? 0)
                        : null,
                    'description' => $item->description,
                ];
            }
        }

        return [
            'id' => $adjustment->id,
            'outlet_id' => $adjustment->outlet_id,
            'outlet_name' => $adjustment->outlet?->name,
            'adjustment_number' => $adjustment->adjustment_number,
            'status' => $statusValue,
            'requires_approval' => (bool) $adjustment->requires_approval,
            'notes' => $adjustment->notes,
            'created_by' => $adjustment->created_by,
            'creator_name' => $adjustment->creator?->name,
            'approved_by' => $adjustment->approved_by,
            'approver_name' => $adjustment->approver?->name,
            'approved_at' => $adjustment->approved_at?->toIso8601String(),
            'rejected_by' => $adjustment->rejected_by,
            'rejecter_name' => $adjustment->rejector?->name,
            'rejected_at' => $adjustment->rejected_at?->toIso8601String(),
            'rejection_reason' => $adjustment->rejection_reason,
            'voided_by' => $adjustment->voided_by,
            'voided_by_name' => $adjustment->voidedBy?->name,
            'voided_at' => $adjustment->voided_at?->toIso8601String(),
            'void_reason' => $adjustment->void_reason,
            'can_edit' => $actor !== null
                ? match ($adjustment->status) {
                    AdjustmentStatus::Draft => $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_ADJUST_UPDATE->value]),
                    AdjustmentStatus::Rejected => $this->sodService->canEditRejectedDocument(
                        $actor,
                        $adjustment->created_by,
                        PermissionEnum::INVENTORY_ADJUST_CREATE,
                        PermissionEnum::INVENTORY_ADJUST_UPDATE,
                        $adjustment->business ?? $actor->business,
                    ),
                    default => false,
                }
                : null,
            'can_delete' => $actor !== null
                ? match ($adjustment->status) {
                    AdjustmentStatus::Draft => $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_ADJUST_DELETE->value]),
                    AdjustmentStatus::Rejected => $this->sodService->canDeleteRejectedDocument(
                        $actor,
                        $adjustment->created_by,
                        PermissionEnum::INVENTORY_ADJUST_CREATE,
                        PermissionEnum::INVENTORY_ADJUST_DELETE,
                        $adjustment->business ?? $actor->business,
                    ),
                    default => false,
                }
                : null,
            'items_count' => (int) ($adjustment->items_count ?? count($items)),
            'created_at' => $adjustment->created_at?->toIso8601String(),
            'updated_at' => $adjustment->updated_at?->toIso8601String(),
            'items' => $items,
        ];
    }

    private function assertFeatureEnabled(Outlet $outlet): void
    {
        $business = $outlet->business;
        if (! $business
            || ! $business->hasFeature(FeatureEnum::INVENTORY_MANAGEMENT)
            || ! $business->hasFeature(FeatureEnum::STOCK_ADJUSTMENTS)) {
            abort(response()->json([
                'success' => false,
                'message' => 'Fitur Penyesuaian Stok tidak tersedia pada paket langganan bisnis Anda.',
                'error_code' => 'FEATURE_LOCKED',
                'is_feature_locked' => true,
                'feature' => FeatureEnum::STOCK_ADJUSTMENTS->value,
            ], 403));
        }
    }

    private function findOutletAdjustment(Outlet $outlet, string $id): StockAdjustment
    {
        return StockAdjustment::query()
            ->where('business_id', $outlet->business_id)
            ->where('outlet_id', $outlet->id)
            ->findOrFail($id);
    }

    private function resolveActor(OutletDevice $device, string $actorId): User
    {
        $outlet = $device->outlet;
        $user = User::query()
            ->where('business_id', $outlet->business_id)
            ->where('id', $actorId)
            ->where(function ($q) use ($outlet) {
                $q->where('is_root_user', true)
                    ->orWhereHas('outlets', fn ($oq) => $oq->where('outlets.id', $outlet->id));
            })
            ->first();

        if (! $user) {
            throw new AuthorizationException('Staf tidak ditemukan atau tidak terdaftar pada outlet ini.');
        }

        return $user;
    }

    private function resolveApprovalAuthorizer(
        OutletDevice $device,
        User $actor,
        ?string $supervisorId,
        ?string $supervisorPin,
    ): User {
        $required = [PermissionEnum::INVENTORY_ADJUST_VALIDATE->value];

        // If supervisor override credentials are explicitly provided, validate supervisor + PIN
        if ($supervisorId !== null && $supervisorId !== '') {
            return $this->validateSupervisorOverride(
                device: $device,
                supervisorId: $supervisorId,
                supervisorPin: $supervisorPin,
                requiredPermissions: $required,
                allowWhenSodEnabled: true,
            );
        }

        if ($this->userHasAnyPermission($actor, $required)) {
            return $actor;
        }

        throw new AuthorizationException('Anda tidak memiliki izin untuk memvalidasi penyesuaian stok.');
    }

    /**
     * Resolve effective user for sensitive actions (Void / Stock Freeze).
     * - If actor already holds the required permission, execute directly WITHOUT re-prompting PIN.
     * - If actor lacks the permission, allow Supervisor PIN fallback ONLY when `enable_supervisor_pin` is enabled in Cloud.
     *
     * @param  array<int, string>  $requiredPermissions
     */
    private function resolveSensitiveActionAuthorizer(
        OutletDevice $device,
        User $actor,
        array $requiredPermissions,
        ?string $supervisorId,
        ?string $supervisorPin,
    ): User {
        if ($this->userHasAnyPermission($actor, $requiredPermissions)) {
            return $actor;
        }

        if ($supervisorId !== null && $supervisorId !== '') {
            return $this->validateSupervisorOverride(
                device: $device,
                supervisorId: $supervisorId,
                supervisorPin: $supervisorPin,
                requiredPermissions: $requiredPermissions,
                allowWhenSodEnabled: false,
            );
        }

        throw new AuthorizationException('Anda tidak memiliki izin untuk melakukan tindakan ini.');
    }

    /**
     * @param  array<int, string>  $requiredPermissions
     */
    private function validateSupervisorOverride(
        OutletDevice $device,
        string $supervisorId,
        ?string $supervisorPin,
        array $requiredPermissions,
        bool $allowWhenSodEnabled,
    ): User {
        $policy = $this->buildPolicySnapshot($device->outlet);
        $canUsePinFallback = (bool) $policy['enable_supervisor_pin']
            || ($allowWhenSodEnabled && (bool) ($policy['inventory_sod']['enabled'] ?? false));

        if (! $canUsePinFallback) {
            throw new AuthorizationException('Otorisasi PIN Supervisor sedang nonaktif pada pengaturan Cloud.');
        }

        $supervisor = $this->resolveActor($device, $supervisorId);
        if (! $this->userHasAnyPermission($supervisor, $requiredPermissions)) {
            throw new AuthorizationException('Supervisor yang dipilih tidak memiliki hak akses yang diperlukan.');
        }

        if ($supervisorPin === null || $supervisorPin === '' || empty($supervisor->pin) || ! Hash::check($supervisorPin, $supervisor->pin)) {
            throw ValidationException::withMessages([
                'supervisor_pin' => 'PIN supervisor tidak valid.',
            ]);
        }

        return $supervisor;
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function userHasAnyPermission(User $user, array $permissions): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        foreach ($permissions as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $itemIds
     * @return Collection<string, mixed>
     */
    private function fetchBalancesMap(Outlet $outlet, array $itemIds): Collection
    {
        if (empty($itemIds)) {
            return collect();
        }

        return InventoryBalance::query()
            ->where('business_id', $outlet->business_id)
            ->where('outlet_id', $outlet->id)
            ->whereIn('inventory_item_id', $itemIds)
            ->pluck('current_stock', 'inventory_item_id');
    }

    /**
     * @param  array<int, string>  $inventoryItemIds
     * @return array<int, array<string, mixed>>
     */
    private function collectUpdatedBalances(string $outletId, array $inventoryItemIds): array
    {
        if (empty($inventoryItemIds)) {
            return [];
        }

        return InventoryBalance::query()
            ->where('outlet_id', $outletId)
            ->whereIn('inventory_item_id', $inventoryItemIds)
            ->select(['inventory_item_id', 'current_stock', 'updated_at'])
            ->get()
            ->map(fn (InventoryBalance $b): array => [
                'inventory_item_id' => $b->inventory_item_id,
                'current_stock' => (float) $b->current_stock,
                'updated_at' => $b->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }
}
