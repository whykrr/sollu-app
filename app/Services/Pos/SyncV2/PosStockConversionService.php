<?php

declare(strict_types=1);

namespace App\Services\Pos\SyncV2;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockConversionItem;
use App\Models\Inventory\StockConversionTemplate;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\User;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockConversionService;
use App\Services\App\Inventory\StockConversionTemplateService;
use App\Services\App\Inventory\StockFreezeService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PosStockConversionService
{
    public function __construct(
        private readonly StockConversionService $conversionService,
        private readonly StockConversionTemplateService $templateService,
        private readonly InventorySodService $sodService,
        private readonly StockFreezeService $freezeService,
    ) {}

    /**
     * Paginate stock conversions involving the authenticated POS device's outlet (O(1) queries).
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
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat konversi stok.');
            }
        }

        $canViewHpp = $actor ? ($business?->canUserViewConversionHpp($actor) ?? false) : false;

        $sort = (string) ($filters['sort'] ?? 'created_at');
        $direction = (string) ($filters['direction'] ?? 'desc');
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        $filterData = [
            'search' => $filters['search'] ?? null,
            'status' => $filters['status'] ?? null,
            'conversion_mode' => $filters['conversion_mode'] ?? null,
            'conversion_type' => $filters['conversion_type'] ?? 'all',
            'outlet_id' => $outlet->id,
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
        ];

        $paginator = StockConversion::query()
            ->where('stock_conversions.business_id', $outlet->business_id)
            ->select([
                'stock_conversions.id',
                'stock_conversions.business_id',
                'stock_conversions.from_outlet_id',
                'stock_conversions.to_outlet_id',
                'stock_conversions.conversion_number',
                'stock_conversions.conversion_mode',
                'stock_conversions.status',
                'stock_conversions.requires_approval',
                'stock_conversions.notes',
                'stock_conversions.created_by',
                'stock_conversions.approved_by',
                'stock_conversions.approved_at',
                'stock_conversions.received_by',
                'stock_conversions.received_at',
                'stock_conversions.voided_by',
                'stock_conversions.voided_at',
                'stock_conversions.void_reason',
                'stock_conversions.created_at',
                'stock_conversions.updated_at',
            ])
            ->withCount('items')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = collect($paginator->items());
        $balancesByOutletItem = $this->loadConversionBatchGraph($rows, (string) $outlet->business_id);

        $conversions = $rows
            ->map(fn (StockConversion $conversion): array => $this->serializeConversion($conversion, $balancesByOutletItem, $canViewHpp))
            ->values()
            ->all();

        return [
            'conversions' => $conversions,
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
     * Fetch a single stock conversion detail scoped to the device's outlet.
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
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat rincian konversi stok.');
            }
        }

        $canViewHpp = $actor ? ($business?->canUserViewConversionHpp($actor) ?? false) : false;

        $conversion = $this->findAccessibleConversion($outlet, $id);
        $balancesByOutletItem = $this->loadConversionBatchGraph(collect([$conversion]), (string) $outlet->business_id, withTemplates: true);

        return [
            'conversion' => $this->serializeConversion($conversion, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'actor_outlet_ids' => $this->resolveActorOutletIds($actor, (string) $outlet->business_id),
            'capabilities' => $actor ? $this->conversionService->resolveActionCapabilities($conversion, $actor) : null,
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Search convertible inventory items for the device's outlet (or destination outlet if cross-outlet enabled).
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
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk mencari barang konversi stok.');
            }
        }

        $canViewHpp = $actor ? ($business?->canUserViewConversionHpp($actor) ?? false) : false;

        $targetOutletId = trim((string) ($filters['outlet_id'] ?? $outlet->id));
        if ($targetOutletId === '') {
            $targetOutletId = $outlet->id;
        }

        $role = (string) ($filters['role'] ?? 'source');

        if ($targetOutletId !== $outlet->id) {
            if (! $business?->isCrossOutletConversionEnabled()) {
                throw new AuthorizationException('Konversi stok lintas outlet tidak diaktifkan.');
            }

            $targetExists = Outlet::query()
                ->where('business_id', $outlet->business_id)
                ->where('is_active', true)
                ->where('id', $targetOutletId)
                ->exists();

            if (! $targetExists) {
                throw new AuthorizationException('Outlet tujuan tidak ditemukan atau tidak aktif.');
            }

            if ($role !== 'target' && $actor !== null && ! $this->conversionService->userHasOutletAccess($actor, $business, $targetOutletId)) {
                throw new AuthorizationException('Anda tidak memiliki akses ke outlet tersebut.');
            }
        }
        $search = trim((string) ($filters['query'] ?? $filters['search'] ?? ''));
        $limit = max(1, min(50, (int) ($filters['limit'] ?? 20)));
        $excludeId = ! empty($filters['exclude_id']) ? (string) $filters['exclude_id'] : null;
        $businessId = (string) $outlet->business_id;

        $query = DB::table('inventory_items')
            ->where('inventory_items.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('products', 'product_items.product_id', '=', 'products.id')
            ->leftJoin('uoms as ii_uoms', 'inventory_items.uom_id', '=', 'ii_uoms.id')
            ->leftJoin('uoms as pi_uoms', 'product_items.uom_id', '=', 'pi_uoms.id')
            ->leftJoin('inventory_balances', function ($join) use ($businessId, $targetOutletId) {
                $join->on('inventory_balances.inventory_item_id', '=', 'inventory_items.id')
                    ->where('inventory_balances.business_id', '=', $businessId)
                    ->where('inventory_balances.outlet_id', '=', $targetOutletId);
            })
            ->where('product_items.track_inventory', true)
            ->whereNull('product_items.deleted_at');

        if ($excludeId !== null) {
            $query->where('inventory_items.id', '!=', $excludeId);
        }

        if ($role === 'target') {
            $query->where(function ($q) use ($targetOutletId) {
                $q->where('product_items.item_type', 'raw_material')
                    ->orWhereExists(function ($sub) use ($targetOutletId) {
                        $sub->select(DB::raw(1))
                            ->from('outlet_product')
                            ->whereColumn('outlet_product.product_id', 'product_items.product_id')
                            ->where('outlet_product.outlet_id', $targetOutletId)
                            ->where('outlet_product.is_enabled', true);
                    });
            });
        } elseif ($role === 'source') {
            $query->where(function ($q) use ($targetOutletId) {
                $q->where('product_items.item_type', 'raw_material')
                    ->orWhereExists(function ($sub) use ($targetOutletId) {
                        $sub->select(DB::raw(1))
                            ->from('outlet_product')
                            ->whereColumn('outlet_product.product_id', 'product_items.product_id')
                            ->where('outlet_product.outlet_id', $targetOutletId)
                            ->where('outlet_product.is_enabled', true);
                    })
                    ->orWhere('inventory_balances.current_stock', '>', 0);
            });
        }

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
            'product_items.sku',
            'products.code as product_code',
            'product_items.barcode',
            'product_items.item_type',
            DB::raw("COALESCE(ii_uoms.code, pi_uoms.code, 'Pcs') as uom"),
            DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock'),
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
                $code = filled($row->sku) ? $row->sku : ($row->product_code ?: null);
                $avgCost = null;
                if ($canViewHpp) {
                    $avg = (float) ($row->average_cost ?? 0);
                    $avgCost = $avg > 0 ? $avg : (float) ($row->last_cost ?? 0);
                }

                return [
                    'inventory_item_id' => $row->id,
                    'name' => $row->name,
                    'code' => $code,
                    'sku' => $code,
                    'barcode' => $row->barcode ?: null,
                    'item_type' => $row->item_type,
                    'uom' => $row->uom,
                    'current_stock' => (float) ($row->current_stock ?? 0),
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
     * List active sibling outlets eligible for cross-outlet stock conversion.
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
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat daftar outlet.');
            }
        }

        if (! $business?->isCrossOutletConversionEnabled()) {
            return [
                'outlets' => [],
                'allow_cross_outlet' => false,
            ];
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
            'allow_cross_outlet' => count($outlets) > 0,
            'actor_outlet_ids' => $this->resolveActorOutletIds($actor, (string) $outlet->business_id),
        ];
    }

    /**
     * Create a new stock conversion from POS device (draft, pending approval, waiting receipt, or completed).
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
        if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_CREATE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk membuat konversi stok.');
        }

        $toOutletId = ! empty($data['to_outlet_id']) ? (string) $data['to_outlet_id'] : $outlet->id;
        $payload = [
            'from_outlet_id' => $outlet->id,
            'to_outlet_id' => $toOutletId,
            'notes' => $data['notes'] ?? null,
            'is_draft' => (bool) ($data['is_draft'] ?? false),
            'items' => $data['items'],
        ];

        $explicitId = isset($data['id']) && is_string($data['id']) ? $data['id'] : null;
        $occurredAt = ! empty($data['occurred_at']) ? Carbon::parse((string) $data['occurred_at']) : null;

        try {
            $conversion = $this->conversionService->create($payload, $actor, $explicitId, $occurredAt);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        $canViewHpp = $business?->canUserViewConversionHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadConversionBatchGraph(collect([$conversion]), (string) $outlet->business_id, withTemplates: true);

        return [
            'conversion' => $this->serializeConversion($conversion, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($conversion, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Update an existing draft stock conversion created at this outlet.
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
        if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_UPDATE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mengubah draf konversi stok.');
        }

        $conversion = $this->findOriginOutletConversion($outlet, $id);
        $toOutletId = ! empty($data['to_outlet_id']) ? (string) $data['to_outlet_id'] : $conversion->to_outlet_id;

        $payload = [
            'from_outlet_id' => $outlet->id,
            'to_outlet_id' => $toOutletId,
            'notes' => $data['notes'] ?? null,
            'is_draft' => (bool) ($data['is_draft'] ?? false),
            'items' => $data['items'],
        ];

        try {
            $updated = $this->conversionService->update($conversion, $payload, $actor);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        $canViewHpp = $business?->canUserViewConversionHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadConversionBatchGraph(collect([$updated]), (string) $outlet->business_id, withTemplates: true);

        return [
            'conversion' => $this->serializeConversion($updated, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($updated, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Delete a draft stock conversion.
     *
     * @return array<string, mixed>
     */
    public function deleteForDevice(OutletDevice $device, string $id, string $actorId): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = $this->resolveActor($device, $actorId);
        if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_DELETE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk menghapus draf konversi stok.');
        }

        $conversion = $this->findOriginOutletConversion($outlet, $id);
        $this->conversionService->delete($conversion, $actor);

        return [
            'deleted_id' => $id,
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Approve a pending-approval stock conversion (RBAC + SoD + Supervisor PIN fallback).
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

        $conversion = $this->findOriginOutletConversion($outlet, $id);
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $effectiveApprover = $this->resolvePermissionOrPinAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: [PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value],
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
            allowWhenSodEnabled: true,
            deniedMessage: 'Anda tidak memiliki izin untuk memvalidasi konversi stok.',
        );

        $approved = $this->conversionService->approve($conversion, $effectiveApprover);
        $canViewHpp = $business?->canUserViewConversionHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadConversionBatchGraph(collect([$approved]), (string) $outlet->business_id, withTemplates: true);

        return [
            'conversion' => $this->serializeConversion($approved, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($approved, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Reject a pending-approval stock conversion.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function rejectForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $conversion = $this->findOriginOutletConversion($outlet, $id);
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $effectiveReviewer = $this->resolvePermissionOrPinAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: [PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value],
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
            allowWhenSodEnabled: true,
            deniedMessage: 'Anda tidak memiliki izin untuk menolak konversi stok.',
        );

        $rejected = $this->conversionService->reject($conversion, (string) $data['notes'], $effectiveReviewer);
        $canViewHpp = $business?->canUserViewConversionHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadConversionBatchGraph(collect([$rejected]), (string) $outlet->business_id, withTemplates: true);

        return [
            'conversion' => $this->serializeConversion($rejected, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Confirm physical receipt for a WaitingReceipt conversion at its destination outlet.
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

        $conversion = $this->findAccessibleConversion($outlet, $id);
        if ($conversion->to_outlet_id !== $outlet->id) {
            throw new AuthorizationException('Penerimaan barang hanya dapat dikonfirmasi dari outlet tujuan.');
        }

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        $effectiveReceiver = $this->resolvePermissionOrPinAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: [PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value],
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
            allowWhenSodEnabled: true,
            deniedMessage: 'Anda tidak memiliki izin untuk mengonfirmasi penerimaan konversi stok.',
        );

        $received = $this->conversionService->receive($conversion, $data, $effectiveReceiver);
        $canViewHpp = $business?->canUserViewConversionHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadConversionBatchGraph(collect([$received]), (string) $outlet->business_id, withTemplates: true);

        return [
            'conversion' => $this->serializeConversion($received, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($received, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * Void a stock conversion (direct if actor has delete permission; Supervisor PIN fallback if enabled).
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

        $conversion = $this->findOriginOutletConversion($outlet, $id);
        $actor = $this->resolveActor($device, (string) $data['actor_id']);

        $effectiveUser = $this->resolveSensitiveActionAuthorizer(
            device: $device,
            actor: $actor,
            requiredPermissions: [PermissionEnum::INVENTORY_CONVERSION_DELETE->value],
            supervisorId: isset($data['supervisor_id']) ? (string) $data['supervisor_id'] : null,
            supervisorPin: isset($data['supervisor_pin']) ? (string) $data['supervisor_pin'] : null,
        );

        $voided = $this->conversionService->void($conversion, $effectiveUser, (string) ($data['reason'] ?? ''));
        $canViewHpp = $business?->canUserViewConversionHpp($actor) ?? false;
        $balancesByOutletItem = $this->loadConversionBatchGraph(collect([$voided]), (string) $outlet->business_id, withTemplates: true);

        return [
            'conversion' => $this->serializeConversion($voided, $balancesByOutletItem, $canViewHpp),
            'can_view_hpp' => $canViewHpp,
            'updated_inventory_balances' => $this->collectAffectedDeviceBalances($voided, $outlet->id),
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    // ──────────────────────────────────────────────────────────────────────────
    // TEMPLATES CRUD (O(1) Batched Metadata & Outlet Catalog Filter)
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listTemplatesForDevice(OutletDevice $device, array $filters): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = null;
        if (! empty($filters['actor_id'])) {
            $actor = $this->resolveActor($device, (string) $filters['actor_id']);
            if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_VIEW->value])) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk melihat template konversi stok.');
            }
        }

        $canViewHpp = $actor ? ($business?->canUserViewConversionHpp($actor) ?? false) : false;
        $businessId = (string) $outlet->business_id;
        $applyOutletFilter = filter_var($filters['filter_by_outlet'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $fromOutletId = $applyOutletFilter ? $outlet->id : '';
        $toOutletId = $applyOutletFilter
            ? (trim((string) ($filters['to_outlet_id'] ?? '')) ?: $outlet->id)
            : '';
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 30)));

        $query = StockConversionTemplate::query()
            ->where('business_id', $businessId)
            ->filters([
                'search' => $filters['search'] ?? $filters['query'] ?? null,
                'is_active' => $filters['is_active'] ?? null,
            ]);

        if ($applyOutletFilter) {
            $query->where(function (Builder $outer) use ($fromOutletId, $toOutletId) {
                $outer->where(function (Builder $forward) use ($fromOutletId, $toOutletId) {
                    $this->applyFlatOutletCatalogExists($forward, 'stock_conversion_templates.source_inventory_item_id', $fromOutletId, true);
                    $this->applyFlatOutletCatalogExists($forward, 'stock_conversion_templates.target_inventory_item_id', $toOutletId, false);
                })->orWhere(function (Builder $reverse) use ($fromOutletId, $toOutletId) {
                    $reverse->where('stock_conversion_templates.is_bidirectional', true);
                    $this->applyFlatOutletCatalogExists($reverse, 'stock_conversion_templates.target_inventory_item_id', $fromOutletId, true);
                    $this->applyFlatOutletCatalogExists($reverse, 'stock_conversion_templates.source_inventory_item_id', $toOutletId, false);
                });
            });
        }

        $templates = $query
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        $itemsMap = $this->preloadTemplateItems($templates);
        $serialized = $this->serializeTemplates(
            templates: $templates,
            itemsMap: $itemsMap,
            businessId: $businessId,
            fromOutletId: $fromOutletId !== '' ? $fromOutletId : $outlet->id,
            toOutletId: $toOutletId !== '' ? $toOutletId : $outlet->id,
            canViewHpp: $canViewHpp,
        );

        return [
            'templates' => $serialized,
            'can_view_hpp' => $canViewHpp,
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createTemplateForDevice(OutletDevice $device, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_CREATE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk membuat template konversi stok.');
        }

        try {
            $template = $this->templateService->create($data, $actor);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['template' => $e->getMessage()]);
        }

        $canViewHpp = $business?->canUserViewConversionHpp($actor) ?? false;
        $collection = collect([$template]);
        $itemsMap = $this->preloadTemplateItems($collection);
        $serialized = $this->serializeTemplates($collection, $itemsMap, (string) $outlet->business_id, $outlet->id, $outlet->id, $canViewHpp);

        return [
            'template' => $serialized[0],
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateTemplateForDevice(OutletDevice $device, string $id, array $data): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = $this->resolveActor($device, (string) $data['actor_id']);
        if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_UPDATE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk mengubah template konversi stok.');
        }

        $template = StockConversionTemplate::query()
            ->where('business_id', $outlet->business_id)
            ->findOrFail($id);

        try {
            $updated = $this->templateService->update($template, $data);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['template' => $e->getMessage()]);
        }

        $canViewHpp = $business?->canUserViewConversionHpp($actor) ?? false;
        $collection = collect([$updated]);
        $itemsMap = $this->preloadTemplateItems($collection);
        $serialized = $this->serializeTemplates($collection, $itemsMap, (string) $outlet->business_id, $outlet->id, $outlet->id, $canViewHpp);

        return [
            'template' => $serialized[0],
            'policy' => $this->buildPolicySnapshot($outlet, $business),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteTemplateForDevice(OutletDevice $device, string $id, string $actorId): array
    {
        $outlet = $device->outlet;
        $business = $this->resolveBusiness($outlet);
        $this->assertFeatureEnabled($business);

        $actor = $this->resolveActor($device, $actorId);
        if (! $this->userHasAnyPermission($actor, [PermissionEnum::INVENTORY_CONVERSION_DELETE->value])) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk menghapus template konversi stok.');
        }

        $template = StockConversionTemplate::query()
            ->where('business_id', $outlet->business_id)
            ->findOrFail($id);

        $this->templateService->delete($template);

        return [
            'deleted_id' => $id,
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
            'inventory_conversion' => $resolvedBusiness?->getInventoryConversionSettings() ?? [
                'workflow_mode' => StockConversionMode::DIRECT->value,
                'allow_cross_outlet' => false,
                'show_hpp' => true,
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
            || ! $business->hasFeature(FeatureEnum::STOCK_CONVERSIONS)) {
            abort(response()->json([
                'success' => false,
                'message' => 'Fitur Konversi Stok tidak tersedia pada paket langganan bisnis Anda.',
                'error_code' => 'FEATURE_LOCKED',
                'is_feature_locked' => true,
                'feature' => FeatureEnum::STOCK_CONVERSIONS->value,
            ], 403));
        }
    }

    private function findAccessibleConversion(Outlet $outlet, string $id): StockConversion
    {
        return StockConversion::query()
            ->where('business_id', $outlet->business_id)
            ->where(function (Builder $q) use ($outlet) {
                $q->where('from_outlet_id', $outlet->id)
                    ->orWhere('to_outlet_id', $outlet->id);
            })
            ->findOrFail($id);
    }

    private function findOriginOutletConversion(Outlet $outlet, string $id): StockConversion
    {
        return StockConversion::query()
            ->where('business_id', $outlet->business_id)
            ->where('from_outlet_id', $outlet->id)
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
     * Batch-load all outlets, users, line items, unique inventory items, and inventory balances
     * across a collection of StockConversions using constant queries.
     *
     * @param  Collection<int, StockConversion>  $conversions
     * @return Collection<string, InventoryBalance>
     */
    private function loadConversionBatchGraph(
        Collection $conversions,
        string $businessId,
        bool $withTemplates = false
    ): Collection {
        if ($conversions->isEmpty()) {
            return collect();
        }

        $outletIds = $conversions
            ->flatMap(fn (StockConversion $c) => [$c->from_outlet_id, $c->to_outlet_id])
            ->filter()
            ->unique()
            ->values();

        $outletsMap = $outletIds->isNotEmpty()
            ? Outlet::query()->whereIn('id', $outletIds)->get(['id', 'name', 'is_stock_frozen'])->keyBy('id')
            : collect();

        $userIds = $conversions
            ->flatMap(fn (StockConversion $c) => [$c->created_by, $c->approved_by, $c->received_by, $c->voided_by])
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

        $conversionIds = $conversions->pluck('id')->values();
        $itemsQuery = StockConversionItem::query()->whereIn('stock_conversion_id', $conversionIds);
        if ($withTemplates) {
            $itemsQuery->with('template:id,name,source_qty,target_qty,is_bidirectional');
        }
        $allLineItems = $itemsQuery->get();

        $allItemIds = $allLineItems
            ->flatMap(fn (StockConversionItem $i) => [$i->source_inventory_item_id, $i->target_inventory_item_id])
            ->filter()
            ->unique()
            ->values();

        $inventoryItemsMap = $allItemIds->isNotEmpty()
            ? InventoryItem::query()
                ->select(['id', 'business_id', 'product_item_id', 'uom_id', 'name'])
                ->whereIn('id', $allItemIds)
                ->with([
                    'uom:id,name,code',
                    'productItem:id,product_id,uom_id,sku,barcode,item_type',
                    'productItem.uom:id,code',
                    'productItem.product:id,code',
                ])
                ->get()
                ->keyBy('id')
            : collect();

        $lineItemsByConversion = $allLineItems->groupBy('stock_conversion_id');

        $conversions->each(function (StockConversion $conversion) use ($outletsMap, $usersMap, $lineItemsByConversion, $inventoryItemsMap) {
            $conversion->setRelation('fromOutlet', $outletsMap->get($conversion->from_outlet_id));
            $conversion->setRelation('toOutlet', $outletsMap->get($conversion->to_outlet_id));
            $conversion->setRelation('creator', $conversion->created_by ? $usersMap->get($conversion->created_by) : null);
            $conversion->setRelation('approver', $conversion->approved_by ? $usersMap->get($conversion->approved_by) : null);
            $conversion->setRelation('receiver', $conversion->received_by ? $usersMap->get($conversion->received_by) : null);
            $conversion->setRelation('voidedBy', $conversion->voided_by ? $usersMap->get($conversion->voided_by) : null);

            $lines = $lineItemsByConversion->get($conversion->id, collect());
            $lines->each(function (StockConversionItem $line) use ($inventoryItemsMap) {
                $line->setRelation('sourceInventoryItem', $inventoryItemsMap->get($line->source_inventory_item_id));
                $line->setRelation('targetInventoryItem', $inventoryItemsMap->get($line->target_inventory_item_id));
            });
            $conversion->setRelation('items', $lines);
        });

        if ($allItemIds->isEmpty() || $outletIds->isEmpty()) {
            return collect();
        }

        return InventoryBalance::query()
            ->where('business_id', $businessId)
            ->whereIn('outlet_id', $outletIds)
            ->whereIn('inventory_item_id', $allItemIds)
            ->get(['outlet_id', 'inventory_item_id', 'current_stock', 'average_cost', 'last_cost'])
            ->keyBy(fn (InventoryBalance $b): string => $b->outlet_id.':'.$b->inventory_item_id);
    }

    /**
     * @param  Collection<string, InventoryBalance>  $balancesByOutletItem
     * @return array<string, mixed>
     */
    public function serializeConversion(
        StockConversion $conversion,
        Collection $balancesByOutletItem,
        bool $canViewHpp
    ): array {
        $statusVal = $conversion->status instanceof StockConversionStatus
            ? $conversion->status->value
            : (string) $conversion->status;
        $modeVal = $conversion->conversion_mode instanceof StockConversionMode
            ? $conversion->conversion_mode->value
            : (string) $conversion->conversion_mode;

        $items = [];
        if ($conversion->relationLoaded('items')) {
            foreach ($conversion->items as $item) {
                $src = $item->sourceInventoryItem;
                $tgt = $item->targetInventoryItem;

                $srcBal = $balancesByOutletItem->get($conversion->from_outlet_id.':'.$item->source_inventory_item_id);
                $tgtBal = $balancesByOutletItem->get($conversion->to_outlet_id.':'.$item->target_inventory_item_id);

                $srcCode = $this->resolveItemCode($src);
                $tgtCode = $this->resolveItemCode($tgt);
                $srcCost = null;
                if ($canViewHpp && $srcBal) {
                    $avg = (float) ($srcBal->average_cost ?? 0);
                    $srcCost = $avg > 0 ? $avg : (float) ($srcBal->last_cost ?? 0);
                }

                $items[] = [
                    'id' => $item->id,
                    'stock_conversion_id' => $item->stock_conversion_id,
                    'template_id' => $item->template_id,
                    'source_inventory_item_id' => $item->source_inventory_item_id,
                    'source_name' => $src?->name ?? '-',
                    'source_code' => $srcCode,
                    'source_sku' => $srcCode,
                    'source_barcode' => $src?->productItem?->barcode ?: null,
                    'source_uom' => $this->resolveItemUom($src),
                    'source_qty' => (float) $item->source_qty,
                    'current_source_stock' => (float) ($srcBal?->current_stock ?? 0),
                    'current_source_cost' => $srcCost,
                    'source_unit_cost' => $canViewHpp && $item->source_unit_cost !== null ? (float) $item->source_unit_cost : null,
                    'total_source_cost' => $canViewHpp && $item->total_source_cost !== null ? (float) $item->total_source_cost : null,
                    'source_stock_before' => $item->source_stock_before !== null ? (float) $item->source_stock_before : null,
                    'source_stock_after' => $item->source_stock_after !== null ? (float) $item->source_stock_after : null,
                    'target_inventory_item_id' => $item->target_inventory_item_id,
                    'target_name' => $tgt?->name ?? '-',
                    'target_code' => $tgtCode,
                    'target_sku' => $tgtCode,
                    'target_barcode' => $tgt?->productItem?->barcode ?: null,
                    'target_uom' => $this->resolveItemUom($tgt),
                    'target_qty' => (float) $item->target_qty,
                    'current_target_stock' => (float) ($tgtBal?->current_stock ?? 0),
                    'target_unit_cost' => $canViewHpp && $item->target_unit_cost !== null ? (float) $item->target_unit_cost : null,
                    'target_stock_before' => $item->target_stock_before !== null ? (float) $item->target_stock_before : null,
                    'target_stock_after' => $item->target_stock_after !== null ? (float) $item->target_stock_after : null,
                    'qty_received' => (float) $item->qty_received,
                    'qty_difference' => (float) $item->qty_difference,
                    'difference_reason' => $item->difference_reason,
                    'notes' => $item->notes,
                ];
            }
        }

        return [
            'id' => $conversion->id,
            'from_outlet_id' => $conversion->from_outlet_id,
            'from_outlet_name' => $conversion->fromOutlet?->name,
            'to_outlet_id' => $conversion->to_outlet_id,
            'to_outlet_name' => $conversion->toOutlet?->name,
            'is_cross_outlet' => $conversion->from_outlet_id !== $conversion->to_outlet_id,
            'conversion_number' => $conversion->conversion_number,
            'conversion_mode' => $modeVal,
            'status' => $statusVal,
            'requires_approval' => (bool) $conversion->requires_approval,
            'notes' => $conversion->notes,
            'created_by' => $conversion->created_by,
            'creator_name' => $conversion->creator?->name,
            'approved_by' => $conversion->approved_by,
            'approver_name' => $conversion->approver?->name,
            'approved_at' => $conversion->approved_at?->toIso8601String(),
            'received_by' => $conversion->received_by,
            'receiver_name' => $conversion->receiver?->name,
            'received_at' => $conversion->received_at?->toIso8601String(),
            'voided_by' => $conversion->voided_by,
            'voided_by_name' => $conversion->voidedBy?->name,
            'voided_at' => $conversion->voided_at?->toIso8601String(),
            'void_reason' => $conversion->void_reason,
            'items_count' => (int) ($conversion->items_count ?? count($items)),
            'can_view_hpp' => $canViewHpp,
            'created_at' => $conversion->created_at?->toIso8601String(),
            'updated_at' => $conversion->updated_at?->toIso8601String(),
            'items' => $items,
        ];
    }

    /**
     * Collect affected inventory_item_ids belonging to the current POS device's outlet.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectAffectedDeviceBalances(StockConversion $conversion, string $deviceOutletId): array
    {
        $statusVal = $conversion->status instanceof StockConversionStatus
            ? $conversion->status
            : StockConversionStatus::tryFrom((string) $conversion->status);

        if (! in_array($statusVal, [StockConversionStatus::Completed, StockConversionStatus::WaitingReceipt, StockConversionStatus::Voided], true)) {
            return [];
        }

        $itemIds = collect();
        if ($conversion->from_outlet_id === $deviceOutletId) {
            $itemIds = $itemIds->merge($conversion->items->pluck('source_inventory_item_id'));
        }
        if ($conversion->to_outlet_id === $deviceOutletId) {
            $itemIds = $itemIds->merge($conversion->items->pluck('target_inventory_item_id'));
        }

        $ids = $itemIds->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        return InventoryBalance::query()
            ->where('outlet_id', $deviceOutletId)
            ->whereIn('inventory_item_id', $ids)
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

    private function applyFlatOutletCatalogExists(Builder $query, string $itemColumn, string $outletId, bool $allowPositiveBalance): void
    {
        $query->whereExists(function ($sub) use ($itemColumn, $outletId, $allowPositiveBalance) {
            $sub->select(DB::raw(1))
                ->from('inventory_items as ii')
                ->join('product_items as pi', 'ii.product_item_id', '=', 'pi.id')
                ->whereColumn('ii.id', $itemColumn)
                ->where('ii.is_active', true)
                ->where('pi.track_inventory', true)
                ->whereNull('pi.deleted_at')
                ->where(function ($access) use ($outletId, $allowPositiveBalance) {
                    $access->where('pi.item_type', 'raw_material')
                        ->orWhereExists(function ($op) use ($outletId) {
                            $op->select(DB::raw(1))
                                ->from('outlet_product')
                                ->whereColumn('outlet_product.product_id', 'pi.product_id')
                                ->where('outlet_product.outlet_id', $outletId)
                                ->where('outlet_product.is_enabled', true);
                        });

                    if ($allowPositiveBalance) {
                        $access->orWhereExists(function ($bal) use ($outletId) {
                            $bal->select(DB::raw(1))
                                ->from('inventory_balances')
                                ->whereColumn('inventory_balances.inventory_item_id', 'ii.id')
                                ->where('inventory_balances.outlet_id', $outletId)
                                ->where('inventory_balances.current_stock', '>', 0);
                        });
                    }
                });
        });
    }

    /**
     * @param  Collection<int, StockConversionTemplate>  $templates
     * @return Collection<string, InventoryItem>
     */
    private function preloadTemplateItems(Collection $templates): Collection
    {
        $allItemIds = $templates
            ->flatMap(fn (StockConversionTemplate $tpl) => [$tpl->source_inventory_item_id, $tpl->target_inventory_item_id])
            ->filter()
            ->unique()
            ->values();

        if ($allItemIds->isEmpty()) {
            return collect();
        }

        $itemsMap = InventoryItem::query()
            ->select(['id', 'business_id', 'product_item_id', 'uom_id', 'name'])
            ->whereIn('id', $allItemIds)
            ->with([
                'uom:id,name,code',
                'productItem:id,product_id,uom_id,sku,barcode,item_type',
                'productItem.uom:id,code',
                'productItem.product:id,code',
            ])
            ->get()
            ->keyBy('id');

        $templates->each(function (StockConversionTemplate $tpl) use ($itemsMap) {
            $tpl->setRelation('sourceInventoryItem', $itemsMap->get($tpl->source_inventory_item_id));
            $tpl->setRelation('targetInventoryItem', $itemsMap->get($tpl->target_inventory_item_id));
        });

        return $itemsMap;
    }

    /**
     * @param  Collection<int, StockConversionTemplate>  $templates
     * @param  Collection<string, InventoryItem>  $itemsMap
     * @return array<int, array<string, mixed>>
     */
    private function serializeTemplates(
        Collection $templates,
        Collection $itemsMap,
        string $businessId,
        string $fromOutletId,
        string $toOutletId,
        bool $canViewHpp
    ): array {
        if ($templates->isEmpty()) {
            return [];
        }

        $allItemIds = $itemsMap->keys()->values();
        $outletIds = array_values(array_unique(array_filter([$fromOutletId, $toOutletId])));

        $balancesByOutletItem = $allItemIds->isNotEmpty()
            ? InventoryBalance::query()
                ->where('business_id', $businessId)
                ->whereIn('outlet_id', $outletIds)
                ->whereIn('inventory_item_id', $allItemIds)
                ->get(['outlet_id', 'inventory_item_id', 'current_stock', 'average_cost', 'last_cost'])
                ->keyBy(fn (InventoryBalance $b): string => $b->outlet_id.':'.$b->inventory_item_id)
            : collect();

        $productIds = $itemsMap
            ->map(fn (InventoryItem $item) => $item->productItem?->product_id)
            ->filter()
            ->unique()
            ->values();

        $enabledByOutletProduct = $productIds->isNotEmpty()
            ? DB::table('outlet_product')
                ->whereIn('outlet_id', $outletIds)
                ->whereIn('product_id', $productIds)
                ->where('is_enabled', true)
                ->get(['outlet_id', 'product_id'])
                ->mapWithKeys(fn ($row) => [$row->outlet_id.':'.$row->product_id => true])
            : collect();

        $isValidAt = function (?InventoryItem $item, string $outletId, bool $allowBalance) use ($enabledByOutletProduct, $balancesByOutletItem): bool {
            if (! $item || ! $item->productItem) {
                return false;
            }
            if ($item->productItem->item_type === 'raw_material') {
                return true;
            }
            if ($item->productItem->product_id && $enabledByOutletProduct->has($outletId.':'.$item->productItem->product_id)) {
                return true;
            }

            $bal = $balancesByOutletItem->get($outletId.':'.$item->id);

            return $allowBalance && (float) ($bal?->current_stock ?? 0) > 0;
        };

        return $templates->map(function (StockConversionTemplate $tpl) use (
            $fromOutletId,
            $toOutletId,
            $balancesByOutletItem,
            $isValidAt,
            $canViewHpp
        ): array {
            $src = $tpl->sourceInventoryItem;
            $tgt = $tpl->targetInventoryItem;

            $forwardValid = $isValidAt($src, $fromOutletId, true) && $isValidAt($tgt, $toOutletId, false);
            $suggestedReversed = false;
            if (! $forwardValid && $tpl->is_bidirectional) {
                $reverseValid = $isValidAt($tgt, $fromOutletId, true) && $isValidAt($src, $toOutletId, false);
                if ($reverseValid) {
                    $suggestedReversed = true;
                }
            }

            $srcBal = $balancesByOutletItem->get($fromOutletId.':'.$tpl->source_inventory_item_id);
            $tgtAtFromBal = $balancesByOutletItem->get($fromOutletId.':'.$tpl->target_inventory_item_id);
            $tgtAtToBal = $balancesByOutletItem->get($toOutletId.':'.$tpl->target_inventory_item_id);
            $srcAtToBal = $balancesByOutletItem->get($toOutletId.':'.$tpl->source_inventory_item_id);

            $srcAvg = null;
            $tgtAvg = null;
            if ($canViewHpp) {
                $s = (float) ($srcBal?->average_cost ?? 0);
                $srcAvg = $s > 0 ? $s : (float) ($srcBal?->last_cost ?? 0);
                $t = (float) ($tgtAtFromBal?->average_cost ?? 0);
                $tgtAvg = $t > 0 ? $t : (float) ($tgtAtFromBal?->last_cost ?? 0);
            }

            return [
                'id' => $tpl->id,
                'name' => $tpl->name,
                'source_inventory_item_id' => $tpl->source_inventory_item_id,
                'source_name' => $src?->name ?? '-',
                'source_code' => $this->resolveItemCode($src),
                'source_barcode' => $src?->productItem?->barcode ?: null,
                'source_uom' => $this->resolveItemUom($src),
                'source_current_stock' => (float) ($srcBal?->current_stock ?? 0),
                'source_at_to_stock' => (float) ($srcAtToBal?->current_stock ?? 0),
                'source_average_cost' => $srcAvg,
                'target_inventory_item_id' => $tpl->target_inventory_item_id,
                'target_name' => $tgt?->name ?? '-',
                'target_code' => $this->resolveItemCode($tgt),
                'target_barcode' => $tgt?->productItem?->barcode ?: null,
                'target_uom' => $this->resolveItemUom($tgt),
                'target_current_stock' => (float) ($tgtAtToBal?->current_stock ?? 0),
                'target_at_from_stock' => (float) ($tgtAtFromBal?->current_stock ?? 0),
                'target_average_cost' => $tgtAvg,
                'source_qty' => (float) $tpl->source_qty,
                'target_qty' => (float) $tpl->target_qty,
                'is_bidirectional' => (bool) $tpl->is_bidirectional,
                'suggested_reversed' => $suggestedReversed,
                'is_active' => (bool) $tpl->is_active,
            ];
        })->values()->all();
    }

    private function resolveItemCode(?InventoryItem $item): ?string
    {
        if (! $item) {
            return null;
        }
        $sku = $item->productItem?->sku;
        if (filled($sku)) {
            return $sku;
        }
        $productCode = $item->productItem?->product?->code;

        return filled($productCode) ? $productCode : null;
    }

    private function resolveItemUom(?InventoryItem $item): string
    {
        if (! $item) {
            return 'Pcs';
        }

        return $item->uom?->code
            ?? $item->productItem?->uom?->code
            ?? $item->uom?->name
            ?? 'Pcs';
    }
}
