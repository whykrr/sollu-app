<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifyNegativeStockSettingMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_settings_are_migrated_to_allow_sell_negative_stock(): void
    {
        // 1. Siapkan tenant & outlet dummy untuk pengujian migrasi
        $businessType = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => 'Setting Test Business',
            'owner_name' => 'Owner',
            'email' => 'setting_test_'.uniqid().'@example.com',
            'phone' => '08123456789',
            'status' => 'active',
            'business_type_id' => $businessType->id,
        ]);

        $outlet = Outlet::create([
            'business_id' => $business->id,
            'name' => 'Main Outlet',
            'code' => 'OUT-'.rand(100, 999),
            'status' => 'active',
        ]);

        // 2. Masukkan data legacy
        $legacyId1 = (string) Str::uuid();
        $legacyId2 = (string) Str::uuid();

        DB::table('outlet_settings')->insert([
            [
                'id' => $legacyId1,
                'outlet_id' => $outlet->id,
                'category' => 'sales',
                'key' => 'allow_negative_stock',
                'value' => json_encode(true),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => $legacyId2,
                'outlet_id' => $outlet->id,
                'category' => 'sales',
                'key' => 'allow_negative_stock_b2b',
                'value' => json_encode(false),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // 3. Jalankan migrasi up()
        $migration = require database_path('migrations/2026_11_02_000002_unify_negative_stock_setting_key.php');
        $migration->up();

        // 4. Verifikasi hasil migrasi
        $unified = DB::table('outlet_settings')
            ->where('outlet_id', $outlet->id)
            ->where('key', 'allow_sell_negative_stock')
            ->first();

        $this->assertNotNull($unified, 'Setting allow_sell_negative_stock harus dibuat');
        $this->assertTrue(filter_var(json_decode((string) $unified->value, true) ?? $unified->value, FILTER_VALIDATE_BOOLEAN));

        // Verifikasi key lama sudah dibersihkan
        $legacyCount = DB::table('outlet_settings')
            ->where('outlet_id', $outlet->id)
            ->whereIn('key', ['allow_negative_stock', 'allow_negative_stock_b2b'])
            ->count();

        $this->assertSame(0, $legacyCount, 'Key allow_negative_stock dan allow_negative_stock_b2b harus dibersihkan');

        // 5. Uji down() (Rollback Symmetry)
        $migration->down();

        $restored = DB::table('outlet_settings')
            ->where('outlet_id', $outlet->id)
            ->where('key', 'allow_negative_stock')
            ->first();

        $this->assertNotNull($restored, 'Rollback harus mengembalikan allow_negative_stock');

        $restoredB2b = DB::table('outlet_settings')
            ->where('outlet_id', $outlet->id)
            ->where('key', 'allow_negative_stock_b2b')
            ->first();

        $this->assertNotNull($restoredB2b, 'Rollback harus mengembalikan allow_negative_stock_b2b');
    }

    public function test_live_database_has_unified_settings(): void
    {
        try {
            if (config('database.connections.pgsql.database') === ':memory:') {
                config(['database.connections.pgsql.database' => 'sollu_core']);
                DB::purge('pgsql');
            }
            $pgsql = DB::connection('pgsql');
            $pgsql->getPdo();
        } catch (\Throwable) {
            $this->markTestSkipped('PostgreSQL server tidak dapat diakses.');
        }

        $unifiedCount = $pgsql->table('outlet_settings')
            ->where('key', 'allow_sell_negative_stock')
            ->count();

        $this->assertGreaterThan(0, $unifiedCount, 'PostgreSQL database harus memuat allow_sell_negative_stock');

        $legacyCount = $pgsql->table('outlet_settings')
            ->whereIn('key', ['allow_negative_stock', 'allow_negative_stock_b2b'])
            ->count();

        $this->assertSame(0, $legacyCount, 'PostgreSQL database tidak boleh memuat key legacy');
    }
}
