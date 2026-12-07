<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private array $permissions = [
        'inventory.view_cost',
        'inventory.conversion.view',
        'inventory.conversion.create',
        'inventory.conversion.update',
        'inventory.conversion.delete',
        'inventory.conversion.validate',
        'inventory.conversion.receive',
    ];

    public function up(): void
    {
        $now = now();

        if (Schema::hasTable('features')) {
            $existingFeature = DB::table('features')
                ->where('code', 'stock_conversions')
                ->first();

            $featureId = $existingFeature?->id ?? (string) Str::uuid();

            if (! $existingFeature) {
                DB::table('features')->insert([
                    'id' => $featureId,
                    'code' => 'stock_conversions',
                    'name' => 'Konversi Stok (Pecah / Gabung Barang)',
                    'description' => 'Konversi dan pemecahan stok antar barang kemasan berbeda (dalam outlet maupun lintas outlet) dengan konservasi HPP otomatis.',
                    'module' => 'inventory',
                    'group' => 'inventory_and_supply_chain',
                    'group_label' => 'Inventori & Rantai Pasok',
                    'sort_order' => 165,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if (Schema::hasTable('subscription_plans') && Schema::hasTable('plan_features')) {
                $planIds = DB::table('subscription_plans')
                    ->whereIn('code', ['basic', 'pro'])
                    ->pluck('id');

                foreach ($planIds as $planId) {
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

        if (Schema::hasTable('permissions')) {
            foreach ($this->permissions as $permission) {
                $exists = DB::table('permissions')
                    ->where('name', $permission)
                    ->where('guard_name', 'web')
                    ->exists();

                if (! $exists) {
                    DB::table('permissions')->insert([
                        'name' => $permission,
                        'guard_name' => 'web',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('features')) {
            $featureId = DB::table('features')
                ->where('code', 'stock_conversions')
                ->value('id');

            if ($featureId) {
                if (Schema::hasTable('plan_features')) {
                    DB::table('plan_features')->where('feature_id', $featureId)->delete();
                }

                DB::table('features')->where('id', $featureId)->delete();
            }
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')
                ->whereIn('name', $this->permissions)
                ->where('guard_name', 'web')
                ->delete();
        }
    }
};
