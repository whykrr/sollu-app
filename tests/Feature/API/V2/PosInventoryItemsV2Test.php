<?php

declare(strict_types=1);

namespace Tests\Feature\API\V2;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\Pos\PosDeviceAuthCacheService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosInventoryItemsV2Test extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outletA;

    private Outlet $outletB;

    private OutletDevice $deviceA;

    private User $viewerNoCost;

    private User $managerFull;

    private User $cashierNoAccess;

    private InventoryItem $finishedInvItem;

    private InventoryItem $rawMaterialInvItem;

    private InventoryBalance $balanceA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Inventory API Merchant',
            'owner_name' => 'Owner Inv',
            'email' => 'inv_api_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => ['active_features' => array_column(FeatureEnum::cases(), 'value')],
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($proPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $proPlan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->outletA = Outlet::create(['business_id' => $this->business->id, 'name' => 'Outlet A', 'is_active' => true]);
        $this->outletB = Outlet::create(['business_id' => $this->business->id, 'name' => 'Outlet B', 'is_active' => true]);

        $this->deviceA = OutletDevice::create([
            'outlet_id' => $this->outletA->id,
            'device_name' => 'POS A',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'inv-dev-a',
            'hardware_fingerprint' => 'inv-sig-a',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->deviceA);

        setPermissionsTeamId($this->business->id);

        $this->cashierNoAccess = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Biasa',
            'email' => 'kasir_inv_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('111111'),
            'email_verified_at' => now(),
        ]);
        $this->outletA->users()->attach($this->cashierNoAccess->id);

        $this->viewerNoCost = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staf Gudang',
            'email' => 'gudang_inv_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('222222'),
            'email_verified_at' => now(),
        ]);
        $this->outletA->users()->attach($this->viewerNoCost->id);
        $this->viewerNoCost->givePermissionTo([PermissionEnum::INVENTORY_VIEW->value]);

        $this->managerFull = User::create([
            'business_id' => $this->business->id,
            'name' => 'Manager Inv',
            'email' => 'mgr_inv_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('333333'),
            'email_verified_at' => now(),
        ]);
        $this->outletA->users()->attach($this->managerFull->id);
        $this->outletB->users()->attach($this->managerFull->id);
        $this->managerFull->givePermissionTo([
            PermissionEnum::INVENTORY_VIEW->value,
            PermissionEnum::INVENTORY_VIEW_COST->value,
            PermissionEnum::INVENTORY_UPDATE->value,
        ]);

        Sanctum::actingAs($this->deviceA);

        $uom = Uom::where('code', 'Pcs')->first() ?? Uom::create(['code' => 'Pcs', 'name' => 'Pieces']);
        $category = ProductCategory::create(['business_id' => $this->business->id, 'name' => 'Minuman']);

        $product = Product::create([
            'business_id' => $this->business->id,
            'product_category_id' => $category->id,
            'name' => 'Kopi Susu',
            'product_type' => 'basic',
            'has_variant' => false,
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
        ]);

        $piFinished = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'item_type' => 'variant_sku',
            'name' => 'Kopi Susu',
            'sku' => 'KOPI-001',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->finishedInvItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piFinished->id,
            'uom_id' => $uom->id,
            'name' => 'Kopi Susu',
            'is_active' => true,
        ]);
        $this->balanceA = InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $this->finishedInvItem->id,
            'current_stock' => 25,
            'minimum_stock' => 5,
            'average_cost' => 12000,
            'last_purchase_cost' => 11500,
            'total_value' => 300000,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletB->id,
            'inventory_item_id' => $this->finishedInvItem->id,
            'current_stock' => 99,
            'minimum_stock' => 5,
            'average_cost' => 12000,
            'total_value' => 1188000,
        ]);

        $piRaw = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'item_type' => 'raw_material',
            'name' => 'Biji Kopi Arabika',
            'sku' => 'RAW-KOPI-001',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->rawMaterialInvItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piRaw->id,
            'uom_id' => $uom->id,
            'name' => 'Biji Kopi Arabika',
            'is_active' => true,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $this->rawMaterialInvItem->id,
            'current_stock' => 3,
            'minimum_stock' => 10,
            'average_cost' => 50000,
            'last_purchase_cost' => 52000,
            'total_value' => 150000,
        ]);
    }

    private function posHeaders(): array
    {
        return [
            'X-DEVICE-UUID' => 'inv-dev-a',
            'X-HARDWARE-SIGNATURE' => 'inv-sig-a',
        ];
    }

    public function test_denies_user_without_inventory_view_permission(): void
    {
        $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/inventory/items?actor_id='.$this->cashierNoAccess->id)
            ->assertForbidden();
    }

    public function test_hides_cost_fields_without_inventory_view_cost_and_scopes_to_device_outlet(): void
    {
        $resp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/inventory/items?actor_id='.$this->viewerNoCost->id);

        $resp->assertOk()
            ->assertJsonPath('data.summary.total_item', 2)
            ->assertJsonPath('data.summary.total_nilai_stok', null)
            ->assertJsonPath('data.summary.stok_menipis', 1)
            ->assertJsonPath('data.permissions.can_view_cost', false)
            ->assertJsonPath('data.permissions.can_update', false);

        $items = $resp->json('data.items');
        $this->assertCount(2, $items);

        $kopi = collect($items)->firstWhere('sku', 'KOPI-001');
        $this->assertSame(25.0, (float) $kopi['current_stock']); // Outlet A only, NOT Outlet B (99)
        $this->assertArrayNotHasKey('average_cost', $kopi);
        $this->assertArrayNotHasKey('last_purchase_cost', $kopi);

        // Unauthorized update
        $this->withHeaders($this->posHeaders())
            ->patchJson("http://api.sollu.test/v2/pos/inventory/items/{$this->balanceA->id}/minimum-stock", [
                'actor_id' => $this->viewerNoCost->id,
                'minimum_stock' => 20,
            ])
            ->assertForbidden();
    }

    public function test_manager_sees_costs_raw_materials_and_can_update_minimum_stock(): void
    {
        $resp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/inventory/items?actor_id='.$this->managerFull->id.'&item_type=raw_material');

        $resp->assertOk()
            ->assertJsonPath('data.permissions.can_view_cost', true)
            ->assertJsonPath('data.permissions.can_update', true)
            ->assertJsonPath('data.summary.total_nilai_stok', 450000);

        $items = $resp->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame('RAW-KOPI-001', $items[0]['sku']);
        $this->assertSame(50000.0, (float) $items[0]['average_cost']);

        $this->withHeaders($this->posHeaders())
            ->patchJson("http://api.sollu.test/v2/pos/inventory/items/{$this->balanceA->id}/minimum-stock", [
                'actor_id' => $this->managerFull->id,
                'minimum_stock' => 15,
            ])
            ->assertOk()
            ->assertJsonPath('data.minimum_stock', 15);

        $this->assertSame(15.0, (float) $this->balanceA->fresh()->minimum_stock);
    }

    public function test_returns_feature_locked_403_when_inventory_management_disabled(): void
    {
        $this->business->update([
            'settings' => ['active_features' => [FeatureEnum::POS->value]],
        ]);
        $this->business->clearMemoizedFeatures();
        Business::clearCache($this->business->id);

        $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/inventory/items?actor_id='.$this->managerFull->id)
            ->assertForbidden()
            ->assertJsonPath('error_code', 'FEATURE_LOCKED');
    }
}
