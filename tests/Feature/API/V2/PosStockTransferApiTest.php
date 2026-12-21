<?php

declare(strict_types=1);

namespace Tests\Feature\API\V2;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\StockInitiationType;
use App\Enums\StockTransferMode;
use App\Enums\StockTransferStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockTransfer;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\Pos\PosDeviceAuthCacheService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosStockTransferApiTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private Outlet $cabang;

    private OutletDevice $device;

    private OutletDevice $cabangDevice;

    private User $rootUser;

    private User $cashier;

    private User $supervisor;

    private User $cabangStaff;

    private InventoryItem $itemKopi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Transfer POS Merchant',
            'owner_name' => 'Owner TF',
            'email' => 'tf_pos_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => array_column(FeatureEnum::cases(), 'value'),
                'inventory_sod' => [
                    'enabled' => false,
                    'allow_owner_bypass' => true,
                    'rules' => [
                        'stock_transfer_approval' => true,
                        'stock_transfer_receive' => true,
                    ],
                ],
                'inventory_transfer' => [
                    'transfer_mode' => StockTransferMode::DIRECT->value,
                    'show_hpp' => true,
                ],
            ],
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

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Utama',
            'code' => 'OUT-TF-01',
            'address' => 'Jl. Raya 1',
            'phone' => '08123456789',
            'is_active' => true,
            'is_stock_frozen' => false,
        ]);

        $this->cabang = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Cabang',
            'code' => 'OUT-TF-02',
            'address' => 'Jl. Raya 2',
            'phone' => '08123456788',
            'is_active' => true,
            'is_stock_frozen' => false,
        ]);

        OutletSetting::create([
            'outlet_id' => $this->outlet->id,
            'category' => 'pos',
            'key' => 'enable_supervisor_pin',
            'value' => '1',
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Kasir Utama',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-tf-dev-001',
            'hardware_fingerprint' => 'pos-tf-sig-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        $this->cabangDevice = OutletDevice::create([
            'outlet_id' => $this->cabang->id,
            'device_name' => 'Kasir Cabang',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-tf-dev-002',
            'hardware_fingerprint' => 'pos-tf-sig-002',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->cabangDevice);

        setPermissionsTeamId($this->business->id);

        $cashierRole = Role::firstOrCreate([
            'name' => 'kasir_tf_test',
            'guard_name' => 'business',
            'business_id' => $this->business->id,
        ]);

        $supervisorRole = Role::firstOrCreate([
            'name' => 'spv_tf_test',
            'guard_name' => 'business',
            'business_id' => $this->business->id,
        ]);

        foreach ([
            PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
            PermissionEnum::INVENTORY_TRANSFER_CREATE->value,
            PermissionEnum::INVENTORY_TRANSFER_UPDATE->value,
            PermissionEnum::INVENTORY_TRANSFER_DELETE->value,
            PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value,
            PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value,
            PermissionEnum::INVENTORY_VIEW_COST->value,
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
        }

        $cashierRole->syncPermissions([
            PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
            PermissionEnum::INVENTORY_TRANSFER_CREATE->value,
            PermissionEnum::INVENTORY_TRANSFER_UPDATE->value,
            PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value,
        ]);

        $supervisorRole->syncPermissions([
            PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
            PermissionEnum::INVENTORY_TRANSFER_CREATE->value,
            PermissionEnum::INVENTORY_TRANSFER_UPDATE->value,
            PermissionEnum::INVENTORY_TRANSFER_DELETE->value,
            PermissionEnum::INVENTORY_TRANSFER_VALIDATE->value,
            PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value,
            PermissionEnum::INVENTORY_VIEW_COST->value,
        ]);

        $this->rootUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner Root',
            'email' => 'root_tf_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('999999'),
            'is_root_user' => true,
        ]);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Mutasi',
            'email' => 'cashier_tf_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('111111'),
            'is_root_user' => false,
        ]);
        $this->cashier->assignRole($cashierRole);
        $this->outlet->users()->attach($this->cashier->id);

        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor Mutasi',
            'email' => 'spv_tf_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('222222'),
            'is_root_user' => false,
        ]);
        $this->supervisor->assignRole($supervisorRole);
        $this->outlet->users()->attach($this->supervisor->id);
        $this->cabang->users()->attach($this->supervisor->id);

        $this->cabangStaff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staf Cabang',
            'email' => 'cabang_tf_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('333333'),
            'is_root_user' => false,
        ]);
        $this->cabangStaff->assignRole($cashierRole);
        $this->cabang->users()->attach($this->cabangStaff->id);

        $pcsUom = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first() ?? Uom::create(['code' => 'Pcs', 'name' => 'Pcs']);

        $prod = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Arabika',
            'code' => 'KOP-TF',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
            'track_inventory' => true,
        ]);
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prod->id,
            'uom_id' => $pcsUom->id,
            'item_type' => 'variant_sku',
            'name' => 'Kopi Arabika 250g',
            'sku' => 'SKU-KOP-250',
            'barcode' => '899000777',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->itemKopi = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'uom_id' => $pcsUom->id,
            'name' => 'Kopi Arabika 250g',
            'is_active' => true,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->itemKopi->id,
            'current_stock' => 40,
            'average_cost' => 35000,
            'last_cost' => 35000,
            'total_value' => 1400000,
        ]);

        $this->actingAsMainDevice();
    }

    private function actingAsMainDevice(): void
    {
        Sanctum::actingAs($this->device);
        $this->withHeaders([
            'X-DEVICE-UUID' => 'pos-tf-dev-001',
            'X-HARDWARE-SIGNATURE' => 'pos-tf-sig-001',
        ]);
    }

    private function actingAsCabangDevice(): void
    {
        Sanctum::actingAs($this->cabangDevice);
        $this->withHeaders([
            'X-DEVICE-UUID' => 'pos-tf-dev-002',
            'X-HARDWARE-SIGNATURE' => 'pos-tf-sig-002',
        ]);
    }

    public function test_full_pull_syncs_inventory_transfer_settings_and_search_items_enforces_dual_gate_hpp(): void
    {
        $pull = $this->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $pull->assertOk()
            ->assertJsonPath('data.snapshot.settings.inventory_transfer.transfer_mode', 'direct')
            ->assertJsonPath('data.snapshot.settings.inventory_transfer.show_hpp', true);

        // Cashier lacks inventory.view_cost -> average_cost is null
        $cashierSearch = $this->getJson('http://api.sollu.test/v2/pos/stock-transfers/search-items?actor_id='.$this->cashier->id.'&query=899000777');
        $cashierSearch->assertOk()
            ->assertJsonPath('data.can_view_hpp', false)
            ->assertJsonPath('data.items.0.sku', 'SKU-KOP-250')
            ->assertJsonPath('data.items.0.current_stock', 40)
            ->assertJsonPath('data.items.0.average_cost', null);

        // Supervisor has inventory.view_cost -> sees average_cost
        $spvSearch = $this->getJson('http://api.sollu.test/v2/pos/stock-transfers/search-items?actor_id='.$this->supervisor->id.'&query=Kopi');
        $spvSearch->assertOk()
            ->assertJsonPath('data.can_view_hpp', true)
            ->assertJsonPath('data.items.0.average_cost', 35000);
    }

    public function test_destination_outlets_and_draft_crud_and_direct_execution_work(): void
    {
        // Cashier only assigned to main outlet -> cabang has_access: false
        $outlets = $this->getJson('http://api.sollu.test/v2/pos/stock-transfers/outlets?actor_id='.$this->cashier->id);
        $outlets->assertOk()
            ->assertJsonPath('data.outlets.0.id', $this->cabang->id)
            ->assertJsonPath('data.outlets.0.has_access', false);

        // Create Draft
        $draftRes = $this->postJson('http://api.sollu.test/v2/pos/stock-transfers', [
            'actor_id' => $this->supervisor->id,
            'to_outlet_id' => $this->cabang->id,
            'submit_action' => 'draft',
            'notes' => 'Draft POS',
            'items' => [['inventory_item_id' => $this->itemKopi->id, 'qty' => 5]],
        ]);
        $draftRes->assertCreated()
            ->assertJsonPath('data.transfer.status', StockTransferStatus::Draft->value);
        $draftId = $draftRes->json('data.transfer.id');

        // Update Draft and Submit directly (SoD off, supervisor has access to both outlets -> Completed)
        $updateRes = $this->putJson("http://api.sollu.test/v2/pos/stock-transfers/{$draftId}", [
            'actor_id' => $this->supervisor->id,
            'to_outlet_id' => $this->cabang->id,
            'submit_action' => 'submit',
            'notes' => 'Direct submit from POS',
            'items' => [['inventory_item_id' => $this->itemKopi->id, 'qty' => 8]],
        ]);
        $updateRes->assertOk()
            ->assertJsonPath('data.transfer.status', StockTransferStatus::Completed->value)
            ->assertJsonPath('data.transfer.total_cost', 280000)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 32);

        $this->assertEquals(8, InventoryBalance::where('outlet_id', $this->cabang->id)->where('inventory_item_id', $this->itemKopi->id)->value('current_stock'));

        // Void completed transfer via supervisor
        $voidRes = $this->postJson("http://api.sollu.test/v2/pos/stock-transfers/{$draftId}/void", [
            'actor_id' => $this->supervisor->id,
            'reason' => 'Salah kirim POS',
        ]);
        $voidRes->assertOk()
            ->assertJsonPath('data.transfer.status', StockTransferStatus::Void->value)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 40);
    }

    public function test_two_step_with_sod_supervisor_pin_approve_and_destination_receive(): void
    {
        $settings = $this->business->settings ?? [];
        $settings['inventory_sod'] = [
            'enabled' => true,
            'allow_owner_bypass' => false,
            'rules' => [
                'stock_transfer_approval' => true,
                'stock_transfer_receive' => true,
            ],
        ];
        $settings['inventory_transfer'] = [
            'transfer_mode' => StockTransferMode::TWO_STEP->value,
            'show_hpp' => true,
        ];
        $this->business->settings = $settings;
        $this->business->save();
        $this->business->clearMemoizedFeatures();

        // Cashier submits -> Pending
        $createRes = $this->postJson('http://api.sollu.test/v2/pos/stock-transfers', [
            'actor_id' => $this->cashier->id,
            'to_outlet_id' => $this->cabang->id,
            'submit_action' => 'submit',
            'items' => [['inventory_item_id' => $this->itemKopi->id, 'qty' => 10]],
        ]);
        $createRes->assertCreated()
            ->assertJsonPath('data.transfer.status', StockTransferStatus::Pending->value);
        $transferId = $createRes->json('data.transfer.id');
        $itemId = $createRes->json('data.transfer.items.0.id');

        // Cashier tries to approve without PIN -> 403
        $this->postJson("http://api.sollu.test/v2/pos/stock-transfers/{$transferId}/approve", [
            'actor_id' => $this->cashier->id,
        ])->assertForbidden();

        // Approve using Supervisor PIN -> InTransit & deducts main outlet stock (40 -> 30)
        $approveRes = $this->postJson("http://api.sollu.test/v2/pos/stock-transfers/{$transferId}/approve", [
            'actor_id' => $this->cashier->id,
            'supervisor_id' => $this->supervisor->id,
            'supervisor_pin' => '222222',
        ]);
        $approveRes->assertOk()
            ->assertJsonPath('data.transfer.status', StockTransferStatus::InTransit->value)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 30);

        // Switch to Destination POS device (cabangDevice) to receive
        $this->actingAsCabangDevice();
        $receiveRes = $this->postJson("http://api.sollu.test/v2/pos/stock-transfers/{$transferId}/receive", [
            'actor_id' => $this->cabangStaff->id,
            'items' => [
                ['id' => $itemId, 'qty_received' => 9, 'difference_reason' => 'Susut perjalanan'],
            ],
        ]);
        $receiveRes->assertOk()
            ->assertJsonPath('data.transfer.status', StockTransferStatus::Completed->value)
            ->assertJsonPath('data.transfer.items.0.qty_received', 9)
            ->assertJsonPath('data.transfer.items.0.qty_difference', 1)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 9);
    }

    public function test_paginate_list_executes_bounded_constant_queries(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $t = StockTransfer::create([
                'business_id' => $this->business->id,
                'from_outlet_id' => $this->outlet->id,
                'to_outlet_id' => $this->cabang->id,
                'transfer_number' => sprintf('TF-LIST-%03d', $i),
                'status' => StockTransferStatus::Completed,
                'transfer_mode' => StockTransferMode::DIRECT,
                'requested_by' => $this->supervisor->id,
            ]);
            $t->items()->create([
                'inventory_item_id' => $this->itemKopi->id,
                'qty' => 2,
                'qty_received' => 2,
                'unit_cost' => 35000,
            ]);
        }

        // Warm up auth/permission/device caches before measuring O(1) query count
        $this->getJson('http://api.sollu.test/v2/pos/stock-transfers?actor_id='.$this->supervisor->id.'&per_page=1')->assertOk();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $res5 = $this->getJson('http://api.sollu.test/v2/pos/stock-transfers?actor_id='.$this->supervisor->id.'&per_page=2');
        $res5->assertOk();
        $queries2 = count(DB::getQueryLog());

        DB::flushQueryLog();
        $res10 = $this->getJson('http://api.sollu.test/v2/pos/stock-transfers?actor_id='.$this->supervisor->id.'&per_page=10');
        $res10->assertOk();
        $queries10 = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($queries2, $queries10);
    }

    public function test_pos_v2_pull_stock_request_flow_summary_and_partial_approve(): void
    {
        $settings = $this->business->settings ?? [];
        $settings['inventory_transfer'] = [
            'transfer_mode' => StockTransferMode::TWO_STEP->value,
            'allow_stock_request' => true,
            'allow_partial_fulfillment' => true,
            'show_hpp' => true,
        ];
        $settings['inventory_sod'] = [
            'enabled' => true,
            'allow_owner_bypass' => false,
            'rules' => [
                'stock_transfer_approval' => true,
                'stock_transfer_receive' => true,
            ],
        ];
        $this->business->settings = $settings;
        $this->business->save();
        $this->business->clearMemoizedFeatures();

        // Store (cabangDevice) searches Warehouse stock in pull mode
        $this->actingAsCabangDevice();
        $searchRes = $this->getJson(
            'http://api.sollu.test/v2/pos/stock-transfers/search-items?actor_id='.$this->cabangStaff->id.'&outlet_id='.$this->outlet->id.'&initiation_type=pull'
        )->assertOk();
        $this->assertNotEmpty($searchRes->json('data.items'));
        $this->assertSame(40, (int) $searchRes->json('data.items.0.current_stock'));

        // Store creates pull request for 8 units -> Requested
        $createRes = $this->postJson('http://api.sollu.test/v2/pos/stock-transfers', [
            'actor_id' => $this->cabangStaff->id,
            'from_outlet_id' => $this->outlet->id,
            'initiation_type' => StockInitiationType::PULL->value,
            'notes' => 'POS request kopi',
            'items' => [['inventory_item_id' => $this->itemKopi->id, 'qty' => 8]],
        ])->assertCreated();
        $createRes->assertJsonPath('data.transfer.status', StockTransferStatus::Requested->value)
            ->assertJsonPath('data.transfer.initiation_type', StockInitiationType::PULL->value)
            ->assertJsonPath('data.transfer.items.0.qty_requested', 8);

        $transferId = $createRes->json('data.transfer.id');
        $itemId = $createRes->json('data.transfer.items.0.id');

        // Warehouse sees incoming_requests summary count = 1 and filtered list
        $this->actingAsMainDevice();
        $listRes = $this->getJson(
            'http://api.sollu.test/v2/pos/stock-transfers?actor_id='.$this->supervisor->id.'&transfer_type=incoming_requests'
        )->assertOk();
        $listRes->assertJsonPath('data.summary.incoming_requests', 1)
            ->assertJsonPath('data.transfers.0.id', $transferId);

        // Warehouse partially approves (5 of 8)
        $approveRes = $this->postJson("http://api.sollu.test/v2/pos/stock-transfers/{$transferId}/approve", [
            'actor_id' => $this->supervisor->id,
            'items' => [
                ['id' => $itemId, 'qty' => 5, 'fulfillment_note' => 'Kirim sebagian dulu'],
            ],
        ])->assertOk();
        $approveRes->assertJsonPath('data.transfer.status', StockTransferStatus::InTransit->value)
            ->assertJsonPath('data.transfer.items.0.qty_requested', 8)
            ->assertJsonPath('data.transfer.items.0.qty', 5)
            ->assertJsonPath('data.transfer.items.0.fulfillment_note', 'Kirim sebagian dulu');

        // Store requester receives goods (Pull-aware SoD permits requester!)
        $this->actingAsCabangDevice();
        $receiveRes = $this->postJson("http://api.sollu.test/v2/pos/stock-transfers/{$transferId}/receive", [
            'actor_id' => $this->cabangStaff->id,
            'items' => [['id' => $itemId, 'qty_received' => 5]],
        ])->assertOk();
        $receiveRes->assertJsonPath('data.transfer.status', StockTransferStatus::Completed->value)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 5);
    }
}
