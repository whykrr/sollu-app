<?php

namespace Tests\Integration\Services\App\Inventory;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\StockTransferMode;
use App\Enums\StockTransferStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockTransfer;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockFreezeService;
use App\Services\App\Inventory\StockTransferService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StockTransferServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ActivityLoggerInterface $auditLoggerMock;

    protected StockFreezeService $stockFreezeServiceMock;

    protected StockTransferService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->auditLoggerMock = Mockery::mock(ActivityLoggerInterface::class);
        $this->auditLoggerMock->shouldReceive('log')->andReturnNull();

        $this->stockFreezeServiceMock = Mockery::mock(StockFreezeService::class);
        $this->stockFreezeServiceMock->shouldReceive('assertNotFrozen')->andReturnNull();

        $this->service = new StockTransferService(
            $this->auditLoggerMock,
            $this->stockFreezeServiceMock,
            app(InventoryCostingService::class),
            app(InventorySodService::class)
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function setupBaseData(
        bool $enableSupervision = false,
        StockTransferMode $mode = StockTransferMode::DIRECT
    ) {
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_TRANSFERS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
            ]
        );

        $business = Business::create([
            'name' => 'Test Business',
            'owner_name' => 'Owner',
            'email' => 'owner_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_TRANSFERS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
                'inventory_sod' => [
                    'enabled' => $enableSupervision,
                    'allow_owner_bypass' => false,
                    'rules' => [
                        'stock_transfer_approval' => true,
                        'stock_transfer_receive' => true,
                    ],
                ],
                'inventory_transfer' => [
                    'transfer_mode' => $mode->value,
                    'show_hpp' => true,
                ],
            ],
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
            PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
            PermissionEnum::INVENTORY_TRANSFER_CREATE->value,
            PermissionEnum::INVENTORY_TRANSFER_UPDATE->value,
            PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value,
            PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value,
            PermissionEnum::INVENTORY_TRANSFER_DELETE->value,
        ] as $p) {
            Permission::findOrCreate($p, 'business');
            Permission::findOrCreate($p, 'web');
            $user->givePermissionTo($p);
        }

        $outlet1 = Outlet::create([
            'business_id' => $business->id,
            'name' => 'Outlet 1',
            'is_active' => true,
        ]);

        $outlet2 = Outlet::create([
            'business_id' => $business->id,
            'name' => 'Outlet 2',
            'is_active' => true,
        ]);

        $inventoryItem = InventoryItem::firstOrCreate([
            'business_id' => $business->id,
        ], [
            'name' => 'Flour',
            'sku' => 'FL-001',
            'item_type' => 'raw_material',
        ]);

        return [$user, $business, $outlet1, $outlet2, $inventoryItem];
    }

    public function test_it_creates_draft_and_deletes_draft_without_moving_stock()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(enableSupervision: false);

        InventoryBalance::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet1->id,
            'inventory_item_id' => $inventoryItem->id,
            'current_stock' => 50,
            'average_cost' => 1000,
        ]);

        $draft = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'submit_action' => 'draft',
            'notes' => 'Draft transfer',
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $user);

        $this->assertEquals(StockTransferStatus::Draft, $draft->status);
        $this->assertEquals(50, InventoryBalance::where('outlet_id', $outlet1->id)->where('inventory_item_id', $inventoryItem->id)->value('current_stock'));

        $this->service->deleteDraft($draft, $user);
        $this->assertDatabaseMissing('stock_transfers', ['id' => $draft->id]);
    }

    public function test_it_creates_transfer_in_pending_when_supervision_is_enabled()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(enableSupervision: true);

        $staff = User::factory()->create(['business_id' => $business->id, 'is_root_user' => false]);
        $staff->outlets()->attach([$outlet1->id, $outlet2->id]);

        $transfer = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'notes' => 'Test Transfer',
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $staff);

        $this->assertInstanceOf(StockTransfer::class, $transfer);
        $this->assertEquals(StockTransferStatus::Pending, $transfer->status);
        $this->assertTrue($transfer->requires_approval);
        $this->assertCount(1, $transfer->items);
        $this->assertStringStartsWith('TF-', $transfer->transfer_number);
    }

    public function test_it_creates_direct_transfer_and_completes_instantly_when_supervision_disabled()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(
            enableSupervision: false,
            mode: StockTransferMode::DIRECT
        );

        InventoryBalance::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet1->id,
            'inventory_item_id' => $inventoryItem->id,
            'current_stock' => 50,
            'average_cost' => 1000,
        ]);

        $transfer = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $user);

        $this->assertEquals(StockTransferStatus::Completed, $transfer->status);
        $this->assertEquals(StockTransferMode::DIRECT, $transfer->transfer_mode);

        $sourceBalance = InventoryBalance::where('outlet_id', $outlet1->id)->where('inventory_item_id', $inventoryItem->id)->first();
        $this->assertEquals(40, $sourceBalance->current_stock);

        $destBalance = InventoryBalance::where('outlet_id', $outlet2->id)->where('inventory_item_id', $inventoryItem->id)->first();
        $this->assertEquals(10, $destBalance->current_stock);
    }

    public function test_it_updates_draft_transfer_and_locks_pending_transfer()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(enableSupervision: true);

        $staff = User::factory()->create(['business_id' => $business->id, 'is_root_user' => false]);
        $staff->outlets()->attach([$outlet1->id, $outlet2->id]);

        $draft = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'submit_action' => 'draft',
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $staff);

        $updatedDraft = $this->service->updateTransfer($draft, [
            'notes' => 'Updated notes',
            'submit_action' => 'draft',
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 20]],
        ]);

        $this->assertEquals('Updated notes', $updatedDraft->notes);
        $this->assertEquals(20, $updatedDraft->items()->first()->qty);

        $pending = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $staff);

        $this->expectException(HttpException::class);
        $this->service->updateTransfer($pending, [
            'notes' => 'Should fail',
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 15]],
        ]);
    }

    public function test_it_fails_to_approve_own_transfer_when_sod_is_enabled()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Pemisahan tugas aktif');

        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(
            enableSupervision: true,
            mode: StockTransferMode::TWO_STEP
        );

        $requester = User::factory()->create(['business_id' => $business->id]);
        $requester->outlets()->attach([$outlet1->id, $outlet2->id]);
        $requester->givePermissionTo(PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value);

        $transfer = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 5]],
        ], $requester);

        $this->service->approveTransfer($transfer, $requester);
    }

    public function test_it_allows_self_approval_when_sod_is_disabled()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(
            enableSupervision: false,
            mode: StockTransferMode::TWO_STEP
        );

        InventoryBalance::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet1->id,
            'inventory_item_id' => $inventoryItem->id,
            'current_stock' => 20,
            'average_cost' => 1000,
        ]);

        $requester = User::factory()->create(['business_id' => $business->id]);
        $requester->outlets()->attach([$outlet1->id, $outlet2->id]);

        $transfer = StockTransfer::create([
            'business_id' => $business->id,
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'transfer_number' => 'TF-202610-TEST',
            'status' => StockTransferStatus::Pending,
            'transfer_mode' => StockTransferMode::TWO_STEP,
            'requested_by' => $requester->id,
        ]);
        $transfer->items()->create(['inventory_item_id' => $inventoryItem->id, 'qty' => 5]);

        $approved = $this->service->approveTransfer($transfer, $requester);
        $this->assertEquals(StockTransferStatus::InTransit, $approved->status);
    }

    public function test_it_approves_two_step_transfer_directly_into_in_transit_and_deducts_origin_stock()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(
            enableSupervision: true,
            mode: StockTransferMode::TWO_STEP
        );

        InventoryBalance::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet1->id,
            'inventory_item_id' => $inventoryItem->id,
            'current_stock' => 50,
            'average_cost' => 1200,
        ]);

        $requester = User::factory()->create(['business_id' => $business->id]);
        $requester->outlets()->attach([$outlet1->id, $outlet2->id]);

        $transfer = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $requester);

        $approvedTransfer = $this->service->approveTransfer($transfer, $user);

        $this->assertEquals(StockTransferStatus::InTransit, $approvedTransfer->status);
        $this->assertEquals($user->id, $approvedTransfer->approved_by);
        $this->assertEquals($user->id, $approvedTransfer->shipped_by);
        $this->assertNotNull($approvedTransfer->shipped_at);

        $sourceBalance = InventoryBalance::where('outlet_id', $outlet1->id)->where('inventory_item_id', $inventoryItem->id)->first();
        $this->assertEquals(40, $sourceBalance->current_stock);
    }

    public function test_it_rejects_transfer()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(enableSupervision: true);

        $staff = User::factory()->create(['business_id' => $business->id, 'is_root_user' => false]);
        $staff->outlets()->attach([$outlet1->id, $outlet2->id]);

        $transfer = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 5]],
        ], $staff);

        $rejectedTransfer = $this->service->rejectTransfer($transfer, ['notes' => 'Rejected'], $user);

        $this->assertEquals(StockTransferStatus::Rejected, $rejectedTransfer->status);
        $this->assertEquals('Rejected', $rejectedTransfer->notes);
        $this->assertEquals('Rejected', $rejectedTransfer->rejection_reason);
        $this->assertEquals($user->id, $rejectedTransfer->rejected_by);
        $this->assertNotNull($rejectedTransfer->rejected_at);
    }

    public function test_it_completes_transfer_and_updates_balances_and_enforces_shipper_sod()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(
            enableSupervision: true,
            mode: StockTransferMode::TWO_STEP
        );

        InventoryBalance::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet1->id,
            'inventory_item_id' => $inventoryItem->id,
            'current_stock' => 15,
            'average_cost' => 1000,
        ]);

        $requester = User::factory()->create(['business_id' => $business->id, 'is_root_user' => false]);
        $requester->outlets()->attach([$outlet1->id, $outlet2->id]);

        $shipper = User::factory()->create(['business_id' => $business->id, 'is_root_user' => false]);
        $shipper->outlets()->attach([$outlet1->id, $outlet2->id]);

        $receiver = User::factory()->create(['business_id' => $business->id, 'is_root_user' => false]);
        $receiver->outlets()->attach([$outlet1->id, $outlet2->id]);

        $transfer = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $requester);

        $this->service->approveTransfer($transfer, $shipper);

        $transferItem = $transfer->items()->first();

        // Shipper ($shipper) cannot receive when stock_transfer_receive SoD is active
        try {
            $this->service->completeTransfer($transfer, [
                'items' => [['id' => $transferItem->id, 'qty_received' => 10]],
            ], $shipper);
            $this->fail('Expected SoD exception when shipper tries to receive.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Pemisahan tugas aktif', $e->getMessage());
        }

        $completedTransfer = $this->service->completeTransfer($transfer, [
            'items' => [['id' => $transferItem->id, 'qty_received' => 10]],
        ], $receiver);

        $this->assertEquals(StockTransferStatus::Completed, $completedTransfer->status);

        $sourceBalance = InventoryBalance::where('outlet_id', $outlet1->id)->where('inventory_item_id', $inventoryItem->id)->first();
        $this->assertEquals(5, $sourceBalance->current_stock);

        $destBalance = InventoryBalance::where('outlet_id', $outlet2->id)->where('inventory_item_id', $inventoryItem->id)->first();
        $this->assertEquals(10, $destBalance->current_stock);
    }

    public function test_it_voids_in_transit_transfer_and_restores_origin_stock()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(
            enableSupervision: true,
            mode: StockTransferMode::TWO_STEP
        );

        InventoryBalance::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet1->id,
            'inventory_item_id' => $inventoryItem->id,
            'current_stock' => 20,
            'average_cost' => 1000,
        ]);

        $requester = User::factory()->create(['business_id' => $business->id]);
        $requester->outlets()->attach([$outlet1->id, $outlet2->id]);

        $transfer = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $requester);

        $this->service->approveTransfer($transfer, $user);

        $sourceBalance = InventoryBalance::where('outlet_id', $outlet1->id)->where('inventory_item_id', $inventoryItem->id)->first();
        $this->assertEquals(10, $sourceBalance->current_stock);

        $voidedTransfer = $this->service->voidTransfer($transfer, ['void_reason' => 'Truck breakdown'], $user);

        $this->assertEquals(StockTransferStatus::Void, $voidedTransfer->status);
        $this->assertEquals('Truck breakdown', $voidedTransfer->void_reason);

        $sourceBalance->refresh();
        $this->assertEquals(20, $sourceBalance->current_stock);
    }

    public function test_it_voids_completed_transfer_with_symmetric_reversal()
    {
        [$user, $business, $outlet1, $outlet2, $inventoryItem] = $this->setupBaseData(
            enableSupervision: true,
            mode: StockTransferMode::TWO_STEP
        );

        InventoryBalance::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet1->id,
            'inventory_item_id' => $inventoryItem->id,
            'current_stock' => 30,
            'average_cost' => 1500,
        ]);

        $requester = User::factory()->create(['business_id' => $business->id]);
        $requester->outlets()->attach([$outlet1->id, $outlet2->id]);

        $receiver = User::factory()->create(['business_id' => $business->id]);
        $receiver->outlets()->attach([$outlet1->id, $outlet2->id]);

        $transfer = $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => [['inventory_item_id' => $inventoryItem->id, 'qty' => 10]],
        ], $requester);

        $this->service->approveTransfer($transfer, $user);

        $transferItem = $transfer->items()->first();
        $this->service->completeTransfer($transfer, [
            'items' => [['id' => $transferItem->id, 'qty_received' => 10]],
        ], $receiver);

        $this->assertEquals(20, InventoryBalance::where('outlet_id', $outlet1->id)->where('inventory_item_id', $inventoryItem->id)->first()->current_stock);
        $this->assertEquals(10, InventoryBalance::where('outlet_id', $outlet2->id)->where('inventory_item_id', $inventoryItem->id)->first()->current_stock);

        $voided = $this->service->voidTransfer($transfer, ['void_reason' => 'Wrong branch requested'], $user);
        $this->assertEquals(StockTransferStatus::Void, $voided->status);

        $this->assertEquals(30, InventoryBalance::where('outlet_id', $outlet1->id)->where('inventory_item_id', $inventoryItem->id)->first()->current_stock);
        $this->assertEquals(0, InventoryBalance::where('outlet_id', $outlet2->id)->where('inventory_item_id', $inventoryItem->id)->first()->current_stock);
    }

    public function test_bounded_query_count_during_batch_direct_transfer()
    {
        [$user, $business, $outlet1, $outlet2, $firstItem] = $this->setupBaseData(
            enableSupervision: false,
            mode: StockTransferMode::DIRECT
        );

        $items5 = [];
        $items25 = [];
        for ($i = 1; $i <= 25; $i++) {
            $item = InventoryItem::create([
                'business_id' => $business->id,
                'name' => "Item {$i}",
                'sku' => "SKU-{$i}",
                'item_type' => 'raw_material',
            ]);
            InventoryBalance::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet1->id,
                'inventory_item_id' => $item->id,
                'current_stock' => 100,
                'average_cost' => 1000,
            ]);
            InventoryBalance::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet2->id,
                'inventory_item_id' => $item->id,
                'current_stock' => 10,
                'average_cost' => 1000,
            ]);

            if ($i <= 5) {
                $items5[] = ['inventory_item_id' => $item->id, 'qty' => 2];
            }
            $items25[] = ['inventory_item_id' => $item->id, 'qty' => 2];
        }

        // Warm caches
        $this->service->getAccessibleOutletIds($user, $business);

        \DB::enableQueryLog();
        \DB::flushQueryLog();
        $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => $items5,
        ], $user);
        $queries5 = count(\DB::getQueryLog());

        \DB::flushQueryLog();
        $this->service->createTransfer([
            'from_outlet_id' => $outlet1->id,
            'to_outlet_id' => $outlet2->id,
            'items' => $items25,
        ], $user);
        $queries25 = count(\DB::getQueryLog());
        \DB::disableQueryLog();

        // Each item executes fixed balance update + ledger insert (approx 4 queries per item in CostingService)
        // Crucially, item & balance preloading + bulk insert means zero extra N+1 lookup queries.
        $this->assertLessThan($queries5 + 20 * 5, $queries25);
    }
}
