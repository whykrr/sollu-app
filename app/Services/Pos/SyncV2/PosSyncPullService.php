<?php

declare(strict_types=1);

namespace App\Services\Pos\SyncV2;

use App\Enums\PromotionStatus;
use App\Models\Master\Customer;
use App\Models\Master\PaymentMethod;
use App\Models\Master\ProductCategory;
use App\Models\OutletDevice;
use App\Models\Promotion\Promotion;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Transaction\DeltaSyncService;
use App\Services\App\Transaction\MasterDataSyncService;
use App\Services\Auth\UserPermissionCacheService;
use Carbon\Carbon;

class PosSyncPullService
{
    public function __construct(
        private readonly MasterDataSyncService $masterDataSyncService,
        private readonly DeltaSyncService $deltaSyncService,
        private readonly PosShiftRecoveryService $shiftRecoveryService,
    ) {}

    /**
     * Unified V2 pull endpoint: full snapshot when cursor is null or full=true,
     * otherwise complete delta across catalog, stock, settings, and master entities.
     *
     * @param  array<int, string>|null  $entities
     * @return array<string, mixed>
     */
    public function pull(
        OutletDevice $device,
        ?string $cursor = null,
        bool $full = false,
        ?array $entities = null,
        ?bool $hasActiveShift = null,
    ): array {
        $devicePayload = [
            'id' => $device->id,
            'device_name' => $device->device_name,
            'device_type' => $device->device_type instanceof \BackedEnum
                ? (string) $device->device_type->value
                : (string) $device->device_type,
        ];

        if ($full || empty($cursor)) {
            $snapshot = $this->masterDataSyncService->getPayload($device, force: true);
            $snapshot['device'] = $devicePayload;
            $snapshot['active_shift'] = $this->shiftRecoveryService->resolveActiveShiftPayload($device);
            $snapshot['last_closed_shift'] = $this->shiftRecoveryService->resolveLastClosedShiftPayload($device);
            $serverCursor = (string) ($snapshot['synced_at'] ?? now()->toIso8601String());

            return [
                'mode' => 'full',
                'server_cursor' => $serverCursor,
                'snapshot' => $snapshot,
                'changes' => null,
                'deletions' => null,
                'settings' => null,
            ];
        }

        $since = Carbon::parse($cursor);
        $outlet = $device->outlet;
        $businessId = $outlet->business_id;

        // Core catalog, product_items, prices, inventory_balances, settings & tombstones
        $coreDelta = $this->deltaSyncService->getDelta($device, $cursor, $entities);

        $includeAll = empty($entities);
        $wants = static fn (string ...$keys): bool => $includeAll || ! empty(array_intersect($keys, $entities ?? []));

        $updatedCategories = $wants('category', 'categories')
            ? ProductCategory::where('business_id', $businessId)
                ->where('updated_at', '>', $since)
                ->select(['id', 'parent_id', 'name', 'sort_order', 'updated_at'])
                ->get()
            : [];

        $updatedPaymentMethods = $wants('payment_method', 'payment_methods')
            ? PaymentMethod::where('business_id', $businessId)
                ->where('updated_at', '>', $since)
                ->select([
                    'id', 'name', 'type', 'provider', 'account_number', 'account_name',
                    'reference_policy', 'open_cash_drawer', 'instructions', 'qr_image_path',
                    'is_system', 'is_active', 'updated_at',
                ])
                ->get()
                ->makeHidden('qr_image_path')
            : [];

        $updatedPromos = $wants('promo', 'promos', 'promotion')
            ? Promotion::where('business_id', $businessId)
                ->where('updated_at', '>', $since)
                ->whereIn('status', [PromotionStatus::Active->value, PromotionStatus::Inactive->value, PromotionStatus::Expired->value])
                ->select([
                    'id', 'name', 'description', 'application_mode', 'promo_code',
                    'target_scope', 'discount_type', 'discount_value', 'max_discount_amount',
                    'min_subtotal', 'min_quantity', 'applies_to_all_outlets',
                    'status', 'start_date', 'end_date', 'updated_at',
                ])
                ->get()
            : [];

        $updatedCustomers = $wants('customer', 'customers')
            ? Customer::where('business_id', $businessId)
                ->where('updated_at', '>', $since)
                ->select(['id', 'name', 'phone', 'email', 'is_active', 'updated_at'])
                ->get()
            : [];

        $updatedEmployees = $wants('employee', 'employees')
            ? $this->resolveUpdatedEmployees($device, $since)
            : [];

        $updatedShifts = $wants('shift', 'shifts')
            ? $this->shiftRecoveryService->resolveUpdatedShiftsSince($device, $since)
            : [];

        $shouldRecoverShift = $hasActiveShift === false
            || (! empty($entities) && ! empty(array_intersect(['shift', 'shifts', 'shift_recovery'], $entities)));

        $activeShift = $shouldRecoverShift
            ? $this->shiftRecoveryService->resolveActiveShiftPayload($device)
            : null;
        $lastClosedShift = $shouldRecoverShift
            ? $this->shiftRecoveryService->resolveLastClosedShiftPayload($device)
            : null;

        $variantsIncluded = $wants('product', 'product_item', 'variant', 'variants', 'variant_group', 'variant_groups');
        $modifiersIncluded = $wants('product', 'modifier', 'modifiers', 'modifier_group', 'modifier_groups');

        $changes = [
            'device' => $devicePayload,
            'products' => $coreDelta['updated_products'] ?? [],
            'product_items' => $coreDelta['updated_product_items'] ?? [],
            'prices' => $coreDelta['updated_prices'] ?? [],
            'inventory_balances' => $coreDelta['updated_inventory_balances'] ?? [],
            'categories' => $updatedCategories,
            'payment_methods' => $updatedPaymentMethods,
            'promos' => $updatedPromos,
            'customers' => $updatedCustomers,
            'employees' => $updatedEmployees,
            'shifts' => $updatedShifts,
            'active_shift' => $activeShift,
            'last_closed_shift' => $lastClosedShift,
        ];

        // Only emit variant/modifier delta keys when actually queried so partial pulls (e.g. entities=product_price)
        // never instruct SyncPullExecutor to wipe existing local variant/modifier graphs.
        if ($variantsIncluded) {
            $changes['variant_groups'] = $coreDelta['variant_groups'] ?? [];
            $changes['variant_group_options'] = $coreDelta['variant_group_options'] ?? [];
            $changes['product_item_variant_group_options'] = $coreDelta['product_item_variant_group_options'] ?? [];
        }

        if ($modifiersIncluded) {
            $changes['product_modifier_groups'] = $coreDelta['product_modifier_groups'] ?? [];
            $changes['modifier_groups'] = $coreDelta['modifier_groups'] ?? [];
            $changes['modifier_options'] = $coreDelta['modifier_options'] ?? [];
        }

        return [
            'mode' => 'delta',
            'server_cursor' => (string) ($coreDelta['synced_at'] ?? now()->toIso8601String()),
            'snapshot' => null,
            'changes' => $changes,
            'deletions' => [
                'product_ids' => $coreDelta['deleted_product_ids'] ?? [],
                'product_item_ids' => $coreDelta['deleted_product_item_ids'] ?? [],
            ],
            'settings' => [
                'outlet' => $coreDelta['outlet'] ?? null,
                'outlet_settings' => $coreDelta['outlet_settings'] ?? null,
                'settings' => $coreDelta['settings'] ?? null,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function resolveUpdatedEmployees(OutletDevice $device, Carbon $since): array
    {
        $outlet = $device->outlet;
        $business = $outlet->business;
        $businessId = $outlet->business_id;
        $permissionCache = app(UserPermissionCacheService::class);
        $sodService = app(InventorySodService::class);

        $users = $business->users()
            ->with(['roles:id,name,label'])
            ->where(function ($q) use ($outlet) {
                $q->where('is_root_user', true)
                    ->orWhereHas('outlets', fn ($oq) => $oq->where('outlets.id', $outlet->id));
            })
            ->where('users.updated_at', '>', $since)
            ->select(['users.id', 'users.name', 'users.email', 'users.pin', 'users.photo', 'users.is_root_user', 'users.updated_at'])
            ->get();

        return $users->map(function ($user) use ($businessId, $business, $permissionCache, $sodService) {
            $role = $user->roles->first();

            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'pin' => $user->pin,
                'photo' => $user->photo,
                'is_root_user' => (bool) $user->is_root_user,
                'is_owner' => $sodService->isOwnerCandidate($business, $user),
                'role' => $user->is_root_user ? 'Akun Utama' : ($role?->label ?? 'Kasir'),
                'permissions' => $permissionCache->getPermissions($user, $businessId),
            ];
        })->values()->all();
    }
}
