<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryMovementType;
use App\Enums\LandedCostAllocationMethod;
use App\Enums\LandedCostChargeType;
use App\Enums\LandedCostStatus;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\Supplier;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\GoodsReceiptService;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\LandedCostService;
use App\Services\App\Reports\ProfitLossReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandedCostTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected Uom $uom;

    protected InventoryItem $item;

    protected GoodsReceipt $receipt;

    protected LandedCostService $landedCostService;

    protected GoodsReceiptService $grService;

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
                FeatureEnum::PURCHASE_ORDER->value,
                FeatureEnum::LANDED_COST->value,
                FeatureEnum::DOUBLE_AUTHORIZATION->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Landed Cost Test Biz',
            'owner_name' => 'Owner LC',
            'email' => 'owner_lc_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::PURCHASE_ORDER->value,
                    FeatureEnum::LANDED_COST->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
                'inventory_sod' => [
                    'enabled' => false,
                    'allow_owner_bypass' => true,
                    'rules' => ['landed_cost' => true],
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
            'name' => 'Outlet LC',
            'slug' => 'outlet-lc-'.uniqid(),
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner LC',
            'email' => 'lc_owner_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
            'is_active' => true,
        ]);
        $this->owner->outlets()->attach($this->outlet->id);

        $this->uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $product = Product::create(['business_id' => $this->business->id, 'name' => 'Barang Impor', 'product_type' => 'basic', 'track_inventory' => true, 'is_active' => true]);
        $productItem = ProductItem::create(['business_id' => $this->business->id, 'product_id' => $product->id, 'name' => 'Barang Impor', 'sku' => 'IMP-'.uniqid(), 'item_type' => 'variant_sku', 'track_inventory' => true, 'is_active' => true]);
        $this->item = InventoryItem::create(['business_id' => $this->business->id, 'product_item_id' => $productItem->id, 'name' => 'Barang Impor', 'uom_id' => $this->uom->id, 'track_inventory' => true, 'is_active' => true]);

        $supplier = Supplier::create([
            'business_id' => $this->business->id,
            'name' => 'Supplier Utama',
            'is_active' => true,
        ]);

        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $supplier->id,
            'po_number' => 'PO-TEST-001',
            'status' => PurchaseOrderStatus::Received,
            'order_date' => now()->toDateString(),
            'total_amount' => 1000000,
            'created_by' => $this->owner->id,
        ]);

        $poItem = $po->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uom->id,
            'qty_ordered' => 100,
            'qty_received' => 100,
            'conversion_factor' => 1,
            'converted_qty' => 100,
            'purchase_price' => 10000,
            'subtotal' => 1000000,
        ]);

        $this->receipt = GoodsReceipt::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'purchase_order_id' => $po->id,
            'receipt_number' => 'GR-TEST-001',
            'received_at' => now(),
            'status' => GoodsReceiptStatus::Completed,
            'received_by' => $this->owner->id,
        ]);

        $this->receipt->items()->create([
            'purchase_order_item_id' => $poItem->id,
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uom->id,
            'received_purchase_qty' => 100,
            'conversion_factor' => 1,
            'received_inventory_qty' => 100,
            'unit_cost' => 10000,
            'total_cost' => 1000000,
        ]);

        $costing = app(InventoryCostingService::class);
        $costing->recordIncomingStock($this->business, $this->outlet, $this->item, 100, 10000, InventoryMovementType::Purchase, $this->receipt, 'GR 100', $this->owner);

        $this->landedCostService = app(LandedCostService::class);
        $this->grService = app(GoodsReceiptService::class);
        $this->pnlService = app(ProfitLossReportService::class);
    }

    public function test_landed_cost_splits_remaining_stock_capitalization_vs_sold_variance_and_guards_gr_void(): void
    {
        // Simulate 60 pcs already sold -> 40 pcs remain on hand at avg_cost 10.000
        app(InventoryCostingService::class)->recordOutgoingStock($this->business, $this->outlet, $this->item, 60, InventoryMovementType::Sale, null, 'Sold 60', $this->owner);

        $lc = $this->landedCostService->create([
            'outlet_id' => $this->outlet->id,
            'allocation_method' => LandedCostAllocationMethod::ByValue->value,
            'vendor_name' => 'Ekspedisi Nusantara',
            'reference_number' => 'INV-ONGKIR-01',
            'is_draft' => false,
            'goods_receipt_ids' => [$this->receipt->id],
            'charges' => [
                ['charge_type' => LandedCostChargeType::Shipping->value, 'description' => 'Ongkir Container', 'amount' => 100000],
            ],
        ], $this->owner);

        $this->assertSame(LandedCostStatus::Approved, $lc->status);
        $this->assertEquals(100000.0, $lc->total_charge_amount);
        $this->assertEquals(40000.0, $lc->total_capitalized_amount);
        $this->assertEquals(60000.0, $lc->total_expensed_variance_amount);

        // Remaining 40 pcs average_cost should increase from 10.000 -> 11.000 (+40k / 40 pcs)
        $bal = InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(11000.0, (float) $bal->average_cost);
        $this->assertEquals(40.0, (float) $bal->current_stock);

        // P&L shows 60k in landed_cost_variance (COGS adjustment)
        $report = $this->pnlService->getReport($this->business->id, [$this->outlet->id], now()->startOfDay(), now()->endOfDay());
        $this->assertEquals(60000.0, $report['summary']['landed_cost_variance']);

        // Void GR MUST be blocked while LandedCost is active
        try {
            $this->grService->voidReceipt($this->receipt, $this->owner, 'Coba void GR');
            $this->fail('Expected DomainException when voiding GR linked to active LandedCost');
        } catch (\DomainException $e) {
            $this->assertStringContainsString($lc->landed_cost_number, $e->getMessage());
        }

        // Void LandedCost restores average_cost to 10.000 and zeros out landed_cost_variance
        $voided = $this->landedCostService->void($lc, $this->owner, 'Salah nominal ongkir');
        $this->assertSame(LandedCostStatus::Voided, $voided->status);
        $this->assertEquals(10000.0, (float) $bal->fresh()->average_cost);

        $reportAfterVoid = $this->pnlService->getReport($this->business->id, [$this->outlet->id], now()->startOfDay(), now()->endOfDay());
        $this->assertEquals(0.0, $reportAfterVoid['summary']['landed_cost_variance']);
    }

    public function test_basic_plan_cannot_access_landed_cost(): void
    {
        $basicPlan = SubscriptionPlan::where('code', PlanEnum::BASIC->value)->first();
        Subscription::where('business_id', $this->business->id)->update(['plan_id' => $basicPlan->id]);
        Business::clearCache($this->business->id);

        $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.landed-costs.index'))
            ->assertStatus(403);
    }

    public function test_non_root_user_cannot_access_or_allocate_landed_cost_for_other_outlet(): void
    {
        $otherOutlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet LC Lain',
            'slug' => 'outlet-lc-lain-'.uniqid(),
            'is_active' => true,
        ]);

        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff LC B',
            'email' => 'lc_staff_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => false,
            'is_active' => true,
        ]);
        $staff->outlets()->attach($otherOutlet->id);
        setPermissionsTeamId($this->business->id);
        $staff->givePermissionTo([
            PermissionEnum::PURCHASE_LANDED_COST_VIEW->value,
            PermissionEnum::PURCHASE_LANDED_COST_CREATE->value,
        ]);

        $this->actingAs($staff, 'business')
            ->getJson(route('inventory.landed-costs.search-receipts', [
                'outlet_id' => $this->outlet->id,
                'q' => 'GR-TEST',
            ]))
            ->assertStatus(403);

        $this->actingAs($staff, 'business')
            ->postJson(route('inventory.landed-costs.preview'), [
                'outlet_id' => $this->outlet->id,
                'goods_receipt_ids' => [$this->receipt->id],
                'allocation_method' => LandedCostAllocationMethod::ByValue->value,
                'charges' => [
                    ['charge_type' => LandedCostChargeType::Shipping->value, 'description' => 'Ongkir', 'amount' => 50000],
                ],
            ])
            ->assertStatus(403);

        $this->actingAs($staff, 'business')
            ->post(route('inventory.landed-costs.store'), [
                'outlet_id' => $this->outlet->id,
                'allocation_method' => LandedCostAllocationMethod::ByValue->value,
                'is_draft' => true,
                'goods_receipt_ids' => [$this->receipt->id],
                'charges' => [
                    ['charge_type' => LandedCostChargeType::Shipping->value, 'description' => 'Ongkir', 'amount' => 50000],
                ],
            ])
            ->assertStatus(403);

        // Authorized search supports `query` alias and returns label/description for AsyncSelectField
        $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.landed-costs.search-receipts', [
                'outlet_id' => $this->outlet->id,
                'query' => 'GR-TEST',
                'limit' => 10,
            ]))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $this->receipt->id,
                'label' => $this->receipt->receipt_number,
            ]);
    }
}
