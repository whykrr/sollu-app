<?php

namespace Tests\Feature\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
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
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockConversionTemplate;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\StockConversionService;
use App\Services\App\Inventory\StockConversionTemplateService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StockConversionTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $gudang;

    protected Outlet $cabang;

    protected User $owner;

    protected User $staff;

    protected User $supervisor;

    protected InventoryItem $aquaDus;

    protected InventoryItem $aquaPcs;

    protected InventoryItem $unassignedPcs;

    protected StockConversionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_CONVERSIONS->value,
                    FeatureEnum::STOCK_TRANSFERS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
            ]
        );

        $this->business = Business::create([
            'name' => 'Conversion Test Business',
            'owner_name' => 'Owner Conversion',
            'email' => 'owner_conversion@test.com',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_CONVERSIONS->value,
                    FeatureEnum::STOCK_TRANSFERS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
                'inventory_sod' => [
                    'enabled' => false,
                    'allow_owner_bypass' => true,
                ],
                'inventory_conversion' => [
                    'workflow_mode' => StockConversionMode::DIRECT->value,
                    'allow_cross_outlet' => false,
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
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonth(),
            ]);
        }

        $this->gudang = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Gudang Pusat',
            'is_active' => true,
            'is_main_outlet' => true,
        ]);

        $this->cabang = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Toko Cabang B',
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Owner Conversion',
            'email' => 'owner_conversion@test.com',
            'is_root_user' => true,
        ]);

        $this->staff = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Staff Gudang',
            'email' => 'staff_conversion@test.com',
            'is_root_user' => false,
        ]);

        $this->supervisor = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor Gudang',
            'email' => 'supervisor_conversion@test.com',
            'is_root_user' => false,
        ]);

        foreach (PermissionEnum::cases() as $perm) {
            if ($perm === PermissionEnum::INVENTORY_VIEW_COST || str_starts_with($perm->value, 'inventory.conversion.')) {
                Permission::firstOrCreate(['name' => $perm->value, 'guard_name' => 'web']);
            }
        }

        setPermissionsTeamId($this->business->id);

        $this->staff->givePermissionTo([
            PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
            PermissionEnum::INVENTORY_CONVERSION_CREATE->value,
            PermissionEnum::INVENTORY_CONVERSION_UPDATE->value,
            PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
            PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value,
        ]);

        $this->supervisor->givePermissionTo([
            PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
            PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value,
            PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value,
            PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
        ]);

        $uomDus = Uom::whereRaw('LOWER(code) = ?', ['dus'])->first()
            ?? Uom::create(['code' => 'Dus', 'name' => 'Dus', 'category' => 'unit', 'conversion_factor' => 1]);
        $uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first()
            ?? Uom::create(['code' => 'Pcs', 'name' => 'Pcs', 'category' => 'unit', 'conversion_factor' => 1]);

        $this->aquaDus = $this->createTrackedItem('Aqua 600ml (Dus)', 'AQ-DUS', $uomDus, [$this->gudang->id], '899100100001');
        $this->aquaPcs = $this->createTrackedItem('Aqua 600ml (Pcs)', 'AQ-PCS', $uomPcs, [$this->gudang->id, $this->cabang->id], '899100100002');
        $this->unassignedPcs = $this->createTrackedItem('Produk Khusus Gudang', 'GUD-ONLY', $uomPcs, [$this->gudang->id], '899100100099');

        // Initial stock: 10 Dus @ Rp 48.000 in Gudang Pusat
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->gudang->id,
            'inventory_item_id' => $this->aquaDus->id,
            'current_stock' => 10,
            'average_cost' => 48000,
            'last_cost' => 48000,
            'total_value' => 480000,
        ]);

        $this->service = app(StockConversionService::class);
    }

    protected function createTrackedItem(
        string $name,
        string $sku,
        Uom $uom,
        array $enabledOutletIds,
        ?string $barcode = null,
        ?string $productCode = null
    ): InventoryItem {
        $product = Product::create([
            'business_id' => $this->business->id,
            'product_type' => ProductTypeEnum::BASIC,
            'name' => $name,
            'code' => $productCode ?? $sku,
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
            'purchasable' => true,
        ]);

        foreach ($enabledOutletIds as $outletId) {
            DB::table('outlet_product')->insert([
                'outlet_id' => $outletId,
                'product_id' => $product->id,
                'is_enabled' => true,
                'is_available' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'item_type' => 'variant_sku',
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name' => $name,
            'sku' => $sku,
            'barcode' => $barcode,
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
            'is_active' => true,
        ]);

        return InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'name' => $name,
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);
    }

    protected function setBusinessSettings(array $sod = [], array $conversion = []): void
    {
        $settings = $this->business->settings ?? [];
        if ($sod !== []) {
            $settings['inventory_sod'] = array_merge($settings['inventory_sod'] ?? [], $sod);
        }
        if ($conversion !== []) {
            $settings['inventory_conversion'] = array_merge($settings['inventory_conversion'] ?? [], $conversion);
        }
        $this->business->settings = $settings;
        $this->business->save();
        $this->business->refresh();
        $this->staff->refresh();
        $this->supervisor->refresh();
        $this->owner->refresh();
    }

    public function test_opsi_1_flexible_intra_outlet_conserves_cost_and_records_movements(): void
    {
        $conversion = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 2,
                    'target_qty' => 48,
                ],
            ],
        ], $this->staff);

        $this->assertEquals(StockConversionStatus::Completed, $conversion->status);
        $this->assertEquals(StockConversionMode::DIRECT, $conversion->conversion_mode);
        $this->assertFalse($conversion->requires_approval);

        $dusBalance = InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaDus->id)->first();
        $pcsBalance = InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->first();

        $this->assertEquals(8.0, (float) $dusBalance->current_stock);
        $this->assertEquals(48.0, (float) $pcsBalance->current_stock);
        // PSAK 14 Cost Conservation: 2 * 48,000 = 96,000 / 48 = 2,000 per Pcs
        $this->assertEquals(2000.0, (float) $pcsBalance->average_cost);
        $this->assertEquals(96000.0, (float) $pcsBalance->total_value);

        $this->assertTrue(InventoryMovement::where('reference_id', $conversion->id)
            ->where('movement_type', InventoryMovementType::ConversionOut)->exists());
        $this->assertTrue(InventoryMovement::where('reference_id', $conversion->id)
            ->where('movement_type', InventoryMovementType::ConversionIn)->exists());
    }

    public function test_opsi_2_flexible_waiting_receipt_and_partial_receive_preserves_unit_cost(): void
    {
        $this->setBusinessSettings(conversion: ['workflow_mode' => StockConversionMode::WITH_RECEIPT->value]);

        $conversion = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                ],
            ],
        ], $this->staff);

        $this->assertEquals(StockConversionStatus::WaitingReceipt, $conversion->status);
        $this->assertEquals(9.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaDus->id)->value('current_stock'));
        $this->assertNull(InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->first());

        $item = $conversion->items->first();
        $completed = $this->service->receive($conversion, [
            'items' => [
                [
                    'id' => $item->id,
                    'qty_received' => 23,
                    'difference_reason' => '1 botol bocor',
                ],
            ],
        ], $this->staff);

        $this->assertEquals(StockConversionStatus::Completed, $completed->status);
        $item->refresh();
        $this->assertEquals(23.0, (float) $item->qty_received);
        $this->assertEquals(1.0, (float) $item->qty_difference);
        $this->assertEquals('1 botol bocor', $item->difference_reason);

        $pcsBalance = InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->first();
        $this->assertEquals(23.0, (float) $pcsBalance->current_stock);
        // Unit cost remains pure Rp 2,000 (not inflated to 48000/23)
        $this->assertEquals(2000.0, (float) $pcsBalance->average_cost);
    }

    public function test_opsi_2_with_sod_enforces_maker_cannot_approve_or_receive(): void
    {
        $this->setBusinessSettings(
            sod: ['enabled' => true, 'allow_owner_bypass' => true],
            conversion: ['workflow_mode' => StockConversionMode::WITH_RECEIPT->value, 'allow_cross_outlet' => true]
        );

        // Staff submits cross-outlet conversion -> PendingApproval
        $conversion = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->cabang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 2,
                    'target_qty' => 48,
                ],
            ],
        ], $this->staff);

        $this->assertEquals(StockConversionStatus::PendingApproval, $conversion->status);
        $this->assertTrue($conversion->requires_approval);

        // Maker cannot approve own conversion
        try {
            $this->service->approve($conversion, $this->staff);
            $this->fail('Expected SoD exception for self-approval');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Pemisahan tugas aktif', $e->getMessage());
        }

        // Supervisor approves -> source cut immediately -> WaitingReceipt
        $approved = $this->service->approve($conversion, $this->supervisor);
        $this->assertEquals(StockConversionStatus::WaitingReceipt, $approved->status);

        // Maker cannot receive own conversion when SoD enabled
        try {
            $this->service->receive($approved, [
                'items' => [['id' => $approved->items->first()->id, 'qty_received' => 48]],
            ], $this->staff);
            $this->fail('Expected SoD exception for maker receiving');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Pemisahan tugas aktif', $e->getMessage());
        }

        // Supervisor (2-person rule: approver != maker) can receive -> Completed at Cabang B
        $received = $this->service->receive($approved, [
            'items' => [['id' => $approved->items->first()->id, 'qty_received' => 48]],
        ], $this->supervisor);

        $this->assertEquals(StockConversionStatus::Completed, $received->status);
        $this->assertEquals(48.0, (float) InventoryBalance::where('outlet_id', $this->cabang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->value('current_stock'));
    }

    public function test_cross_outlet_blocked_when_setting_disabled_and_strict_target_catalog_enforced(): void
    {
        // Cross-outlet disabled by default
        $this->expectException(\DomainException::class);
        $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->cabang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                ],
            ],
        ], $this->staff);
    }

    public function test_strict_destination_outlet_catalog_rejects_unenabled_target_sku(): void
    {
        $this->setBusinessSettings(conversion: ['allow_cross_outlet' => true]);

        $this->expectException(\DomainException::class);
        $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->cabang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->unassignedPcs->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                ],
            ],
        ], $this->staff);
    }

    public function test_void_completed_conversion_reverses_stock_symmetrically(): void
    {
        $conversion = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                ],
            ],
        ], $this->staff);

        $voided = $this->service->void($conversion, $this->supervisor, 'Salah input jumlah');
        $this->assertEquals(StockConversionStatus::Voided, $voided->status);

        $this->assertEquals(10.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaDus->id)->value('current_stock'));
        $this->assertEquals(0.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->value('current_stock'));
    }

    public function test_template_crud_and_save_as_template_from_conversion(): void
    {
        $tplService = app(StockConversionTemplateService::class);

        $tpl = $tplService->create([
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $this->aquaPcs->id,
            'source_qty' => 1,
            'target_qty' => 24,
            'is_bidirectional' => true,
        ], $this->staff);

        $this->assertDatabaseHas('stock_conversion_templates', [
            'id' => $tpl->id,
            'business_id' => $this->business->id,
            'is_bidirectional' => true,
        ]);

        $tplService->delete($tpl);
        $this->assertEquals(0, StockConversionTemplate::where('business_id', $this->business->id)->count());

        // Save as template inline during conversion creation
        $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'is_draft' => true,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 2,
                    'target_qty' => 48,
                    'save_as_template' => true,
                ],
            ],
        ], $this->staff);

        $this->assertDatabaseHas('stock_conversion_templates', [
            'business_id' => $this->business->id,
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $this->aquaPcs->id,
            'source_qty' => 1,
            'target_qty' => 24,
        ]);
    }

    public function test_async_search_items_matches_name_code_and_barcode_and_respects_limit(): void
    {
        $uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first();
        $customCodeItem = $this->createTrackedItem(
            name: 'Teh Botol Sosro',
            sku: 'TBS-PCS',
            uom: $uomPcs,
            enabledOutletIds: [$this->gudang->id],
            barcode: '899777888001',
            productCode: 'PRD-SOSRO-99'
        );

        // Search by product code (products.code)
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->gudang->id,
                'role' => 'source',
                'query' => 'PRD-SOSRO-99',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $customCodeItem->id);

        // Search by barcode
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->gudang->id,
                'role' => 'source',
                'query' => '899100100001',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->aquaDus->id)
            ->assertJsonPath('data.0.current_stock', 10);

        // Respect limit parameter
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->gudang->id,
                'role' => 'source',
                'limit' => 2,
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_async_search_templates_matches_search_and_filters_by_outlet_catalog(): void
    {
        $tplService = app(StockConversionTemplateService::class);

        // Valid for both Gudang -> Cabang (aquaPcs enabled in cabang)
        $crossTemplate = $tplService->create([
            'name' => 'Pecah Aqua Paket',
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $this->aquaPcs->id,
            'source_qty' => 1,
            'target_qty' => 24,
            'is_bidirectional' => false,
        ], $this->owner);

        // Only valid inside Gudang (unassignedPcs NOT enabled in cabang)
        $gudangOnlyTemplate = $tplService->create([
            'name' => 'Pecah Khusus Gudang',
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $this->unassignedPcs->id,
            'source_qty' => 1,
            'target_qty' => 12,
            'is_bidirectional' => false,
        ], $this->owner);

        // Intra-outlet in Gudang returns both
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.templates.index', [
                'is_active' => 1,
                'from_outlet_id' => $this->gudang->id,
                'to_outlet_id' => $this->gudang->id,
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // Cross-outlet Gudang -> Cabang excludes unassignedPcs template
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.templates.index', [
                'is_active' => 1,
                'from_outlet_id' => $this->gudang->id,
                'to_outlet_id' => $this->cabang->id,
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $crossTemplate->id)
            ->assertJsonPath('data.0.source_current_stock', 10);

        // Search by target barcode returns matching template
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.templates.index', [
                'query' => '899100100099',
                'from_outlet_id' => $this->gudang->id,
                'to_outlet_id' => $this->gudang->id,
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $gudangOnlyTemplate->id);
    }

    public function test_hpp_dual_gate_visibility_and_api_redaction_and_pdf_export(): void
    {
        $conversion = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                ],
            ],
        ], $this->staff);

        // 1. Default show_hpp = true: Owner sees HPP
        $ownerItemRes = $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->gudang->id,
                'role' => 'source',
                'query' => 'AQ-DUS',
            ]))
            ->assertOk();
        $this->assertArrayHasKey('average_cost', $ownerItemRes->json('data.0'));

        $ownerShowRes = $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.show', $conversion->id))
            ->assertOk()
            ->assertJsonPath('can_view_hpp', true);
        $this->assertArrayHasKey('total_source_cost', $ownerShowRes->json('data.items.0'));
        $this->assertArrayHasKey('target_unit_cost', $ownerShowRes->json('data.items.0'));

        // 2. Default show_hpp = true: Staff WITHOUT inventory.view_cost -> HPP redacted
        $staffItemRes = $this->actingAs($this->staff)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->gudang->id,
                'role' => 'source',
                'query' => 'AQ-DUS',
            ]))
            ->assertOk();
        $this->assertArrayNotHasKey('average_cost', $staffItemRes->json('data.0'));

        $staffShowRes = $this->actingAs($this->staff)
            ->getJson(route('inventory.conversions.show', $conversion->id))
            ->assertOk()
            ->assertJsonPath('can_view_hpp', false);
        $this->assertArrayNotHasKey('total_source_cost', $staffShowRes->json('data.items.0'));
        $this->assertArrayNotHasKey('target_unit_cost', $staffShowRes->json('data.items.0'));
        $this->assertArrayNotHasKey('source_unit_cost', $staffShowRes->json('data.items.0'));
        $this->assertArrayNotHasKey('current_source_cost', $staffShowRes->json('data.items.0'));

        // 3. Grant inventory.view_cost to staff -> Staff now sees HPP
        setPermissionsTeamId($this->business->id);
        $this->staff->givePermissionTo(PermissionEnum::INVENTORY_VIEW_COST->value);
        $this->staff->unsetRelation('permissions')->unsetRelation('roles');
        $this->staff->clearCachedPermissions($this->business->id);

        $staffAllowedShow = $this->actingAs($this->staff)
            ->getJson(route('inventory.conversions.show', $conversion->id))
            ->assertOk()
            ->assertJsonPath('can_view_hpp', true);
        $this->assertArrayHasKey('total_source_cost', $staffAllowedShow->json('data.items.0'));

        // 4. Disable show_hpp globally -> Owner (and Staff) BOTH lose HPP visibility (AND gate)
        $this->setBusinessSettings(conversion: ['show_hpp' => false]);

        $ownerHiddenRes = $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.show', $conversion->id))
            ->assertOk()
            ->assertJsonPath('can_view_hpp', false);
        $this->assertArrayNotHasKey('total_source_cost', $ownerHiddenRes->json('data.items.0'));

        // 5. Verify PDF download endpoint & Blade conditional rendering
        $this->actingAs($this->owner)
            ->get(route('inventory.conversions.export.pdf', $conversion->id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $conversion->load(['fromOutlet', 'toOutlet', 'creator', 'approver', 'receiver', 'items.sourceInventoryItem.uom', 'items.targetInventoryItem.uom']);
        $pdfVisibleHtml = view('pdf.inventory.conversion-detail', [
            'data' => $conversion,
            'business' => $this->business,
            'outlet' => $this->gudang,
            'canViewHpp' => true,
        ])->render();
        $this->assertStringContainsString('Total HPP', $pdfVisibleHtml);
        $this->assertStringContainsString('Barang Sumber', $pdfVisibleHtml);

        $pdfHiddenHtml = view('pdf.inventory.conversion-detail', [
            'data' => $conversion,
            'business' => $this->business,
            'outlet' => $this->gudang,
            'canViewHpp' => false,
        ])->render();
        $this->assertStringNotContainsString('Total HPP', $pdfHiddenHtml);
        $this->assertStringNotContainsString('HPP / Unit', $pdfHiddenHtml);
    }

    public function test_update_conversion_settings_persists_show_hpp_toggle(): void
    {
        $this->actingAs($this->owner)
            ->put(route('settings.inventory.conversion.update'), [
                'workflow_mode' => StockConversionMode::WITH_RECEIPT->value,
                'allow_cross_outlet' => true,
                'show_hpp' => false,
            ])
            ->assertRedirect();

        $this->business->refresh();
        $settings = $this->business->getInventoryConversionSettings();

        $this->assertSame(StockConversionMode::WITH_RECEIPT->value, $settings['workflow_mode']);
        $this->assertTrue($settings['allow_cross_outlet']);
        $this->assertFalse($settings['show_hpp']);
        $this->assertFalse($this->business->canUserViewConversionHpp($this->owner));
    }
}
