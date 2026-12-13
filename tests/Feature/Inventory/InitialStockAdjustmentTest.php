<?php

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Jobs\Inventory\ExportStockJob;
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

    public function test_removed_initial_stock_eligible_items_route_returns_404(): void
    {
        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/inventories/adjustments/initial-stock/eligible-items?outlet_id={$this->outlet->id}")
            ->assertNotFound();
    }

    public function test_manual_stock_adjustment_rejects_initial_stock_reason_and_accepts_correction_with_note(): void
    {
        $freshItem = $this->createTrackedItem('Produk Stok Awal', 'INIT-001');

        // 1. Alasan initial_stock ditolak di input manual Penyesuaian Stok
        $rejectedResponse = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/adjustments", [
                'outlet_id' => $this->outlet->id,
                'is_draft' => false,
                'items' => [
                    [
                        'inventory_item_id' => $freshItem->id,
                        'reason' => AdjustmentReason::InitialStock->value,
                        'qty_change' => 30,
                        'unit_cost' => 12000,
                        'description' => 'Stok awal',
                    ],
                ],
            ]);

        $rejectedResponse->assertSessionHasErrors(['items.0.reason']);

        // 2. Flow user: pilih Koreksi + catatan "stok awal"
        $payload = [
            'outlet_id' => $this->outlet->id,
            'notes' => 'Input stok awal pembukaan toko',
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $freshItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 30,
                    'unit_cost' => 12000,
                    'description' => 'Stok awal',
                ],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/adjustments", $payload);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('success');

        $adjustment = StockAdjustment::where('business_id', $this->business->id)->first();
        $this->assertNotNull($adjustment);
        $this->assertEquals(AdjustmentStatus::Approved, $adjustment->status);
        $this->assertEquals(AdjustmentReason::Correction, $adjustment->items()->first()->reason);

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
        $this->assertEquals(InventoryMovementType::AdjustmentIn, $movement->movement_type);
        $this->assertEquals('adjustment', $movement->movement_type->group());
        $this->assertEquals(StockAdjustment::class, $movement->reference_type);
        $this->assertEquals($adjustment->id, $movement->reference_id);
        $this->assertEquals('Stok awal', $movement->description);
    }

    public function test_stock_index_detail_and_export_gate_cost_and_hpp_by_inventory_view_cost_permission(): void
    {
        $item = $this->createTrackedItem('Kopi Gayo', 'KG-001');

        $balance = InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 10,
            'minimum_stock' => 2,
            'average_cost' => 11000,
            'last_purchase_cost' => 12000,
            'last_purchased_at' => now(),
            'total_value' => 110000,
        ]);

        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $item->id,
            'movement_type' => InventoryMovementType::Purchase->value,
            'qty_change' => 10,
            'stock_before' => 0,
            'stock_after' => 10,
            'cost' => 12000,
            'unit_cost' => 12000,
            'total_cost' => 120000,
            'balance_value_after' => 120000,
            'created_by' => $this->user->id,
            'created_at' => now(),
        ]);

        // 1. Staff WITHOUT inventory.view_cost
        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Gudang Staff',
            'email' => 'gudang_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);
        $staff->outlets()->attach($this->outlet->id);
        setPermissionsTeamId($this->business->id);
        Permission::findOrCreate(PermissionEnum::INVENTORY_VIEW->value, 'business');
        $staff->givePermissionTo(PermissionEnum::INVENTORY_VIEW->value);

        $staffIndex = $this->actingAs($staff, 'business')
            ->get("http://{$this->appDomain}/inventories/items?sort=last_purchase_cost");
        $staffIndex->assertOk();
        $staffIndex->assertInertia(fn ($page) => $page
            ->where('canViewCost', false)
            ->where('summary.total_nilai_stok', null)
            ->where('filters.sort', 'item_name')
            ->has('stocks.data', 1)
            ->missing('stocks.data.0.last_purchase_cost')
            ->missing('stocks.data.0.average_cost')
        );

        $staffShow = $this->actingAs($staff, 'business')
            ->getJson("http://{$this->appDomain}/inventories/items/{$balance->id}")
            ->assertOk();
        $staffShow->assertJsonPath('can_view_cost', false);
        $staffShow->assertJsonMissingPath('current_balance.average_cost');
        $staffShow->assertJsonMissingPath('current_balance.last_purchase_cost');
        $staffShow->assertJsonMissingPath('current_balance.total_value');
        $staffShow->assertJsonMissingPath('movements.data.0.unit_cost');

        // 2. Root / User WITH inventory.view_cost
        $ownerIndex = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/items?sort=last_purchase_cost");
        $ownerIndex->assertOk();
        $ownerIndex->assertInertia(fn ($page) => $page
            ->where('canViewCost', true)
            ->where('summary.total_nilai_stok', 110000)
            ->where('filters.sort', 'last_purchase_cost')
            ->where('stocks.data.0.last_purchase_cost', fn ($v) => (float) $v === 12000.0)
            ->where('stocks.data.0.average_cost', fn ($v) => (float) $v === 11000.0)
        );

        $ownerShow = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/inventories/items/{$balance->id}")
            ->assertOk();
        $ownerShow->assertJsonPath('can_view_cost', true);
        $ownerShow->assertJsonPath('current_balance.last_purchase_cost', 12000);
        $ownerShow->assertJsonPath('current_balance.average_cost', 11000);
        $ownerShow->assertJsonPath('current_balance.total_value', 110000);
        $ownerShow->assertJsonPath('movements.data.0.unit_cost', 12000);
        $ownerShow->assertJsonMissingPath('chart');

        // 3. ExportStockJob headers & rows gating
        $jobNoCost = new ExportStockJob($staff, $this->business->id, [], false);
        $this->assertNotContains('Harga Beli Terakhir', $jobNoCost->getHeaders());
        $rowNoCost = $jobNoCost->getQuery()->first();
        $this->assertCount(10, $jobNoCost->mapRow($rowNoCost));

        $jobWithCost = new ExportStockJob($this->user, $this->business->id, ['sort' => 'sku', 'direction' => 'desc'], true);
        $headersWithCost = $jobWithCost->getHeaders();
        $this->assertSame('Outlet', $headersWithCost[0]);
        $this->assertSame('SKU', $headersWithCost[1]);
        $this->assertSame('Nama Barang', $headersWithCost[2]);
        $this->assertContains('Harga Beli Terakhir', $headersWithCost);
        $this->assertContains('HPP (Rata-rata)', $headersWithCost);
        $this->assertContains('Total Nilai Stok', $headersWithCost);
        $rowWithCost = $jobWithCost->getQuery()->first();
        $mappedWithCost = $jobWithCost->mapRow($rowWithCost);
        $this->assertCount(13, $mappedWithCost);
        $this->assertSame($rowWithCost->sku ?? '-', $mappedWithCost[1]);
        $this->assertSame($rowWithCost->item_name ?? '-', $mappedWithCost[2]);
        $this->assertEquals(12000.0, $mappedWithCost[10]);
        $this->assertEquals(11000.0, $mappedWithCost[11]);
        $this->assertEquals(110000.0, $mappedWithCost[12]);
    }
}
