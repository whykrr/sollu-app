<?php

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentStatus;
use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SalesChannelEnum;
use App\Jobs\Inventory\ExportStockJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockTransfer;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionInvoice;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StockIndexAndDetailTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outletA;

    protected Outlet $outletB;

    protected User $rootUser;

    protected Uom $uom;

    protected ProductCategory $category;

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
                'features' => array_column(FeatureEnum::cases(), 'value'),
            ]
        );

        $this->business = Business::create([
            'name' => 'Multi Outlet Stock Biz',
            'owner_name' => 'Owner Test',
            'email' => 'stock_multi_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => array_column(FeatureEnum::cases(), 'value'),
            ],
        ]);

        $this->outletA = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Jakarta',
            'code' => 'JKT-01',
            'address' => 'Jl. Sudirman 1',
            'is_active' => true,
        ]);

        $this->outletB = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Bandung',
            'code' => 'BDG-01',
            'address' => 'Jl. Braga 2',
            'is_active' => true,
        ]);

        $this->rootUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner Root',
            'email' => 'owner_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $this->uom = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first()
            ?? Uom::create(['code' => 'PCS', 'name' => 'Pieces', 'status' => 'active']);

        $this->category = ProductCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Minuman',
        ]);

        $plan = SubscriptionPlan::firstOrCreate(
            ['code' => PlanEnum::PRO->value],
            ['name' => 'Pro Plan', 'is_active' => true]
        );

        Subscription::create([
            'business_id' => $this->business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(30),
        ]);
    }

    protected function createTrackedItem(string $name, string $sku): InventoryItem
    {
        $product = Product::create([
            'business_id' => $this->business->id,
            'product_category_id' => $this->category->id,
            'name' => $name,
            'product_type' => 'basic',
            'track_inventory' => true,
            'sellable' => true,
            'is_show' => true,
        ]);

        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'name' => $name,
            'sku' => $sku,
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        return InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);
    }

    public function test_multi_outlet_index_groups_items_with_sku_and_switches_to_single_outlet_mode(): void
    {
        $item = $this->createTrackedItem('Kopi Susu Gula Aren', 'SKU-KSGA-01');

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 25,
            'minimum_stock' => 5,
            'average_cost' => 10000,
            'last_purchase_cost' => 11000,
            'total_value' => 250000,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletB->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 0,
            'minimum_stock' => 5,
            'average_cost' => 12000,
            'last_purchase_cost' => 12000,
            'total_value' => 0,
        ]);

        // 1. Grouped multi-outlet mode
        $multiResponse = $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items");

        $multiResponse->assertOk();
        $multiResponse->assertInertia(fn ($page) => $page
            ->component('Inventory/Stock/Index')
            ->where('isMultiOutletMode', true)
            ->where('summary.total_item', 1)
            ->where('summary.stok_habis', 1)
            ->where('summary.total_nilai_stok', 250000)
            ->has('stocks.data', 1)
            ->where('stocks.data.0.sku', 'SKU-KSGA-01')
            ->where('stocks.data.0.outlet_count', 2)
            ->where('stocks.data.0.out_of_stock_outlets_count', 1)
            ->where('stocks.data.0.current_stock', fn ($v) => (float) $v === 25.0)
        );

        // 2. Filtered to single outlet + sort by SKU
        $singleResponse = $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items?outlet_id={$this->outletB->id}&sort=sku&direction=desc");

        $singleResponse->assertOk();
        $singleResponse->assertInertia(fn ($page) => $page
            ->where('isMultiOutletMode', false)
            ->where('filters.sort', 'sku')
            ->where('filters.direction', 'desc')
            ->where('summary.total_item', 1)
            ->where('summary.stok_habis', 1)
            ->has('stocks.data', 1)
            ->where('stocks.data.0.sku', 'SKU-KSGA-01')
            ->where('stocks.data.0.outlet_id', $this->outletB->id)
            ->where('stocks.data.0.outlet_name', 'Cabang Bandung')
            ->where('stocks.data.0.current_stock', fn ($v) => (float) $v === 0.0)
        );

        // 3. Multi-outlet sort by SKU works cleanly across grouped query
        $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items?sort=sku&direction=asc")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('isMultiOutletMode', true)
                ->where('filters.sort', 'sku')
                ->where('stocks.data.0.sku', 'SKU-KSGA-01')
            );
    }

    public function test_detail_show_returns_outlet_tabs_without_chart_and_paginates_movements_with_source_links(): void
    {
        $item = $this->createTrackedItem('Matcha Latte Powder', 'SKU-MATCHA');

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 20,
            'minimum_stock' => 5,
            'average_cost' => 50000,
            'total_value' => 1000000,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletB->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 8,
            'minimum_stock' => 10,
            'average_cost' => 50000,
            'total_value' => 400000,
        ]);

        // Create source documents across modules
        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'adjustment_number' => 'ADJ-202612-0001',
            'status' => AdjustmentStatus::Approved,
            'created_by' => $this->rootUser->id,
        ]);

        $transfer = StockTransfer::create([
            'business_id' => $this->business->id,
            'from_outlet_id' => $this->outletA->id,
            'to_outlet_id' => $this->outletB->id,
            'transfer_number' => 'TF-202612-0001',
            'status' => 'completed',
            'requested_by' => $this->rootUser->id,
        ]);

        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'po_number' => 'PO-202612-0001',
            'status' => 'received',
            'order_date' => now()->toDateString(),
            'total_amount' => 500000,
            'created_by' => $this->rootUser->id,
        ]);

        $receipt = GoodsReceipt::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'purchase_order_id' => $po->id,
            'receipt_number' => 'GR-202612-0001',
            'received_at' => now(),
            'status' => 'completed',
            'received_by' => $this->rootUser->id,
        ]);

        $posTx = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'channel' => SalesChannelEnum::POS->value,
            'transaction_number' => 'TRX-POS-0001',
            'transaction_date' => now(),
            'total' => 25000,
            'payment_status' => 'paid',
            'status' => 'completed',
        ]);

        $invoiceTx = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'channel' => SalesChannelEnum::Wholesale->value,
            'transaction_number' => 'TRX-WS-0001',
            'transaction_date' => now(),
            'total' => 100000,
            'payment_status' => 'paid',
            'status' => 'completed',
        ]);

        TransactionInvoice::create([
            'transaction_id' => $invoiceTx->id,
            'invoice_number' => 'INV-202612-0001',
            'invoice_date' => now()->toDateString(),
            'created_by' => $this->rootUser->id,
        ]);

        // Create 8 movements on Outlet A (newest first) + 1 on Outlet B
        $refs = [
            [$adjustment, InventoryMovementType::AdjustmentIn, 10],
            [$transfer, InventoryMovementType::TransferOut, -2],
            [$receipt, InventoryMovementType::Purchase, 12],
            [$posTx, InventoryMovementType::Sale, -1],
            [$invoiceTx, InventoryMovementType::Sale, -3],
            [$adjustment, InventoryMovementType::AdjustmentIn, 2],
            [$adjustment, InventoryMovementType::AdjustmentIn, 1],
            [$adjustment, InventoryMovementType::AdjustmentIn, 1],
        ];

        foreach ($refs as $idx => [$ref, $type, $qty]) {
            InventoryMovement::create([
                'business_id' => $this->business->id,
                'outlet_id' => $this->outletA->id,
                'inventory_item_id' => $item->id,
                'movement_type' => $type->value,
                'qty_change' => $qty,
                'stock_before' => 10,
                'stock_after' => 10 + $qty,
                'unit_cost' => 50000,
                'total_cost' => abs($qty) * 50000,
                'reference_type' => get_class($ref),
                'reference_id' => $ref->id,
                'created_by' => $this->rootUser->id,
                'created_at' => now()->subMinutes(20 - $idx),
            ]);
        }

        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletB->id,
            'inventory_item_id' => $item->id,
            'movement_type' => InventoryMovementType::TransferIn->value,
            'qty_change' => 2,
            'stock_before' => 6,
            'stock_after' => 8,
            'unit_cost' => 50000,
            'total_cost' => 100000,
            'reference_type' => StockTransfer::class,
            'reference_id' => $transfer->id,
            'created_by' => $this->rootUser->id,
            'created_at' => now(),
        ]);

        // 1. Detail show on item ID (selects Outlet B alphabetically first: Cabang Bandung, or requested Outlet A)
        $showResp = $this->actingAs($this->rootUser, 'business')
            ->getJson("http://{$this->appDomain}/inventories/items/{$item->id}?outlet_id={$this->outletA->id}&per_page=5")
            ->assertOk();

        $showResp->assertJsonMissingPath('chart');
        $showResp->assertJsonPath('item.sku', 'SKU-MATCHA');
        $showResp->assertJsonCount(2, 'outlets');
        $showResp->assertJsonPath('active_outlet_id', $this->outletA->id);
        $showResp->assertJsonPath('total_stock', 28);
        $showResp->assertJsonPath('movements.total', 8);
        $showResp->assertJsonPath('movements.last_page', 2);
        $showResp->assertJsonCount(5, 'movements.data');

        // Page 2 via dedicated movements endpoint
        $page2Resp = $this->actingAs($this->rootUser, 'business')
            ->getJson("http://{$this->appDomain}/inventories/items/{$item->id}/movements?outlet_id={$this->outletA->id}&page=2&per_page=5")
            ->assertOk();

        $page2Resp->assertJsonPath('current_page', 2);
        $page2Resp->assertJsonCount(3, 'data');

        // Verify source_document links across page 1 & page 2
        $allMovements = array_merge($showResp->json('movements.data'), $page2Resp->json('data'));
        $docsByLabel = collect($allMovements)->pluck('source_document', 'source_document.label');

        $this->assertStringContainsString('/inventories/adjustments?open='.$adjustment->id, $docsByLabel['ADJ-202612-0001']['url']);
        $this->assertStringContainsString('/inventories/transfers?open='.$transfer->id, $docsByLabel['TF-202612-0001']['url']);
        $this->assertStringContainsString('/inventories/purchases?open='.$po->id, $docsByLabel['GR-202612-0001']['url']);
        $this->assertStringContainsString('/transactions/direct-sales?open='.$posTx->id, $docsByLabel['TRX-POS-0001']['url']);
        $this->assertStringContainsString('/transactions/invoices?open='.$invoiceTx->id, $docsByLabel['INV-202612-0001']['url']);
    }

    public function test_non_root_user_outlet_isolation_and_source_document_permission_gating(): void
    {
        $item = $this->createTrackedItem('Gula Pasir', 'SKU-GULA');

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 15,
            'minimum_stock' => 5,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletB->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 99,
            'minimum_stock' => 5,
        ]);

        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'adjustment_number' => 'ADJ-202612-9999',
            'status' => AdjustmentStatus::Approved,
            'created_by' => $this->rootUser->id,
        ]);

        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $item->id,
            'movement_type' => InventoryMovementType::AdjustmentIn->value,
            'qty_change' => 15,
            'stock_before' => 0,
            'stock_after' => 15,
            'reference_type' => StockAdjustment::class,
            'reference_id' => $adjustment->id,
            'created_by' => $this->rootUser->id,
            'created_at' => now(),
        ]);

        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff Jakarta',
            'email' => 'jkt_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);
        $staff->outlets()->attach($this->outletA->id);

        setPermissionsTeamId($this->business->id);
        Permission::findOrCreate(PermissionEnum::INVENTORY_VIEW->value, 'business');
        $staff->givePermissionTo(PermissionEnum::INVENTORY_VIEW->value);

        // Staff only sees Outlet A (15), never Outlet B (99)
        $indexResp = $this->actingAs($staff, 'business')
            ->get("http://{$this->appDomain}/inventories/items");
        $indexResp->assertOk();
        $indexResp->assertInertia(fn ($page) => $page
            ->where('stocks.data.0.current_stock', fn ($v) => (float) $v === 15.0)
        );

        // Show only exposes Outlet A, and document link url is null without inventory.adjust.view
        $showResp = $this->actingAs($staff, 'business')
            ->getJson("http://{$this->appDomain}/inventories/items/{$item->id}")
            ->assertOk();

        $showResp->assertJsonCount(1, 'outlets');
        $showResp->assertJsonPath('outlets.0.outlet_id', $this->outletA->id);
        $showResp->assertJsonPath('movements.data.0.source_document.label', 'ADJ-202612-9999');
        $showResp->assertJsonPath('movements.data.0.source_document.url', null);

        // Requesting movements of unauthorized Outlet B returns 403
        $this->actingAs($staff, 'business')
            ->getJson("http://{$this->appDomain}/inventories/items/{$item->id}/movements?outlet_id={$this->outletB->id}")
            ->assertForbidden();

        // ExportStockJob enforces outlet isolation
        $exportJob = new ExportStockJob($staff, $this->business->id, [], false);
        $exportedRows = $exportJob->getQuery()->get();
        $this->assertCount(1, $exportedRows);
        $this->assertEquals('Cabang Jakarta', $exportedRows->first()->outlet_name);
    }

    public function test_export_pdf_list_and_movement_pdf_endpoints_succeed(): void
    {
        $item = $this->createTrackedItem('Susu UHT Full Cream', 'SKU-SUSU');

        $balanceA = InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 12,
            'minimum_stock' => 4,
            'average_cost' => 18000,
            'last_purchase_cost' => 19000,
            'total_value' => 216000,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletB->id,
            'inventory_item_id' => $item->id,
            'current_stock' => 5,
            'minimum_stock' => 4,
            'average_cost' => 18000,
            'total_value' => 90000,
        ]);

        $adjustment = StockAdjustment::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'adjustment_number' => 'ADJ-202612-1111',
            'status' => AdjustmentStatus::Approved,
            'created_by' => $this->rootUser->id,
        ]);

        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $item->id,
            'movement_type' => InventoryMovementType::AdjustmentIn->value,
            'qty_change' => 12,
            'stock_before' => 0,
            'stock_after' => 12,
            'unit_cost' => 18000,
            'reference_type' => StockAdjustment::class,
            'reference_id' => $adjustment->id,
            'created_by' => $this->rootUser->id,
            'created_at' => now(),
        ]);

        $pdfMulti = $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items/export-pdf-list");
        $pdfMulti->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfMulti->headers->get('content-type'));

        $pdfSingle = $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items/export-pdf-list?outlet_id={$this->outletA->id}");
        $pdfSingle->assertOk();

        $pdfMovements = $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items/{$balanceA->id}/export-pdf");
        $pdfMovements->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfMovements->headers->get('content-type'));

        // Verify Blade PDF list separates SKU and Nama Barang columns with updated colspans
        $renderedHtml = view('pdf.inventory.stock-list', [
            'business' => $this->business,
            'outlet' => null,
            'stocks' => [[
                'sku' => 'SKU-SUSU',
                'item_name' => 'Susu UHT Full Cream',
                'item_type' => 'variant_sku',
                'category_name' => 'Minuman',
                'outlet_count' => 2,
                'out_of_stock_outlets_count' => 0,
                'low_stock_outlets_count' => 0,
                'current_stock' => 17,
                'current_stock_formatted' => '17',
                'minimum_stock' => 4,
                'minimum_stock_formatted' => '4',
                'uom' => 'PCS',
                'last_purchase_cost' => 19000,
                'average_cost' => 18000,
                'total_value' => 306000,
            ]],
            'canViewCost' => true,
            'isMultiOutletMode' => true,
        ])->render();

        $this->assertStringContainsString('<th>SKU</th>', $renderedHtml);
        $this->assertStringContainsString('<th>Nama Barang</th>', $renderedHtml);
        $this->assertStringNotContainsString('Nama Barang &amp; SKU', $renderedHtml);
        $this->assertStringContainsString('colspan="8" class="text-right">Total Nilai Stok', $renderedHtml);
    }

    public function test_index_query_count_remains_constant_between_3_and_12_items(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $item = $this->createTrackedItem("Barang A{$i}", "SKU-A{$i}");
            InventoryBalance::create([
                'business_id' => $this->business->id,
                'outlet_id' => $this->outletA->id,
                'inventory_item_id' => $item->id,
                'current_stock' => 10,
                'minimum_stock' => 2,
            ]);
            InventoryBalance::create([
                'business_id' => $this->business->id,
                'outlet_id' => $this->outletB->id,
                'inventory_item_id' => $item->id,
                'current_stock' => 5,
                'minimum_stock' => 2,
            ]);
        }

        // Warm session/auth
        $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items")
            ->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items")
            ->assertOk();
        $queriesWith3 = count(DB::getQueryLog());
        DB::disableQueryLog();

        for ($i = 4; $i <= 12; $i++) {
            $item = $this->createTrackedItem("Barang B{$i}", "SKU-B{$i}");
            InventoryBalance::create([
                'business_id' => $this->business->id,
                'outlet_id' => $this->outletA->id,
                'inventory_item_id' => $item->id,
                'current_stock' => 10,
                'minimum_stock' => 2,
            ]);
            InventoryBalance::create([
                'business_id' => $this->business->id,
                'outlet_id' => $this->outletB->id,
                'inventory_item_id' => $item->id,
                'current_stock' => 5,
                'minimum_stock' => 2,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->rootUser, 'business')
            ->get("http://{$this->appDomain}/inventories/items")
            ->assertOk();
        $queriesWith12 = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($queriesWith3, $queriesWith12);
    }
}
