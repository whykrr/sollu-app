<?php

namespace Tests\Integration\Services\App\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockAdjustment;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockAdjustmentService;
use App\Services\App\Master\ActivityLogService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StockAdjustmentServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ActivityLogService $activityLogServiceMock;

    protected StockAdjustmentService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activityLogServiceMock = Mockery::mock(ActivityLogService::class);
        $this->activityLogServiceMock->shouldReceive('log')->andReturnNull();

        $this->service = new StockAdjustmentService(
            $this->activityLogServiceMock,
            app(InventoryCostingService::class),
            app(InventorySodService::class)
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function setupBaseData()
    {
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => 'Test Business',
            'owner_name' => 'Owner',
            'email' => 'owner_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($proPlan) {
            Subscription::create([
                'business_id' => $business->id,
                'plan_id' => $proPlan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
            $business->clearMemoizedFeatures();
        }

        $user = User::create([
            'business_id' => $business->id,
            'name' => 'Test User',
            'email' => 'user_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
        ]);

        setPermissionsTeamId($business->id);
        $user->update(['is_root_user' => true]);
        foreach ([
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_ADJUST_UPDATE->value,
            PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
            PermissionEnum::INVENTORY_ADJUST_DELETE->value,
        ] as $p) {
            Permission::findOrCreate($p, 'business');
            Permission::findOrCreate($p, 'web');
            $user->givePermissionTo($p);
        }

        $outlet = Outlet::create([
            'business_id' => $business->id,
            'name' => 'Main Outlet',
            'is_active' => true,
        ]);

        $inventoryItem = InventoryItem::firstOrCreate([
            'business_id' => $business->id,
        ], [
            'name' => 'Flour',
            'sku' => 'FL-001',
            'item_type' => 'raw_material',
        ]);

        return [$user, $business, $outlet, $inventoryItem];
    }

    public function test_it_creates_stock_adjustment()
    {
        [$user, $business, $outlet, $inventoryItem] = $this->setupBaseData();

        $data = [
            'outlet_id' => $outlet->id,
            'notes' => 'Test notes',
            'items' => [
                [
                    'inventory_item_id' => $inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 10,
                    'unit_cost' => 1000,
                    'description' => 'Add 10 items',
                ],
            ],
        ];

        $adj = $this->service->create($data, $user);

        $this->assertInstanceOf(StockAdjustment::class, $adj);
        $this->assertEquals(AdjustmentStatus::Draft, $adj->status);
        $this->assertCount(1, $adj->items);
        $this->assertEquals(AdjustmentReason::Correction, $adj->items->first()->reason);
        $this->assertStringStartsWith('ADJ-', $adj->adjustment_number);
    }

    public function test_it_approves_stock_adjustment()
    {
        [$user, $business, $outlet, $inventoryItem] = $this->setupBaseData();

        $data = [
            'outlet_id' => $outlet->id,
            'notes' => 'Test',
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 5,
                    'unit_cost' => 100,
                    'description' => 'Add 5',
                ],
            ],
        ];

        $business->settings = [
            'inventory_sod' => [
                'enabled' => true,
                'allow_owner_bypass' => false,
                'rules' => ['stock_adjustment' => true],
            ],
        ];
        $business->save();

        $user->update(['is_root_user' => false]);
        $adj = $this->service->create($data, $user);
        $this->assertEquals(AdjustmentStatus::PendingApproval, $adj->status);

        $user->update(['is_root_user' => true]);
        $approvedAdj = $this->service->approve($adj, $user);

        $this->assertEquals(AdjustmentStatus::Approved, $approvedAdj->status);

        $balance = InventoryBalance::where('inventory_item_id', $inventoryItem->id)->first();
        $this->assertEquals(5, $balance->current_stock);

        $movement = $approvedAdj->inventoryMovements()->first();
        $this->assertNotNull($movement);
        $this->assertEquals(5, $movement->qty_change);
    }

    public function test_it_fails_to_approve_if_sod_is_enabled_and_user_created_adjustment()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Pemisahan tugas aktif');

        [$user, $business, $outlet, $inventoryItem] = $this->setupBaseData();

        $business->settings = [
            'inventory_sod' => [
                'enabled' => true,
                'allow_owner_bypass' => true,
                'rules' => ['stock_adjustment' => true],
            ],
        ];
        $business->save();

        $data = [
            'outlet_id' => $outlet->id,
            'notes' => 'Self created',
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 5,
                    'unit_cost' => 100,
                    'description' => 'Add 5',
                ],
            ],
        ];
        $user->update(['is_root_user' => false]);
        $adj = $this->service->create($data, $user);
        $this->assertEquals(AdjustmentStatus::PendingApproval, $adj->status);

        $this->service->approve($adj, $user);
    }

    public function test_it_allows_self_approval_when_sod_is_disabled()
    {
        [$user, $business, $outlet, $inventoryItem] = $this->setupBaseData();

        $business->settings = [
            'inventory_sod' => [
                'enabled' => false,
            ],
        ];
        $business->save();

        $user->update(['is_root_user' => false]);

        $adj = StockAdjustment::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'adjustment_number' => 'ADJ-TEST-SELF-001',
            'status' => AdjustmentStatus::PendingApproval,
            'requires_approval' => true,
            'created_by' => $user->id,
        ]);
        $adj->items()->create([
            'inventory_item_id' => $inventoryItem->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => InventoryMovementType::Adjustment,
            'qty_change' => 5,
            'unit_cost' => 100,
            'description' => 'Add 5',
        ]);
        $approvedAdj = $this->service->approve($adj, $user);

        $this->assertEquals(AdjustmentStatus::Approved, $approvedAdj->status);
    }

    public function test_it_fails_to_approve_if_stock_becomes_negative()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Stok tidak mencukupi');

        [$user, $business, $outlet, $inventoryItem] = $this->setupBaseData();

        $adj = StockAdjustment::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'adjustment_number' => 'ADJ-TEST-NEG-001',
            'status' => AdjustmentStatus::PendingApproval,
            'requires_approval' => true,
            'created_by' => $user->id,
        ]);
        $adj->items()->create([
            'inventory_item_id' => $inventoryItem->id,
            'reason' => AdjustmentReason::Waste,
            'movement_type' => InventoryMovementType::Waste,
            'qty_change' => -5,
            'unit_cost' => null,
            'description' => 'Remove 5',
        ]);

        $this->service->approve($adj, $user);
    }

    public function test_it_rejects_stock_adjustment()
    {
        [$user, $business, $outlet, $inventoryItem] = $this->setupBaseData();

        $adj = StockAdjustment::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'adjustment_number' => 'ADJ-TEST-REJ-001',
            'status' => AdjustmentStatus::PendingApproval,
            'requires_approval' => true,
            'created_by' => $user->id,
        ]);
        $adj->items()->create([
            'inventory_item_id' => $inventoryItem->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => InventoryMovementType::Adjustment,
            'qty_change' => 5,
            'unit_cost' => 100,
            'description' => 'Add 5',
        ]);

        $rejectedAdj = $this->service->reject($adj, 'Wrong items', $user);

        $this->assertEquals(AdjustmentStatus::Rejected, $rejectedAdj->status);
        $this->assertEquals('Wrong items', $rejectedAdj->rejection_reason);
        $this->assertEquals($user->id, $rejectedAdj->rejected_by);
        $this->assertNotNull($rejectedAdj->rejected_at);
        $this->assertNull($rejectedAdj->approved_by);
    }

    public function test_it_voids_approved_stock_adjustment()
    {
        [$user, $business, $outlet, $inventoryItem] = $this->setupBaseData();

        $data = [
            'outlet_id' => $outlet->id,
            'notes' => 'Test',
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 10,
                    'unit_cost' => 100,
                    'description' => 'Add 10',
                ],
            ],
        ];
        $adj = $this->service->create($data, $user);
        $this->assertEquals(AdjustmentStatus::Approved, $adj->status);

        $balanceBefore = InventoryBalance::where('inventory_item_id', $inventoryItem->id)->first()->current_stock;
        $this->assertEquals(10, $balanceBefore);

        $voidedAdj = $this->service->void($adj, $user);

        $this->assertEquals(AdjustmentStatus::Voided, $voidedAdj->status);

        $balanceAfter = InventoryBalance::where('inventory_item_id', $inventoryItem->id)->first()->current_stock;
        $this->assertEquals(0, $balanceAfter);
    }
}
