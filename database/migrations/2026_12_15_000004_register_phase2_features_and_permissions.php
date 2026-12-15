<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Support\Enums\FrontendEnumProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $features = [
        [
            'code' => 'sales_return',
            'name' => 'Retur Penjualan & Nota Kredit',
            'description' => 'Retur parsial maupun penuh atas Penjualan Langsung & Faktur Penjualan dengan disposisi Restock/Scrap, potongan piutang AR, dan opsi sinkron kas keluar.',
            'module' => 'transactions',
            'group' => 'pos_and_transactions',
            'group_label' => 'Transaksi & Kasir',
            'sort_order' => 42,
        ],
        [
            'code' => 'internal_consumption',
            'name' => 'Pemakaian Internal (Stock Issue)',
            'description' => 'Pengeluaran stok non-penjualan untuk sampel, promosi, konsumsi staf, dan operasional dengan pos OPEX terpisah dari waste.',
            'module' => 'inventory',
            'group' => 'inventory_and_supply_chain',
            'group_label' => 'Inventori & Rantai Pasok',
            'sort_order' => 145,
        ],
        [
            'code' => 'landed_cost',
            'name' => 'Biaya Tambahan Pembelian (Landed Cost)',
            'description' => 'Alokasi ongkos kirim, bea cukai, asuransi, dan bongkar muat lintas GR ke HPP sisa stok serta varians HPP stok terjual.',
            'module' => 'inventory',
            'group' => 'inventory_and_supply_chain',
            'group_label' => 'Inventori & Rantai Pasok',
            'sort_order' => 185,
        ],
    ];

    /**
     * @var array<int, string>
     */
    private array $permissions = [
        PermissionEnum::SALES_RETURN_VIEW->value,
        PermissionEnum::SALES_RETURN_CREATE->value,
        PermissionEnum::SALES_RETURN_UPDATE->value,
        PermissionEnum::SALES_RETURN_VALIDATE->value,
        PermissionEnum::SALES_RETURN_DELETE->value,
        PermissionEnum::SALES_RETURN_VOID->value,
        PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
        PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value,
        PermissionEnum::INVENTORY_CONSUMPTION_UPDATE->value,
        PermissionEnum::INVENTORY_CONSUMPTION_VALIDATE->value,
        PermissionEnum::INVENTORY_CONSUMPTION_DELETE->value,
        PermissionEnum::PURCHASE_LANDED_COST_VIEW->value,
        PermissionEnum::PURCHASE_LANDED_COST_CREATE->value,
        PermissionEnum::PURCHASE_LANDED_COST_UPDATE->value,
        PermissionEnum::PURCHASE_LANDED_COST_VALIDATE->value,
        PermissionEnum::PURCHASE_LANDED_COST_DELETE->value,
    ];

    public function up(): void
    {
        $now = now();

        DB::transaction(function () use ($now): void {
            // 1. Register features & attach to Pro (and legacy Ultimate)
            if (Schema::hasTable('features')) {
                $featureIds = [];
                foreach ($this->features as $feature) {
                    $existingId = DB::table('features')
                        ->where('code', $feature['code'])
                        ->value('id');

                    if ($existingId) {
                        DB::table('features')->where('id', $existingId)->update([
                            'name' => $feature['name'],
                            'description' => $feature['description'],
                            'module' => $feature['module'],
                            'group' => $feature['group'],
                            'group_label' => $feature['group_label'],
                            'sort_order' => $feature['sort_order'],
                            'is_active' => true,
                            'updated_at' => $now,
                        ]);
                        $featureIds[] = $existingId;
                    } else {
                        $newId = (string) Str::uuid();
                        DB::table('features')->insert([
                            ...$feature,
                            'id' => $newId,
                            'is_active' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $featureIds[] = $newId;
                    }
                }

                if (Schema::hasTable('subscription_plans') && Schema::hasTable('plan_features')) {
                    $planIds = DB::table('subscription_plans')
                        ->whereIn('code', ['pro', 'ultimate'])
                        ->pluck('id');

                    foreach ($planIds as $planId) {
                        foreach ($featureIds as $featureId) {
                            $exists = DB::table('plan_features')
                                ->where('plan_id', $planId)
                                ->where('feature_id', $featureId)
                                ->exists();

                            if (! $exists) {
                                DB::table('plan_features')->insert([
                                    'plan_id' => $planId,
                                    'feature_id' => $featureId,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ]);
                            }
                        }
                    }
                }
            }

            // 2. Sync business_types.features JSON
            if (Schema::hasTable('business_types')) {
                $businessTypes = DB::table('business_types')->whereNotNull('features')->get(['id', 'features']);
                foreach ($businessTypes as $bt) {
                    $features = json_decode((string) $bt->features, true);
                    if (! is_array($features)) {
                        continue;
                    }

                    $changed = false;
                    if (in_array('pos', $features, true) || in_array('sales_invoice', $features, true)) {
                        if (! in_array('sales_return', $features, true)) {
                            $features[] = 'sales_return';
                            $changed = true;
                        }
                    }
                    if (in_array('inventory_management', $features, true) || in_array('purchase_order', $features, true)) {
                        if (! in_array('internal_consumption', $features, true)) {
                            $features[] = 'internal_consumption';
                            $changed = true;
                        }
                        if (! in_array('landed_cost', $features, true)) {
                            $features[] = 'landed_cost';
                            $changed = true;
                        }
                    }

                    if ($changed) {
                        DB::table('business_types')->where('id', $bt->id)->update([
                            'features' => json_encode(array_values(array_unique($features))),
                        ]);
                    }
                }
            }

            // 3. Upsert permissions (guard_name = 'business') & attach to Owner roles
            if (Schema::hasTable('permissions')) {
                $permissionIds = [];
                foreach ($this->permissions as $name) {
                    $existing = DB::table('permissions')
                        ->where('name', $name)
                        ->where('guard_name', 'business')
                        ->first();

                    if ($existing) {
                        $permissionIds[] = $existing->id;
                    } else {
                        $permissionIds[] = DB::table('permissions')->insertGetId([
                            'name' => $name,
                            'guard_name' => 'business',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }

                if (Schema::hasTable('roles') && Schema::hasTable('role_has_permissions')) {
                    $ownerRoleIds = DB::table('roles')
                        ->where('name', RoleEnum::OWNER->value)
                        ->where('guard_name', 'business')
                        ->pluck('id');

                    foreach ($ownerRoleIds as $roleId) {
                        foreach ($permissionIds as $permissionId) {
                            $attached = DB::table('role_has_permissions')
                                ->where('permission_id', $permissionId)
                                ->where('role_id', $roleId)
                                ->exists();

                            if (! $attached) {
                                DB::table('role_has_permissions')->insert([
                                    'permission_id' => $permissionId,
                                    'role_id' => $roleId,
                                ]);
                            }
                        }
                    }
                }
            }
        });

        $this->flushCaches();
    }

    public function down(): void
    {
        $codes = array_column($this->features, 'code');

        DB::transaction(function () use ($codes): void {
            if (Schema::hasTable('features')) {
                $featureIds = DB::table('features')->whereIn('code', $codes)->pluck('id');
                if ($featureIds->isNotEmpty()) {
                    if (Schema::hasTable('plan_features')) {
                        DB::table('plan_features')->whereIn('feature_id', $featureIds)->delete();
                    }
                    DB::table('features')->whereIn('id', $featureIds)->delete();
                }
            }

            if (Schema::hasTable('business_types')) {
                $businessTypes = DB::table('business_types')->whereNotNull('features')->get(['id', 'features']);
                foreach ($businessTypes as $bt) {
                    $features = json_decode((string) $bt->features, true);
                    if (! is_array($features)) {
                        continue;
                    }
                    $filtered = array_values(array_diff($features, $codes));
                    if (count($filtered) !== count($features)) {
                        DB::table('business_types')->where('id', $bt->id)->update([
                            'features' => json_encode($filtered),
                        ]);
                    }
                }
            }

            if (Schema::hasTable('permissions')) {
                $ids = DB::table('permissions')
                    ->whereIn('name', $this->permissions)
                    ->where('guard_name', 'business')
                    ->pluck('id');

                if ($ids->isNotEmpty()) {
                    if (Schema::hasTable('role_has_permissions')) {
                        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
                    }
                    if (Schema::hasTable('model_has_permissions')) {
                        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
                    }
                    DB::table('permissions')->whereIn('id', $ids)->delete();
                }
            }
        });

        $this->flushCaches();
    }

    private function flushCaches(): void
    {
        Cache::forget('system:features_all');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        FrontendEnumProvider::clearCache();
    }
};
