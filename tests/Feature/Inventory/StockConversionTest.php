<?php

namespace Tests\Feature\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionLineRole;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Enums\StockConversionType;
use App\Enums\StockInitiationType;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockConversionTemplate;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductPrice;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockConversionService;
use App\Services\App\Inventory\StockConversionTemplateService;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

        $this->staff->outlets()->sync([$this->gudang->id, $this->cabang->id]);
        $this->supervisor->outlets()->sync([$this->gudang->id, $this->cabang->id]);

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

    public function test_search_items_returns_exact_sku_barcode_code_and_uom_without_null_clobbering(): void
    {
        $uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first();

        // Create item with null inventory_items.uom_id so fallback to product_items.uom_id is tested
        $product = Product::create([
            'business_id' => $this->business->id,
            'product_type' => ProductTypeEnum::BASIC,
            'name' => 'Gula Pasir Curah',
            'code' => 'PRD-GULA',
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
            'purchasable' => true,
        ]);
        DB::table('outlet_product')->insert([
            'outlet_id' => $this->gudang->id,
            'product_id' => $product->id,
            'is_enabled' => true,
            'is_available' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'item_type' => 'variant_sku',
            'product_id' => $product->id,
            'uom_id' => $uomPcs->id,
            'name' => 'Gula Pasir Curah',
            'sku' => 'GULA-1KG',
            'barcode' => '899000111222',
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
            'is_active' => true,
        ]);
        InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'name' => 'Gula Pasir Curah',
            'uom_id' => null,
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->gudang->id,
                'role' => 'source',
                'query' => 'GULA-1KG',
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.sku', 'GULA-1KG')
            ->assertJsonPath('data.0.code', 'GULA-1KG')
            ->assertJsonPath('data.0.barcode', '899000111222')
            ->assertJsonPath('data.0.uom', $uomPcs->code);
    }

    public function test_endpoints_execute_bounded_constant_queries_without_duplicates_or_n_plus_one(): void
    {
        $uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first();
        $tplService = app(StockConversionTemplateService::class);

        $targets = [];
        for ($i = 1; $i <= 6; $i++) {
            $item = $this->createTrackedItem(
                name: "Item Uji {$i}",
                sku: "UJI-{$i}",
                uom: $uomPcs,
                enabledOutletIds: [$this->gudang->id],
                barcode: "899555000{$i}"
            );
            // Force null uom_id on even items to verify zero hidden UOM N+1
            if ($i % 2 === 0) {
                $item->update(['uom_id' => null]);
            }
            $targets[] = $item;

            $tplService->create([
                'name' => "Template Uji {$i}",
                'source_inventory_item_id' => $this->aquaDus->id,
                'target_inventory_item_id' => $item->id,
                'source_qty' => 1,
                'target_qty' => 10 + $i,
                'is_bidirectional' => true,
            ], $this->owner);
        }

        // Single-row conversion vs 5-row conversion
        $singleConv = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $targets[0]->id,
                    'source_qty' => 1,
                    'target_qty' => 10,
                ],
            ],
        ], $this->staff);

        $multiRows = array_map(fn ($target) => [
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $target->id,
            'source_qty' => 1,
            'target_qty' => 12,
        ], array_slice($targets, 0, 5));

        $multiConv = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'is_draft' => false,
            'items' => $multiRows,
        ], $this->staff);

        // Warm user/business/summary caches once
        $this->actingAs($this->owner)->get(route('inventory.conversions.index'))->assertOk();

        // 1. index(): zero duplicate users/outlets/businesses queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner)->get(route('inventory.conversions.index'))->assertOk();
        $indexQueries = collect(DB::getQueryLog())->pluck('query')->all();
        DB::disableQueryLog();

        $conversionIndexQueries = array_values(array_filter(
            $indexQueries,
            fn (string $sql) => str_contains($sql, 'stock_conversions')
        ));
        $this->assertCount(2, $conversionIndexQueries); // Paginator count + single joined select
        $userQueries = array_filter($indexQueries, fn (string $sql) => preg_match('/from ["`]?users["`]?/i', $sql) === 1);
        $this->assertCount(0, $userQueries);

        // 2. searchItems(): 1 single query against inventory_items + inventory_balances
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->gudang->id,
                'role' => 'source',
                'limit' => 15,
            ]))
            ->assertOk();
        $searchQueries = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql) => str_contains($sql, 'inventory_items'))
            ->values();
        DB::disableQueryLog();
        $this->assertCount(1, $searchQueries);

        // 3. templates.index(): O(1) constant query count for limit=2 vs limit=6
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.templates.index', [
                'is_active' => 1,
                'from_outlet_id' => $this->gudang->id,
                'to_outlet_id' => $this->gudang->id,
                'limit' => 2,
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $tplCount2 = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.templates.index', [
                'is_active' => 1,
                'from_outlet_id' => $this->gudang->id,
                'to_outlet_id' => $this->gudang->id,
                'limit' => 6,
            ]))
            ->assertOk()
            ->assertJsonCount(6, 'data');
        $tplCount6 = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($tplCount2, $tplCount6);

        // 4. show(): O(1) constant query count for 1-row vs 5-row conversion
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.show', $singleConv->id))
            ->assertOk();
        $showCount1 = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.show', $multiConv->id))
            ->assertOk();
        $showCount5 = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($showCount1, $showCount5);
    }

    public function test_multi_row_conversion_with_preloaded_balances_conserves_cost_and_handles_void(): void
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
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 3,
                    'target_qty' => 72,
                ],
            ],
        ], $this->staff);

        $this->assertEquals(StockConversionStatus::Completed, $conversion->status);

        $dusBalance = InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaDus->id)->first();
        $pcsBalance = InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->first();

        $this->assertEquals(5.0, (float) $dusBalance->current_stock);
        $this->assertEquals(120.0, (float) $pcsBalance->current_stock);
        $this->assertEquals(2000.0, (float) $pcsBalance->average_cost);
        $this->assertEquals(240000.0, (float) $pcsBalance->total_value);

        // Void reverses both rows accurately via preloaded cumulative validation
        $voided = $this->service->void($conversion, $this->supervisor, 'Batal massal');
        $this->assertEquals(StockConversionStatus::Voided, $voided->status);

        $dusBalance->refresh();
        $pcsBalance->refresh();
        $this->assertEquals(10.0, (float) $dusBalance->current_stock);
        $this->assertEquals(0.0, (float) $pcsBalance->current_stock);
    }

    public function test_show_draft_includes_template_item_ids_and_one_outlet_user_cross_outlet_forces_with_receipt_and_guards(): void
    {
        $tplService = app(StockConversionTemplateService::class);
        $template = $tplService->create([
            'name' => 'Template Aqua',
            'source_inventory_item_id' => $this->aquaDus->id,
            'target_inventory_item_id' => $this->aquaPcs->id,
            'source_qty' => 1,
            'target_qty' => 24,
            'is_bidirectional' => true,
        ], $this->owner);

        $draft = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'is_draft' => true,
            'notes' => 'Draf edit test',
            'items' => [
                [
                    'template_id' => $template->id,
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                ],
            ],
        ], $this->owner);

        $this->actingAs($this->owner)
            ->getJson(route('inventory.conversions.show', $draft->id))
            ->assertOk()
            ->assertJsonPath('data.id', $draft->id)
            ->assertJsonPath('data.items.0.template.source_inventory_item_id', $this->aquaDus->id)
            ->assertJsonPath('data.items.0.template.target_inventory_item_id', $this->aquaPcs->id);

        // Enable cross-outlet (with global workflow_mode = direct) and restrict staff strictly to Gudang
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

        $this->staff->outlets()->sync([$this->gudang->id]);

        // 1. Web index exposes businessOutlets & searchItems allows target outlet catalog lookup
        $this->actingAs($this->staff)
            ->get(route('inventory.conversions.index'))
            ->assertOk();

        $this->actingAs($this->staff)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->cabang->id,
                'role' => 'target',
                'query' => 'AQ-PCS',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Search source at unassigned outlet must be forbidden
        $this->actingAs($this->staff)
            ->getJson(route('inventory.conversions.search-items', [
                'outlet_id' => $this->cabang->id,
                'role' => 'source',
            ]))
            ->assertForbidden();

        // 2. 1-outlet staff creates cross-outlet conversion -> automatically forced to WITH_RECEIPT (WaitingReceipt)
        $conversion = $this->service->create([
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

        $this->assertEquals(StockConversionMode::WITH_RECEIPT, $conversion->conversion_mode);
        $this->assertEquals(StockConversionStatus::WaitingReceipt, $conversion->status);
        $this->assertEquals(9.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaDus->id)->value('current_stock'));
        $this->assertNull(InventoryBalance::where('outlet_id', $this->cabang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->first());

        // 3. 1-outlet Gudang staff CANNOT receive at Cabang
        $line = $conversion->items->first();
        try {
            $this->service->receive($conversion, [
                'items' => [['id' => $line->id, 'qty_received' => 24]],
            ], $this->staff);
            $this->fail('Expected AuthorizationException when origin-only staff tries to receive at Cabang');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('outlet tujuan', $e->getMessage());
        }

        // 4. Cabang staff receives -> Completed
        $cabangReceiver = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Staff Cabang',
            'is_root_user' => false,
        ]);
        $cabangReceiver->outlets()->sync([$this->cabang->id]);
        setPermissionsTeamId($this->business->id);
        $cabangReceiver->givePermissionTo([
            PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
            PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value,
            PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
        ]);

        $completed = $this->service->receive($conversion, [
            'items' => [['id' => $line->id, 'qty_received' => 24]],
        ], $cabangReceiver);
        $this->assertEquals(StockConversionStatus::Completed, $completed->status);
        $this->assertEquals(24.0, (float) InventoryBalance::where('outlet_id', $this->cabang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->value('current_stock'));

        // 5. Neither 1-outlet Gudang staff nor 1-outlet Cabang staff can void Completed cross-outlet alone
        try {
            $this->service->void($completed, $this->staff, 'Coba void sepihak');
            $this->fail('Expected AuthorizationException when 1-outlet staff voids Completed cross-outlet');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('outlet asal dan outlet tujuan', $e->getMessage());
        }

        // 6. Third outlet user not involved cannot view conversion
        $thirdOutlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang C',
            'is_active' => true,
        ]);
        $thirdUser = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Staff Cabang C',
            'is_root_user' => false,
        ]);
        $thirdUser->outlets()->sync([$thirdOutlet->id]);
        $thirdUser->givePermissionTo([PermissionEnum::INVENTORY_CONVERSION_VIEW->value]);

        $this->actingAs($thirdUser)
            ->getJson(route('inventory.conversions.show', $completed->id))
            ->assertForbidden();

        // 7. Root Owner CAN void Completed cross-outlet
        $voided = $this->service->void($completed, $this->owner, 'Void resmi oleh owner');
        $this->assertEquals(StockConversionStatus::Voided, $voided->status);
    }

    public function test_many_to_one_direct_and_void_reversal_with_cost_conservation(): void
    {
        $uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first();
        $beras = $this->createTrackedItem('Beras 1Kg', 'BRS-1', $uomPcs, [$this->gudang->id]);
        $gula = $this->createTrackedItem('Gula 1Kg', 'GUL-1', $uomPcs, [$this->gudang->id]);
        $paket = $this->createTrackedItem('Paket Sembako', 'PKT-1', $uomPcs, [$this->gudang->id]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->gudang->id,
            'inventory_item_id' => $beras->id,
            'current_stock' => 50,
            'average_cost' => 10000,
            'last_cost' => 10000,
            'total_value' => 500000,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->gudang->id,
            'inventory_item_id' => $gula->id,
            'current_stock' => 30,
            'average_cost' => 15000,
            'last_cost' => 15000,
            'total_value' => 450000,
        ]);

        $conversion = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'conversion_type' => StockConversionType::MANY_TO_ONE->value,
            'is_draft' => false,
            'save_as_template' => true,
            'template_name' => 'Paket Sembako Hemat',
            'sources' => [
                ['inventory_item_id' => $beras->id, 'qty' => 2], // 20.000
                ['inventory_item_id' => $gula->id, 'qty' => 1],  // 15.000
            ],
            'targets' => [
                ['inventory_item_id' => $paket->id, 'qty' => 1],
            ],
        ], $this->staff);

        $this->assertEquals(StockConversionType::MANY_TO_ONE, $conversion->conversion_type);
        $this->assertEquals(StockConversionStatus::Completed, $conversion->status);
        $this->assertNotNull($conversion->template_id);

        $targetLine = $conversion->lines->where('role', StockConversionLineRole::TARGET)->first();
        $this->assertEquals(35000.0, (float) $targetLine->unit_cost);
        $this->assertEquals(35000.0, (float) $targetLine->total_cost);

        $this->assertEquals(48.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)->where('inventory_item_id', $beras->id)->value('current_stock'));
        $this->assertEquals(29.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)->where('inventory_item_id', $gula->id)->value('current_stock'));
        $this->assertEquals(1.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)->where('inventory_item_id', $paket->id)->value('current_stock'));

        // Void reversal restores source stocks and removes target stock
        $voided = $this->service->void($conversion, $this->owner, 'Batal rakit');
        $this->assertEquals(StockConversionStatus::Voided, $voided->status);
        $this->assertEquals(50.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)->where('inventory_item_id', $beras->id)->value('current_stock'));
        $this->assertEquals(30.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)->where('inventory_item_id', $gula->id)->value('current_stock'));
        $this->assertEquals(0.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)->where('inventory_item_id', $paket->id)->value('current_stock'));
    }

    public function test_one_to_many_conversion_factor_allocation_yield_and_soft_warning(): void
    {
        $uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first();
        $sakBeras = $this->createTrackedItem('Beras Sak 25Kg', 'BRS-25', $uomPcs, [$this->gudang->id]);
        $beras1Kg = $this->createTrackedItem('Beras 1Kg', 'BRS-1K', $uomPcs, [$this->gudang->id]);
        $beras500g = $this->createTrackedItem('Beras 0.5Kg', 'BRS-500', $uomPcs, [$this->gudang->id]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->gudang->id,
            'inventory_item_id' => $sakBeras->id,
            'current_stock' => 5,
            'average_cost' => 250000,
            'last_cost' => 250000,
            'total_value' => 1250000,
        ]);

        // Exact 100% split: 10/25 (0.40) + 30/50 (0.60) = 1.00 sak
        $exact = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'conversion_type' => StockConversionType::ONE_TO_MANY->value,
            'allocation_method' => StockConversionAllocationMethod::CONVERSION_FACTOR->value,
            'is_draft' => false,
            'sources' => [
                ['inventory_item_id' => $sakBeras->id, 'qty' => 1],
            ],
            'targets' => [
                ['inventory_item_id' => $beras1Kg->id, 'qty' => 10, 'conversion_factor' => 25],
                ['inventory_item_id' => $beras500g->id, 'qty' => 30, 'conversion_factor' => 50],
            ],
        ], $this->staff);

        $this->assertEquals(100.0, (float) $exact->yield_percentage);
        $t1 = $exact->lines->firstWhere('inventory_item_id', $beras1Kg->id);
        $t2 = $exact->lines->firstWhere('inventory_item_id', $beras500g->id);
        $this->assertEquals(10000.0, (float) $t1->unit_cost);
        $this->assertEquals(5000.0, (float) $t2->unit_cost);
        $this->assertEquals(250000.0, round((float) $t1->total_cost + (float) $t2->total_cost, 2));

        // Over-yield (>100% soft warning): 15/25 (0.60) + 25/50 (0.50) = 1.10 sak (110%) -> still allowed & conserves 250.000
        $overYield = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'conversion_type' => StockConversionType::ONE_TO_MANY->value,
            'allocation_method' => StockConversionAllocationMethod::CONVERSION_FACTOR->value,
            'is_draft' => false,
            'sources' => [
                ['inventory_item_id' => $sakBeras->id, 'qty' => 1],
            ],
            'targets' => [
                ['inventory_item_id' => $beras1Kg->id, 'qty' => 15, 'conversion_factor' => 25],
                ['inventory_item_id' => $beras500g->id, 'qty' => 25, 'conversion_factor' => 50],
            ],
        ], $this->staff);

        $this->assertEquals(110.0, (float) $overYield->yield_percentage);
        $this->assertEquals(StockConversionStatus::Completed, $overYield->status);
        $ovSum = $overYield->lines->where('role', StockConversionLineRole::TARGET)->sum('total_cost');
        $this->assertEquals(250000.0, round((float) $ovSum, 2));
    }

    public function test_one_to_many_sales_value_psak14_and_dual_gate_hpp_redaction_and_resolve_factors(): void
    {
        $uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first();
        $ayamUtuh = $this->createTrackedItem('Ayam Utuh', 'AYM-1', $uomPcs, [$this->gudang->id]);
        $dada = $this->createTrackedItem('Dada Ayam', 'AYM-DADA', $uomPcs, [$this->gudang->id]);
        $ceker = $this->createTrackedItem('Ceker Ayam', 'AYM-CEKER', $uomPcs, [$this->gudang->id]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->gudang->id,
            'inventory_item_id' => $ayamUtuh->id,
            'current_stock' => 10,
            'average_cost' => 40000,
            'last_cost' => 40000,
            'total_value' => 400000,
        ]);

        ProductPrice::create([
            'product_id' => $dada->productItem->product_id,
            'outlet_id' => $this->gudang->id,
            'product_item_id' => $dada->productItem->id,
            'amount' => 15000, // 2 * 15.000 = 30.000 (75%)
        ]);
        ProductPrice::create([
            'product_id' => $ceker->productItem->product_id,
            'outlet_id' => $this->gudang->id,
            'product_item_id' => $ceker->productItem->id,
            'amount' => 5000, // 2 * 5.000 = 10.000 (25%)
        ]);

        $conversion = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->gudang->id,
            'conversion_type' => StockConversionType::ONE_TO_MANY->value,
            'allocation_method' => StockConversionAllocationMethod::SALES_VALUE->value,
            'is_draft' => false,
            'sources' => [
                ['inventory_item_id' => $ayamUtuh->id, 'qty' => 1],
            ],
            'targets' => [
                ['inventory_item_id' => $dada->id, 'qty' => 2],
                ['inventory_item_id' => $ceker->id, 'qty' => 2],
            ],
        ], $this->staff);

        $dadaLine = $conversion->lines->firstWhere('inventory_item_id', $dada->id);
        $cekerLine = $conversion->lines->firstWhere('inventory_item_id', $ceker->id);
        $this->assertEquals(0.75, (float) $dadaLine->cost_allocation_ratio);
        $this->assertEquals(30000.0, (float) $dadaLine->total_cost);
        $this->assertEquals(15000.0, (float) $dadaLine->unit_cost);
        $this->assertEquals(10000.0, (float) $cekerLine->total_cost);
        $this->assertEquals(5000.0, (float) $cekerLine->unit_cost);

        // Staff without inventory.view_cost sees allocation ratio but NOT cost numbers
        $staffShow = $this->actingAs($this->staff)
            ->getJson(route('inventory.conversions.show', $conversion->id))
            ->assertOk();
        $staffShow->assertJsonPath('can_view_hpp', false);
        $linesPayload = collect($staffShow->json('data.lines'))->keyBy('inventory_item_id');
        $this->assertArrayNotHasKey('unit_cost', $linesPayload[$dada->id]);
        $this->assertArrayNotHasKey('total_cost', $linesPayload[$dada->id]);
        $this->assertEquals(0.75, $linesPayload[$dada->id]['cost_allocation_ratio']);

        // Resolve conversion factors from 1:1 templates
        app(StockConversionTemplateService::class)->create([
            'source_inventory_item_id' => $ayamUtuh->id,
            'target_inventory_item_id' => $dada->id,
            'source_qty' => 1,
            'target_qty' => 2,
        ], $this->owner);

        $this->actingAs($this->staff)
            ->getJson(route('inventory.conversions.resolve-factors', [
                'source_inventory_item_id' => $ayamUtuh->id,
                'target_inventory_item_ids' => [$dada->id, $ceker->id],
            ]))
            ->assertOk()
            ->assertJsonPath("data.{$dada->id}.conversion_factor", 2);
    }

    public function test_pull_stock_conversion_request_gating_partial_psak14_and_sod(): void
    {
        // Requires allow_cross_outlet AND allow_stock_request
        $this->setBusinessSettings(conversion: [
            'allow_cross_outlet' => false,
            'allow_stock_request' => true,
        ]);
        $this->assertFalse($this->business->fresh()->isConversionStockRequestEnabled());

        $this->setBusinessSettings(
            sod: [
                'enabled' => true,
                'allow_owner_bypass' => false,
                'rules' => [
                    'stock_conversion_approval' => true,
                    'stock_conversion_receive' => true,
                ],
            ],
            conversion: [
                'workflow_mode' => StockConversionMode::WITH_RECEIPT->value,
                'allow_cross_outlet' => true,
                'allow_stock_request' => true,
                'allow_partial_fulfillment' => true,
            ]
        );
        $this->assertTrue($this->business->fresh()->isConversionStockRequestEnabled());

        // Create pull conversion request: Cabang requests 2 Dus -> 48 Pcs from Gudang
        $req = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->cabang->id,
            'initiation_type' => StockInitiationType::PULL->value,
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

        $this->assertEquals(StockConversionStatus::Requested, $req->status);
        $this->assertEquals(10.0, (float) InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaDus->id)->value('current_stock'));

        $item = $req->items->first();
        $this->assertEquals(2.0, (float) $item->requested_source_qty);
        $this->assertEquals(48.0, (float) $item->requested_target_qty);

        // Picking List PDF hides HPP
        $req->load(['fromOutlet', 'toOutlet', 'creator', 'items.sourceInventoryItem.uom', 'items.targetInventoryItem.uom']);
        $pickingHtml = view('pdf.inventory.conversion-detail', [
            'data' => $req,
            'business' => $this->business,
            'outlet' => $this->gudang,
            'canViewHpp' => true,
        ])->render();
        $this->assertStringContainsString('PICKING LIST', strtoupper($pickingHtml));
        $this->assertStringNotContainsString('Total HPP', $pickingHtml);

        // Reject preserves original state & unlocks revise -> Requested
        $rejected = $this->service->reject($req, 'Stok dus belum cukup', $this->supervisor);
        $this->assertEquals(StockConversionStatus::Rejected, $rejected->status);

        $revised = $this->service->update($rejected, [
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 2,
                    'target_qty' => 48,
                ],
            ],
        ], $this->staff);
        $this->assertEquals(StockConversionStatus::Requested, $revised->status);

        // Warehouse partially fulfills: 1 Dus -> 24 Pcs (recalculates PSAK 14 unit cost = Rp 2.000/Pcs)
        $revItem = $revised->items()->first();
        $approved = $this->service->approve($revised, $this->supervisor, [
            'items' => [
                [
                    'id' => $revItem->id,
                    'source_qty' => 1,
                    'target_qty' => 24,
                    'fulfillment_note' => 'Kirim 1 dus dulu',
                ],
            ],
        ]);
        $this->assertEquals(StockConversionStatus::WaitingReceipt, $approved->status);
        $revItem->refresh();
        $this->assertEquals(2.0, (float) $revItem->requested_source_qty);
        $this->assertEquals(1.0, (float) $revItem->source_qty);
        $this->assertEquals(48.0, (float) $revItem->requested_target_qty);
        $this->assertEquals(24.0, (float) $revItem->target_qty);
        $this->assertEquals(2000.0, (float) $revItem->target_unit_cost);
        $this->assertEquals('Kirim 1 dus dulu', $revItem->fulfillment_note);

        // Pull-aware SoD: Approver cannot receive, Requester CAN receive
        try {
            $this->service->receive($approved, [
                'items' => [['id' => $revItem->id, 'qty_received' => 24]],
            ], $this->supervisor);
            $this->fail('Expected SoD exception for approver receiving pull conversion');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Pemisahan tugas aktif', $e->getMessage());
        }

        $completed = $this->service->receive($approved, [
            'items' => [['id' => $revItem->id, 'qty_received' => 24]],
        ], $this->staff);
        $this->assertEquals(StockConversionStatus::Completed, $completed->status);
        $this->assertEquals(24.0, (float) InventoryBalance::where('outlet_id', $this->cabang->id)
            ->where('inventory_item_id', $this->aquaPcs->id)->value('current_stock'));
    }

    public function test_reserved_stock_lifecycle_owner_bypass_strict_capabilities_and_compact_pdf(): void
    {
        $this->setBusinessSettings(
            sod: [
                'enabled' => true,
                'allow_owner_bypass' => false,
                'allow_non_owner_rejected_edit' => false,
                'allow_non_owner_rejected_delete' => false,
                'rules' => [
                    'stock_conversion_approval' => true,
                    'stock_conversion_receive' => true,
                ],
            ],
            conversion: [
                'workflow_mode' => StockConversionMode::WITH_RECEIPT->value,
                'allow_cross_outlet' => true,
                'allow_stock_request' => true,
            ]
        );

        // 1. PendingApproval locks 8 of 10 Dus in Gudang
        $first = $this->service->create([
            'from_outlet_id' => $this->gudang->id,
            'to_outlet_id' => $this->cabang->id,
            'is_draft' => false,
            'items' => [
                [
                    'source_inventory_item_id' => $this->aquaDus->id,
                    'target_inventory_item_id' => $this->aquaPcs->id,
                    'source_qty' => 8,
                    'target_qty' => 192,
                ],
            ],
        ], $this->staff);

        $this->assertEquals(StockConversionStatus::PendingApproval, $first->status);
        $balance = InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaDus->id)
            ->firstOrFail();
        $this->assertEquals(10.0, (float) $balance->current_stock);
        $this->assertEquals(8.0, (float) $balance->reserved_stock);
        $this->assertEquals(2.0, $balance->getAvailableStock());

        // 2. Second conversion asking 3 Dus (> available 2) is blocked
        try {
            $this->service->create([
                'from_outlet_id' => $this->gudang->id,
                'to_outlet_id' => $this->cabang->id,
                'is_draft' => false,
                'items' => [
                    [
                        'source_inventory_item_id' => $this->aquaDus->id,
                        'target_inventory_item_id' => $this->aquaPcs->id,
                        'source_qty' => 3,
                        'target_qty' => 72,
                    ],
                ],
            ], $this->staff);
            $this->fail('Expected ValidationException when exceeding available stock after reservation');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('tidak mencukupi', implode(' ', Arr::flatten($e->errors())));
        }

        // 3. Strict capabilities: staff lacks validate permission -> cannot approve; supervisor can
        $sodService = app(InventorySodService::class);
        $this->assertFalse($sodService->canApproveDocument($this->business, 'stock_conversion', $first->created_by, $this->staff, PermissionEnum::INVENTORY_CONVERSION_VALIDATE));
        $this->assertTrue($sodService->canApproveDocument($this->business, 'stock_conversion', $first->created_by, $this->supervisor, PermissionEnum::INVENTORY_CONVERSION_VALIDATE));

        // 4. Reject releases reserved stock back to 0
        $rejected = $this->service->reject($first, 'Cek ulang', $this->supervisor);
        $this->assertEquals(StockConversionStatus::Rejected, $rejected->status);
        $this->assertEquals(0.0, (float) $balance->fresh()->reserved_stock);

        // 5. Non-root business owner bypasses rejected edit & delete restrictions
        $nonRootOwner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Pemilik Non-Root',
            'email' => 'non_root_owner_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => false,
            'is_active' => true,
        ]);
        $this->business->update(['email' => $nonRootOwner->email]);
        $this->assertTrue($sodService->canEditRejectedDocument($nonRootOwner, $rejected->created_by, PermissionEnum::INVENTORY_CONVERSION_CREATE, PermissionEnum::INVENTORY_CONVERSION_UPDATE, $this->business));
        $this->assertTrue($sodService->canDeleteRejectedDocument($nonRootOwner, $rejected->created_by, PermissionEnum::INVENTORY_CONVERSION_CREATE, PermissionEnum::INVENTORY_CONVERSION_DELETE, $this->business));
        $this->assertFalse($sodService->canEditRejectedDocument($this->supervisor, $rejected->created_by, PermissionEnum::INVENTORY_CONVERSION_CREATE, PermissionEnum::INVENTORY_CONVERSION_UPDATE, $this->business));
        $this->assertFalse($sodService->canDeleteRejectedDocument($this->supervisor, $rejected->created_by, PermissionEnum::INVENTORY_CONVERSION_CREATE, PermissionEnum::INVENTORY_CONVERSION_DELETE, $this->business));

        // 6. Compact PDF smoke render via DomPDF produces valid %PDF output
        $rejected->load(['fromOutlet', 'toOutlet', 'creator', 'rejector', 'items.sourceInventoryItem.uom', 'items.targetInventoryItem.uom']);
        $pdfBytes = Pdf::loadView('pdf.inventory.conversion-detail', [
            'data' => $rejected,
            'business' => $this->business,
            'outlet' => $this->gudang,
            'canViewHpp' => false,
        ])->setPaper('a4', 'portrait')->output();
        $this->assertStringStartsWith('%PDF', $pdfBytes);
    }

    public function test_http_reject_endpoint_validates_notes_and_rejects_pending_conversion(): void
    {
        $this->setBusinessSettings(
            sod: [
                'enabled' => true,
                'allow_owner_bypass' => false,
                'rules' => [
                    'stock_conversion_approval' => true,
                ],
            ],
            conversion: [
                'workflow_mode' => StockConversionMode::DIRECT->value,
                'allow_cross_outlet' => false,
            ]
        );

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

        $this->assertEquals(StockConversionStatus::PendingApproval, $conversion->status);

        // 1. Staff without validation permission cannot reject
        $this->actingAs($this->staff)
            ->from(route('inventory.conversions.index'))
            ->post(route('inventory.conversions.reject', $conversion->id), [
                'notes' => 'Tidak sesuai',
            ])
            ->assertRedirect(route('inventory.conversions.index'))
            ->assertSessionHas('failed');

        // 2. Empty notes fails validation
        $this->actingAs($this->supervisor)
            ->from(route('inventory.conversions.index'))
            ->post(route('inventory.conversions.reject', $conversion->id), [
                'notes' => '',
            ])
            ->assertSessionHasErrors('notes');

        // 3. Valid reject updates status, persists rejection metadata, and releases stock reservation
        $this->actingAs($this->supervisor)
            ->from(route('inventory.conversions.index'))
            ->post(route('inventory.conversions.reject', $conversion->id), [
                'notes' => 'Jumlah fisik dus perlu dicek ulang',
            ])
            ->assertRedirect(route('inventory.conversions.index'))
            ->assertSessionHas('success');

        $conversion->refresh();
        $this->assertEquals(StockConversionStatus::Rejected, $conversion->status);
        $this->assertEquals($this->supervisor->id, $conversion->rejected_by);
        $this->assertEquals('Jumlah fisik dus perlu dicek ulang', $conversion->rejection_reason);

        $balance = InventoryBalance::where('outlet_id', $this->gudang->id)
            ->where('inventory_item_id', $this->aquaDus->id)
            ->firstOrFail();
        $this->assertEquals(0.0, (float) $balance->reserved_stock);
    }

    public function test_http_void_endpoint_voids_conversion_with_void_reason(): void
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

        $this->assertEquals(StockConversionStatus::Completed, $conversion->status);

        $this->actingAs($this->supervisor)
            ->from(route('inventory.conversions.index'))
            ->post(route('inventory.conversions.void', $conversion->id), [
                'void_reason' => 'Salah pilih barang tujuan',
            ])
            ->assertRedirect(route('inventory.conversions.index'))
            ->assertSessionHas('success');

        $conversion->refresh();
        $this->assertEquals(StockConversionStatus::Voided, $conversion->status);
        $this->assertEquals($this->supervisor->id, $conversion->voided_by);
        $this->assertEquals('Salah pilih barang tujuan', $conversion->void_reason);
    }
}
