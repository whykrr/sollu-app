<?php

declare(strict_types=1);

namespace Tests\Feature\API\V2;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversion;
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
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosStockConversionApiTest extends TestCase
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

    private InventoryItem $aquaDus;

    private InventoryItem $aquaPcs;

    private InventoryItem $cabangOnlyPcs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Conv POS Merchant',
            'owner_name' => 'Owner Conv',
            'email' => 'conv_pos_'.uniqid().'@test.test',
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
                        'stock_conversion_approval' => true,
                        'stock_conversion_receive' => true,
                    ],
                ],
                'inventory_conversion' => [
                    'workflow_mode' => StockConversionMode::DIRECT->value,
                    'allow_cross_outlet' => false,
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
            'code' => 'OUT-01',
            'address' => 'Jl. Raya 1',
            'phone' => '08123456789',
            'is_active' => true,
            'is_stock_frozen' => false,
        ]);

        $this->cabang = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Cabang',
            'code' => 'OUT-02',
            'address' => 'Jl. Raya 2',
            'phone' => '08123456788',
            'is_active' => true,
            'is_stock_frozen' => false,
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Kasir Utama',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-conv-dev-001',
            'hardware_fingerprint' => 'pos-conv-sig-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        $this->cabangDevice = OutletDevice::create([
            'outlet_id' => $this->cabang->id,
            'device_name' => 'Kasir Cabang',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-conv-dev-002',
            'hardware_fingerprint' => 'pos-conv-sig-002',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->cabangDevice);

        setPermissionsTeamId($this->business->id);

        $cashierRole = Role::firstOrCreate([
            'name' => 'kasir_conv_test',
            'guard_name' => 'business',
            'business_id' => $this->business->id,
        ], ['label' => 'Kasir']);

        $supervisorRole = Role::firstOrCreate([
            'name' => 'spv_conv_test',
            'guard_name' => 'business',
            'business_id' => $this->business->id,
        ], ['label' => 'Supervisor']);

        foreach ([
            PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
            PermissionEnum::INVENTORY_CONVERSION_CREATE->value,
            PermissionEnum::INVENTORY_CONVERSION_UPDATE->value,
            PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
            PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value,
            PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value,
            PermissionEnum::INVENTORY_VIEW_COST->value,
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
        }

        $cashierRole->syncPermissions([
            PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
            PermissionEnum::INVENTORY_CONVERSION_CREATE->value,
            PermissionEnum::INVENTORY_CONVERSION_UPDATE->value,
        ]);

        $supervisorRole->syncPermissions([
            PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
            PermissionEnum::INVENTORY_CONVERSION_CREATE->value,
            PermissionEnum::INVENTORY_CONVERSION_UPDATE->value,
            PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
            PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value,
            PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value,
            PermissionEnum::INVENTORY_VIEW_COST->value,
        ]);

        $this->rootUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner Root',
            'email' => 'root_conv_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('999999'),
            'is_root_user' => true,
        ]);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Konversi',
            'email' => 'cashier_conv_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('111111'),
            'is_root_user' => false,
        ]);
        $this->cashier->assignRole($cashierRole);
        $this->outlet->users()->attach($this->cashier->id);
        $this->cabang->users()->attach($this->cashier->id);

        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor Konversi',
            'email' => 'spv_conv_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('222222'),
            'is_root_user' => false,
        ]);
        $this->supervisor->assignRole($supervisorRole);
        $this->outlet->users()->attach($this->supervisor->id);
        $this->cabang->users()->attach($this->supervisor->id);

        $dusUom = Uom::whereRaw('LOWER(code) = ?', ['dus'])->first() ?? Uom::create(['code' => 'Dus', 'name' => 'Dus']);
        $pcsUom = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first() ?? Uom::create(['code' => 'Pcs', 'name' => 'Pcs']);

        $prodDus = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Aqua Dus 600ml',
            'code' => 'AQ-DUS-P',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
            'track_inventory' => true,
        ]);
        $piDus = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prodDus->id,
            'uom_id' => $dusUom->id,
            'item_type' => 'variant_sku',
            'name' => 'Aqua Dus 600ml (24)',
            'sku' => 'SKU-AQ-DUS',
            'barcode' => '899000111',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->aquaDus = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piDus->id,
            'uom_id' => $dusUom->id,
            'name' => 'Aqua Dus 600ml',
            'is_active' => true,
        ]);

        $prodPcs = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Aqua 600ml Pcs',
            'code' => 'AQ-PCS-P',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
            'track_inventory' => true,
        ]);
        $piPcs = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prodPcs->id,
            'uom_id' => $pcsUom->id,
            'item_type' => 'variant_sku',
            'name' => 'Aqua 600ml Botol',
            'sku' => 'SKU-AQ-PCS',
            'barcode' => '899000222',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->aquaPcs = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piPcs->id,
            'uom_id' => $pcsUom->id,
            'name' => 'Aqua 600ml Botol',
            'is_active' => true,
        ]);

        $prodCabang = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Aqua Cabang Only',
            'code' => 'AQ-CAB',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
            'track_inventory' => true,
        ]);
        $piCabang = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prodCabang->id,
            'uom_id' => $pcsUom->id,
            'item_type' => 'variant_sku',
            'name' => 'Aqua Cabang 600ml',
            'sku' => 'SKU-CAB-PCS',
            'barcode' => '899000333',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->cabangOnlyPcs = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piCabang->id,
            'uom_id' => $pcsUom->id,
            'name' => 'Aqua Cabang 600ml',
            'is_active' => true,
        ]);

        DB::table('outlet_product')->insert([
            ['outlet_id' => $this->outlet->id, 'product_id' => $prodDus->id, 'is_enabled' => true],
            ['outlet_id' => $this->outlet->id, 'product_id' => $prodPcs->id, 'is_enabled' => true],
            ['outlet_id' => $this->cabang->id, 'product_id' => $prodCabang->id, 'is_enabled' => true],
            ['outlet_id' => $this->cabang->id, 'product_id' => $prodPcs->id, 'is_enabled' => true],
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->aquaDus->id,
            'current_stock' => 10,
            'average_cost' => 48000,
            'last_cost' => 48000,
            'total_value' => 480000,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->aquaPcs->id,
            'current_stock' => 6,
            'average_cost' => 2000,
            'last_cost' => 2000,
            'total_value' => 12000,
        ]);

        $this->actingAsMainDevice();
    }

    private function actingAsMainDevice(): void
    {
        Sanctum::actingAs($this->device);
        $this->withHeaders([
            'X-DEVICE-UUID' => 'pos-conv-dev-001',
            'X-HARDWARE-SIGNATURE' => 'pos-conv-sig-001',
        ]);
    }

    private function actingAsCabangDevice(): void
    {
        Sanctum::actingAs($this->cabangDevice);
        $this->withHeaders([
            'X-DEVICE-UUID' => 'pos-conv-dev-002',
            'X-HARDWARE-SIGNATURE' => 'pos-conv-sig-002',
        ]);
    }

    public function test_full_pull_syncs_inventory_conversion_settings_and_search_items_with_dual_gate_hpp(): void
    {
        $pull = $this->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $pull->assertOk()
            ->assertJsonPath('data.snapshot.settings.inventory_conversion.workflow_mode', 'direct')
            ->assertJsonPath('data.snapshot.settings.inventory_conversion.allow_cross_outlet', false)
            ->assertJsonPath('data.snapshot.settings.inventory_conversion.show_hpp', true);

        // Staff WITHOUT inventory.view_cost gets redacted average_cost (null), but still gets code/barcode/stock
        $cashierSearch = $this->getJson('http://api.sollu.test/v2/pos/stock-conversions/search-items?actor_id='.$this->cashier->id.'&query=899000111');
        $cashierSearch->assertOk()
            ->assertJsonPath('data.can_view_hpp', false)
            ->assertJsonPath('data.items.0.code', 'SKU-AQ-DUS')
            ->assertJsonPath('data.items.0.barcode', '899000111')
            ->assertJsonPath('data.items.0.current_stock', 10)
            ->assertJsonPath('data.items.0.average_cost', null);

        // Supervisor WITH inventory.view_cost sees average_cost when show_hpp=true
        $spvSearch = $this->getJson('http://api.sollu.test/v2/pos/stock-conversions/search-items?actor_id='.$this->supervisor->id.'&query=SKU-AQ-DUS');
        $spvSearch->assertOk()
            ->assertJsonPath('data.can_view_hpp', true)
            ->assertJsonPath('data.items.0.average_cost', 48000);

        // Disable show_hpp -> even Root Owner sees redacted HPP!
        $settings = $this->business->settings;
        $settings['inventory_conversion']['show_hpp'] = false;
        $this->business->update(['settings' => $settings]);
        Business::clearCache($this->business->id);

        $ownerHidden = $this->getJson('http://api.sollu.test/v2/pos/stock-conversions/search-items?actor_id='.$this->rootUser->id.'&query=SKU-AQ-DUS');
        $ownerHidden->assertOk()
            ->assertJsonPath('data.can_view_hpp', false)
            ->assertJsonPath('data.items.0.average_cost', null);
    }

    public function test_intra_outlet_direct_conversion_completes_and_updates_balances_and_voids(): void
    {
        $conversionId = (string) Str::uuid();
        $res = $this->postJson('http://api.sollu.test/v2/pos/stock-conversions', [
            'id' => $conversionId,
            'actor_id' => $this->cashier->id,
            'is_draft' => false,
            'notes' => 'Buka dus aqua untuk eceran kasir',
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 2,
                    'target_qty' => 48,
                    'save_as_template' => true,
                ],
            ],
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.conversion.id', $conversionId)
            ->assertJsonPath('data.conversion.status', StockConversionStatus::Completed->value)
            ->assertJsonPath('data.conversion.can_view_hpp', false)
            ->assertJsonPath('data.conversion.items.0.source_unit_cost', null);

        $this->assertDatabaseHas('inventory_balances', [
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->aquaDus->id,
            'current_stock' => 8,
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->aquaPcs->id,
            'current_stock' => 54,
        ]);
        // Auto-saved normalized template (1 Dus -> 24 Pcs)
        $this->assertDatabaseHas('stock_conversion_templates', [
            'business_id' => $this->business->id,
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $this->aquaPcs->id,
            'target_qty' => 24,
        ]);

        // Cashier without delete permission cannot void without PIN fallback enabled
        $forbiddenVoid = $this->postJson("http://api.sollu.test/v2/pos/stock-conversions/{$conversionId}/void", [
            'actor_id' => $this->cashier->id,
            'reason' => 'Salah hitung',
        ]);
        $forbiddenVoid->assertForbidden();

        // Enable Supervisor PIN and void with Supervisor PIN
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => 'true']
        );

        $voidOk = $this->postJson("http://api.sollu.test/v2/pos/stock-conversions/{$conversionId}/void", [
            'actor_id' => $this->cashier->id,
            'reason' => 'Salah hitung oleh kasir',
            'supervisor_id' => $this->supervisor->id,
            'supervisor_pin' => '222222',
        ]);
        $voidOk->assertOk()
            ->assertJsonPath('data.conversion.status', StockConversionStatus::Voided->value);

        $this->assertDatabaseHas('inventory_balances', [
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->aquaDus->id,
            'current_stock' => 10,
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->aquaPcs->id,
            'current_stock' => 6,
        ]);
    }

    public function test_with_receipt_sod_cross_outlet_workflow_and_receive_at_destination_pos(): void
    {
        $settings = $this->business->settings;
        $settings['inventory_sod']['enabled'] = true;
        $settings['inventory_conversion'] = [
            'workflow_mode' => StockConversionMode::WITH_RECEIPT->value,
            'allow_cross_outlet' => true,
            'show_hpp' => true,
        ];
        $this->business->update(['settings' => $settings]);
        Business::clearCache($this->business->id);

        // Destination outlets endpoint
        $this->getJson('http://api.sollu.test/v2/pos/stock-conversions/outlets?actor_id='.$this->cashier->id)
            ->assertOk()
            ->assertJsonPath('data.allow_cross_outlet', true)
            ->assertJsonPath('data.outlets.0.id', $this->cabang->id);

        // Submit cross-outlet conversion as cashier -> PendingApproval (SoD ON)
        $storeRes = $this->postJson('http://api.sollu.test/v2/pos/stock-conversions', [
            'actor_id' => $this->cashier->id,
            'to_outlet_id' => $this->cabang->id,
            'is_draft' => false,
            'notes' => 'Kirim Aqua ke Cabang',
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->cabangOnlyPcs->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                ],
            ],
        ]);

        $storeRes->assertCreated()
            ->assertJsonPath('data.conversion.status', StockConversionStatus::PendingApproval->value)
            ->assertJsonPath('data.conversion.is_cross_outlet', true);

        $convId = $storeRes->json('data.conversion.id');
        $lineId = $storeRes->json('data.conversion.items.0.id');

        // Approve using Supervisor PIN override -> WaitingReceipt
        $approveRes = $this->postJson("http://api.sollu.test/v2/pos/stock-conversions/{$convId}/approve", [
            'actor_id' => $this->cashier->id,
            'supervisor_id' => $this->supervisor->id,
            'supervisor_pin' => '222222',
        ]);
        $approveRes->assertOk()
            ->assertJsonPath('data.conversion.status', StockConversionStatus::WaitingReceipt->value);

        // Origin outlet CANNOT receive cross-outlet conversion
        $wrongOutletReceive = $this->postJson("http://api.sollu.test/v2/pos/stock-conversions/{$convId}/receive", [
            'actor_id' => $this->supervisor->id,
            'items' => [
                ['id' => $lineId, 'qty_received' => 24],
            ],
        ]);
        $wrongOutletReceive->assertForbidden();

        // Destination outlet POS CAN view and receive (partial 22, diff 2)
        $this->actingAsCabangDevice();
        $receiveRes = $this->postJson("http://api.sollu.test/v2/pos/stock-conversions/{$convId}/receive", [
            'actor_id' => $this->supervisor->id,
            'items' => [
                ['id' => $lineId, 'qty_received' => 22, 'difference_reason' => '2 botol pecah di perjalanan'],
            ],
        ]);
        $receiveRes->assertOk()
            ->assertJsonPath('data.conversion.status', StockConversionStatus::Completed->value)
            ->assertJsonPath('data.conversion.items.0.qty_received', 22)
            ->assertJsonPath('data.conversion.items.0.qty_difference', 2);

        $this->assertDatabaseHas('inventory_balances', [
            'outlet_id' => $this->cabang->id,
            'inventory_item_id' => $this->cabangOnlyPcs->id,
            'current_stock' => 22,
        ]);
    }

    public function test_offline_sync_v2_push_handles_intra_outlet_conversion_and_rejects_cross_outlet(): void
    {
        $offlineId = (string) Str::uuid();
        $crossId = (string) Str::uuid();

        $pushRes = $this->postJson('http://api.sollu.test/v2/pos/sync/push', [
            'operations' => [
                [
                    'idempotency_key' => (string) Str::uuid(),
                    'type' => 'stock_conversion.create',
                    'entity_id' => $offlineId,
                    'occurred_at' => now()->subMinutes(5)->toIso8601String(),
                    'payload' => [
                        'id' => $offlineId,
                        'actor_id' => $this->cashier->id,
                        'is_draft' => true,
                        'notes' => 'Draf offline POS',
                        'items' => [
                            [
                                'source_inventory_item_id' => $this->aquaDus->id,
                                'target_inventory_item_id' => $this->aquaPcs->id,
                                'source_qty' => 1,
                                'target_qty' => 24,
                            ],
                        ],
                    ],
                ],
                [
                    'idempotency_key' => (string) Str::uuid(),
                    'type' => 'stock_conversion.update',
                    'entity_id' => $offlineId,
                    'occurred_at' => now()->subMinutes(2)->toIso8601String(),
                    'payload' => [
                        'id' => $offlineId,
                        'actor_id' => $this->cashier->id,
                        'is_draft' => false,
                        'notes' => 'Submit offline menjadi selesai',
                        'items' => [
                            [
                                'source_inventory_item_id' => $this->aquaDus->id,
                                'target_inventory_item_id' => $this->aquaPcs->id,
                                'source_qty' => 1,
                                'target_qty' => 24,
                            ],
                        ],
                    ],
                ],
                [
                    'idempotency_key' => (string) Str::uuid(),
                    'type' => 'stock_conversion.create',
                    'entity_id' => $crossId,
                    'occurred_at' => now()->toIso8601String(),
                    'payload' => [
                        'id' => $crossId,
                        'actor_id' => $this->cashier->id,
                        'to_outlet_id' => $this->cabang->id,
                        'is_draft' => false,
                        'items' => [
                            [
                                'source_inventory_item_id' => $this->aquaDus->id,
                                'target_inventory_item_id' => $this->cabangOnlyPcs->id,
                                'source_qty' => 1,
                                'target_qty' => 24,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $pushRes->assertOk()
            ->assertJsonPath('data.summary.applied', 2)
            ->assertJsonPath('data.summary.rejected', 1)
            ->assertJsonPath('data.results.1.conversion_status', StockConversionStatus::Completed->value)
            ->assertJsonPath('data.results.2.error_code', 'VALIDATION_ERROR');

        $this->assertDatabaseHas('stock_conversions', [
            'id' => $offlineId,
            'status' => StockConversionStatus::Completed->value,
        ]);
        $this->assertDatabaseMissing('stock_conversions', [
            'id' => $crossId,
        ]);
    }

    public function test_template_crud_and_bounded_queries_for_pos_endpoints(): void
    {
        $createTpl = $this->postJson('http://api.sollu.test/v2/pos/stock-conversion-templates', [
            'actor_id' => $this->supervisor->id,
            'name' => 'Dus ke Botol Aqua',
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $this->aquaPcs->id,
            'source_qty' => 1,
            'target_qty' => 24,
            'is_bidirectional' => true,
        ]);
        $createTpl->assertCreated()
            ->assertJsonPath('data.template.name', 'Dus ke Botol Aqua');

        $tplId = $createTpl->json('data.template.id');

        $this->putJson("http://api.sollu.test/v2/pos/stock-conversion-templates/{$tplId}", [
            'actor_id' => $this->supervisor->id,
            'name' => 'Dus ke Botol Updated',
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $this->aquaPcs->id,
            'source_qty' => 1,
            'target_qty' => 24,
            'is_bidirectional' => false,
        ])->assertOk()
            ->assertJsonPath('data.template.name', 'Dus ke Botol Updated');

        // Seed 6 conversions and ensure paginate queries stay O(1) bounded
        for ($i = 0; $i < 6; $i++) {
            $conv = StockConversion::create([
                'business_id' => $this->business->id,
                'from_outlet_id' => $this->outlet->id,
                'to_outlet_id' => $this->outlet->id,
                'conversion_number' => 'CNV-POS-TEST-'.$i,
                'conversion_mode' => StockConversionMode::DIRECT,
                'status' => StockConversionStatus::Draft,
                'created_by' => $this->cashier->id,
            ]);
            $conv->items()->create([
                'source_inventory_item_id' => $this->aquaDus->id,
                'target_inventory_item_id' => $this->aquaPcs->id,
                'source_qty' => 1,
                'target_qty' => 24,
            ]);
        }

        // Warm caches
        $this->getJson('http://api.sollu.test/v2/pos/stock-conversions?actor_id='.$this->supervisor->id)->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $listRes = $this->getJson('http://api.sollu.test/v2/pos/stock-conversions?actor_id='.$this->supervisor->id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $listRes->assertOk();
        // Should be well under 15 queries for 6 multi-relation conversions
        $this->assertLessThanOrEqual(15, count($queries), 'POS conversions index exceeded O(1) query budget');

        $this->deleteJson("http://api.sollu.test/v2/pos/stock-conversion-templates/{$tplId}", [
            'actor_id' => $this->supervisor->id,
        ])->assertOk();
    }

    public function test_destination_outlets_and_cross_outlet_access_allow_one_outlet_actor_with_forced_receipt(): void
    {
        $this->business->update([
            'settings' => array_merge($this->business->settings ?? [], [
                'inventory_conversion' => [
                    'workflow_mode' => 'direct',
                    'allow_cross_outlet' => true,
                    'show_hpp' => true,
                ],
            ]),
        ]);
        Business::clearCache($this->business->id);

        // Create a 3rd outlet that neither cashier nor supervisor is assigned to
        $unassignedOutlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Rahasia',
            'slug' => 'cabang-rahasia-'.Str::random(5),
            'is_active' => true,
        ]);

        // Restrict cashier strictly to Outlet Utama only (detach Cabang)
        $this->cashier->outlets()->sync([$this->outlet->id]);

        // 1. Cashier with access only to Outlet Utama sees ALL active sibling outlets (with has_access=false)
        $outletsRes = $this->getJson('http://api.sollu.test/v2/pos/stock-conversions/outlets?actor_id='.$this->cashier->id)
            ->assertOk()
            ->assertJsonPath('data.allow_cross_outlet', true)
            ->assertJsonCount(2, 'data.outlets');

        $outletsByName = collect($outletsRes->json('data.outlets'))->keyBy('name');
        $this->assertFalse($outletsByName['Outlet Cabang']['has_access']);
        $this->assertFalse($outletsByName['Cabang Rahasia']['has_access']);

        // 2. Cashier CAN search target items in Cabang (with reference current_stock)
        $this->getJson('http://api.sollu.test/v2/pos/stock-conversions/search-items?actor_id='.$this->cashier->id.'&outlet_id='.$this->cabang->id.'&role=target')
            ->assertOk()
            ->assertJsonPath('data.items.0.current_stock', 0);

        // Cashier CANNOT search source items in unassigned Cabang
        $this->getJson('http://api.sollu.test/v2/pos/stock-conversions/search-items?actor_id='.$this->cashier->id.'&outlet_id='.$this->cabang->id.'&role=source')
            ->assertForbidden();

        // 3. Cashier creates cross-outlet conversion while global mode=direct -> automatically forced to with_receipt (waiting_receipt)
        $createRes = $this->postJson('http://api.sollu.test/v2/pos/stock-conversions', [
            'actor_id' => $this->cashier->id,
            'to_outlet_id' => $this->cabang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->cabangOnlyPcs->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.conversion.conversion_mode', StockConversionMode::WITH_RECEIPT->value)
            ->assertJsonPath('data.conversion.status', StockConversionStatus::WaitingReceipt->value);

        $convId = $createRes->json('data.conversion.id');
        $lineId = $createRes->json('data.conversion.items.0.id');

        // 4. Supervisor assigned to Outlet Utama & Cabang sees has_access=true for Cabang and has_access=false for Cabang Rahasia
        $this->supervisor->outlets()->sync([$this->outlet->id, $this->cabang->id]);
        $spvOutlets = $this->getJson('http://api.sollu.test/v2/pos/stock-conversions/outlets?actor_id='.$this->supervisor->id)
            ->assertOk()
            ->assertJsonPath('data.allow_cross_outlet', true)
            ->assertJsonCount(2, 'data.outlets');
        $spvByName = collect($spvOutlets->json('data.outlets'))->keyBy('name');
        $this->assertTrue($spvByName['Outlet Cabang']['has_access']);
        $this->assertFalse($spvByName['Cabang Rahasia']['has_access']);

        // 5. Cabang supervisor receives conversion -> Completed
        $this->actingAsCabangDevice();
        $this->postJson("http://api.sollu.test/v2/pos/stock-conversions/{$convId}/receive", [
            'actor_id' => $this->supervisor->id,
            'items' => [['id' => $lineId, 'qty_received' => 24]],
        ])->assertOk()
            ->assertJsonPath('data.conversion.status', StockConversionStatus::Completed->value);

        // 6. Origin supervisor restricted to Outlet Utama ONLY cannot void Completed cross-outlet without Root PIN override
        $this->actingAsMainDevice();
        $this->supervisor->outlets()->sync([$this->outlet->id]);
        $this->postJson("http://api.sollu.test/v2/pos/stock-conversions/{$convId}/void", [
            'actor_id' => $this->supervisor->id,
            'reason' => 'Coba void sepihak',
        ])->assertForbidden();

        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => 'true']
        );
        $this->postJson("http://api.sollu.test/v2/pos/stock-conversions/{$convId}/void", [
            'actor_id' => $this->supervisor->id,
            'reason' => 'Void terotorisasi Owner',
            'supervisor_id' => $this->rootUser->id,
            'supervisor_pin' => '999999',
        ])->assertOk()
            ->assertJsonPath('data.conversion.status', StockConversionStatus::Voided->value);

        $this->assertNotNull($unassignedOutlet->id);
    }

    public function test_pos_v2_supports_many_to_one_and_one_to_many_including_offline_sync(): void
    {
        $uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first();
        $itemA = $this->createPosItemWithStock('Item A', 'ITM-A', $uomPcs, 20, 10000);
        $itemB = $this->createPosItemWithStock('Item B', 'ITM-B', $uomPcs, 20, 20000);
        $bundle = $this->createPosItemWithStock('Bundle AB', 'BND-AB', $uomPcs, 0, 0);

        // 1. Offline Sync Push for Many-to-One
        $offlineId = (string) Str::uuid();
        $pushRes = $this->postJson('http://api.sollu.test/v2/pos/sync/push', [
            'operations' => [
                [
                    'idempotency_key' => 'm2o-sync-1',
                    'type' => 'stock_conversion.create',
                    'entity_id' => $offlineId,
                    'occurred_at' => now()->subMinutes(5)->toIso8601String(),
                    'payload' => [
                        'id' => $offlineId,
                        'actor_id' => $this->supervisor->id,
                        'conversion_type' => 'many_to_one',
                        'sources' => [
                            ['inventory_item_id' => $itemA->id, 'qty' => 2],
                            ['inventory_item_id' => $itemB->id, 'qty' => 1],
                        ],
                        'targets' => [
                            ['inventory_item_id' => $bundle->id, 'qty' => 1],
                        ],
                    ],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.results.0.status', 'applied')
            ->assertJsonPath('data.results.0.conversion_status', 'completed');

        $balances = collect($pushRes->json('data.updated_inventory_balances'))->keyBy('inventory_item_id');
        $this->assertEquals(18.0, (float) $balances[$itemA->id]['current_stock']);
        $this->assertEquals(19.0, (float) $balances[$itemB->id]['current_stock']);
        $this->assertEquals(1.0, (float) $balances[$bundle->id]['current_stock']);

        // 2. Direct Online One-to-Many with Faktor Rasio
        $o2mRes = $this->postJson('http://api.sollu.test/v2/pos/stock-conversions', [
            'actor_id' => $this->supervisor->id,
            'conversion_type' => 'one_to_many',
            'allocation_method' => 'conversion_factor',
            'is_draft' => false,
            'sources' => [
                ['inventory_item_id' => $bundle->id, 'qty' => 1],
            ],
            'targets' => [
                ['inventory_item_id' => $itemA->id, 'qty' => 2, 'conversion_factor' => 2],
                ['inventory_item_id' => $itemB->id, 'qty' => 1, 'conversion_factor' => 1],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.conversion.conversion_type', 'one_to_many')
            ->assertJsonPath('data.conversion.status', 'completed');

        $this->assertCount(3, $o2mRes->json('data.conversion.lines'));
    }

    private function createPosItemWithStock(string $name, string $sku, Uom $uom, float $stock, float $cost): InventoryItem
    {
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => $name,
            'code' => $sku,
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
            'track_inventory' => true,
        ]);
        DB::table('outlet_product')->insert([
            'outlet_id' => $this->outlet->id,
            'product_id' => $product->id,
            'is_enabled' => true,
            'is_available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'item_type' => 'variant_sku',
            'name' => $name,
            'sku' => $sku,
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
            'is_active' => true,
        ]);
        $inv = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'uom_id' => $uom->id,
            'name' => $name,
            'is_active' => true,
        ]);
        if ($stock > 0 || $cost > 0) {
            InventoryBalance::create([
                'business_id' => $this->business->id,
                'outlet_id' => $this->outlet->id,
                'inventory_item_id' => $inv->id,
                'current_stock' => $stock,
                'average_cost' => $cost,
                'last_cost' => $cost,
                'total_value' => $stock * $cost,
            ]);
        }

        return $inv;
    }
}
