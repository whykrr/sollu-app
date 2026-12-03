<?php

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InitialStockMovementTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

    protected InventoryItem $item;

    protected InventoryBalance $balance;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_MOVEMENTS->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                ],
            ]
        );

        $this->business = Business::create([
            'name' => 'Inventory Test Biz',
            'owner_name' => 'Biz Owner',
            'email' => 'biz_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_MOVEMENTS->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                ],
            ],
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Main Outlet',
            'code' => 'OUT-01',
            'address' => 'Jl. Test No. 1',
            'is_active' => true,
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Inventory Staff',
            'email' => 'staff_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $uom = Uom::where('code', 'PCS')->orWhere('code', 'Pcs')->orWhere('code', 'pcs')->first()
            ?? Uom::create(['code' => 'PCS', 'name' => 'Pieces']);

        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'name' => 'Bahan Baku Uji',
            'sku' => 'SKU-TEST-001',
            'item_type' => 'raw_material',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $this->item = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);

        $this->balance = InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->item->id,
            'current_stock' => 0,
        ]);

        $this->subscribeBusinessToPlan($this->user);
    }

    protected function subscribeBusinessToPlan(User $user): void
    {
        setPermissionsTeamId($user->business_id);
        $plan = SubscriptionPlan::firstOrCreate(
            ['code' => 'pro'],
            ['name' => 'Pro Plan', 'is_active' => true]
        );

        Subscription::create([
            'business_id' => $user->business_id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDays(1),
            'expired_at' => now()->addDays(29),
        ]);

        $business = $user->business;
        $settings = $business->settings ?? [];
        $settings['active_features'] = array_map(fn (FeatureEnum $case) => $case->value, FeatureEnum::cases());
        $business->settings = $settings;
        $business->save();
        $business->clearMemoizedFeatures();

        $user->refresh();
    }

    public function test_store_initial_stock_via_adjustment_creates_movement_with_initial_stock_type(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/adjustments", [
                'outlet_id' => $this->outlet->id,
                'reason' => AdjustmentReason::InitialStock->value,
                'is_draft' => false,
                'items' => [
                    [
                        'inventory_item_id' => $this->item->id,
                        'qty_change' => 50,
                        'unit_cost' => 12500,
                        'description' => 'Inisiasi Stok Awal',
                    ],
                ],
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('success');

        $this->balance->refresh();
        $this->assertEquals(50, $this->balance->current_stock);
        $this->assertEquals(12500, $this->balance->average_cost);

        $movement = InventoryMovement::where('inventory_item_id', $this->item->id)
            ->where('outlet_id', $this->outlet->id)
            ->first();

        $this->assertNotNull($movement);
        $this->assertEquals(InventoryMovementType::InitialStock, $movement->movement_type);
        $this->assertEquals('initial_stock', $movement->movement_type->value);
        $this->assertEquals('Stok Awal', $movement->movement_type->label());
        $this->assertEquals('adjustment', $movement->movement_type->group());
        $this->assertEquals(50, $movement->qty_change);
        $this->assertEquals(0, $movement->stock_before);
        $this->assertEquals(50, $movement->stock_after);
        $this->assertEquals('Inisiasi Stok Awal', $movement->description);
    }

    public function test_user_can_update_minimum_stock(): void
    {
        $outlet2 = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Second Outlet',
            'code' => 'OUT-02',
            'address' => 'Jl. Test No. 2',
            'is_active' => true,
        ]);

        $balance2 = InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $outlet2->id,
            'inventory_item_id' => $this->item->id,
            'current_stock' => 0,
            'minimum_stock' => 5,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->patch("http://{$this->appDomain}/inventories/items/{$this->balance->id}/minimum-stock", [
                'minimum_stock' => 15.5,
            ]);

        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'Minimum stok berhasil diperbarui.',
            'minimum_stock' => 15.5,
        ]);

        $this->balance->refresh();
        $this->assertEquals(15.5, $this->balance->minimum_stock);

        $balance2->refresh();
        $this->assertEquals(5, $balance2->minimum_stock);
    }

    public function test_update_minimum_stock_validates_required_and_numeric(): void
    {
        $responseNegative = $this->actingAs($this->user, 'business')
            ->patch("http://{$this->appDomain}/inventories/items/{$this->balance->id}/minimum-stock", [
                'minimum_stock' => -5,
            ]);

        $responseNegative->assertStatus(302);
        $responseNegative->assertSessionHasErrors(['minimum_stock']);

        $responseInvalid = $this->actingAs($this->user, 'business')
            ->patch("http://{$this->appDomain}/inventories/items/{$this->balance->id}/minimum-stock", [
                'minimum_stock' => 'abc',
            ]);

        $responseInvalid->assertStatus(302);
        $responseInvalid->assertSessionHasErrors(['minimum_stock']);
    }
}
