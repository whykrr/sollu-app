<?php

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockAdjustment;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class InitialStockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

    protected Uom $uom;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.testing.page_paths' => [
            resource_path('js/Pages'),
            resource_path('js/Pages/App'),
        ]]);

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Initial Stock Adjustment Biz',
            'owner_name' => 'Owner Test',
            'email' => 'adj_init_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => array_column(FeatureEnum::cases(), 'value'),
            ],
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Inventori',
            'code' => 'OUT-INV',
            'address' => 'Jl. Inventori No. 10',
            'is_active' => true,
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Inventory Manager',
            'email' => 'mgr_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        setPermissionsTeamId($this->business->id);
        foreach ([
            PermissionEnum::INVENTORY_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $this->uom = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first()
            ?? Uom::create(['code' => 'PCS', 'name' => 'Pieces', 'status' => 'active']);

        $plan = SubscriptionPlan::firstOrCreate(
            ['code' => PlanEnum::PRO->value],
            ['name' => 'Pro Plan', 'is_active' => true]
        );

        Subscription::create([
            'business_id' => $this->business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(30),
        ]);

        $this->user->refresh();
    }

    protected function createTrackedItem(string $name, string $sku): InventoryItem
    {
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => $name,
            'product_type' => 'basic',
            'track_inventory' => true,
            'sellable' => true,
            'is_show' => true,
        ]);

        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'name' => $name,
            'sku' => $sku,
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        return InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);
    }

    public function test_legacy_stocks_url_redirects_to_items_and_removed_initial_stock_routes_return_404(): void
    {
        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/stocks")
            ->assertRedirect('/inventories/items');

        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/items")
            ->assertOk();

        $this->actingAs($this->user, 'business')
            ->postJson("http://{$this->appDomain}/inventories/stocks/initial-stock/batch", [])
            ->assertNotFound();

        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/inventories/stocks/initial-stock/eligible-items")
            ->assertNotFound();

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/stocks/import", [])
            ->assertNotFound();
    }

    public function test_items_page_supports_sorting_by_item_name_and_searching_by_product_item_name(): void
    {
        $itemAlpha = $this->createTrackedItem('Alpha Kopi', 'SKU-A');
        $itemZeta = $this->createTrackedItem('Zeta Teh', 'SKU-Z');

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $itemAlpha->id,
            'current_stock' => 10,
            'minimum_stock' => 2,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $itemZeta->id,
            'current_stock' => 5,
            'minimum_stock' => 2,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/items?sort=item_name&direction=desc&search=Alpha");

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Inventory/Stock/Index')
            ->where('filters.sort', 'item_name')
            ->where('filters.direction', 'desc')
            ->has('stocks.data', 1)
            ->where('stocks.data.0.item_name', 'Alpha Kopi')
        );
    }

    public function test_adjustment_eligible_items_only_returns_items_without_movements(): void
    {
        $freshItem = $this->createTrackedItem('Fresh Item', 'FRESH-01');
        $usedItem = $this->createTrackedItem('Used Item', 'USED-01');

        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $usedItem->id,
            'movement_type' => InventoryMovementType::InitialStock,
            'qty_change' => 10,
            'stock_before' => 0,
            'stock_after' => 10,
            'cost' => 5000,
            'unit_cost' => 5000,
            'total_cost' => 50000,
            'balance_value_after' => 50000,
            'created_by' => $this->user->id,
            'created_at' => now(),
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/inventories/adjustments/initial-stock/eligible-items?outlet_id={$this->outlet->id}");

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($freshItem->id));
        $this->assertFalse($ids->contains($usedItem->id));
    }

    public function test_stock_adjustment_with_initial_stock_reason_records_initial_stock_movement_under_adjustment_group(): void
    {
        $freshItem = $this->createTrackedItem('Produk Stok Awal', 'INIT-001');

        $payload = [
            'outlet_id' => $this->outlet->id,
            'reason' => AdjustmentReason::InitialStock->value,
            'notes' => 'Input stok awal pembukaan toko',
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $freshItem->id,
                    'qty_change' => 30,
                    'unit_cost' => 12000,
                    'description' => 'Stok awal fisik gudang',
                ],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/adjustments", $payload);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('success');

        $adjustment = StockAdjustment::where('business_id', $this->business->id)
            ->where('reason', AdjustmentReason::InitialStock)
            ->first();

        $this->assertNotNull($adjustment);
        $this->assertEquals(AdjustmentStatus::Approved, $adjustment->status);

        $balance = InventoryBalance::where('inventory_item_id', $freshItem->id)
            ->where('outlet_id', $this->outlet->id)
            ->first();

        $this->assertNotNull($balance);
        $this->assertEquals(30.0, (float) $balance->current_stock);
        $this->assertEquals(12000.0, (float) $balance->average_cost);

        $movement = InventoryMovement::where('inventory_item_id', $freshItem->id)
            ->where('outlet_id', $this->outlet->id)
            ->first();

        $this->assertNotNull($movement);
        $this->assertEquals(InventoryMovementType::InitialStock, $movement->movement_type);
        $this->assertEquals('adjustment', $movement->movement_type->group());
        $this->assertEquals(StockAdjustment::class, $movement->reference_type);
        $this->assertEquals($adjustment->id, $movement->reference_id);
    }

    public function test_stock_adjustment_initial_stock_validates_positive_qty_required_cost_and_no_prior_movements(): void
    {
        $freshItem = $this->createTrackedItem('Validasi Item', 'VAL-001');

        // 1. Qty <= 0 and missing unit_cost rejected
        $invalidResponse = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/adjustments", [
                'outlet_id' => $this->outlet->id,
                'reason' => AdjustmentReason::InitialStock->value,
                'is_draft' => false,
                'items' => [
                    [
                        'inventory_item_id' => $freshItem->id,
                        'qty_change' => -5,
                        'description' => 'Invalid qty',
                    ],
                ],
            ]);

        $invalidResponse->assertSessionHasErrors(['items.0.qty_change', 'items.0.unit_cost']);

        // 2. Existing movement blocks InitialStock adjustment
        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $freshItem->id,
            'movement_type' => InventoryMovementType::Purchase,
            'qty_change' => 5,
            'stock_before' => 0,
            'stock_after' => 5,
            'cost' => 10000,
            'unit_cost' => 10000,
            'total_cost' => 50000,
            'balance_value_after' => 50000,
            'created_by' => $this->user->id,
            'created_at' => now(),
        ]);

        $blockedResponse = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/adjustments", [
                'outlet_id' => $this->outlet->id,
                'reason' => AdjustmentReason::InitialStock->value,
                'is_draft' => false,
                'items' => [
                    [
                        'inventory_item_id' => $freshItem->id,
                        'qty_change' => 10,
                        'unit_cost' => 10000,
                        'description' => 'Should be blocked',
                    ],
                ],
            ]);

        $blockedResponse->assertSessionHasErrors(['items']);
    }
}
