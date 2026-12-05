<?php

declare(strict_types=1);

namespace Tests\Feature\API\V2;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\SubscriptionStatus;
use App\Events\Pos\PosCatalogNudgeEvent;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockAdjustment;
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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosStockAdjustmentApiTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private OutletDevice $device;

    private User $rootUser;

    private User $cashier;

    private User $supervisor;

    private InventoryItem $inventoryItem;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Adj POS Merchant',
            'owner_name' => 'Owner Adj',
            'email' => 'adj_pos_'.uniqid().'@test.test',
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
                        'stock_adjustment' => true,
                    ],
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

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Kasir 1',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-adj-dev-001',
            'hardware_fingerprint' => 'pos-adj-sig-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        setPermissionsTeamId($this->business->id);

        $cashierRole = Role::firstOrCreate([
            'name' => 'kasir_adj_test',
            'guard_name' => 'business',
            'business_id' => $this->business->id,
        ], ['label' => 'Kasir']);

        $supervisorRole = Role::firstOrCreate([
            'name' => 'spv_adj_test',
            'guard_name' => 'business',
            'business_id' => $this->business->id,
        ], ['label' => 'Supervisor']);

        foreach ([
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_ADJUST_UPDATE->value,
            PermissionEnum::INVENTORY_ADJUST_DELETE->value,
            PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
        }

        $cashierRole->syncPermissions([
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_ADJUST_UPDATE->value,
        ]);

        $supervisorRole->syncPermissions([
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_ADJUST_UPDATE->value,
            PermissionEnum::INVENTORY_ADJUST_DELETE->value,
            PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
        ]);

        $this->rootUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner Root',
            'email' => 'root_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('999999'),
            'is_root_user' => true,
        ]);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Budi',
            'email' => 'cashier_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('111111'),
            'is_root_user' => false,
        ]);
        $this->cashier->assignRole($cashierRole);
        $this->outlet->users()->attach($this->cashier->id);

        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor Sari',
            'email' => 'spv_'.uniqid().'@test.test',
            'password' => Hash::make('secret123'),
            'pin' => Hash::make('222222'),
            'is_root_user' => false,
        ]);
        $this->supervisor->assignRole($supervisorRole);
        $this->outlet->users()->attach($this->supervisor->id);

        $uom = Uom::first() ?? Uom::create(['code' => 'Pcs', 'name' => 'Pcs']);
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Arabika',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
            'track_inventory' => true,
        ]);
        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'item_type' => 'variant_sku',
            'name' => 'Kopi Arabika 250g',
            'sku' => 'KOPI-250',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->inventoryItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'uom_id' => $uom->id,
            'name' => 'Kopi Arabika 250g',
            'minimum_stock' => 5,
            'is_active' => true,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->inventoryItem->id,
            'current_stock' => 20,
            'average_cost' => 15000,
            'last_cost' => 15000,
            'total_value' => 300000,
        ]);

        Sanctum::actingAs($this->device);
        $this->withHeaders([
            'X-DEVICE-UUID' => 'pos-adj-dev-001',
            'X-HARDWARE-SIGNATURE' => 'pos-adj-sig-001',
        ]);
    }

    public function test_cloud_inventory_sod_and_stock_freeze_flags_sync_via_full_and_delta_pull_and_emit_nudge(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);

        // 1. Full pull includes initial inventory_sod & is_stock_frozen
        $fullResp = $this->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $fullResp->assertOk()
            ->assertJsonPath('data.snapshot.outlet.is_stock_frozen', false)
            ->assertJsonPath('data.snapshot.settings.inventory_sod.enabled', false)
            ->assertJsonPath('data.snapshot.settings.inventory_sod.rules.stock_adjustment', true);

        $cursor = (string) $fullResp->json('data.server_cursor');

        // 2. Simulate Cloud update: enable Inventory SoD on Business & freeze Outlet
        $this->travel(5)->seconds();
        $settings = $this->business->settings ?? [];
        $settings['inventory_sod'] = [
            'enabled' => true,
            'allow_owner_bypass' => false,
            'rules' => ['stock_adjustment' => true],
        ];
        $this->business->update(['settings' => $settings]);
        $this->outlet->update(['is_stock_frozen' => true]);

        Event::assertDispatched(PosCatalogNudgeEvent::class);

        // 3. Delta pull picks up business.updated_at & outlet.updated_at changes
        $deltaResp = $this->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor));
        $deltaResp->assertOk()
            ->assertJsonPath('data.settings.outlet.is_stock_frozen', true)
            ->assertJsonPath('data.settings.settings.inventory_sod.enabled', true)
            ->assertJsonPath('data.settings.settings.inventory_sod.allow_owner_bypass', false);
    }

    public function test_flexible_mode_create_apply_and_void_without_pin_reprompt_for_permitted_user(): void
    {
        // Enable supervisor pin in Cloud to prove permitted user is NOT forced to re-enter PIN on Void
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => true]
        );

        // 1. Create Draft
        $createResp = $this->postJson('http://api.sollu.test/v2/pos/stock-adjustments', [
            'actor_id' => $this->cashier->id,
            'notes' => 'Cek stok pagi',
            'is_draft' => true,
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Waste->value,
                    'qty_change' => -3,
                    'description' => 'Kemasan sobek',
                ],
            ],
        ]);
        $createResp->assertCreated()
            ->assertJsonPath('data.adjustment.status', AdjustmentStatus::Draft->value);
        $adjId = (string) $createResp->json('data.adjustment.id');

        // 2. Update Draft & Apply directly (inventory_sod.enabled == false)
        $applyResp = $this->putJson("http://api.sollu.test/v2/pos/stock-adjustments/{$adjId}", [
            'actor_id' => $this->cashier->id,
            'notes' => 'Diterapkan langsung',
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Waste->value,
                    'qty_change' => -3,
                    'description' => 'Kemasan sobek',
                ],
            ],
        ]);
        $applyResp->assertOk()
            ->assertJsonPath('data.adjustment.status', AdjustmentStatus::Approved->value)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 17);

        // 3. Supervisor (who holds inventory.adjust.delete) can Void directly WITHOUT supervisor_pin
        $voidResp = $this->postJson("http://api.sollu.test/v2/pos/stock-adjustments/{$adjId}/void", [
            'actor_id' => $this->supervisor->id,
            'reason' => 'Salah hitung',
        ]);
        $voidResp->assertOk()
            ->assertJsonPath('data.adjustment.status', AdjustmentStatus::Voided->value)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 20);
    }

    public function test_supervision_sod_blocks_self_approval_and_allows_supervisor_pin_fallback(): void
    {
        // Enable Inventory SoD in Cloud
        $settings = $this->business->settings ?? [];
        $settings['inventory_sod'] = [
            'enabled' => true,
            'allow_owner_bypass' => true,
            'rules' => ['stock_adjustment' => true],
        ];
        $this->business->update(['settings' => $settings]);
        $this->business->clearMemoizedFeatures();

        // 1. Supervisor creates adjustment -> PendingApproval because SoD is active & supervisor is not Owner/Root
        $createResp = $this->postJson('http://api.sollu.test/v2/pos/stock-adjustments', [
            'actor_id' => $this->supervisor->id,
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 5,
                    'unit_cost' => 16000,
                ],
            ],
        ]);
        $createResp->assertCreated()
            ->assertJsonPath('data.adjustment.status', AdjustmentStatus::PendingApproval->value)
            ->assertJsonPath('data.adjustment.requires_approval', true);
        $adjId = (string) $createResp->json('data.adjustment.id');

        // 2. Self-approval by creator (supervisor) MUST fail due to SoD
        $selfApprove = $this->postJson("http://api.sollu.test/v2/pos/stock-adjustments/{$adjId}/approve", [
            'actor_id' => $this->supervisor->id,
        ]);
        $selfApprove->assertStatus(422);

        // 3. Approval via Root User PIN fallback succeeds & mutates balance (20 + 5 = 25)
        $approveResp = $this->postJson("http://api.sollu.test/v2/pos/stock-adjustments/{$adjId}/approve", [
            'actor_id' => $this->cashier->id,
            'supervisor_id' => $this->rootUser->id,
            'supervisor_pin' => '999999',
        ]);
        $approveResp->assertOk()
            ->assertJsonPath('data.adjustment.status', AdjustmentStatus::Approved->value)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 25);

        // 4. Cashier without inventory.adjust.delete tries Void with Supervisor PIN fallback:
        //    First rejected when enable_supervisor_pin == false
        $voidNoFallback = $this->postJson("http://api.sollu.test/v2/pos/stock-adjustments/{$adjId}/void", [
            'actor_id' => $this->cashier->id,
            'reason' => 'Batal',
            'supervisor_id' => $this->supervisor->id,
            'supervisor_pin' => '222222',
        ]);
        $voidNoFallback->assertForbidden();

        //    Then succeeds once enable_supervisor_pin == true in Cloud
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => true]
        );
        $voidWithFallback = $this->postJson("http://api.sollu.test/v2/pos/stock-adjustments/{$adjId}/void", [
            'actor_id' => $this->cashier->id,
            'reason' => 'Batal dengan PIN SPV',
            'supervisor_id' => $this->supervisor->id,
            'supervisor_pin' => '222222',
        ]);
        $voidWithFallback->assertOk()
            ->assertJsonPath('data.adjustment.status', AdjustmentStatus::Voided->value)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 20);
    }

    public function test_stock_freeze_blocks_adjustment_mutations_and_offline_push_v2_is_idempotent(): void
    {
        // Freeze outlet via POS endpoint
        $freezeResp = $this->postJson('http://api.sollu.test/v2/pos/stock/freeze', [
            'actor_id' => $this->supervisor->id,
        ]);
        $freezeResp->assertOk()
            ->assertJsonPath('data.outlet.is_stock_frozen', true);

        // Mutations blocked while frozen
        $blockedResp = $this->postJson('http://api.sollu.test/v2/pos/stock-adjustments', [
            'actor_id' => $this->cashier->id,
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Lost->value,
                    'qty_change' => -1,
                ],
            ],
        ]);
        $blockedResp->assertForbidden();

        // Unfreeze outlet
        $this->postJson('http://api.sollu.test/v2/pos/stock/unfreeze', [
            'actor_id' => $this->supervisor->id,
        ])->assertOk()->assertJsonPath('data.outlet.is_stock_frozen', false);

        // Offline Push V2 create + idempotent replay
        $adjUuid = (string) Str::uuid();
        $idempotencyKey = (string) Str::uuid();
        $pushPayload = [
            'batch_id' => (string) Str::uuid(),
            'operations' => [
                [
                    'idempotency_key' => $idempotencyKey,
                    'type' => 'stock_adjustment.create',
                    'entity_id' => $adjUuid,
                    'occurred_at' => now()->toIso8601String(),
                    'payload' => [
                        'id' => $adjUuid,
                        'actor_id' => $this->cashier->id,
                        'notes' => 'Offline adjustment',
                        'is_draft' => false,
                        'items' => [
                            [
                                'inventory_item_id' => $this->inventoryItem->id,
                                'reason' => AdjustmentReason::Lost->value,
                                'qty_change' => -2,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $push1 = $this->postJson('http://api.sollu.test/v2/pos/sync/push', $pushPayload);
        $push1->assertOk()
            ->assertJsonPath('data.results.0.status', 'applied')
            ->assertJsonPath('data.results.0.adjustment_status', AdjustmentStatus::Approved->value)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 18);

        $push2 = $this->postJson('http://api.sollu.test/v2/pos/sync/push', $pushPayload);
        $push2->assertOk()
            ->assertJsonPath('data.results.0.status', 'duplicate');

        $this->assertEquals(1, StockAdjustment::where('id', $adjUuid)->count());
    }
}
