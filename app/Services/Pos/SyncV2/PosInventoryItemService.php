<?php

declare(strict_types=1);

namespace App\Services\Pos\SyncV2;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\ProductCategory;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\User;
use App\Services\App\Inventory\StockQueryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PosInventoryItemService
{
    public function __construct(
        private readonly StockQueryService $stockQuery,
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * Paginate inventory items strictly scoped to the authenticated POS device's outlet,
     * reusing StockQueryService for 1:1 parity with Web Inventory > Barang.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginateForDevice(OutletDevice $device, array $filters): array
    {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = $this->resolveActor($device, (string) ($filters['actor_id'] ?? ''));
        if (! $this->userHasPermission($actor, PermissionEnum::INVENTORY_VIEW->value)) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk melihat daftar barang inventori.');
        }

        $canViewCost = $this->userHasPermission($actor, PermissionEnum::INVENTORY_VIEW_COST->value);
        $canUpdate = $this->userHasPermission($actor, PermissionEnum::INVENTORY_UPDATE->value);

        $businessId = (string) $outlet->business_id;
        $outletId = (string) $outlet->id;
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $queryRequest = new Request([
            'search' => $filters['search'] ?? null,
            'item_type' => $filters['item_type'] ?? null,
            'category_id' => $filters['category_id'] ?? null,
            'stock_status' => $filters['stock_status'] ?? null,
            'tracking_status' => $filters['tracking_status'] ?? null,
            'sort' => $filters['sort'] ?? 'item_name',
            'direction' => $filters['direction'] ?? 'asc',
            'page' => $page,
        ]);

        $summary = $this->stockQuery->getSummary(
            businessId: $businessId,
            accessibleOutletIds: [$outletId],
            isMultiOutletMode: false,
            canViewCost: $canViewCost,
        );

        [$normalizedSort, , $direction] = $this->stockQuery->resolveSort($queryRequest, $canViewCost, false);

        $paginator = $this->stockQuery->paginateStocks(
            businessId: $businessId,
            accessibleOutletIds: [$outletId],
            isMultiOutletMode: false,
            request: $queryRequest,
            canViewCost: $canViewCost,
            perPage: $perPage,
        );

        $categories = ProductCategory::query()
            ->where('business_id', $businessId)
            ->select(['id', 'name'])
            ->orderBy('name')
            ->get()
            ->map(fn (ProductCategory $c): array => [
                'id' => $c->id,
                'name' => $c->name,
            ])
            ->values()
            ->all();

        return [
            'items' => array_values($paginator->items()),
            'summary' => $summary,
            'categories' => $categories,
            'outlet' => [
                'id' => $outlet->id,
                'name' => $outlet->name,
            ],
            'filters' => [
                'search' => $filters['search'] ?? null,
                'item_type' => $filters['item_type'] ?? null,
                'category_id' => $filters['category_id'] ?? null,
                'stock_status' => $filters['stock_status'] ?? null,
                'tracking_status' => $filters['tracking_status'] ?? null,
                'sort' => $normalizedSort,
                'direction' => $direction,
            ],
            'permissions' => [
                'can_view_cost' => $canViewCost,
                'can_update' => $canUpdate,
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ];
    }

    /**
     * Load item detail, single-outlet balance snapshot, and first page of movements.
     *
     * @return array<string, mixed>
     */
    public function showForDevice(
        OutletDevice $device,
        string $id,
        string $actorId,
        int $perPage = 15,
    ): array {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = $this->resolveActor($device, $actorId);
        if (! $this->userHasPermission($actor, PermissionEnum::INVENTORY_VIEW->value)) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk melihat rincian barang inventori.');
        }

        $canViewCost = $this->userHasPermission($actor, PermissionEnum::INVENTORY_VIEW_COST->value);
        $canUpdate = $this->userHasPermission($actor, PermissionEnum::INVENTORY_UPDATE->value);
        $outletId = (string) $outlet->id;
        $clampedPerPage = max(5, min(50, $perPage));

        $detail = $this->stockQuery->getItemDetail(
            user: $actor,
            id: $id,
            requestedOutletId: $outletId,
            canViewCost: $canViewCost,
        );

        // Strictly scope detail response to the paired POS device outlet only.
        $deviceBalance = collect($detail['outlets'])
            ->firstWhere('outlet_id', $outletId);

        $movements = $deviceBalance !== null
            ? $this->stockQuery->paginateMovements(
                user: $actor,
                inventoryItemId: (string) $detail['item']['id'],
                outletId: $outletId,
                canViewCost: $canViewCost,
                perPage: $clampedPerPage,
            )
            : [
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $clampedPerPage,
                'total' => 0,
                'from' => null,
                'to' => null,
            ];

        return [
            'item' => $detail['item'],
            'current_balance' => $deviceBalance,
            'outlet' => [
                'id' => $outlet->id,
                'name' => $outlet->name,
            ],
            'movements' => $movements,
            'permissions' => [
                'can_view_cost' => $canViewCost,
                'can_update' => $canUpdate,
            ],
        ];
    }

    /**
     * Paginate movement history strictly scoped to the paired POS device outlet.
     *
     * @return array<string, mixed>
     */
    public function movementsForDevice(
        OutletDevice $device,
        string $id,
        string $actorId,
        int $page = 1,
        int $perPage = 15,
    ): array {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = $this->resolveActor($device, $actorId);
        if (! $this->userHasPermission($actor, PermissionEnum::INVENTORY_VIEW->value)) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk melihat riwayat mutasi stok.');
        }

        $canViewCost = $this->userHasPermission($actor, PermissionEnum::INVENTORY_VIEW_COST->value);
        $inventoryItemId = $this->stockQuery->resolveInventoryItemId((string) $outlet->business_id, $id);
        $clampedPerPage = max(5, min(50, $perPage));

        // Force pagination page parameter for StockQueryService::paginateMovements
        request()->merge(['page' => max(1, $page)]);

        return $this->stockQuery->paginateMovements(
            user: $actor,
            inventoryItemId: $inventoryItemId,
            outletId: (string) $outlet->id,
            canViewCost: $canViewCost,
            perPage: $clampedPerPage,
        );
    }

    /**
     * Update minimum stock threshold for an item balance at the device's outlet.
     *
     * @return array<string, mixed>
     */
    public function updateMinimumStockForDevice(
        OutletDevice $device,
        string $id,
        string $actorId,
        float $minimumStock,
    ): array {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = $this->resolveActor($device, $actorId);
        if (! $this->userHasPermission($actor, PermissionEnum::INVENTORY_UPDATE->value)) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mengubah batas minimum stok.');
        }

        $balance = InventoryBalance::query()
            ->where('business_id', $outlet->business_id)
            ->where('outlet_id', $outlet->id)
            ->where(function ($q) use ($id): void {
                $q->where('id', $id)->orWhere('inventory_item_id', $id);
            })
            ->firstOrFail();

        $oldMin = (float) $balance->minimum_stock;
        $balance->update(['minimum_stock' => $minimumStock]);
        $balance->refresh();

        $this->auditLogger->log(
            module: AuditModuleEnum::INVENTORY->value,
            action: 'inventory.minimum_stock_updated',
            description: "Memperbarui batas minimum stok dari {$oldMin} menjadi {$minimumStock} via POS.",
            subject: $balance,
            causer: $actor,
            businessId: (string) $outlet->business_id,
            outletId: (string) $outlet->id,
            properties: [
                'inventory_item_id' => $balance->inventory_item_id,
                'old_minimum_stock' => $oldMin,
                'new_minimum_stock' => (float) $balance->minimum_stock,
                'source' => 'pos',
                'device_id' => $device->id,
            ],
        );

        return [
            'balance_id' => $balance->id,
            'inventory_item_id' => $balance->inventory_item_id,
            'minimum_stock' => (float) $balance->minimum_stock,
            'minimum_stock_formatted' => $balance->minimum_stock_formatted,
        ];
    }

    /**
     * Toggle or reactivate inventory tracking for an item (1:1 with StockController::toggleTracking).
     *
     * @return array<string, mixed>
     */
    public function toggleTrackingForDevice(
        OutletDevice $device,
        string $id,
        string $actorId,
        bool $isActive,
    ): array {
        $outlet = $device->outlet;
        $this->assertFeatureEnabled($outlet);

        $actor = $this->resolveActor($device, $actorId);
        if (! $this->userHasPermission($actor, PermissionEnum::INVENTORY_UPDATE->value)) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mengubah status pelacakan stok.');
        }

        $businessId = (string) $outlet->business_id;
        $balance = InventoryBalance::query()
            ->where('business_id', $businessId)
            ->where('outlet_id', $outlet->id)
            ->find($id);

        if ($balance) {
            $item = InventoryItem::query()
                ->where('business_id', $businessId)
                ->with(['productItem.product'])
                ->findOrFail($balance->inventory_item_id);
        } else {
            $item = InventoryItem::query()
                ->where('business_id', $businessId)
                ->with(['productItem.product'])
                ->findOrFail($id);
        }

        $oldActive = (bool) $item->is_active;

        DB::transaction(function () use ($item, $isActive): void {
            $item->update(['is_active' => $isActive]);

            $productItem = $item->productItem;
            if ($productItem) {
                $productItem->update(['track_inventory' => $isActive]);

                $product = $productItem->product;
                if ($product && ! $product->has_variants) {
                    $product->update(['track_inventory' => $isActive]);
                }
            }
        });

        $this->auditLogger->log(
            module: AuditModuleEnum::INVENTORY->value,
            action: 'inventory.tracking_toggled',
            description: ($isActive ? 'Mengaktifkan' : 'Menonaktifkan')." pelacakan stok barang {$item->name} via POS.",
            subject: $item,
            causer: $actor,
            businessId: $businessId,
            outletId: (string) $outlet->id,
            properties: [
                'inventory_item_id' => $item->id,
                'old_is_active' => $oldActive,
                'new_is_active' => $isActive,
                'source' => 'pos',
                'device_id' => $device->id,
            ],
        );

        return [
            'inventory_item_id' => $item->id,
            'is_active' => (bool) $item->fresh()->is_active,
        ];
    }

    private function assertFeatureEnabled(Outlet $outlet): void
    {
        $business = $outlet->business;
        if (! $business || ! $business->hasFeature(FeatureEnum::INVENTORY_MANAGEMENT)) {
            abort(response()->json([
                'success' => false,
                'message' => 'Fitur Manajemen Inventori tidak tersedia pada paket langganan bisnis Anda.',
                'error_code' => 'FEATURE_LOCKED',
                'is_feature_locked' => true,
                'feature' => FeatureEnum::INVENTORY_MANAGEMENT->value,
            ], 403));
        }
    }

    private function resolveActor(OutletDevice $device, string $actorId): User
    {
        if ($actorId === '') {
            throw new AuthorizationException('Identitas staf aktif (actor_id) wajib disertakan.');
        }

        $outlet = $device->outlet;
        $user = User::query()
            ->where('business_id', $outlet->business_id)
            ->where('id', $actorId)
            ->where(function ($q) use ($outlet): void {
                $q->where('is_root_user', true)
                    ->orWhereHas('outlets', fn ($oq) => $oq->where('outlets.id', $outlet->id));
            })
            ->first();

        if (! $user) {
            throw new AuthorizationException('Staf tidak ditemukan atau tidak terdaftar pada outlet ini.');
        }

        return $user;
    }

    private function userHasPermission(User $user, string $permission): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        return $user->can($permission);
    }
}
