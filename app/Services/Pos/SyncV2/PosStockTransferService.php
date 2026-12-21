<?php

declare(strict_types=1);

namespace App\Services\Pos\SyncV2;

use App\Enums\DraftDocumentTypeEnum;
use App\Enums\FeatureEnum;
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
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\User;
use App\Services\App\Draft\DocumentDraftService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockFreezeService;
use App\Services\App\Inventory\StockTransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PosStockTransferService
{
    public function __construct(
        private readonly StockTransferService $transferService,
        private readonly InventorySodService $sodService,
        private readonly StockFreezeService $freezeService,
    ) {}

    /**
     * Paginate stock transfers involving the authenticated POS device's outlet (O(1) queries).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginateForDevice(OutletDevice $device, array $filters): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = null;
        if (! empty($filters['actor_id'])) {
            $actor = $this->resolveActor($device, (string) $filters['actor_id']);
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_TRANSFER_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat mutasi stok.');
            }
        }

        $canViewHpp = $actor ? ($business?->canUserViewTransferHpp($actor) ?? false) : false;

        $sort = (string) ($filters['sort'] ?? 'created_at');
        $direction = (string) ($filters['direction'] ?? 'desc');
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        $filterData = [
            'search' => $filters['search'] ?? null,
            'status' => $filters['status'] ?? null,
            'transfer_mode' => $filters['transfer_mode'] ?? null,
            'initiation_type' => $filters['initiation_type'] ?? null,
            'transfer_type' => $filters['transfer_type'] ?? 'all',
            'outlet_id' => $outlet->id,
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
        ];

        $excludeDrafts = filter_var($filters['exclude_drafts'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $paginator = StockTransfer::query()
            ->where('stock_transfers.business_id', $outlet->business_id)
            ->when($excludeDrafts, fn ($q) => $q->where('stock_transfers.status', '!=', StockTransferStatus::Draft->value))
            ->select([
                'stock_transfers.id',
                'stock_transfers.business_id',
                'stock_transfers.from_outlet_id',
                'stock_transfers.to_outlet_id',
                'stock_transfers.transfer_number',
                'stock_transfers.status',
                'stock_transfers.transfer_mode',
                'stock_transfers.initiation_type',
                'stock_transfers.requires_approval',
                'stock_transfers.notes',
                'stock_transfers.requested_by',
                'stock_transfers.approved_by',
                'stock_transfers.shipped_by',
                'stock_transfers.shipped_at',
                'stock_transfers.received_by',
                'stock_transfers.received_at',
                'stock_transfers.rejected_by',
                'stock_transfers.rejected_at',
                'stock_transfers.rejection_reason',
                'stock_transfers.voided_by',
                'stock_transfers.voided_at',
                'stock_transfers.void_reason',
                'stock_transfers.created_at',
                'stock_transfers.updated_at',
            ])
            ->withCount('items')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = collect($paginator->items());
        $balancesByOutletItem = $this->loadTransferBatchGraph($rows, (string) $outlet->business_id);

        $transfers = $rows
            ->map(fn (StockTransfer $transfer): array => $this->serializeTransfer($transfer, $balancesByOutletItem, $canViewHpp))
            ->values()
            ->all();

        $summaryFilters = $filterData;
        unset($summaryFilters['status']);
        $statusCounts = StockTransfer::query()
            ->where('business_id', $outlet->business_id)
            ->filters($summaryFilters)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $incomingRequestsCount = StockTransfer::query()
            ->where('business_id', $outlet->business_id)
            ->where('from_outlet_id', $outlet->id)
            ->where('initiation_type', StockInitiationType::PULL->value)
            ->where('status', StockTransferStatus::Requested->value)
            ->count();

        $summary = [
            'total' => (int) $statusCounts->sum(),
            'draft' => (int) ($statusCounts[StockTransferStatus::Draft->value] ?? 0),
            'requested' => (int) ($statusCounts[StockTransferStatus::Requested->value] ?? 0),
            'incoming_requests' => $incomingRequestsCount,
            'pending' => (int) ($statusCounts[StockTransferStatus::Pending->value] ?? 0),
            'in_transit' => (int) ($statusCounts[StockTransferStatus::InTransit->value] ?? 0),
            'completed' => (int) ($statusCounts[StockTransferStatus::Completed->value] ?? 0),
        ];

        return [
            'transfers' => $transfers,
            'summary' => $summary,
            'can_view_hpp' => $canViewHpp,
            'actor_outlet_ids' => $this->resolveActorOutletIds($actor, (string) $outlet->business_id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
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
     * Fetch a single stock transfer detail scoped to the device's outlet.
     *
     * @return array<string, mixed>
     */
    public function showForDevice(OutletDevice $device, string $id, ?string $actorId = null): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = null;
        if ($actorId !== null && $actorId !== '') {
            $actor = $this->resolveActor($device, $actorId);
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_TRANSFER_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat rincian mutasi stok.');
            }
        }

        $canViewHpp = $actor ? ($business?->canUserViewTransferHpp($actor) ?? false) : false;

        $transfer = $this->findAccessibleTransfer($outlet, $id);
        $balancesByOutletItem = $this->loadTransferBatchGraph(collect([$transfer]), (string) $outlet->business_id);

        return [
            'transfer' => $this->serializeTransfer($transfer, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'actor_outlet_ids' => $this->resolveActorOutletIds($actor, (string) $outlet->business_id),
            'capabilities' => $actor ? $this->transferService->resolveActionCapabilities($transfer, $actor) : null,
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * List active sibling outlets eligible as transfer destination.
     *
     * @return array<string, mixed>
     */
    public function listDestinationOutletsForDevice(OutletDevice $device, ?string $actorId = null): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = null;
        if ($actorId !== null && $actorId !== '') {
            $actor = $this->resolveActor($device, $actorId);
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_TRANSFER_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat daftar outlet.');
            }
        }

        $actorOutletIds = null;
        if ($actor !== null && ! $actor->is_root_user) {
            $actorOutletIds = $actor->outlets()
                ->where('outlets.business_id', $outlet->business_id)
                ->where('outlets.is_active', true)
                ->pluck('outlets.id')
                ->all();
        }

        $outlets = Outlet::query()
            ->where('business_id', $outlet->business_id)
            ->where('is_active', true)
            ->where('id', '!=', $outlet->id)
            ->orderBy('name')
            ->get(['outlets.id', 'outlets.name', 'outlets.is_stock_frozen'])
            ->map(fn (Outlet $o): array => [
                'id' => $o->id,
                'name' => $o->name,
                'is_stock_frozen' => (bool) $o->is_stock_frozen,
                'has_access' => $actorOutletIds === null || in_array($o->id, $actorOutletIds, true),
            ])
            ->values()
            ->all();

        return [
            'outlets' => $outlets,
            'actor_outlet_ids' => $this->resolveActorOutletIds($actor, (string) $outlet->business_id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Search transferable inventory items for the device's origin outlet (O(1) single query).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function searchItemsForDevice(OutletDevice $device, array $filters): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = null;
        if (! empty($filters['actor_id'])) {
            $actor = $this->resolveActor($device, (string) $filters['actor_id']);
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_TRANSFER_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk mencari barang mutasi stok.');
            }
        }

        $canViewHpp = $actor ? ($business?->canUserViewTransferHpp($actor) ?? false) : false;
        $search = trim((string) ($filters['query'] ?? $filters['search'] ?? ''));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 30)));
        $businessId = (string) $outlet->business_id;
        $requestedOutletId = trim((string) ($filters['outlet_id'] ?? $outlet->id));
        $outletId = $requestedOutletId !== '' ? $requestedOutletId : (string) $outlet->id;
        $initiationType = strtolower(trim((string) ($filters['initiation_type'] ?? 'push')));

        if ($outletId !== (string) $outlet->id) {
            if ($initiationType !== StockInitiationType::PULL->value || ! ($business?->isTransferStockRequestEnabled() ?? false)) {
                throw new AuthorizationException('Fitur permintaan mutasi stok antar outlet belum diaktifkan.');
            }

            $targetExists = Outlet::query()
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->where('id', $outletId)
                ->exists();

            if (! $targetExists) {
                throw new AuthorizationException('Outlet penyedia tidak ditemukan atau tidak aktif.');
            }
        }

        $query = DB::table('inventory_items')
            ->where('inventory_items.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->leftJoin('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('products', 'product_items.product_id', '=', 'products.id')
            ->leftJoin('uoms as ii_uoms', 'inventory_items.uom_id', '=', 'ii_uoms.id')
            ->leftJoin('uoms as pi_uoms', 'product_items.uom_id', '=', 'pi_uoms.id')
            ->leftJoin('inventory_balances', function ($join) use ($businessId, $outletId) {
                $join->on('inventory_balances.inventory_item_id', '=', 'inventory_items.id')
                    ->where('inventory_balances.business_id', '=', $businessId)
                    ->where('inventory_balances.outlet_id', '=', $outletId);
            })
            ->where(function ($q) {
                $q->whereNull('inventory_items.product_item_id')
                    ->orWhere(function ($pq) {
                        $pq->where('product_items.track_inventory', true)
                            ->whereNull('product_items.deleted_at');
                    });
            });

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereLike('inventory_items.name', "%{$search}%")
                    ->orWhereLike('product_items.name', "%{$search}%")
                    ->orWhereLike('product_items.sku', "%{$search}%")
                    ->orWhereLike('products.code', "%{$search}%")
                    ->orWhereLike('products.name', "%{$search}%")
                    ->orWhereLike('product_items.barcode', "%{$search}%");
            });
        }

        $selectColumns = [
            'inventory_items.id',
            DB::raw('COALESCE(inventory_items.name, product_items.name) as name'),
            DB::raw('COALESCE(product_items.sku, products.code) as sku'),
            'product_items.barcode',
            DB::raw("COALESCE(ii_uoms.code, pi_uoms.code, ii_uoms.name, pi_uoms.name, 'Pcs') as uom"),
            DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock'),
            DB::raw('COALESCE(inventory_balances.reserved_stock, 0) as reserved_stock'),
        ];

        if ($canViewHpp) {
            $selectColumns[] = 'inventory_balances.average_cost';
            $selectColumns[] = 'inventory_balances.last_cost';
        }

        $items = $query
            ->select($selectColumns)
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(function ($row) use ($canViewHpp): array {
                $avgCost = null;
                if ($canViewHpp) {
                    $avg = (float) ($row->average_cost ?? 0);
                    $avgCost = $avg > 0 ? $avg : (float) ($row->last_cost ?? 0);
                }

                $currentStock = (float) ($row->current_stock ?? 0);
                $reservedStock = max(0.0, (float) ($row->reserved_stock ?? 0));

                return [
                    'id' => $row->id,
                    'name' => $row->name ?? '-',
                    'sku' => $row->sku ?: null,
                    'barcode' => $row->barcode ?: null,
                    'uom' => $row->uom ?? 'Pcs',
                    'current_stock' => $currentStock,
                    'reserved_stock' => $reservedStock,
                    'available_stock' => $currentStock - $reservedStock,
                    'average_cost' => $avgCost,
                ];
            })
            ->values()
            ->all();

        return [
            'items' => $items,
            'can_view_hpp' => $canViewHpp,
        ];
    }

    /**
     * Create a stock transfer from POS device (Online-Only).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createForDevice(OutletDevice $device, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_TRANSFER_CREATE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk membuat mutasi stok.');
        }

        $initiationType = StockInitiationType::tryFrom(strtolower(trim((string) ($data['initiation_type'] ?? 'push'))))
            ?? StockInitiationType::PUSH;
        $isPull = $initiationType === StockInitiationType::PULL;

        if ($isPull) {
            $fromOutletId = (string) ($data['from_outlet_id'] ?? '');
            if ($fromOutletId === '' || $fromOutletId === $outlet->id) {
                throw ValidationException::withMessages([
                    'from_outlet_id' => 'Outlet penyedia (gudang) harus berbeda dengan outlet peminta.',
                ]);
            }
            $toOutletId = (string) $outlet->id;
        } else {
            $fromOutletId = (string) $outlet->id;
            $toOutletId = (string) ($data['to_outlet_id'] ?? '');
            if ($toOutletId === '' || $toOutletId === $outlet->id) {
                throw ValidationException::withMessages([
                    'to_outlet_id' => 'Outlet tujuan harus berbeda dengan outlet asal.',
                ]);
            }
        }

        $payload = [
            'from_outlet_id' => $fromOutletId,
            'to_outlet_id' => $toOutletId,
            'initiation_type' => $initiationType->value,
            'submit_action' => $data['submit_action'] ?? (! empty($data['is_draft']) ? 'draft' : 'submit'),
            'is_draft' => (bool) ($data['is_draft'] ?? false),
            'notes' => $data['notes'] ?? null,
            'items' => $data['items'] ?? [],
        ];

        try {
            $transfer = $this->transferService->createTransfer($payload, $actor);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        if ($payload['submit_action'] !== 'draft' && ! $payload['is_draft'] && ! empty($data['draft_id'])) {
            app(DocumentDraftService::class)->consumeOnPublish(
                (string) $data['draft_id'],
                $actor,
                DraftDocumentTypeEnum::StockTransfer,
            );
        }

        $canViewHpp = $business?->canUserViewTransferHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadTransferBatchGraph(collect([$transfer]), (string) $outlet->business_id);

        return [
            'transfer' => $this->serializeTransfer($transfer, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'capabilities' => $this->transferService->resolveActionCapabilities($transfer, $actor),
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($transfer, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Update an existing draft/pending stock transfer from origin outlet.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        $transfer = $this->findInitiatorOutletTransfer($outlet, $id);
        $isRejected = $transfer->status === StockTransferStatus::Rejected;
        $isPull = $transfer->isPullRequest();

        if ($isRejected) {
            if (! $this->sodService->canEditRejectedDocument(
                $actor,
                $transfer->requested_by,
                PermissionEnum::INVENTORY_TRANSFER_CREATE,
                PermissionEnum::INVENTORY_TRANSFER_UPDATE,
                $business,
            )) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk merevisi mutasi stok yang ditolak ini.');
            }
        } elseif (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_TRANSFER_UPDATE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mengubah mutasi stok.');
        }

        if ($isPull) {
            $fromOutletId = (string) ($data['from_outlet_id'] ?? $transfer->from_outlet_id);
            if ($fromOutletId === '' || $fromOutletId === $outlet->id) {
                throw ValidationException::withMessages([
                    'from_outlet_id' => 'Outlet penyedia (gudang) harus berbeda dengan outlet peminta.',
                ]);
            }
            $toOutletId = (string) $outlet->id;
        } else {
            $fromOutletId = (string) $outlet->id;
            $toOutletId = (string) ($data['to_outlet_id'] ?? $transfer->to_outlet_id);
            if ($toOutletId === '' || $toOutletId === $outlet->id) {
                throw ValidationException::withMessages([
                    'to_outlet_id' => 'Outlet tujuan harus berbeda dengan outlet asal.',
                ]);
            }
        }

        $payload = [
            'from_outlet_id' => $fromOutletId,
            'to_outlet_id' => $toOutletId,
            'submit_action' => $isRejected ? 'submit' : ($data['submit_action'] ?? (! empty($data['is_draft']) ? 'draft' : 'submit')),
            'is_draft' => $isRejected ? false : (bool) ($data['is_draft'] ?? false),
            'notes' => $data['notes'] ?? null,
            'items' => $data['items'] ?? [],
        ];

        try {
            $updated = $this->transferService->updateTransfer($transfer, $payload, $actor);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        $canViewHpp = $business?->canUserViewTransferHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadTransferBatchGraph(collect([$updated]), (string) $outlet->business_id);

        return [
            'transfer' => $this->serializeTransfer($updated, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'capabilities' => $this->transferService->resolveActionCapabilities($updated, $actor),
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($updated, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Delete a draft or rejected stock transfer.
     *
     * @return array<string, mixed>
     */
    public function deleteForDevice(OutletDevice $device, string $id, string $actorId): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = $this->resolveActor($device, $actorId);
        $transfer = $this->findInitiatorOutletTransfer($outlet, $id);
        $isRejected = $transfer->status === StockTransferStatus::Rejected;

        if ($isRejected) {
            if (! $this->sodService->canDeleteRejectedDocument(
                $actor,
                $transfer->requested_by,
                PermissionEnum::INVENTORY_TRANSFER_CREATE,
                PermissionEnum::INVENTORY_TRANSFER_DELETE,
                $business,
            )) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk menghapus mutasi stok yang ditolak ini.');
            }
        } elseif (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_TRANSFER_DELETE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk menghapus draf mutasi stok.');
        }

        $this->transferService->deleteDraft($transfer, $actor);

        return [
            'deleted_id' => $id,
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Approve a pending stock transfer (RBAC + SoD + Supervisor PIN fallback).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function approveForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);
        $this->freezeService->assertNotFrozen($outlet);

        $transfer = $this->findOriginOutletTransfer($outlet, $id);
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $sodEnabled = $this->sodService->isSupervisionEnabledFor($business, 'stock_transfer_approval');
        $validationPermissions = $sodEnabled
            ? [PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value]
            : [PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value, PermissionEnum::INVENTORY_TRANSFER_UPDATE->value];

        $effectiveApprover = $this->resolvePermissionOrPinAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: $validationPermissions,
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
            allowWhenSodEnabled: true,
            deniedMessage: 'Anda tidak memiliki izin untuk menyetujui mutasi stok.',
        );

        $approved = $this->transferService->approveTransfer($transfer, $effectiveApprover, $data);
        $canViewHpp = $business?->canUserViewTransferHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadTransferBatchGraph(collect([$approved]), (string) $outlet->business_id);

        return [
            'transfer' => $this->serializeTransfer($approved, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'capabilities' => $this->transferService->resolveActionCapabilities($approved, $actor),
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($approved, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Reject a pending stock transfer.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function rejectForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $transfer = $this->findOriginOutletTransfer($outlet, $id);
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $sodEnabled = $this->sodService->isSupervisionEnabledFor($business, 'stock_transfer_approval');
        $validationPermissions = $sodEnabled
            ? [PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value]
            : [PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value, PermissionEnum::INVENTORY_TRANSFER_UPDATE->value];

        $effectiveReviewer = $this->resolvePermissionOrPinAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: $validationPermissions,
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
            allowWhenSodEnabled: true,
            deniedMessage: 'Anda tidak memiliki izin untuk menolak mutasi stok.',
        );

        $rejected = $this->transferService->rejectTransfer($transfer, ['notes' => (string) $data['notes']], $effectiveReviewer);
        $canViewHpp = $business?->canUserViewTransferHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadTransferBatchGraph(collect([$rejected]), (string) $outlet->business_id);

        return [
            'transfer' => $this->serializeTransfer($rejected, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'capabilities' => $this->transferService->resolveActionCapabilities($rejected, $actor),
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($rejected, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Confirm physical receipt for an InTransit transfer at its destination outlet.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function receiveForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);
        $this->freezeService->assertNotFrozen($outlet);

        $transfer = $this->findAccessibleTransfer($outlet, $id);
        if ($transfer->to_outlet_id !== $outlet->id) {
            throw new AuthorizationException('Penerimaan barang hanya dapat dikonfirmasi dari outlet tujuan.');
        }

        $transferItems = $transfer->items()->pluck('qty', 'id');
        foreach ($data['items'] ?? [] as $index => $row) {
            $itemId = $row['id'] ?? null;
            $qtyReceived = (float) ($row['qty_received'] ?? 0);
            if ($itemId && isset($transferItems[$itemId]) && $qtyReceived > (float) $transferItems[$itemId]) {
                $maxQty = (float) $transferItems[$itemId];
                throw ValidationException::withMessages([
                    "items.{$index}.qty_received" => "Jumlah diterima tidak boleh melebihi jumlah yang dikirim ({$maxQty}).",
                ]);
            }
        }

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        $effectiveReceiver = $this->resolvePermissionOrPinAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: [PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value],
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
            allowWhenSodEnabled: true,
            deniedMessage: 'Anda tidak memiliki izin untuk menerima barang mutasi stok.',
        );

        $received = $this->transferService->completeTransfer($transfer, $data, $effectiveReceiver);
        $canViewHpp = $business?->canUserViewTransferHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadTransferBatchGraph(collect([$received]), (string) $outlet->business_id);

        return [
            'transfer' => $this->serializeTransfer($received, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'capabilities' => $this->transferService->resolveActionCapabilities($received, $actor),
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($received, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Void a stock transfer (RBAC or Supervisor PIN fallback).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function voidForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);
        $this->freezeService->assertNotFrozen($outlet);

        $transfer = $this->findAccessibleTransfer($outlet, $id);
        if ($transfer->status !== StockTransferStatus::Requested && $transfer->from_outlet_id !== $outlet->id) {
            throw new AuthorizationException('Pembatalan mutasi stok hanya dapat dilakukan dari outlet asal.');
        }
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $effectiveUser = $this->resolveSensitiveActionAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: [
                PermissionEnum::INVENTORY_TRANSFER_DELETE->value,
                PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value,
            ],
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
        );

        $reason = (string) ($data['void_reason'] ?? $data['reason'] ?? '');
        $voided = $this->transferService->voidTransfer($transfer, ['void_reason' => $reason], $effectiveUser);
        $canViewHpp = $business?->canUserViewTransferHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadTransferBatchGraph(collect([$voided]), (string) $outlet->business_id);

        return [
            'transfer' => $this->serializeTransfer($voided, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'capabilities' => $this->transferService->resolveActionCapabilities($voided, $actor),
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($voided, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    // ──────────────────────────────────────────────────────────────────────────
    // POLICY & AUTHORIZATION HELPERS
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function buildPolicySnapshot(Outlet $outlet, ?Business $business = null): array
    {
        $freshOutlet = Outlet::query()->find($outlet->id) ?? $outlet;
        $resolvedBusiness = $business ?? $this->resolveBusiness($freshOutlet);

        $rawSupervisorPin = OutletSetting::where('outlet_id', $freshOutlet->id)
            ->where('category', 'pos')
            ->where('key', 'enable_supervisor_pin')
            ->value('value');

        $enableSupervisorPin = false;
        if ($resolvedBusiness?->hasFeature(FeatureEnum::DOUBLE_AUTHORIZATION)) {
            $enableSupervisorPin = filter_var($rawSupervisorPin, FILTER_VALIDATE_BOOLEAN);
        }

        return [
            'is_stock_frozen' => (bool) $freshOutlet->is_stock_frozen,
            'enable_supervisor_pin' => $enableSupervisorPin,
            'inventory_sod' => $this->sodService->getSettings($resolvedBusiness),
            'inventory_transfer' => $resolvedBusiness?->getInventoryTransferSettings() ?? [
                'transfer_mode' => StockTransferMode::DIRECT->value,
                'show_hpp' => true,
                'allow_stock_request' => false,
                'allow_partial_fulfillment' => false,
            ],
        ];
    }

    private function resolveBusiness(Outlet $outlet): ?Business
    {
        return $outlet->business_id
            ? Business::findCached($outlet->business_id)
            : ($outlet->relationLoaded('business') ? $outlet->business : null);
    }

    private function assertFeatureEnabled(?Business $business): void
    {
        if (! $business
            || ! $business->hasFeature(FeatureEnum::INVENTORY_MANAGEMENT)
            || ! $business->hasFeature(FeatureEnum::STOCK_TRANSFERS)) {
            abort(response()->json([
                'success' => false,
                'message' => 'Fitur Mutasi Stok Antar-Outlet tidak tersedia pada paket langganan bisnis Anda.',
                'error_code' => 'FEATURE_LOCKED',
                'is_feature_locked' => true,
                'feature' => FeatureEnum::STOCK_TRANSFERS->value,
            ], 403));
        }
    }

    private function findAccessibleTransfer(Outlet $outlet, string $id): StockTransfer
    {
        return StockTransfer::query()
            ->where('business_id', $outlet->business_id)
            ->where(function (Builder $q) use ($outlet) {
                $q->where('from_outlet_id', $outlet->id)
                    ->orWhere('to_outlet_id', $outlet->id);
            })
            ->findOrFail($id);
    }

    private function findOriginOutletTransfer(Outlet $outlet, string $id): StockTransfer
    {
        return StockTransfer::query()
            ->where('business_id', $outlet->business_id)
            ->where('from_outlet_id', $outlet->id)
            ->findOrFail($id);
    }

    private function findInitiatorOutletTransfer(Outlet $outlet, string $id): StockTransfer
    {
        return StockTransfer::query()
            ->where('business_id', $outlet->business_id)
            ->where(function (Builder $q) use ($outlet) {
                $q->where(function (Builder $push) use ($outlet) {
                    $push->where('initiation_type', '!=', StockInitiationType::PULL->value)
                        ->where('from_outlet_id', $outlet->id);
                })->orWhere(function (Builder $pull) use ($outlet) {
                    $pull->where('initiation_type', StockInitiationType::PULL->value)
                        ->where('to_outlet_id', $outlet->id);
                });
            })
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

    /**
     * @param  array<int, string>  $requiredPermissions
     */
    private function resolvePermissionOrPinAuthorizer(
        OutletDevice $device,
        User $actor,
        array $requiredPermissions,
        ?string $supervisorId,
        ?string $supervisorPin,
        bool $allowWhenSodEnabled,
        string $deniedMessage,
    ): User {
        if ($supervisorId !== null && $supervisorId !== '') {
            return $this->validateSupervisorOverride(
                device: $device,
                supervisorId: $supervisorId,
                supervisorPin: $supervisorPin,
                requiredPermissions: $requiredPermissions,
                allowWhenSodEnabled: $allowWhenSodEnabled,
            );
        }

        if ($this->userHasAnyPermission($actor, $requiredPermissions)) {
            return $actor;
        }

        throw new AuthorizationException($deniedMessage);
    }

    /**
     * @param  array<int, string>  $requiredPermissions
     */
    private function resolveSensitiveActionAuthorizer(
        OutletDevice $device,
        User $actor,
        array $requiredPermissions,
        ?string $supervisorId,
        ?string $supervisorPin,
    ): User {
        if ($supervisorId !== null && $supervisorId !== '') {
            return $this->validateSupervisorOverride(
                device: $device,
                supervisorId: $supervisorId,
                supervisorPin: $supervisorPin,
                requiredPermissions: $requiredPermissions,
                allowWhenSodEnabled: false,
            );
        }

        if ($this->userHasAnyPermission($actor, $requiredPermissions)) {
            return $actor;
        }

        throw new AuthorizationException('Anda tidak memiliki izin untuk melakukan tindakan ini.');
    }

    /**
     * @return array<int, string>|null
     */
    private function resolveActorOutletIds(?User $actor, string $businessId): ?array
    {
        if ($actor === null) {
            return null;
        }

        if ($actor->is_root_user) {
            return ['*'];
        }

        return $actor->outlets()
            ->where('outlets.business_id', $businessId)
            ->where('outlets.is_active', true)
            ->pluck('outlets.id')
            ->values()
            ->all();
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

    // ──────────────────────────────────────────────────────────────────────────
    // O(1) BATCH HYDRATION & SERIALIZATION HELPERS
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * @param  Collection<int, StockTransfer>  $transfers
     * @return Collection<string, InventoryBalance>
     */
    private function loadTransferBatchGraph(Collection $transfers, string $businessId): Collection
    {
        if ($transfers->isEmpty()) {
            return collect();
        }

        $outletIds = $transfers
            ->flatMap(fn (StockTransfer $t) => [$t->from_outlet_id, $t->to_outlet_id])
            ->filter()
            ->unique()
            ->values();

        $outletsMap = $outletIds->isNotEmpty()
            ? Outlet::query()->whereIn('id', $outletIds)->get(['id', 'name', 'is_stock_frozen'])->keyBy('id')
            : collect();

        $userIds = $transfers
            ->flatMap(fn (StockTransfer $t) => [
                $t->requested_by,
                $t->approved_by,
                $t->shipped_by,
                $t->received_by,
                $t->rejected_by,
                $t->voided_by,
            ])
            ->filter()
            ->unique()
            ->values();

        $usersMap = $userIds->isNotEmpty()
            ? User::query()
                ->whereIn('id', $userIds)
                ->get(['id', 'name'])
                ->each(fn (User $u) => $u->makeHidden(['has_pin', 'has_web_access', 'photo_url']))
                ->keyBy('id')
            : collect();

        $transferIds = $transfers->pluck('id')->values();
        $allItems = StockTransferItem::query()
            ->whereIn('stock_transfer_id', $transferIds)
            ->get();

        $itemIds = $allItems->pluck('inventory_item_id')->filter()->unique()->values();
        $inventoryItemsMap = $itemIds->isNotEmpty()
            ? InventoryItem::query()
                ->select(['id', 'business_id', 'product_item_id', 'uom_id', 'name'])
                ->whereIn('id', $itemIds)
                ->with([
                    'uom:id,name,code',
                    'productItem:id,product_id,uom_id,sku,barcode',
                    'productItem.uom:id,code,name',
                    'productItem.product:id,code',
                ])
                ->get()
                ->keyBy('id')
            : collect();

        $balancesByOutletItem = ($outletIds->isNotEmpty() && $itemIds->isNotEmpty())
            ? InventoryBalance::query()
                ->where('business_id', $businessId)
                ->whereIn('outlet_id', $outletIds)
                ->whereIn('inventory_item_id', $itemIds)
                ->get(['outlet_id', 'inventory_item_id', 'current_stock', 'reserved_stock', 'average_cost', 'last_cost'])
                ->keyBy(fn (InventoryBalance $b): string => $b->outlet_id.':'.$b->inventory_item_id)
            : collect();

        $itemsGrouped = $allItems->groupBy('stock_transfer_id');

        $transfers->each(function (StockTransfer $transfer) use ($outletsMap, $usersMap, $itemsGrouped, $inventoryItemsMap) {
            $transfer->setRelation('fromOutlet', $outletsMap->get($transfer->from_outlet_id));
            $transfer->setRelation('toOutlet', $outletsMap->get($transfer->to_outlet_id));
            $transfer->setRelation('requester', $transfer->requested_by ? $usersMap->get($transfer->requested_by) : null);
            $transfer->setRelation('approver', $transfer->approved_by ? $usersMap->get($transfer->approved_by) : null);
            $transfer->setRelation('shipper', $transfer->shipped_by ? $usersMap->get($transfer->shipped_by) : null);
            $transfer->setRelation('receiver', $transfer->received_by ? $usersMap->get($transfer->received_by) : null);
            $transfer->setRelation('rejecter', $transfer->rejected_by ? $usersMap->get($transfer->rejected_by) : null);
            $transfer->setRelation('voidedBy', $transfer->voided_by ? $usersMap->get($transfer->voided_by) : null);

            $rows = $itemsGrouped->get($transfer->id, collect());
            $rows->each(function (StockTransferItem $item) use ($inventoryItemsMap) {
                $item->setRelation('inventoryItem', $inventoryItemsMap->get($item->inventory_item_id));
            });
            $transfer->setRelation('items', $rows);
        });

        return $balancesByOutletItem;
    }

    /**
     * @param  Collection<string, InventoryBalance>  $balancesByOutletItem
     * @return array<string, mixed>
     */
    private function serializeTransfer(
        StockTransfer $transfer,
        Collection $balancesByOutletItem,
        bool $canViewHpp
    ): array {
        $statusVal = $transfer->status instanceof StockTransferStatus
            ? $transfer->status->value
            : (string) $transfer->status;
        $modeVal = $transfer->transfer_mode instanceof StockTransferMode
            ? $transfer->transfer_mode->value
            : (string) $transfer->transfer_mode;
        $initiationVal = $transfer->initiation_type instanceof StockInitiationType
            ? $transfer->initiation_type->value
            : (string) ($transfer->initiation_type ?: StockInitiationType::PUSH->value);

        $items = [];
        $totalCost = 0.0;
        if ($transfer->relationLoaded('items')) {
            foreach ($transfer->items as $item) {
                $invItem = $item->inventoryItem;
                $bal = $balancesByOutletItem->get($transfer->from_outlet_id.':'.$item->inventory_item_id);
                $sku = $invItem?->productItem?->sku ?? $invItem?->productItem?->product?->code;
                $uom = $invItem?->uom?->code
                    ?? $invItem?->productItem?->uom?->code
                    ?? $invItem?->uom?->name
                    ?? 'Pcs';

                $qty = (float) $item->qty;
                $unitCost = $canViewHpp && $item->unit_cost !== null ? (float) $item->unit_cost : null;
                $lineTotalCost = $unitCost !== null ? round($qty * $unitCost, 4) : null;
                if ($lineTotalCost !== null) {
                    $totalCost += $lineTotalCost;
                }

                $currentCost = null;
                if ($canViewHpp && $bal) {
                    $avg = (float) ($bal->average_cost ?? 0);
                    $currentCost = $avg > 0 ? $avg : (float) ($bal->last_cost ?? 0);
                }

                $items[] = [
                    'id' => $item->id,
                    'stock_transfer_id' => $item->stock_transfer_id,
                    'inventory_item_id' => $item->inventory_item_id,
                    'name' => $invItem?->name ?? '-',
                    'sku' => $sku ?: null,
                    'barcode' => $invItem?->productItem?->barcode ?: null,
                    'uom' => $uom,
                    'qty' => $qty,
                    'qty_requested' => $item->qty_requested !== null ? (float) $item->qty_requested : null,
                    'qty_received' => (float) $item->qty_received,
                    'qty_difference' => (float) $item->qty_difference,
                    'difference_reason' => $item->difference_reason,
                    'fulfillment_note' => $item->fulfillment_note,
                    'current_stock' => (float) ($bal?->current_stock ?? 0),
                    'reserved_stock' => max(0.0, (float) ($bal?->reserved_stock ?? 0)),
                    'available_stock' => (float) ($bal?->current_stock ?? 0) - max(0.0, (float) ($bal?->reserved_stock ?? 0)),
                    'current_cost' => $currentCost,
                    'unit_cost' => $unitCost,
                    'total_cost' => $lineTotalCost,
                ];
            }
        }

        return [
            'id' => $transfer->id,
            'from_outlet_id' => $transfer->from_outlet_id,
            'from_outlet_name' => $transfer->fromOutlet?->name,
            'to_outlet_id' => $transfer->to_outlet_id,
            'to_outlet_name' => $transfer->toOutlet?->name,
            'transfer_number' => $transfer->transfer_number,
            'transfer_mode' => $modeVal,
            'initiation_type' => $initiationVal,
            'status' => $statusVal,
            'requires_approval' => (bool) $transfer->requires_approval,
            'notes' => $transfer->notes,
            'requested_by' => $transfer->requested_by,
            'requester_name' => $transfer->requester?->name,
            'approved_by' => $transfer->approved_by,
            'approver_name' => $transfer->approver?->name,
            'shipped_by' => $transfer->shipped_by,
            'shipper_name' => $transfer->shipper?->name,
            'shipped_at' => $transfer->shipped_at?->toIso8601String(),
            'received_by' => $transfer->received_by,
            'receiver_name' => $transfer->receiver?->name,
            'received_at' => $transfer->received_at?->toIso8601String(),
            'rejected_by' => $transfer->rejected_by,
            'rejecter_name' => $transfer->rejecter?->name,
            'rejected_at' => $transfer->rejected_at?->toIso8601String(),
            'rejection_reason' => $transfer->rejection_reason,
            'voided_by' => $transfer->voided_by,
            'voided_by_name' => $transfer->voidedBy?->name,
            'voided_at' => $transfer->voided_at?->toIso8601String(),
            'void_reason' => $transfer->void_reason,
            'items_count' => (int) ($transfer->items_count ?? count($items)),
            'can_view_hpp' => $canViewHpp,
            'total_cost' => $canViewHpp ? round($totalCost, 4) : null,
            'created_at' => $transfer->created_at?->toIso8601String(),
            'updated_at' => $transfer->updated_at?->toIso8601String(),
            'items' => $items,
        ];
    }

    /**
     * Collect affected inventory balances belonging to the POS device's outlet.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectAffectedDeviceBalances(StockTransfer $transfer, string $deviceOutletId): array
    {
        $statusVal = $transfer->status instanceof StockTransferStatus
            ? $transfer->status
            : StockTransferStatus::tryFrom((string) $transfer->status);

        if (! in_array($statusVal, [
            StockTransferStatus::Requested,
            StockTransferStatus::Pending,
            StockTransferStatus::Rejected,
            StockTransferStatus::InTransit,
            StockTransferStatus::Completed,
            StockTransferStatus::Void,
        ], true)) {
            return [];
        }

        if ($transfer->from_outlet_id !== $deviceOutletId && $transfer->to_outlet_id !== $deviceOutletId) {
            return [];
        }

        $transfer->loadMissing('items');
        $ids = $transfer->items->pluck('inventory_item_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        return InventoryBalance::query()
            ->where('outlet_id', $deviceOutletId)
            ->whereIn('inventory_item_id', $ids)
            ->select(['inventory_item_id', 'current_stock', 'reserved_stock', 'updated_at'])
            ->get()
            ->map(fn (InventoryBalance $b): array => [
                'inventory_item_id' => $b->inventory_item_id,
                'current_stock' => (float) $b->current_stock,
                'reserved_stock' => max(0.0, (float) ($b->reserved_stock ?? 0)),
                'available_stock' => (float) $b->current_stock - max(0.0, (float) ($b->reserved_stock ?? 0)),
                'updated_at' => $b->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }
}
