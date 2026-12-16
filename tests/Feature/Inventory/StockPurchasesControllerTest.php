<?php

namespace Tests\Feature\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\FeatureEnum;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\Inventory\ExportPurchaseOrderJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseReturn;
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
use App\Services\App\Inventory\PurchaseReturnService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StockPurchasesControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

    protected InventoryItem $item;

    protected Supplier $supplier;

    protected Uom $uomPcs;

    protected Uom $uomBox;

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
                    FeatureEnum::PURCHASE_ORDER->value,
                ],
            ]
        );

        $this->business = Business::create([
            'name' => 'Purchasing Test Business',
            'owner_name' => 'Owner',
            'email' => 'purchasing_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::PURCHASE_ORDER->value,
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
            'name' => 'Outlet Store',
            'is_active' => true,
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Purchasing Manager',
            'email' => 'purchasing_mgr_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->user->outlets()->attach($this->outlet->id);

        setPermissionsTeamId($this->business->id);

        $permissions = [
            PermissionEnum::PURCHASE_VIEW->value,
            PermissionEnum::PURCHASE_CREATE->value,
            PermissionEnum::PURCHASE_CREATE_DIRECT->value,
            PermissionEnum::PURCHASE_UPDATE->value,
            PermissionEnum::PURCHASE_DELETE->value,
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
            $this->user->givePermissionTo($perm);
        }

        $this->uomPcs = Uom::where('code', 'Pcs')->first() ?? Uom::first();
        $this->uomBox = Uom::where('code', 'Box')->first() ?? Uom::first();

        $this->item = InventoryItem::firstOrCreate([
            'business_id' => $this->business->id,
        ], [
            'name' => 'Biji Kopi Arabika',
            'sku' => 'SKU-KOPI-01',
            'item_type' => 'raw_material',
            'uom_id' => $this->uomPcs->id,
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $this->supplier = Supplier::create([
            'business_id' => $this->business->id,
            'name' => 'Pemasok Kopi Nusantara',
            'phone' => '081233334444',
            'status' => 'active',
        ]);
    }

    public function test_user_can_view_purchases_index_with_date_preset(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/purchases?preset=this_month");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Inventory/Purchase/Index')
            ->has('purchases.data')
            ->has('suppliers')
            ->has('outlets')
            ->has('params')
        );
    }

    public function test_user_can_create_draft_purchase_order_with_line_discounts(): void
    {
        $payload = [
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'reference_number' => 'INV-SUPP-999',
            'order_date' => now()->format('Y-m-d'),
            'notes' => 'Harap dikirim pagi hari',
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'uom_id' => $this->uomBox->id,
                    'qty_ordered' => 5,
                    'purchase_price' => 50000,
                    'discount_amount' => 10000,
                    'tax_amount' => 5000,
                    'conversion_factor' => 10.0,
                ],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases", $payload);

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, 'Purchase Order berhasil dibuat dan diproses menjadi pesanan aktif.');

        // Web store() forces non-draft active PO (drafts live in Pusat Draf Dokumen).
        $this->assertDatabaseHas('purchase_orders', [
            'business_id' => $this->business->id,
            'reference_number' => 'INV-SUPP-999',
            'status' => PurchaseOrderStatus::Ordered->value,
            'total_amount' => 245000, // (5 * 50,000) - 10,000 + 5,000
        ]);
    }

    public function test_user_can_create_direct_purchase_with_instant_goods_receipt(): void
    {
        $payload = [
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'reference_number' => 'DIRECT-REF-01',
            'delivery_order_number' => 'SJ-LANGSUNG-01',
            'order_date' => now()->format('Y-m-d'),
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'uom_id' => $this->uomPcs->id,
                    'qty_ordered' => 10,
                    'purchase_price' => 15000,
                    'discount_amount' => 5000,
                    'tax_amount' => 0,
                    'conversion_factor' => 1.0,
                ],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/direct", $payload);

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $po = PurchaseOrder::where('business_id', $this->business->id)
            ->where('reference_number', 'DIRECT-REF-01')
            ->first();

        $this->assertNotNull($po);
        $this->assertEquals(PurchaseOrderStatus::Received, $po->status);
        $this->assertCount(1, $po->goodsReceipts);

        $balance = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(10, $balance->current_stock);
    }

    public function test_direct_purchase_succeeds_even_when_supervision_is_enabled(): void
    {
        $this->business->settings = [
            'inventory_sod' => [
                'enabled' => true,
                'allow_owner_bypass' => false,
            ],
        ];
        $this->business->save();

        $payload = [
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'reference_number' => 'DIRECT-SOD-01',
            'delivery_order_number' => 'SJ-SOD-01',
            'order_date' => now()->format('Y-m-d'),
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'uom_id' => $this->uomPcs->id,
                    'qty_ordered' => 5,
                    'purchase_price' => 12000,
                    'discount_amount' => 0,
                    'tax_amount' => 0,
                    'conversion_factor' => 1.0,
                ],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/direct", $payload);

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $po = PurchaseOrder::where('business_id', $this->business->id)
            ->where('reference_number', 'DIRECT-SOD-01')
            ->first();

        $this->assertNotNull($po);
        $this->assertEquals(PurchaseOrderStatus::Received, $po->status);
    }

    public function test_user_can_receive_items_via_goods_receipt(): void
    {
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-RECEIVE-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Ordered,
            'total_amount' => 100000,
            'created_by' => $this->user->id,
        ]);

        $poItem = $po->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uomBox->id,
            'qty_ordered' => 2,
            'purchase_price' => 50000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'subtotal' => 100000,
        ]);

        $receivePayload = [
            'delivery_order_number' => 'DO-RECEIVE-99',
            'items' => [
                [
                    'purchase_order_item_id' => $poItem->id,
                    'qty_received' => 2,
                    'conversion_factor' => 12.0, // 1 Box = 12 Pcs
                ],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/receive", $receivePayload);

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $po->refresh();
        $this->assertEquals(PurchaseOrderStatus::Received, $po->status);

        $receipt = GoodsReceipt::where('purchase_order_id', $po->id)->first();
        $this->assertNotNull($receipt);
        $this->assertEquals('DO-RECEIVE-99', $receipt->delivery_order_number);
        $this->assertEquals(24, $receipt->items->first()->received_inventory_qty);

        // Check stock
        $balance = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(24, $balance->current_stock);
    }

    public function test_user_can_void_goods_receipt(): void
    {
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-VOID-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Ordered,
            'total_amount' => 50000,
            'created_by' => $this->user->id,
        ]);

        $poItem = $po->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uomPcs->id,
            'qty_ordered' => 5,
            'purchase_price' => 10000,
            'subtotal' => 50000,
        ]);

        // Receive
        app(GoodsReceiptService::class)->createReceipt($po, [
            'delivery_order_number' => 'DO-TO-VOID',
            'items' => [
                ['purchase_order_item_id' => $poItem->id, 'qty_received' => 5, 'conversion_factor' => 1.0],
            ],
        ], $this->user);

        $receipt = GoodsReceipt::where('purchase_order_id', $po->id)->firstOrFail();
        $this->assertEquals(PurchaseOrderStatus::Received, $po->refresh()->status);

        // Void receipt
        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/receipts/{$receipt->id}/void", [
                'reason' => 'Salah terima barang',
            ]);

        $response->assertRedirect();
        $this->assertEquals(GoodsReceiptStatus::Voided, $receipt->refresh()->status);
        $this->assertEquals(PurchaseOrderStatus::Ordered, $po->refresh()->status);

        $balance = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(0, $balance->current_stock);
    }

    public function test_user_can_create_and_void_purchase_return(): void
    {
        // Berikan saldo awal 20 pcs
        app(InventoryCostingService::class)->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->item,
            qty: 20,
            unitCost: 10000,
            movementType: InventoryMovementType::Adjustment,
            reference: $this->supplier,
            description: 'Stok awal',
            user: $this->user
        );

        $payload = [
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'return_date' => now()->format('Y-m-d'),
            'reason' => 'Barang rusak saat transit',
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'uom_id' => $this->uomPcs->id,
                    'return_purchase_qty' => 5,
                    'conversion_factor' => 1.0,
                    'unit_cost' => 10000,
                ],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/returns", $payload);

        $response->assertRedirect();

        $return = PurchaseReturn::where('business_id', $this->business->id)->first();
        $this->assertNotNull($return);
        $this->assertEquals(PurchaseReturnStatus::Completed, $return->status);
        $this->assertEquals(50000, $return->total_return_amount);

        // Stok sisa 15
        $balance = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(15, $balance->current_stock);

        // Void return
        $voidResponse = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/returns/{$return->id}/void", [
                'reason' => 'Batal retur',
            ]);

        $voidResponse->assertRedirect();
        $this->assertEquals(PurchaseReturnStatus::Voided, $return->refresh()->status);

        // Stok kembali 20
        $balance->refresh();
        $this->assertEquals(20, $balance->current_stock);
    }

    public function test_user_can_fetch_on_demand_po_detail_json(): void
    {
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-DETAIL-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Draft,
            'total_amount' => 10000,
            'created_by' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/inventories/purchases/{$po->id}");

        $response->assertStatus(200);
        $response->assertJsonPath('id', $po->id);
        $response->assertJsonPath('po_number', 'PO-DETAIL-01');
    }

    public function test_user_can_download_purchase_order_pdf(): void
    {
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-PDF-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Draft,
            'total_amount' => 50000,
            'created_by' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/purchases/{$po->id}/pdf");

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/pdf');
    }

    public function test_user_can_download_goods_receipt_pdf(): void
    {
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-GR-PDF-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Ordered,
            'total_amount' => 50000,
            'created_by' => $this->user->id,
        ]);

        $poItem = $po->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uomPcs->id,
            'qty_ordered' => 5,
            'purchase_price' => 10000,
            'subtotal' => 50000,
        ]);

        $receipt = app(GoodsReceiptService::class)->createReceipt($po, [
            'delivery_order_number' => 'SJ-PDF-01',
            'items' => [
                ['purchase_order_item_id' => $poItem->id, 'qty_received' => 5, 'conversion_factor' => 1.0],
            ],
        ], $this->user);

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/purchases/receipts/{$receipt->id}/pdf");

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/pdf');
    }

    public function test_user_can_download_purchase_return_pdf(): void
    {
        $return = PurchaseReturn::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'return_number' => 'PR-PDF-01',
            'return_date' => now()->format('Y-m-d'),
            'reason' => 'Barang rusak',
            'status' => PurchaseReturnStatus::Completed,
            'total_return_amount' => 50000,
            'created_by' => $this->user->id,
        ]);

        $return->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uomPcs->id,
            'return_purchase_qty' => 5,
            'conversion_factor' => 1.0,
            'return_inventory_qty' => 5,
            'unit_cost' => 10000,
            'subtotal' => 50000,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/purchases/returns/{$return->id}/pdf");

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/pdf');
    }

    public function test_user_can_trigger_async_csv_export(): void
    {
        Queue::fake();

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/inventories/purchases/export-csv?preset=this_month");

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value);

        Queue::assertPushed(ExportPurchaseOrderJob::class);
    }

    public function test_user_can_void_entire_purchase_order_and_lock_status(): void
    {
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-VOID-ALL-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Ordered,
            'total_amount' => 100000,
            'created_by' => $this->user->id,
        ]);

        $poItem = $po->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uomPcs->id,
            'qty_ordered' => 10,
            'purchase_price' => 10000,
            'subtotal' => 100000,
        ]);

        // Receive goods
        app(GoodsReceiptService::class)->createReceipt($po, [
            'delivery_order_number' => 'SJ-VOID-ALL',
            'items' => [
                ['purchase_order_item_id' => $poItem->id, 'qty_received' => 10, 'conversion_factor' => 1.0],
            ],
        ], $this->user);

        $po->refresh();
        $this->assertEquals(PurchaseOrderStatus::Received, $po->status);

        // Void PO
        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/void");

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $po->refresh();
        $this->assertEquals(PurchaseOrderStatus::Cancelled, $po->status);

        // Verify that all receipts are voided
        $this->assertEquals(0, $po->goodsReceipts()->where('status', GoodsReceiptStatus::Completed)->count());
        $this->assertEquals(1, $po->goodsReceipts()->where('status', GoodsReceiptStatus::Voided)->count());

        // Verify that attempting to receive on a Cancelled PO aborts with 403
        $this->expectException(HttpException::class);
        app(GoodsReceiptService::class)->createReceipt($po, [
            'delivery_order_number' => 'SJ-FAIL',
            'items' => [
                ['purchase_order_item_id' => $poItem->id, 'qty_received' => 5, 'conversion_factor' => 1.0],
            ],
        ], $this->user);
    }

    public function test_voiding_goods_receipt_with_active_return_redirects_back_with_flash_error(): void
    {
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-WITH-RETURN-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Ordered,
            'total_amount' => 100000,
            'created_by' => $this->user->id,
        ]);

        $poItem = $po->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uomPcs->id,
            'qty_ordered' => 10,
            'purchase_price' => 10000,
            'subtotal' => 100000,
        ]);

        // Receive goods
        $receipt = app(GoodsReceiptService::class)->createReceipt($po, [
            'delivery_order_number' => 'SJ-WITH-RETURN',
            'items' => [
                ['purchase_order_item_id' => $poItem->id, 'qty_received' => 10, 'conversion_factor' => 1.0],
            ],
        ], $this->user);

        $receiptItem = $receipt->items()->first();

        // Create return
        app(PurchaseReturnService::class)->createReturn([
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'purchase_order_id' => $po->id,
            'return_date' => now()->format('Y-m-d'),
            'reason' => 'Barang cacat',
            'items' => [
                [
                    'goods_receipt_item_id' => $receiptItem->id,
                    'inventory_item_id' => $this->item->id,
                    'uom_id' => $this->uomPcs->id,
                    'return_purchase_qty' => 2,
                    'conversion_factor' => 1.0,
                ],
            ],
        ], $this->user);

        // Attempt to void receipt via HTTP request
        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/receipts/{$receipt->id}/void");

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::FAILED->value);
        $flashError = session(FlashDataVariable::FAILED->value);
        $this->assertStringContainsString('riwayat retur aktif', $flashError);
        $this->assertStringContainsString('Silakan batalkan (void) retur terlebih dahulu', $flashError);

        // Receipt status must still be completed
        $this->assertEquals(GoodsReceiptStatus::Completed, $receipt->refresh()->status);
    }

    public function test_user_can_order_draft_po_with_purchase_update_in_flexible_mode(): void
    {
        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-ORDER-FLEX-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Draft,
            'total_amount' => 50000,
            'created_by' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/order");

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value);
        $this->assertEquals(PurchaseOrderStatus::Ordered, $po->fresh()->status);
    }

    public function test_user_without_purchase_validate_cannot_order_po_when_supervision_is_enabled(): void
    {
        $this->business->settings = [
            'inventory_sod' => [
                'enabled' => true,
                'allow_owner_bypass' => false,
            ],
        ];
        $this->business->save();

        $po = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-ORDER-SUP-01',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Draft,
            'total_amount' => 50000,
            'created_by' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/order");

        $response->assertForbidden();
        $this->assertEquals(PurchaseOrderStatus::Draft, $po->fresh()->status);
    }

    public function test_user_without_purchase_create_direct_cannot_create_direct_purchase(): void
    {
        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff PO Only',
            'email' => 'staff_po_only_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $staff->outlets()->attach($this->outlet->id);
        setPermissionsTeamId($this->business->id);
        $staff->givePermissionTo([
            PermissionEnum::PURCHASE_VIEW->value,
            PermissionEnum::PURCHASE_CREATE->value,
        ]);

        $payload = [
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->format('Y-m-d'),
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'uom_id' => $this->uomPcs->id,
                    'qty_ordered' => 2,
                    'purchase_price' => 10000,
                ],
            ],
        ];

        $response = $this->actingAs($staff, 'business')
            ->postJson("http://{$this->appDomain}/inventories/purchases/direct", $payload);

        $response->assertForbidden();
        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_two_step_approval_workflow_with_sod_and_rejected_revision(): void
    {
        $this->business->settings = [
            'inventory_sod' => [
                'enabled' => true,
                'allow_owner_bypass' => false,
                'rules' => [
                    'purchase_order_approval' => true,
                    'purchase_order_receive' => true,
                ],
            ],
        ];
        $this->business->save();

        // Give creator validate permission too so we verify SoD blocks self-approval
        Permission::firstOrCreate(['name' => PermissionEnum::PURCHASE_VALIDATE->value, 'guard_name' => 'business']);
        $this->user->givePermissionTo(PermissionEnum::PURCHASE_VALIDATE->value);

        $supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Purchasing Supervisor',
            'email' => 'purchasing_sup_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $supervisor->outlets()->attach($this->outlet->id);
        setPermissionsTeamId($this->business->id);
        $supervisor->givePermissionTo([
            PermissionEnum::PURCHASE_VIEW->value,
            PermissionEnum::PURCHASE_UPDATE->value,
            PermissionEnum::PURCHASE_VALIDATE->value,
        ]);

        // 1. Create & submit PO under supervision -> PendingApproval
        $payload = [
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'reference_number' => 'SOD-PO-01',
            'order_date' => now()->format('Y-m-d'),
            'submit_action' => 'submit',
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'uom_id' => $this->uomPcs->id,
                    'qty_ordered' => 5,
                    'purchase_price' => 20000,
                ],
            ],
        ];

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases", $payload)
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $po = PurchaseOrder::where('business_id', $this->business->id)
            ->where('reference_number', 'SOD-PO-01')
            ->firstOrFail();

        $this->assertEquals(PurchaseOrderStatus::PendingApproval, $po->status);
        $this->assertTrue($po->requires_approval);

        // 2. Creator cannot self-approve (SoD Point 1)
        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/approve")
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::FAILED->value);
        $this->assertEquals(PurchaseOrderStatus::PendingApproval, $po->fresh()->status);

        // 3. Supervisor rejects with reason -> Rejected
        $this->actingAs($supervisor, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/reject", [
                'reason' => 'Harga perlu dikonfirmasi ulang',
            ])
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $po->refresh();
        $this->assertEquals(PurchaseOrderStatus::Rejected, $po->status);
        $this->assertEquals($supervisor->id, $po->rejected_by);
        $this->assertEquals('Harga perlu dikonfirmasi ulang', $po->rejection_reason);

        // 4. Creator revises rejected PO & resubmits -> PendingApproval (rejection metadata cleared)
        $payload['items'][0]['purchase_price'] = 18000;
        $this->actingAs($this->user, 'business')
            ->put("http://{$this->appDomain}/inventories/purchases/{$po->id}", $payload)
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $po->refresh();
        $this->assertEquals(PurchaseOrderStatus::PendingApproval, $po->status);
        $this->assertNull($po->rejected_by);
        $this->assertNull($po->rejection_reason);

        // 5. Supervisor approves -> Ordered
        $this->actingAs($supervisor, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/approve")
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $po->refresh();
        $this->assertEquals(PurchaseOrderStatus::Ordered, $po->status);
        $this->assertEquals($supervisor->id, $po->approved_by);
        $this->assertNotNull($po->approved_at);

        // 6. Creator cannot receive goods on own PO (SoD Point 2)
        $poItem = $po->items()->firstOrFail();
        $receivePayload = [
            'delivery_order_number' => 'SJ-SOD-01',
            'received_at' => now()->format('Y-m-d'),
            'items' => [
                [
                    'purchase_order_item_id' => $poItem->id,
                    'qty_received' => 5,
                    'conversion_factor' => 1.0,
                ],
            ],
        ];

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/receive", $receivePayload)
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::FAILED->value);
        $this->assertEquals(PurchaseOrderStatus::Ordered, $po->fresh()->status);

        // 7. Different staff receives goods -> Received (Selesai)
        $this->actingAs($supervisor, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/{$po->id}/receive", $receivePayload)
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $this->assertEquals(PurchaseOrderStatus::Received, $po->fresh()->status);
    }

    public function test_goods_receipt_tracks_last_purchase_and_void_reconciles_history(): void
    {
        // GR 1: Box (factor 12) @ Rp 120.000 -> base cost = 10.000
        $po1 = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-HIST-01',
            'order_date' => now()->subDays(2)->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Ordered,
            'total_amount' => 120000,
            'created_by' => $this->user->id,
        ]);

        $poItem1 = $po1->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uomBox->id,
            'qty_ordered' => 1,
            'purchase_price' => 120000,
            'subtotal' => 120000,
            'conversion_factor' => 12.0,
        ]);

        app(GoodsReceiptService::class)->createReceipt($po1, [
            'delivery_order_number' => 'SJ-HIST-01',
            'received_at' => now()->subDays(2),
            'items' => [
                ['purchase_order_item_id' => $poItem1->id, 'qty_received' => 1, 'conversion_factor' => 12.0],
            ],
        ], $this->user);

        // Non-purchase incoming stock (Adjustment) updates last_cost, NOT last_purchase_cost
        app(InventoryCostingService::class)->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->item,
            qty: 2,
            unitCost: 25000,
            movementType: InventoryMovementType::AdjustmentIn,
            user: $this->user
        );

        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->item->id)
            ->firstOrFail();

        $this->assertEquals(25000.0, (float) $balance->last_cost);
        $this->assertEquals(10000.0, (float) $balance->last_purchase_cost);
        $this->assertNotNull($balance->last_purchased_at);

        // GR 2: Pcs (factor 1) @ Rp 15.000
        $po2 = PurchaseOrder::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'po_number' => 'PO-HIST-02',
            'order_date' => now()->format('Y-m-d'),
            'status' => PurchaseOrderStatus::Ordered,
            'total_amount' => 15000,
            'created_by' => $this->user->id,
        ]);

        $poItem2 = $po2->items()->create([
            'inventory_item_id' => $this->item->id,
            'uom_id' => $this->uomPcs->id,
            'qty_ordered' => 1,
            'purchase_price' => 15000,
            'subtotal' => 15000,
            'conversion_factor' => 1.0,
        ]);

        $receipt2 = app(GoodsReceiptService::class)->createReceipt($po2, [
            'delivery_order_number' => 'SJ-HIST-02',
            'received_at' => now(),
            'items' => [
                ['purchase_order_item_id' => $poItem2->id, 'qty_received' => 1, 'conversion_factor' => 1.0],
            ],
        ], $this->user);

        $balance->refresh();
        $this->assertEquals(15000.0, (float) $balance->last_purchase_cost);
        $this->assertDatabaseHas('supplier_inventory_items', [
            'supplier_id' => $this->supplier->id,
            'inventory_item_id' => $this->item->id,
            'last_purchase_price' => 15000,
            'last_purchase_uom_id' => $this->uomPcs->id,
            'last_conversion_factor' => 1,
            'last_purchase_base_price' => 15000,
        ]);

        // Void GR 2 -> reconciles back to GR 1 (10.000 base / 120.000 Box)
        app(GoodsReceiptService::class)->voidReceipt($receipt2, $this->user, 'Salah input harga');

        $balance->refresh();
        $this->assertEquals(10000.0, (float) $balance->last_purchase_cost);
        $this->assertDatabaseHas('supplier_inventory_items', [
            'supplier_id' => $this->supplier->id,
            'inventory_item_id' => $this->item->id,
            'last_purchase_price' => 120000,
            'last_purchase_uom_id' => $this->uomBox->id,
            'last_conversion_factor' => 12,
            'last_purchase_base_price' => 10000,
        ]);
    }

    public function test_search_items_and_last_prices_respect_inventory_view_cost_permission(): void
    {
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->item->id,
            'current_stock' => 10,
            'average_cost' => 10000,
            'last_purchase_cost' => 9500,
            'last_purchased_at' => now(),
            'total_value' => 100000,
        ]);

        DB::table('supplier_inventory_items')->insert([
            'supplier_id' => $this->supplier->id,
            'inventory_item_id' => $this->item->id,
            'last_purchase_price' => 114000,
            'last_purchase_uom_id' => $this->uomBox->id,
            'last_conversion_factor' => 12,
            'last_purchase_base_price' => 9500,
            'last_purchased_at' => now(),
        ]);

        // 1. User WITHOUT inventory.view_cost cannot see last_purchase_ref
        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/inventories/purchases/search-items?outlet_id={$this->outlet->id}&supplier_id={$this->supplier->id}")
            ->assertOk()
            ->assertJsonMissingPath('0.last_purchase_ref');

        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/inventories/purchases/last-prices?outlet_id={$this->outlet->id}&supplier_id={$this->supplier->id}&item_ids[]={$this->item->id}")
            ->assertOk()
            ->assertJsonPath('can_view_cost', false)
            ->assertJsonPath('prices', []);

        // 2. User WITH inventory.view_cost -> supplier priority & outlet fallback work
        $userWithCost = User::create([
            'business_id' => $this->business->id,
            'name' => 'Cost Viewer',
            'email' => 'cost_viewer_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $userWithCost->outlets()->attach($this->outlet->id);
        setPermissionsTeamId($this->business->id);
        Permission::firstOrCreate(['name' => PermissionEnum::INVENTORY_VIEW_COST->value, 'guard_name' => 'business']);
        $userWithCost->givePermissionTo([
            PermissionEnum::PURCHASE_VIEW->value,
            PermissionEnum::INVENTORY_VIEW_COST->value,
        ]);

        $searchRes = $this->actingAs($userWithCost, 'business')
            ->getJson("http://{$this->appDomain}/inventories/purchases/search-items?outlet_id={$this->outlet->id}&supplier_id={$this->supplier->id}")
            ->assertOk();

        $searchRes->assertJsonPath('0.last_purchase_ref.price', 114000);
        $searchRes->assertJsonPath('0.last_purchase_ref.uom_id', $this->uomBox->id);
        $searchRes->assertJsonPath('0.last_purchase_ref.conversion_factor', 12);
        $searchRes->assertJsonPath('0.last_purchase_ref.base_price', 9500);
        $searchRes->assertJsonPath('0.last_purchase_ref.source', 'supplier');

        // Without supplier_id -> falls back to outlet last_purchase_cost
        $outletRes = $this->actingAs($userWithCost, 'business')
            ->getJson("http://{$this->appDomain}/inventories/purchases/last-prices?outlet_id={$this->outlet->id}&item_ids[]={$this->item->id}")
            ->assertOk();

        $outletRes->assertJsonPath('can_view_cost', true);
        $outletRes->assertJsonPath("prices.{$this->item->id}.price", 9500);
        $outletRes->assertJsonPath("prices.{$this->item->id}.source", 'outlet');
    }

    public function test_purchase_order_and_direct_purchase_reject_untracked_items(): void
    {
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Non Tracked Product',
            'product_type' => 'basic',
            'track_inventory' => false,
            'has_variants' => false,
            'is_active' => true,
        ]);

        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'name' => 'Non Tracked Product',
            'sku' => 'SKU-UNTRACKED-01',
            'item_type' => 'variant_sku',
            'track_inventory' => false,
            'is_active' => true,
        ]);

        $untrackedItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'name' => 'Non Tracked Product',
            'uom_id' => $this->uomPcs->id,
            'is_active' => false,
        ]);

        $payload = [
            'outlet_id' => $this->outlet->id,
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->format('Y-m-d'),
            'items' => [
                [
                    'inventory_item_id' => $untrackedItem->id,
                    'uom_id' => $this->uomPcs->id,
                    'qty_ordered' => 2,
                    'purchase_price' => 10000,
                ],
            ],
        ];

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases", $payload)
            ->assertSessionHasErrors('items');

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/inventories/purchases/direct", $payload)
            ->assertSessionHasErrors('items');
    }
}
