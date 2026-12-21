<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\StockConsumptionCategory;
use App\Enums\StockConsumptionStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\StockConsumptionService;
use App\Services\App\Reports\ProfitLossReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockConsumptionTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected InventoryItem $item;

    protected StockConsumptionService $service;

    protected ProfitLossReportService $pnlService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(['code' => 'retail'], [
            'name' => 'Retail',
            'sort_order' => 1,
            'is_visible' => true,
            'features' => [
                FeatureEnum::INVENTORY_MANAGEMENT->value,
                FeatureEnum::INTERNAL_CONSUMPTION->value,
                FeatureEnum::DOUBLE_AUTHORIZATION->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Consumption Test Biz',
            'owner_name' => 'Owner SC',
            'email' => 'owner_sc_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::INTERNAL_CONSUMPTION->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
                'inventory_sod' => [
                    'enabled' => false,
                    'allow_owner_bypass' => true,
                    'rules' => ['stock_consumption' => true],
                ],
            ],
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        Subscription::create([
            'business_id' => $this->business->id,
            'plan_id' => $proPlan->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => now()->subDay(),
            'expired_at' => now()->addDays(30),
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet SC',
            'slug' => 'outlet-sc-'.uniqid(),
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner SC',
            'email' => 'sc_owner_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
            'is_active' => true,
        ]);
        $this->owner->outlets()->attach($this->outlet->id);

        $uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $product = Product::create(['business_id' => $this->business->id, 'name' => 'Kopi Sampel', 'product_type' => 'basic', 'track_inventory' => true, 'is_active' => true]);
        $productItem = ProductItem::create(['business_id' => $this->business->id, 'product_id' => $product->id, 'name' => 'Kopi Sampel', 'sku' => 'KPI-'.uniqid(), 'item_type' => 'variant_sku', 'track_inventory' => true, 'is_active' => true]);
        $this->item = InventoryItem::create(['business_id' => $this->business->id, 'product_item_id' => $productItem->id, 'name' => 'Kopi Sampel', 'uom_id' => $uom->id, 'track_inventory' => true, 'is_active' => true]);

        app(InventoryCostingService::class)->recordIncomingStock($this->business, $this->outlet, $this->item, 20, 15000, InventoryMovementType::OpeningStock, null, 'Init', $this->owner);

        $this->service = app(StockConsumptionService::class);
        $this->pnlService = app(ProfitLossReportService::class);
    }

    public function test_internal_consumption_posts_to_separate_opex_line_and_void_is_pnl_neutral(): void
    {
        $doc = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'category' => StockConsumptionCategory::Sample->value,
            'recipient_name' => 'Budi',
            'department_name' => 'Marketing',
            'is_draft' => false,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'qty' => 4, 'notes' => 'Tester event'],
            ],
        ], $this->owner);

        $this->assertSame(StockConsumptionStatus::Approved, $doc->status);
        $this->assertEquals(60000.0, $doc->total_cost);
        $this->assertEquals(16.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $this->item->id)->value('current_stock'));

        $report = $this->pnlService->getReport($this->business->id, [$this->outlet->id], now()->startOfDay(), now()->endOfDay());
        $this->assertEquals(60000.0, $report['summary']['internal_consumption_cost']);
        $this->assertEquals(0.0, $report['summary']['waste_cost']);

        $voided = $this->service->void($doc, $this->owner, 'Batal event');
        $this->assertSame(StockConsumptionStatus::Voided, $voided->status);
        $this->assertEquals(20.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $this->item->id)->value('current_stock'));

        $reportAfterVoid = $this->pnlService->getReport($this->business->id, [$this->outlet->id], now()->startOfDay(), now()->endOfDay());
        $this->assertEquals(0.0, $reportAfterVoid['summary']['internal_consumption_cost']);
    }

    public function test_basic_plan_cannot_access_internal_consumption(): void
    {
        $basicPlan = SubscriptionPlan::where('code', PlanEnum::BASIC->value)->first();
        Subscription::where('business_id', $this->business->id)->update(['plan_id' => $basicPlan->id]);
        Business::clearCache($this->business->id);

        $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.consumptions.index'))
            ->assertStatus(403);
    }

    public function test_non_root_user_cannot_access_or_create_consumption_for_other_outlet(): void
    {
        $otherOutlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet SC Lain',
            'slug' => 'outlet-sc-lain-'.uniqid(),
            'is_active' => true,
        ]);

        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff SC B',
            'email' => 'sc_staff_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => false,
            'is_active' => true,
        ]);
        $staff->outlets()->attach($otherOutlet->id);
        setPermissionsTeamId($this->business->id);
        $staff->givePermissionTo([
            PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
            PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value,
        ]);

        $this->actingAs($staff, 'business')
            ->getJson(route('inventory.consumptions.search-items', [
                'outlet_id' => $this->outlet->id,
                'query' => 'Kopi',
            ]))
            ->assertStatus(403);

        $this->actingAs($staff, 'business')
            ->post(route('inventory.consumptions.store'), [
                'outlet_id' => $this->outlet->id,
                'category' => StockConsumptionCategory::Sample->value,
                'is_draft' => true,
                'items' => [
                    ['inventory_item_id' => $this->item->id, 'qty' => 1],
                ],
            ])
            ->assertStatus(403);

        // Authorized search supports `search` / `query` / `q` aliases used by ItemPickerModal
        $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.consumptions.search-items', [
                'outlet_id' => $this->outlet->id,
                'search' => 'Kopi',
                'limit' => 50,
            ]))
            ->assertOk()
            ->assertJsonFragment(['id' => $this->item->id]);
    }

    public function test_pending_consumption_validates_negative_stock_and_reserves_stock(): void
    {
        $settings = $this->business->settings ?? [];
        $settings['inventory'] = ['allow_negative_stock' => false];
        $settings['inventory_sod'] = [
            'enabled' => true,
            'allow_owner_bypass' => true,
            'rules' => ['stock_consumption' => true],
        ];
        $this->business->settings = $settings;
        $this->business->save();
        Business::clearCache($this->business->id);

        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff SC Test',
            'email' => 'sc_staff_neg_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => false,
            'is_active' => true,
        ]);
        $staff->outlets()->attach($this->outlet->id);
        setPermissionsTeamId($this->business->id);
        $staff->givePermissionTo([
            PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
            PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value,
        ]);

        // Exceeds physical stock (20) while SoD active -> throws ValidationException immediately
        try {
            $this->service->create([
                'outlet_id' => $this->outlet->id,
                'category' => StockConsumptionCategory::Sample->value,
                'is_draft' => false,
                'items' => [
                    ['inventory_item_id' => $this->item->id, 'qty' => 25],
                ],
            ], $staff);
            $this->fail('Expected ValidationException for insufficient stock on PendingApproval consumption');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('tidak mencukupi', implode(' ', Arr::flatten($e->errors())));
        }

        // Simulate 15 units reserved by another pending conversion/transfer (available = 20 - 15 = 5)
        InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->item->id)
            ->update(['reserved_stock' => 15]);

        // Requesting 6 (> available 5) throws ValidationException even under PendingApproval
        try {
            $this->service->create([
                'outlet_id' => $this->outlet->id,
                'category' => StockConsumptionCategory::Sample->value,
                'is_draft' => false,
                'items' => [
                    ['inventory_item_id' => $this->item->id, 'qty' => 6],
                ],
            ], $staff);
            $this->fail('Expected ValidationException when exceeding available stock after reservation');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('tidak mencukupi', implode(' ', Arr::flatten($e->errors())));
        }

        // Within available stock (5 <= 5) -> PendingApproval created cleanly
        $doc = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'category' => StockConsumptionCategory::Sample->value,
            'is_draft' => false,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'qty' => 5],
            ],
        ], $staff);
        $this->assertSame(StockConsumptionStatus::PendingApproval, $doc->status);
    }
}
