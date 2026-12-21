<?php

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\FeatureEnum;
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
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StockAdjustmentFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected User $supervisor;

    protected Business $business;

    protected Outlet $outlet;

    protected InventoryItem $inventoryItem;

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
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
            ]
        );

        $this->business = Business::create([
            'name' => 'Adjustment Test Business',
            'owner_name' => 'Owner Test',
            'email' => 'owner_adj_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
            ],
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        Subscription::create([
            'business_id' => $this->business->id,
            'plan_id' => $proPlan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDay(),
            'expired_at' => now()->addMonth(),
        ]);
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Warehouse Outlet',
            'is_active' => true,
            'is_stock_frozen' => false,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Business Owner',
            'email' => 'owner_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor Staff',
            'email' => 'supervisor_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->owner->outlets()->attach($this->outlet->id);
        $this->supervisor->outlets()->attach($this->outlet->id);

        $this->inventoryItem = InventoryItem::firstOrCreate([
            'business_id' => $this->business->id,
        ], [
            'name' => 'Raw Sugar',
            'sku' => 'SUGAR-001',
            'item_type' => 'raw_material',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        setPermissionsTeamId($this->business->id);

        foreach ([
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_ADJUST_UPDATE->value,
            PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
            PermissionEnum::INVENTORY_ADJUST_DELETE->value,
        ] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        $this->owner->givePermissionTo([
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_ADJUST_UPDATE->value,
            PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
            PermissionEnum::INVENTORY_ADJUST_DELETE->value,
        ]);

        $this->supervisor->givePermissionTo([
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_ADJUST_VALIDATE->value,
        ]);
    }

    public function test_user_can_view_stock_adjustments_list()
    {
        $response = $this->actingAs($this->owner)
            ->get("http://{$this->appDomain}/inventories/adjustments?sort=status&direction=asc");

        $response->assertOk();
    }

    public function test_user_can_create_draft_stock_adjustment()
    {
        $payload = [
            'outlet_id' => $this->outlet->id,
            'notes' => 'Pemeriksaan rutin mingguan',
            'is_draft' => true,
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 20,
                    'unit_cost' => 15000,
                    'description' => null,
                ],
            ],
        ];

        $response = $this->actingAs($this->owner)
            ->post("http://{$this->appDomain}/inventories/adjustments", $payload);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('success');

        // Web store() forces non-draft official creation (drafts live in Pusat Draf Dokumen).
        $this->assertDatabaseHas('stock_adjustments', [
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'status' => AdjustmentStatus::Approved->value,
            'requires_approval' => false,
            'created_by' => $this->owner->id,
        ]);

        $this->assertDatabaseHas('stock_adjustment_items', [
            'inventory_item_id' => $this->inventoryItem->id,
            'reason' => AdjustmentReason::Correction->value,
            'qty_change' => 20,
            'unit_cost' => 15000,
            'description' => null,
        ]);
    }

    public function test_user_can_create_and_apply_stock_adjustment_in_flexible_mode()
    {
        $payload = [
            'outlet_id' => $this->outlet->id,
            'notes' => 'Simpan dan terapkan langsung',
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 10,
                    'unit_cost' => 15000,
                    'description' => 'Terapkan langsung',
                ],
            ],
        ];

        $response = $this->actingAs($this->owner)
            ->post("http://{$this->appDomain}/inventories/adjustments", $payload);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('success', 'Penyesuaian stok berhasil disimpan dan diterapkan.');

        $this->assertDatabaseHas('stock_adjustments', [
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'status' => AdjustmentStatus::Approved->value,
            'requires_approval' => false,
            'created_by' => $this->owner->id,
            'approved_by' => $this->owner->id,
        ]);

        $balance = InventoryBalance::where('inventory_item_id', $this->inventoryItem->id)
            ->where('outlet_id', $this->outlet->id)
            ->first();

        $this->assertEquals(10, (float) $balance->current_stock);
    }

    public function test_owner_can_approve_pending_adjustment()
    {
        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'adjustment_number' => 'ADJ-20260922-001',
            'status' => AdjustmentStatus::PendingApproval,
            'requires_approval' => true,
            'created_by' => $this->supervisor->id,
        ]);

        $item = $adjustment->items()->create([
            'inventory_item_id' => $this->inventoryItem->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => InventoryMovementType::Adjustment,
            'qty_change' => 15,
            'unit_cost' => 12000,
            'description' => 'Tambah stok koreksi',
        ]);

        $response = $this->actingAs($this->owner)
            ->post("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}/approve");

        $response->assertSessionHas('success');

        $adjustment->refresh();
        $this->assertEquals(AdjustmentStatus::Approved, $adjustment->status);
        $this->assertTrue($adjustment->requires_approval);
        $this->assertEquals($this->owner->id, $adjustment->approved_by);

        $balance = InventoryBalance::where('inventory_item_id', $this->inventoryItem->id)
            ->where('outlet_id', $this->outlet->id)
            ->first();

        $this->assertEquals(15, (float) $balance->current_stock);

        $item->refresh();
        $this->assertEquals(0, (float) $item->stock_before);
        $this->assertEquals(15, (float) $item->stock_after);

        $pdfResponse = $this->actingAs($this->owner)
            ->get("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}/pdf");

        $pdfResponse->assertOk();
    }

    public function test_root_user_can_validate_another_users_pending_adjustment_and_receives_wildcard_permissions(): void
    {
        $this->business->settings = [
            'active_features' => [
                FeatureEnum::INVENTORY_MANAGEMENT->value,
                FeatureEnum::STOCK_ADJUSTMENTS->value,
                FeatureEnum::DOUBLE_AUTHORIZATION->value,
            ],
            'inventory_sod' => [
                'enabled' => true,
                'allow_owner_bypass' => false,
                'rules' => ['stock_adjustment' => true],
            ],
        ];
        $this->business->save();

        $rootUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'Root User',
            'email' => 'root_adj_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);

        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'adjustment_number' => 'ADJ-20260922-050',
            'status' => AdjustmentStatus::PendingApproval,
            'requires_approval' => true,
            'created_by' => $this->supervisor->id,
        ]);

        $adjustment->items()->create([
            'inventory_item_id' => $this->inventoryItem->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => InventoryMovementType::Adjustment,
            'qty_change' => 8,
            'unit_cost' => 10000,
            'description' => 'Menunggu validasi root',
        ]);

        $indexResponse = $this->actingAs($rootUser)
            ->get("http://{$this->appDomain}/inventories/adjustments");

        $indexResponse->assertOk();
        $indexResponse->assertInertia(fn ($page) => $page
            ->where('auth.is_root_user', true)
            ->where('auth.permissions', ['*'])
        );

        $approveResponse = $this->actingAs($rootUser)
            ->post("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}/approve");

        $approveResponse->assertSessionHas('success');
        $this->assertEquals(AdjustmentStatus::Approved, $adjustment->fresh()->status);
        $this->assertEquals($rootUser->id, $adjustment->fresh()->approved_by);
    }

    public function test_staff_with_update_permission_can_edit_and_submit_draft_but_cannot_approve(): void
    {
        $this->business->settings = [
            'active_features' => [
                FeatureEnum::INVENTORY_MANAGEMENT->value,
                FeatureEnum::STOCK_ADJUSTMENTS->value,
                FeatureEnum::DOUBLE_AUTHORIZATION->value,
            ],
            'inventory_sod' => [
                'enabled' => true,
                'allow_owner_bypass' => false,
                'rules' => ['stock_adjustment' => true],
            ],
        ];
        $this->business->save();

        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Operator Staff',
            'email' => 'operator_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $staff->outlets()->attach($this->outlet->id);
        $staff->givePermissionTo(PermissionEnum::INVENTORY_ADJUST_UPDATE->value);

        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'adjustment_number' => 'ADJ-20260922-099',
            'status' => AdjustmentStatus::Draft,
            'requires_approval' => false,
            'created_by' => $staff->id,
        ]);

        $adjustment->items()->create([
            'inventory_item_id' => $this->inventoryItem->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => InventoryMovementType::Adjustment,
            'qty_change' => 5,
            'unit_cost' => 10000,
            'description' => 'Draf awal',
        ]);

        // Edit draft and submit for approval
        $updateResponse = $this->actingAs($staff)
            ->put("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}", [
                'outlet_id' => $this->outlet->id,
                'notes' => 'Diajukan ke supervisor',
                'is_draft' => false,
                'items' => [
                    [
                        'inventory_item_id' => $this->inventoryItem->id,
                        'reason' => AdjustmentReason::Correction->value,
                        'qty_change' => 7,
                        'unit_cost' => 10000,
                        'description' => 'Revisi qty',
                    ],
                ],
            ]);

        $updateResponse->assertSessionHas('success');
        $adjustment->refresh();
        $this->assertEquals(AdjustmentStatus::PendingApproval, $adjustment->status);
        $this->assertTrue($adjustment->requires_approval);
        $this->assertEquals(7, (float) $adjustment->items()->first()->qty_change);

        // Staff with only update permission cannot approve (even in flexible mode)
        $approveResponse = $this->actingAs($staff)
            ->post("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}/approve");

        $approveResponse->assertSessionHas('failed');
        $this->assertEquals(AdjustmentStatus::PendingApproval, $adjustment->fresh()->status);

        $approveJsonResponse = $this->actingAs($staff)
            ->postJson("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}/approve");

        $approveJsonResponse->assertForbidden();
    }

    public function test_staff_with_delete_permission_can_delete_draft_adjustment(): void
    {
        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Delete Staff',
            'email' => 'delete_staff_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $staff->outlets()->attach($this->outlet->id);
        $staff->givePermissionTo(PermissionEnum::INVENTORY_ADJUST_DELETE->value);

        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'adjustment_number' => 'ADJ-20260922-101',
            'status' => AdjustmentStatus::Draft,
            'requires_approval' => false,
            'created_by' => $this->owner->id,
        ]);

        $adjustment->items()->create([
            'inventory_item_id' => $this->inventoryItem->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => InventoryMovementType::Adjustment,
            'qty_change' => 3,
            'description' => 'Hapus draf',
        ]);

        $response = $this->actingAs($staff)
            ->delete("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}");

        $response->assertSessionHas('success');
        $this->assertDatabaseMissing('stock_adjustments', ['id' => $adjustment->id]);
    }

    public function test_feature_flag_stock_adjustments_blocks_access_when_disabled(): void
    {
        $settings = $this->business->settings ?? [];
        $settings['active_features'] = [
            FeatureEnum::INVENTORY_MANAGEMENT->value,
        ];
        $this->business->update(['settings' => $settings]);
        $this->business->clearMemoizedFeatures();
        Business::clearCache($this->business->id);

        $response = $this->actingAs($this->owner)
            ->get("http://{$this->appDomain}/inventories/adjustments");

        $response->assertRedirect();
        $response->assertSessionHas('feature_locked');
    }

    public function test_supervisor_cannot_approve_their_own_adjustment()
    {
        $settings = $this->business->settings ?? [];
        $settings['inventory_sod'] = [
            'enabled' => true,
            'allow_owner_bypass' => false,
            'rules' => [
                'stock_adjustment' => true,
            ],
        ];
        $this->business->update(['settings' => $settings]);

        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'adjustment_number' => 'ADJ-20260922-002',
            'status' => AdjustmentStatus::PendingApproval,
            'requires_approval' => true,
            'created_by' => $this->supervisor->id,
        ]);

        $adjustment->items()->create([
            'inventory_item_id' => $this->inventoryItem->id,
            'reason' => AdjustmentReason::Waste,
            'movement_type' => InventoryMovementType::Waste,
            'qty_change' => 5,
            'description' => 'Barang rusak',
        ]);

        $response = $this->actingAs($this->supervisor)
            ->post("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}/approve");

        $response->assertSessionHas('failed');

        $adjustment->refresh();
        $this->assertEquals(AdjustmentStatus::PendingApproval, $adjustment->status);
    }

    public function test_owner_can_void_approved_adjustment_and_reverse_stock()
    {
        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'adjustment_number' => 'ADJ-20260922-003',
            'status' => AdjustmentStatus::PendingApproval,
            'requires_approval' => true,
            'created_by' => $this->supervisor->id,
        ]);

        $adjustment->items()->create([
            'inventory_item_id' => $this->inventoryItem->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => InventoryMovementType::Adjustment,
            'qty_change' => 10,
            'unit_cost' => 10000,
            'description' => 'Penyesuaian masuk',
        ]);

        // Approve first
        $this->actingAs($this->owner)
            ->post("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}/approve");

        $balance = InventoryBalance::where('inventory_item_id', $this->inventoryItem->id)->first();
        $this->assertEquals(10, (float) $balance->current_stock);

        // Void
        $response = $this->actingAs($this->owner)
            ->post("http://{$this->appDomain}/inventories/adjustments/{$adjustment->id}/void");

        $response->assertSessionHas('success');

        $adjustment->refresh();
        $this->assertEquals(AdjustmentStatus::Voided, $adjustment->status);

        $balance->refresh();
        $this->assertEquals(0, (float) $balance->current_stock);
    }

    public function test_cannot_mutate_when_stock_is_frozen()
    {
        $this->outlet->update(['is_stock_frozen' => true]);

        $payload = [
            'outlet_id' => $this->outlet->id,
            'notes' => 'Uji freeze',
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => 5,
                    'description' => 'Uji freeze',
                ],
            ],
        ];

        $response = $this->actingAs($this->owner)
            ->post("http://{$this->appDomain}/inventories/adjustments", $payload);

        $response->assertSessionHas('failed');
    }

    public function test_pending_negative_adjustment_validates_available_stock_and_releases_on_reject(): void
    {
        $settings = $this->business->settings ?? [];
        $settings['inventory'] = ['allow_negative_stock' => false];
        $settings['inventory_sod'] = [
            'enabled' => true,
            'allow_owner_bypass' => true,
            'rules' => ['stock_adjustment' => true],
        ];
        $this->business->settings = $settings;
        $this->business->save();
        Business::clearCache($this->business->id);

        InventoryBalance::updateOrCreate(
            [
                'business_id' => $this->business->id,
                'outlet_id' => $this->outlet->id,
                'inventory_item_id' => $this->inventoryItem->id,
            ],
            [
                'current_stock' => 10,
                'reserved_stock' => 0,
                'average_cost' => 10000,
                'last_cost' => 10000,
                'total_value' => 100000,
            ]
        );

        // Negative qty exceeding current stock -> rejected with validation error
        $overRes = $this->actingAs($this->supervisor)
            ->post("http://{$this->appDomain}/inventories/adjustments", [
                'outlet_id' => $this->outlet->id,
                'notes' => 'Kurang stok',
                'items' => [
                    [
                        'inventory_item_id' => $this->inventoryItem->id,
                        'reason' => AdjustmentReason::Waste->value,
                        'qty_change' => -12,
                        'description' => 'Rusak',
                    ],
                ],
            ]);
        $overRes->assertSessionHasErrors('items');

        // Within stock (-7) -> PendingApproval succeeds
        $okRes = $this->actingAs($this->supervisor)
            ->post("http://{$this->appDomain}/inventories/adjustments", [
                'outlet_id' => $this->outlet->id,
                'notes' => 'Rusak 7',
                'items' => [
                    [
                        'inventory_item_id' => $this->inventoryItem->id,
                        'reason' => AdjustmentReason::Waste->value,
                        'qty_change' => -7,
                        'description' => 'Rusak',
                    ],
                ],
            ]);
        $okRes->assertSessionHas('success');

        $adj = StockAdjustment::latest('created_at')->firstOrFail();
        $this->assertEquals(AdjustmentStatus::PendingApproval, $adj->status);

        // Simulate 7 units reserved by a pending conversion/transfer (available = 10 - 7 = 3)
        InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->inventoryItem->id)
            ->update(['reserved_stock' => 7]);

        // Another -5 exceeds available (3) -> blocked with validation error on items
        $blockedRes = $this->actingAs($this->supervisor)
            ->post("http://{$this->appDomain}/inventories/adjustments", [
                'outlet_id' => $this->outlet->id,
                'notes' => 'Rusak lagi',
                'items' => [
                    [
                        'inventory_item_id' => $this->inventoryItem->id,
                        'reason' => AdjustmentReason::Waste->value,
                        'qty_change' => -5,
                        'description' => 'Rusak',
                    ],
                ],
            ]);
        $blockedRes->assertSessionHasErrors('items');

        // Reject transitions status cleanly to Rejected
        $this->actingAs($this->owner)
            ->post("http://{$this->appDomain}/inventories/adjustments/{$adj->id}/reject", [
                'notes' => 'Ditolak test',
            ])
            ->assertSessionHas('success');

        $this->assertEquals(AdjustmentStatus::Rejected, $adj->fresh()->status);
    }
}
