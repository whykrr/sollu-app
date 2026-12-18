<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\LandedCostAllocationMethod;
use App\Enums\LandedCostStatus;
use App\Enums\OpeningBalanceMode;
use App\Enums\OpeningBalanceStatus;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockConsumptionCategory;
use App\Enums\StockConsumptionStatus;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Enums\StockConversionType;
use App\Enums\StockOpnameStatus;
use App\Enums\StockTransferMode;
use App\Enums\StockTransferStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\LandedCost;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockConsumption;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Inventory\StockOpname;
use App\Models\Inventory\StockTransfer;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\LandedCostService;
use App\Services\App\Inventory\PurchaseOrderService;
use App\Services\App\Inventory\StockAdjustmentService;
use App\Services\App\Inventory\StockConsumptionService;
use App\Services\App\Inventory\StockConversionService;
use App\Services\App\Inventory\StockOpeningBalanceService;
use App\Services\App\Inventory\StockOpnameService;
use App\Services\App\Inventory\StockTransferService;
use App\Services\Pos\PosDeviceAuthCacheService;
use App\Services\Pos\PosSettingsPayloadBuilder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RejectedDocumentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outletA;

    private Outlet $outletB;

    private User $rootOwner;

    private User $maker;

    private User $otherStaff;

    private InventoryItem $itemA;

    private InventoryItem $itemB;

    private Uom $uom;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.testing.page_paths' => [
            resource_path('js/Pages'),
            resource_path('js/Pages/App'),
        ]]);

        $this->seed(DatabaseSeeder::class);

        $allFeatures = array_column(FeatureEnum::cases(), 'value');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail_rejected_test'],
            [
                'name' => 'Retail Test',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => $allFeatures,
            ]
        );

        $this->business = Business::create([
            'name' => 'Rejected Lifecycle Biz',
            'owner_name' => 'Root Owner',
            'email' => 'root_rej_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => $allFeatures,
                'inventory_sod' => [
                    'enabled' => true,
                    'allow_owner_bypass' => true,
                ],
            ],
        ]);

        $plan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($plan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->outletA = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet A',
            'is_active' => true,
        ]);
        $this->outletB = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet B',
            'is_active' => true,
        ]);

        $this->rootOwner = User::factory()->create([
            'business_id' => $this->business->id,
            'is_root_user' => true,
            'name' => 'Root Owner',
        ]);
        $this->rootOwner->outlets()->attach([$this->outletA->id, $this->outletB->id]);

        $this->maker = User::factory()->create([
            'business_id' => $this->business->id,
            'is_root_user' => false,
            'name' => 'Maker Staff',
        ]);
        $this->maker->outlets()->attach([$this->outletA->id, $this->outletB->id]);

        $this->otherStaff = User::factory()->create([
            'business_id' => $this->business->id,
            'is_root_user' => false,
            'name' => 'Other Staff',
        ]);
        $this->otherStaff->outlets()->attach([$this->outletA->id, $this->outletB->id]);

        $createPermissions = [
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_CREATE->value,
            PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
            PermissionEnum::INVENTORY_CONVERSION_CREATE->value,
            PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
            PermissionEnum::INVENTORY_TRANSFER_CREATE->value,
            PermissionEnum::INVENTORY_OPNAME_VIEW->value,
            PermissionEnum::INVENTORY_OPNAME_CREATE->value,
            PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
            PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value,
            PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value,
            PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value,
            PermissionEnum::PURCHASE_VIEW->value,
            PermissionEnum::PURCHASE_CREATE->value,
            PermissionEnum::PURCHASE_LANDED_COST_VIEW->value,
            PermissionEnum::PURCHASE_LANDED_COST_CREATE->value,
        ];

        $otherPermissions = [
            PermissionEnum::INVENTORY_ADJUST_VIEW->value,
            PermissionEnum::INVENTORY_ADJUST_UPDATE->value,
            PermissionEnum::INVENTORY_ADJUST_DELETE->value,
            PermissionEnum::INVENTORY_CONVERSION_VIEW->value,
            PermissionEnum::INVENTORY_CONVERSION_UPDATE->value,
            PermissionEnum::INVENTORY_CONVERSION_DELETE->value,
            PermissionEnum::INVENTORY_TRANSFER_VIEW->value,
            PermissionEnum::INVENTORY_TRANSFER_UPDATE->value,
            PermissionEnum::INVENTORY_TRANSFER_DELETE->value,
            PermissionEnum::INVENTORY_OPNAME_VIEW->value,
            PermissionEnum::INVENTORY_OPNAME_UPDATE->value,
            PermissionEnum::INVENTORY_OPNAME_DELETE->value,
            PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value,
            PermissionEnum::INVENTORY_CONSUMPTION_UPDATE->value,
            PermissionEnum::INVENTORY_CONSUMPTION_DELETE->value,
            PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value,
            PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE->value,
            PermissionEnum::INVENTORY_OPENING_BALANCE_DELETE->value,
            PermissionEnum::PURCHASE_VIEW->value,
            PermissionEnum::PURCHASE_UPDATE->value,
            PermissionEnum::PURCHASE_DELETE->value,
            PermissionEnum::PURCHASE_LANDED_COST_VIEW->value,
            PermissionEnum::PURCHASE_LANDED_COST_UPDATE->value,
            PermissionEnum::PURCHASE_LANDED_COST_DELETE->value,
        ];

        foreach (array_unique(array_merge($createPermissions, $otherPermissions)) as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        setPermissionsTeamId($this->business->id);
        $this->maker->givePermissionTo($createPermissions);
        $this->otherStaff->givePermissionTo($otherPermissions);

        $this->uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $this->itemA = InventoryItem::create([
            'business_id' => $this->business->id,
            'name' => 'Item Alpha',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);
        $this->itemB = InventoryItem::create([
            'business_id' => $this->business->id,
            'name' => 'Item Beta',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $this->itemA->id,
            'current_stock' => 100,
            'average_cost' => 1000,
            'last_cost' => 1000,
            'total_value' => 100000,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $this->itemB->id,
            'current_stock' => 50,
            'average_cost' => 1000,
            'last_cost' => 1000,
            'total_value' => 50000,
        ]);
    }

    private function setNonOwnerRejectedFlags(bool $allowEdit, bool $allowDelete): void
    {
        $settings = $this->business->settings ?? [];
        $settings['inventory_sod']['allow_non_owner_rejected_edit'] = $allowEdit;
        $settings['inventory_sod']['allow_non_owner_rejected_delete'] = $allowDelete;
        $this->business->settings = $settings;
        $this->business->save();
        $this->business->refresh();
        $this->otherStaff->unsetRelation('business');
        $this->maker->unsetRelation('business');
        $this->rootOwner->unsetRelation('business');
    }

    public function test_sod_service_defaults_and_pos_payload_expose_rejected_document_flags(): void
    {
        $sod = app(InventorySodService::class);
        $defaults = $sod->getSettings($this->business);

        $this->assertFalse($defaults['allow_non_owner_rejected_edit']);
        $this->assertFalse($defaults['allow_non_owner_rejected_delete']);

        $this->assertTrue($sod->canEditRejectedDocument($this->rootOwner, $this->maker->id, PermissionEnum::INVENTORY_ADJUST_CREATE, PermissionEnum::INVENTORY_ADJUST_UPDATE, $this->business));
        $this->assertTrue($sod->canEditRejectedDocument($this->maker, $this->maker->id, PermissionEnum::INVENTORY_ADJUST_CREATE, PermissionEnum::INVENTORY_ADJUST_UPDATE, $this->business));
        $this->assertFalse($sod->canEditRejectedDocument($this->otherStaff, $this->maker->id, PermissionEnum::INVENTORY_ADJUST_CREATE, PermissionEnum::INVENTORY_ADJUST_UPDATE, $this->business));
        $this->assertFalse($sod->canDeleteRejectedDocument($this->otherStaff, $this->maker->id, PermissionEnum::INVENTORY_ADJUST_CREATE, PermissionEnum::INVENTORY_ADJUST_DELETE, $this->business));

        $this->actingAs($this->rootOwner)
            ->put(route('settings.inventory.sod.update'), [
                'enabled' => true,
                'allow_owner_bypass' => true,
                'allow_non_owner_rejected_edit' => true,
                'allow_non_owner_rejected_delete' => true,
            ])
            ->assertRedirect();

        $this->business->refresh();
        $this->assertTrue($sod->allowsNonOwnerRejectedEdit($this->business));
        $this->assertTrue($sod->allowsNonOwnerRejectedDelete($this->business));
        $this->assertTrue($sod->canEditRejectedDocument($this->otherStaff, $this->maker->id, PermissionEnum::INVENTORY_ADJUST_CREATE, PermissionEnum::INVENTORY_ADJUST_UPDATE, $this->business));
        $this->assertTrue($sod->canDeleteRejectedDocument($this->otherStaff, $this->maker->id, PermissionEnum::INVENTORY_ADJUST_CREATE, PermissionEnum::INVENTORY_ADJUST_DELETE, $this->business));

        $builder = app(PosSettingsPayloadBuilder::class);
        $structured = $builder->buildStructuredSettings($this->outletA->fresh('business'), collect());
        $this->assertTrue($structured['inventory_sod']['allow_non_owner_rejected_edit']);
        $this->assertTrue($structured['inventory_sod']['allow_non_owner_rejected_delete']);
    }

    public function test_stock_adjustment_reject_preserves_notes_and_enforces_ownership_revision_and_delete(): void
    {
        $service = app(StockAdjustmentService::class);
        $adj = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'adjustment_number' => 'ADJ-REJ-001',
            'status' => AdjustmentStatus::PendingApproval,
            'requires_approval' => true,
            'notes' => 'Catatan asli pembuat',
            'created_by' => $this->maker->id,
        ]);
        $adj->items()->create([
            'inventory_item_id' => $this->itemA->id,
            'reason' => AdjustmentReason::Correction,
            'movement_type' => 'adjustment',
            'qty_change' => -2,
        ]);

        $service->reject($adj, 'Bukti foto kurang jelas', $this->rootOwner);
        $adj->refresh();

        $this->assertSame(AdjustmentStatus::Rejected, $adj->status);
        $this->assertSame('Catatan asli pembuat', $adj->notes);
        $this->assertSame('Bukti foto kurang jelas', $adj->rejection_reason);
        $this->assertSame($this->rootOwner->id, $adj->rejected_by);
        $this->assertNotNull($adj->rejected_at);
        $this->assertNull($adj->approved_by);

        $payload = [
            'outlet_id' => $this->outletA->id,
            'notes' => 'Catatan revisi',
            'is_draft' => true, // Must be ignored for Rejected -> forced resubmit
            'items' => [
                [
                    'inventory_item_id' => $this->itemA->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => -1,
                ],
            ],
        ];

        // Non-owner blocked when config is default false (ExceptionHandler redirects 302 with flash on AuthorizationException)
        $this->actingAs($this->otherStaff)
            ->put(route('inventory.adjustments.update', $adj->id), $payload)
            ->assertRedirect();
        $this->assertSame(AdjustmentStatus::Rejected, $adj->fresh()->status);
        $this->assertSame('Catatan asli pembuat', $adj->fresh()->notes);
        $this->actingAs($this->otherStaff)
            ->delete(route('inventory.adjustments.destroy', $adj->id))
            ->assertForbidden();

        // Maker (create-only) can revise & resubmit (forced PendingApproval, rejection metadata cleared)
        $this->actingAs($this->maker)
            ->put(route('inventory.adjustments.update', $adj->id), $payload)
            ->assertRedirect();
        $adj->refresh();

        $this->assertSame(AdjustmentStatus::PendingApproval, $adj->status);
        $this->assertNull($adj->rejected_by);
        $this->assertNull($adj->rejected_at);
        $this->assertNull($adj->rejection_reason);
        $this->assertSame('Catatan revisi', $adj->notes);

        // Reject again & enable non-owner config -> otherStaff can delete
        $service->reject($adj, 'Masih salah', $this->rootOwner);
        $this->setNonOwnerRejectedFlags(allowEdit: true, allowDelete: true);

        $this->actingAs($this->otherStaff)
            ->delete(route('inventory.adjustments.destroy', $adj->id))
            ->assertRedirect();
        $this->assertDatabaseMissing('stock_adjustments', ['id' => $adj->id]);
    }

    public function test_stock_conversion_reject_preserves_notes_and_supports_owner_revision_and_delete(): void
    {
        $service = app(StockConversionService::class);
        $conv = StockConversion::create([
            'business_id' => $this->business->id,
            'from_outlet_id' => $this->outletA->id,
            'to_outlet_id' => $this->outletA->id,
            'conversion_number' => 'CNV-REJ-001',
            'conversion_type' => StockConversionType::ONE_TO_ONE,
            'conversion_mode' => StockConversionMode::DIRECT,
            'status' => StockConversionStatus::PendingApproval,
            'requires_approval' => true,
            'notes' => 'Catatan konversi awal',
            'created_by' => $this->maker->id,
        ]);

        $service->reject($conv, 'Rasio tidak tepat', $this->rootOwner);
        $conv->refresh();

        $this->assertSame(StockConversionStatus::Rejected, $conv->status);
        $this->assertSame('Catatan konversi awal', $conv->notes);
        $this->assertSame('Rasio tidak tepat', $conv->rejection_reason);
        $this->assertSame($this->rootOwner->id, $conv->rejected_by);
        $this->assertNull($conv->approved_by);

        $capsMaker = $service->resolveActionCapabilities($conv, $this->maker);
        $capsOther = $service->resolveActionCapabilities($conv, $this->otherStaff);
        $capsRoot = $service->resolveActionCapabilities($conv, $this->rootOwner);

        $this->assertTrue($capsMaker['can_edit']);
        $this->assertTrue($capsMaker['can_delete']);
        $this->assertFalse($capsOther['can_edit']);
        $this->assertFalse($capsOther['can_delete']);
        $this->assertTrue($capsRoot['can_edit']);
        $this->assertTrue($capsRoot['can_delete']);

        // Maker can delete rejected conversion
        $service->delete($conv, $this->maker);
        $this->assertDatabaseMissing('stock_conversions', ['id' => $conv->id]);
    }

    public function test_stock_opname_reject_preserves_notes_and_reopen_and_delete(): void
    {
        $service = app(StockOpnameService::class);
        $opname = StockOpname::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'opname_number' => 'OP-REJ-001',
            'status' => StockOpnameStatus::PendingApproval,
            'notes' => 'Catatan opname asli',
            'created_by' => $this->maker->id,
        ]);

        $service->rejectOpname($opname, ['notes' => 'Hitung ulang rak B'], $this->rootOwner);
        $opname->refresh();

        $this->assertSame(StockOpnameStatus::Rejected, $opname->status);
        $this->assertSame('Catatan opname asli', $opname->notes);
        $this->assertSame('Hitung ulang rak B', $opname->rejection_reason);
        $this->assertSame($this->rootOwner->id, $opname->rejected_by);

        $this->actingAs($this->otherStaff)
            ->post(route('inventory.opnames.reopen', $opname->id))
            ->assertForbidden();

        $this->actingAs($this->maker)
            ->post(route('inventory.opnames.reopen', $opname->id))
            ->assertRedirect();
        $opname->refresh();

        $this->assertSame(StockOpnameStatus::InProgress, $opname->status);
        $this->assertNull($opname->rejected_by);
        $this->assertNull($opname->rejected_at);
        $this->assertNull($opname->rejection_reason);

        // Mark rejected again and verify maker can delete
        $opname->update([
            'status' => StockOpnameStatus::Rejected,
            'rejected_by' => $this->rootOwner->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Ditolak kedua kali',
        ]);
        $this->actingAs($this->maker)
            ->delete(route('inventory.opnames.destroy', $opname->id))
            ->assertRedirect();
        $this->assertDatabaseMissing('stock_opnames', ['id' => $opname->id]);
    }

    public function test_transfer_consumption_opening_balance_landed_cost_and_po_enforce_rejected_ownership(): void
    {
        // StockTransfer
        $transferService = app(StockTransferService::class);
        $transfer = StockTransfer::create([
            'business_id' => $this->business->id,
            'from_outlet_id' => $this->outletA->id,
            'to_outlet_id' => $this->outletB->id,
            'transfer_number' => 'TF-REJ-001',
            'transfer_mode' => StockTransferMode::DIRECT,
            'status' => StockTransferStatus::Rejected,
            'requested_by' => $this->maker->id,
            'rejected_by' => $this->rootOwner->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Qty berlebih',
        ]);
        $this->assertTrue($transferService->resolveActionCapabilities($transfer, $this->maker)['can_edit']);
        $this->assertFalse($transferService->resolveActionCapabilities($transfer, $this->otherStaff)['can_edit']);
        $transferService->deleteDraft($transfer, $this->maker);
        $this->assertDatabaseMissing('stock_transfers', ['id' => $transfer->id]);

        // StockConsumption
        $consService = app(StockConsumptionService::class);
        $cons = StockConsumption::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'consumption_number' => 'CON-REJ-001',
            'consumption_date' => now(),
            'category' => StockConsumptionCategory::Operational,
            'status' => StockConsumptionStatus::Rejected,
            'created_by' => $this->maker->id,
            'rejected_by' => $this->rootOwner->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Salah kategori',
        ]);
        try {
            $consService->delete($cons, $this->otherStaff);
            $this->fail('Expected 403 for non-owner deleting rejected consumption.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $consService->delete($cons, $this->maker);
        $this->assertDatabaseMissing('stock_consumptions', ['id' => $cons->id]);

        // StockOpeningBalance
        $obService = app(StockOpeningBalanceService::class);
        $ob = StockOpeningBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'document_number' => 'OB-REJ-001',
            'mode' => OpeningBalanceMode::MigrationCorrection,
            'effective_date' => now(),
            'status' => OpeningBalanceStatus::Rejected,
            'created_by' => $this->maker->id,
            'rejected_by' => $this->rootOwner->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Tanggal keliru',
        ]);
        try {
            $obService->delete($ob, $this->otherStaff);
            $this->fail('Expected 403 for non-owner deleting rejected opening balance.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $obService->delete($ob, $this->maker);
        $this->assertDatabaseMissing('stock_opening_balances', ['id' => $ob->id]);

        // LandedCost
        $lcService = app(LandedCostService::class);
        $lc = LandedCost::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'landed_cost_number' => 'LC-REJ-001',
            'effective_date' => now(),
            'allocation_method' => LandedCostAllocationMethod::ByValue,
            'status' => LandedCostStatus::Rejected,
            'created_by' => $this->maker->id,
            'rejected_by' => $this->rootOwner->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Nominal tidak sesuai invoice',
        ]);
        try {
            $lcService->delete($lc, $this->otherStaff);
            $this->fail('Expected 403 for non-owner deleting rejected landed cost.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $lcService->delete($lc, $this->maker);
        $this->assertDatabaseMissing('landed_costs', ['id' => $lc->id]);

        // PurchaseOrder
        $poService = app(PurchaseOrderService::class);
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'po_number' => 'PO-REJ-001',
            'order_date' => now()->toDateString(),
            'status' => PurchaseOrderStatus::Rejected,
            'created_by' => $this->maker->id,
            'rejected_by' => $this->rootOwner->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Harga terlalu tinggi',
        ]);
        $this->actingAs($this->otherStaff)
            ->delete(route('inventory.purchases.destroy', $po->id))
            ->assertForbidden();
        $poService->submitForApproval($po, $this->maker);
        $po->refresh();
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $po->status);
        $this->assertNull($po->rejected_by);
    }

    public function test_pos_v2_stock_adjustment_supports_rejected_revision_and_delete(): void
    {
        $device = OutletDevice::create([
            'outlet_id' => $this->outletA->id,
            'device_name' => 'POS Kasir A',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-rej-dev-001',
            'hardware_fingerprint' => 'pos-rej-sig-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($device);
        Sanctum::actingAs($device);
        $this->withHeaders([
            'X-DEVICE-UUID' => 'pos-rej-dev-001',
            'X-HARDWARE-SIGNATURE' => 'pos-rej-sig-001',
        ]);

        $apiDomain = config('domain.api', 'api.sollu.test');

        $adj = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'adjustment_number' => 'ADJ-POS-REJ-1',
            'status' => AdjustmentStatus::Rejected,
            'requires_approval' => true,
            'notes' => 'Original POS note',
            'created_by' => $this->maker->id,
            'rejected_by' => $this->rootOwner->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Perbaiki qty',
        ]);

        // Show includes rejection metadata + capabilities
        $this->getJson("http://{$apiDomain}/v2/pos/stock-adjustments/{$adj->id}?actor_id={$this->maker->id}")
            ->assertOk()
            ->assertJsonPath('data.adjustment.rejection_reason', 'Perbaiki qty')
            ->assertJsonPath('data.adjustment.rejecter_name', 'Root Owner')
            ->assertJsonPath('data.adjustment.can_edit', true)
            ->assertJsonPath('data.adjustment.can_delete', true);

        $this->getJson("http://{$apiDomain}/v2/pos/stock-adjustments/{$adj->id}?actor_id={$this->otherStaff->id}")
            ->assertOk()
            ->assertJsonPath('data.adjustment.can_edit', false)
            ->assertJsonPath('data.adjustment.can_delete', false);

        // Non-owner blocked from revising
        $this->putJson("http://{$apiDomain}/v2/pos/stock-adjustments/{$adj->id}", [
            'actor_id' => $this->otherStaff->id,
            'notes' => 'Hack edit',
            'items' => [
                [
                    'inventory_item_id' => $this->itemA->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => -1,
                ],
            ],
        ])->assertForbidden();

        // Owner (maker) can revise & resubmit (forced PendingApproval)
        $this->putJson("http://{$apiDomain}/v2/pos/stock-adjustments/{$adj->id}", [
            'actor_id' => $this->maker->id,
            'notes' => 'Revised via POS',
            'is_draft' => true,
            'items' => [
                [
                    'inventory_item_id' => $this->itemA->id,
                    'reason' => AdjustmentReason::Correction->value,
                    'qty_change' => -1,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.adjustment.status', AdjustmentStatus::PendingApproval->value)
            ->assertJsonPath('data.adjustment.rejection_reason', null);
    }
}
