<?php

declare(strict_types=1);

namespace Tests\Feature\Transactions;

use App\Contracts\Inventory\InventoryDeductionServiceInterface;
use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Events\Transaction\TransactionCompleted;
use App\Jobs\Transactions\ExportSalesInvoicesJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\Customer;
use App\Models\Master\PaymentMethod;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductPrice;
use App\Models\Master\ProductRecipeItem;
use App\Models\Master\RecipeVersion;
use App\Models\Outlet;
use App\Models\OutletSetting;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionPayment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\SalesInvoice\CreateSalesInvoiceService;
use App\Services\App\SalesInvoice\SalesInvoiceSettingResolver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SalesInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected string $appDomain;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected User $staff;

    protected Customer $customer;

    protected Product $product;

    protected ProductItem $productItem;

    protected InventoryItem $inventoryItem;

    protected PaymentMethod $paymentMethod;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.testing.page_paths' => [
            resource_path('js/Pages'),
            resource_path('js/Pages/App'),
        ]]);

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');
        SalesInvoiceSettingResolver::clearCache();

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );
        $type->update([
            'features' => array_values(array_unique(array_merge($type->features ?? [], [
                FeatureEnum::POS->value,
                FeatureEnum::SALES_INVOICE->value,
                FeatureEnum::CASH_FLOW->value,
                FeatureEnum::DOUBLE_AUTHORIZATION->value,
            ]))),
        ]);
        BusinessType::clearCache();

        $this->business = Business::create([
            'name' => 'Toko Grosir Nusantara',
            'owner_name' => 'Owner Grosir',
            'email' => 'grosir_'.uniqid().'@test.com',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SALES_INVOICE->value,
                    FeatureEnum::CASH_FLOW->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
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

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Gudang Pusat',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner Supervisor',
            'email' => 'owner_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $this->staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Admin Penjualan',
            'email' => 'admin_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);
        $this->staff->outlets()->attach($this->outlet->id);

        setPermissionsTeamId($this->business->id);
        $this->staff->givePermissionTo([
            PermissionEnum::SALES_INVOICE_VIEW->value,
            PermissionEnum::SALES_INVOICE_CREATE->value,
            PermissionEnum::SALES_INVOICE_UPDATE->value,
            PermissionEnum::SALES_INVOICE_DELETE->value,
            PermissionEnum::SALES_INVOICE_ISSUE->value,
            PermissionEnum::SALES_INVOICE_RECORD_PAYMENT->value,
            PermissionEnum::SALES_INVOICE_EDIT_DUE_DATE->value,
            PermissionEnum::SALES_INVOICE_OVERRIDE_PRICE->value,
            PermissionEnum::SALES_INVOICE_VOID->value,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'PT Maju Jaya',
            'phone' => '081200001234',
            'address' => 'Jl. Sudirman No. 10, Jakarta',
        ]);

        $uom = Uom::firstOrCreate(['name' => 'Box'], ['symbol' => 'Box', 'is_base' => true]);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Arabika Gayo',
            'code' => 'KOP-001',
            'product_type' => 'basic',
            'track_inventory' => true,
            'has_recipe' => false,
            'sellable' => true,
            'is_show' => true,
        ]);

        $this->productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'uom_id' => $uom->id,
            'item_type' => 'variant_sku',
            'name' => 'Kopi Arabika Gayo 1Kg',
            'sku' => 'KOP-001-1KG',
            'track_inventory' => true,
            'is_active' => true,
            'sellable' => true,
            'is_show' => true,
        ]);

        ProductPrice::create([
            'product_id' => $this->product->id,
            'product_item_id' => $this->productItem->id,
            'outlet_id' => null,
            'amount' => 100000,
        ]);

        $this->inventoryItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $this->productItem->id,
            'uom_id' => $uom->id,
            'name' => 'Kopi Arabika Gayo 1Kg',
            'is_active' => true,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->inventoryItem->id,
            'current_stock' => 20,
            'average_cost' => 60000,
        ]);

        $this->paymentMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Transfer Bank BCA',
            'type' => 'bank_transfer',
            'is_active' => true,
        ]);
    }

    public function test_index_renders_erp_invoices_and_bounded_query_count(): void
    {
        DB::enableQueryLog();
        $response = $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/invoices");
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Transactions/Invoices/Index')
            ->has('summary', fn ($s) => $s
                ->hasAll(['total_billed', 'total_paid', 'total_unpaid', 'total_overdue'])
            )
            ->has('transactions.data')
        );

        $this->assertLessThan(25, $queryCount);
    }

    public function test_lifecycle_draft_update_issue_partial_full_payment_pdf_and_void(): void
    {
        // 0. Per commit 20d21aea, HTTP store converts action=draft -> issue (drafts live in document_drafts)
        $storeDraftRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'invoice_date' => '2026-12-01',
                'due_date' => '2026-12-15',
                'payment_term' => 'credit',
                'payment_term_code' => 'net_14',
                'action' => 'draft',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 1,
                        'price' => 100000,
                    ],
                ],
            ]);
        $storeDraftRes->assertCreated();
        $this->assertSame(TransactionStatus::Completed->value, $storeDraftRes->json('data.status'));
        $this->assertEquals(19.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));

        // Reset balance back to 20 for full draft -> update -> issue -> payment -> pdf -> void lifecycle
        InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->inventoryItem->id)
            ->update(['current_stock' => 20, 'total_value' => 1200000]);

        // 1. Create Draft directly via service to exercise legacy update/issue endpoints
        $draftTx = app(CreateSalesInvoiceService::class)->execute(
            data: [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'invoice_date' => '2026-12-01',
                'due_date' => '2026-12-15',
                'payment_term' => 'credit',
                'payment_term_code' => 'net_14',
                'customer_po_number' => 'PO-CUST-88',
                'tax_mode' => 'exclusive',
                'tax_rate' => 11,
                'shipping_fee' => 15000,
                'other_fee' => 5000,
                'action' => 'draft',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 2,
                        'price' => 100000,
                    ],
                ],
            ],
            actor: $this->staff,
        );
        $txId = $draftTx->id;

        // Subtotal = 200,000, PPN 11% = 22,000, Shipping = 15,000, Other = 5,000 => Total = 242,000
        $this->assertEquals(242000.0, (float) $draftTx->total);
        $this->assertSame(TransactionStatus::Draft, $draftTx->status);
        // Stock should NOT be deducted while in draft
        $this->assertEquals(20.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));

        // 2. Update Draft (qty 3 => subtotal 300,000 + PPN 33,000 + 20,000 = 353,000)
        $updateRes = $this->actingAs($this->staff, 'business')
            ->putJson("http://{$this->appDomain}/transactions/invoices/{$txId}", [
                'customer_id' => $this->customer->id,
                'tax_mode' => 'exclusive',
                'tax_rate' => 11,
                'shipping_fee' => 15000,
                'other_fee' => 5000,
                'action' => 'draft',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 3,
                        'price' => 100000,
                    ],
                ],
            ]);

        $updateRes->assertOk();
        $this->assertEquals(353000.0, (float) $updateRes->json('data.total'));

        // 3. Issue Invoice (deducts 3 units => 17 left, assigns sequential INV/... number)
        $issueRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/issue");

        $issueRes->assertOk();
        $this->assertSame(TransactionStatus::Completed->value, $issueRes->json('data.status'));
        $invoiceNumber = (string) $issueRes->json('data.invoice.invoice_number');
        $this->assertStringStartsWith('INV/', $invoiceNumber);
        $this->assertEquals(17.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));

        $saleMovement = InventoryMovement::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->inventoryItem->id)
            ->where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->where('movement_type', InventoryMovementType::Sale)
            ->first();

        $this->assertNotNull($saleMovement);
        $this->assertEquals(-3.0, (float) $saleMovement->qty_change);
        $this->assertEquals(20.0, (float) $saleMovement->stock_before);
        $this->assertEquals(17.0, (float) $saleMovement->stock_after);
        $this->assertEquals(60000.0, (float) $saleMovement->unit_cost);
        $this->assertSame($this->staff->id, $saleMovement->created_by);
        $this->assertStringContainsString($invoiceNumber, (string) $saleMovement->description);

        $issuedTx = Transaction::with('items')->findOrFail($txId);
        $this->assertEquals(60000.0, (float) $issuedTx->items->first()->unit_cogs);
        $this->assertEquals(180000.0, (float) $issuedTx->items->first()->cogs_amount);

        // 4. Record Partial Payment (DP 153,000 -> balance_due = 200,000)
        $dpRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/payments", [
                'payment_method_id' => $this->paymentMethod->id,
                'amount' => 153000,
                'payment_reference' => 'TRF-DP-01',
            ]);

        $dpRes->assertOk();
        $this->assertSame(TransactionPaymentStatus::Partial->value, $dpRes->json('data.payment_status'));
        $this->assertEquals(200000.0, (float) $dpRes->json('data.balance_due'));
        $paymentId = $dpRes->json('data.payments.0.id');

        // 5. Overpayment must be rejected
        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/payments", [
                'payment_method_id' => $this->paymentMethod->id,
                'amount' => 250000,
            ])
            ->assertStatus(422);

        // 6. Full Settlement (200,000 -> Paid)
        $fullRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/payments", [
                'payment_method_id' => $this->paymentMethod->id,
                'amount' => 200000,
                'payment_reference' => 'TRF-FULL-02',
            ]);
        $fullRes->assertOk();
        $this->assertSame(TransactionPaymentStatus::Paid->value, $fullRes->json('data.payment_status'));
        $this->assertEquals(0.0, (float) $fullRes->json('data.balance_due'));

        // 7. Download 3 PDFs (Invoice, Delivery Note, Receipt)
        $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/invoices/{$txId}/pdf/invoice")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/invoices/{$txId}/pdf/delivery-note")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/invoices/{$txId}/payments/{$paymentId}/pdf/receipt")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // 8. Void Issued Invoice -> Stock must be restored back to 20
        $voidRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/void", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ]);

        $voidRes->assertOk();
        $this->assertSame(TransactionStatus::Void->value, $voidRes->json('data.status'));
        $this->assertEquals(20.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));

        $returnMovement = InventoryMovement::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->inventoryItem->id)
            ->where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->where('movement_type', InventoryMovementType::SaleReturn)
            ->first();

        $this->assertNotNull($returnMovement);
        $this->assertEquals(3.0, (float) $returnMovement->qty_change);
        $this->assertEquals(17.0, (float) $returnMovement->stock_before);
        $this->assertEquals(20.0, (float) $returnMovement->stock_after);
        $this->assertSame($this->staff->id, $returnMovement->created_by);
        $this->assertStringContainsString($invoiceNumber, (string) $returnMovement->description);
    }

    public function test_inclusive_tax_calculation_and_negative_stock_guard(): void
    {
        // Stock available = 20, request 25 -> blocked when allow_negative_stock = false
        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'tax_mode' => 'inclusive',
                'tax_rate' => 11,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 25,
                        'price' => 111000,
                    ],
                ],
            ])
            ->assertStatus(422);

        // Enable allow_negative_stock in centralized inventory settings
        $this->business->update([
            'settings' => [
                ...($this->business->settings ?? []),
                'inventory' => ['allow_negative_stock' => true],
            ],
        ]);
        $this->outlet->unsetRelation('business');
        SalesInvoiceSettingResolver::clearCache($this->outlet->id);

        $res = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'tax_mode' => 'inclusive',
                'tax_rate' => 11,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 25,
                        'price' => 111000,
                    ],
                ],
            ]);

        $res->assertCreated();
        // Inclusive: 25 * 111,000 = 2,775,000; tax = 2,775,000 * 11 / 111 = 275,000; grand total stays 2,775,000
        $this->assertEquals(2775000.0, (float) $res->json('data.total'));
        $this->assertEquals(275000.0, (float) $res->json('data.tax_amount'));
        $this->assertEquals(-5.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));
    }

    public function test_sod_approval_workflow_and_maker_checker_enforcement(): void
    {
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'sales_invoice', 'key' => 'require_approval'],
            ['value' => true]
        );
        SalesInvoiceSettingResolver::clearCache($this->outlet->id);

        // Staff tries to issue -> automatically routed to pending_approval
        $res = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 1,
                        'price' => 100000,
                    ],
                ],
            ]);

        $res->assertCreated();
        $txId = $res->json('data.id');
        $this->assertSame(TransactionStatus::PendingApproval->value, $res->json('data.status'));
        $this->assertTrue((bool) $res->json('data.invoice.requires_approval'));

        // Give staff approve permission -> Maker-Checker MUST still reject approving own invoice (403)
        $this->staff->givePermissionTo(PermissionEnum::SALES_INVOICE_APPROVE->value);
        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/approve")
            ->assertForbidden();

        // Owner/Supervisor approves -> Issued & stock deducted
        $approveRes = $this->actingAs($this->owner, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/approve");

        $approveRes->assertOk();
        $this->assertSame(TransactionStatus::Completed->value, $approveRes->json('data.status'));
        $this->assertEquals(19.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));
    }

    public function test_export_dispatches_queued_job_and_tenant_isolation_blocks_other_business(): void
    {
        Queue::fake();

        $this->actingAs($this->staff, 'business')
            ->getJson("http://{$this->appDomain}/transactions/invoices/export")
            ->assertOk();

        Queue::assertPushed(ExportSalesInvoicesJob::class);

        // Tenant isolation test
        $otherBusiness = Business::create([
            'name' => 'Competitor Corp',
            'owner_name' => 'Other',
            'email' => 'other_'.uniqid().'@test.com',
            'phone' => '081111111111',
            'status' => 'active',
            'business_type_id' => $this->business->business_type_id,
        ]);
        $otherOutlet = Outlet::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other Outlet',
            'is_active' => true,
        ]);
        $otherTx = Transaction::create([
            'business_id' => $otherBusiness->id,
            'outlet_id' => $otherOutlet->id,
            'channel' => 'wholesale',
            'type' => 'invoice',
            'transaction_number' => 'TRX/OTHER/0001',
            'transaction_date' => now(),
            'total' => 50000,
            'balance_due' => 50000,
            'status' => TransactionStatus::Completed->value,
            'payment_status' => TransactionPaymentStatus::Unpaid->value,
        ]);

        $this->actingAs($this->staff, 'business')
            ->getJson("http://{$this->appDomain}/transactions/invoices/{$otherTx->id}")
            ->assertForbidden();
    }

    public function test_update_draft_to_issue_with_cash_payment_and_optimized_query_budget(): void
    {
        $createService = app(CreateSalesInvoiceService::class);
        $draftTx = $createService->execute(
            data: [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'payment_term' => 'credit',
                'action' => 'draft',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 1,
                        'price' => 100000,
                    ],
                ],
            ],
            actor: $this->staff,
        );
        $txId = $draftTx->id;

        // Detail endpoint attaches available_stock for draft items
        $showRes = $this->actingAs($this->staff, 'business')
            ->getJson("http://{$this->appDomain}/transactions/invoices/{$txId}");
        $showRes->assertOk();
        $this->assertEquals(20.0, (float) $showRes->json('data.items.0.available_stock'));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $issueRes = $this->actingAs($this->staff, 'business')
            ->from("http://{$this->appDomain}/transactions/invoices")
            ->put("http://{$this->appDomain}/transactions/invoices/{$txId}", [
                'customer_id' => $this->customer->id,
                'payment_term' => 'cash',
                'payment_term_code' => 'cash',
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 1,
                        'price' => 100000,
                    ],
                ],
                'payment' => [
                    'payment_method_id' => $this->paymentMethod->id,
                    'amount' => 100000,
                    'payment_reference' => 'CASH-001',
                ],
            ]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $appQueries = array_values(array_filter(
            $queries,
            fn (array $q) => ! str_contains($q['query'], 'pragma_') && ! str_contains($q['query'], 'sqlite_master')
        ));

        $issueRes->assertRedirect("http://{$this->appDomain}/transactions/invoices");

        $tx = Transaction::with('invoice')->findOrFail($txId);
        $this->assertSame(TransactionStatus::Completed, $tx->status);
        $this->assertSame(TransactionPaymentStatus::Paid, $tx->payment_status);
        $this->assertSame('cash', $tx->invoice?->payment_term_code);
        $this->assertEquals(0.0, (float) $tx->balance_due);
        $this->assertStringStartsWith('INV/', (string) $tx->invoice?->invoice_number);
        $this->assertEquals(19.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));

        // Verify query count stays lean (22 HTTP queries + 14 sync InventoryDeductionListener queries = 36 total in sync PHPUnit mode)
        $this->assertLessThanOrEqual(36, count($appQueries), 'Expected <= 36 total queries (including sync listener). Actual: '.count($appQueries));

        // 2. Also verify direct POST /issue from Draft runs with minimal queries (<= 26 total including sync listener)
        $draftTx2 = $createService->execute(
            data: [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'payment_term' => 'credit',
                'action' => 'draft',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 1,
                        'price' => 100000,
                    ],
                ],
            ],
            actor: $this->staff,
        );
        $draftId2 = $draftTx2->id;

        DB::flushQueryLog();
        DB::enableQueryLog();

        $directIssueRes = $this->actingAs($this->staff, 'business')
            ->from("http://{$this->appDomain}/transactions/invoices")
            ->post("http://{$this->appDomain}/transactions/invoices/{$draftId2}/issue");

        $issueQueries = array_values(array_filter(
            DB::getQueryLog(),
            fn (array $q) => ! str_contains($q['query'], 'pragma_') && ! str_contains($q['query'], 'sqlite_master')
        ));
        DB::disableQueryLog();

        $directIssueRes->assertRedirect("http://{$this->appDomain}/transactions/invoices");
        $this->assertEquals(18.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));
        $this->assertLessThanOrEqual(26, count($issueQueries), 'Expected <= 26 queries for direct POST /issue (including sync listener). Actual: '.count($issueQueries));
    }

    public function test_direct_issue_deducts_stock_synchronously_without_queue_and_is_idempotent(): void
    {
        Event::fake([TransactionCompleted::class]);
        Queue::fake();

        $res = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 4,
                        'price' => 100000,
                    ],
                ],
            ]);

        $res->assertCreated();
        $txId = (string) $res->json('data.id');
        $invoiceNumber = (string) $res->json('data.invoice.invoice_number');

        Event::assertNotDispatched(TransactionCompleted::class);

        $this->assertEquals(16.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));
        $this->assertSame(1, InventoryMovement::where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->where('movement_type', InventoryMovementType::Sale)
            ->count());

        // Calling deduction again for the same transaction must be a no-op (idempotent)
        $tx = Transaction::with(['outlet.business', 'invoice', 'items'])->findOrFail($txId);
        $deductionService = app(InventoryDeductionServiceInterface::class);
        $deductionService->deductFromTransaction($tx, $this->staff);

        $this->assertEquals(16.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));
        $this->assertSame(1, InventoryMovement::where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->where('movement_type', InventoryMovementType::Sale)
            ->count());

        // Voiding restores once and calling restoreFromTransaction again must also be idempotent
        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/void", [
                'reason' => 'Batal uji idempotensi',
            ])
            ->assertOk();

        $deductionService->restoreFromTransaction($tx->fresh(), $this->staff);

        $this->assertEquals(20.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->value('current_stock'));
        $returnMovement = InventoryMovement::where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->where('movement_type', InventoryMovementType::SaleReturn)
            ->first();

        $this->assertNotNull($returnMovement);
        $this->assertSame(1, InventoryMovement::where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->where('movement_type', InventoryMovementType::SaleReturn)
            ->count());
        $this->assertStringContainsString($invoiceNumber, (string) $returnMovement->description);
    }

    public function test_untracked_variant_product_item_skips_stock_validation_and_deduction(): void
    {
        $untrackedItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'uom_id' => $this->productItem->uom_id,
            'item_type' => 'variant_sku',
            'name' => 'Kopi Non-Stok',
            'sku' => 'KOP-NON-STOK',
            'track_inventory' => false,
            'is_active' => true,
            'sellable' => true,
            'is_show' => true,
        ]);

        $untrackedInv = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $untrackedItem->id,
            'uom_id' => $this->productItem->uom_id,
            'name' => 'Kopi Non-Stok',
            'is_active' => true,
        ]);

        // No InventoryBalance exists for $untrackedInv, yet issuing must succeed without creating any movement
        $res = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $untrackedItem->id,
                        'inventory_item_id' => $untrackedInv->id,
                        'qty' => 5,
                        'price' => 100000,
                    ],
                ],
            ]);

        $res->assertCreated();
        $txId = (string) $res->json('data.id');
        $this->assertFalse((bool) Transaction::with('items')->findOrFail($txId)->items->first()->metadata['track_inventory']);
        $this->assertSame(0, InventoryMovement::where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->count());
    }

    public function test_recipe_product_invoice_respects_negative_stock_policy_deducts_and_restores_ingredients(): void
    {
        $uom = Uom::firstOrCreate(['name' => 'Gram'], ['symbol' => 'g', 'is_base' => true]);

        // Raw material 1 (used in product-level recipe)
        $productRaw = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Biji Kopi Mentah',
            'code' => 'RAW-001',
            'product_type' => 'basic',
            'track_inventory' => true,
            'has_recipe' => false,
            'sellable' => false,
            'is_show' => false,
        ]);
        $productRawItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $productRaw->id,
            'uom_id' => $uom->id,
            'item_type' => 'raw_material',
            'name' => 'Biji Kopi Mentah',
            'sku' => 'RAW-001-G',
            'track_inventory' => true,
            'is_active' => true,
            'sellable' => false,
            'is_show' => false,
        ]);
        $productRawInv = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productRawItem->id,
            'uom_id' => $uom->id,
            'name' => 'Biji Kopi Mentah',
            'is_active' => true,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $productRawInv->id,
            'current_stock' => 100,
            'average_cost' => 200,
            'last_cost' => 200,
            'total_value' => 20000,
        ]);

        // Raw material 2 (used in variant-level recipe that must take precedence)
        $variantRaw = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Susu Segar',
            'code' => 'RAW-002',
            'product_type' => 'basic',
            'track_inventory' => true,
            'has_recipe' => false,
            'sellable' => false,
            'is_show' => false,
        ]);
        $variantRawItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $variantRaw->id,
            'uom_id' => $uom->id,
            'item_type' => 'raw_material',
            'name' => 'Susu Segar',
            'sku' => 'RAW-002-ML',
            'track_inventory' => true,
            'is_active' => true,
            'sellable' => false,
            'is_show' => false,
        ]);
        $variantRawInv = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $variantRawItem->id,
            'uom_id' => $uom->id,
            'name' => 'Susu Segar',
            'is_active' => true,
        ]);
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $variantRawInv->id,
            'current_stock' => 15,
            'average_cost' => 500,
            'last_cost' => 500,
            'total_value' => 7500,
        ]);

        // Recipe product with finished-good track_inventory = false (typical F&B)
        $recipeProduct = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Es Kopi Susu Botol',
            'code' => 'FNB-001',
            'product_type' => 'basic',
            'track_inventory' => false,
            'has_recipe' => true,
            'sellable' => true,
            'is_show' => true,
        ]);
        $recipeVariant = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $recipeProduct->id,
            'uom_id' => $this->productItem->uom_id,
            'item_type' => 'variant_sku',
            'name' => 'Es Kopi Susu 1L',
            'sku' => 'FNB-001-1L',
            'track_inventory' => false,
            'is_active' => true,
            'sellable' => true,
            'is_show' => true,
        ]);
        ProductPrice::create([
            'product_id' => $recipeProduct->id,
            'product_item_id' => $recipeVariant->id,
            'outlet_id' => null,
            'amount' => 50000,
        ]);

        $productLevelRecipe = RecipeVersion::create([
            'product_id' => $recipeProduct->id,
            'product_item_id' => null,
            'version_number' => 1,
            'is_active' => true,
        ]);
        ProductRecipeItem::create([
            'recipe_version_id' => $productLevelRecipe->id,
            'product_item_id' => $productRawItem->id,
            'qty' => 20,
            'uom' => 'g',
        ]);

        $variantLevelRecipe = RecipeVersion::create([
            'product_id' => $recipeProduct->id,
            'product_item_id' => $recipeVariant->id,
            'version_number' => 1,
            'is_active' => true,
        ]);
        ProductRecipeItem::create([
            'recipe_version_id' => $variantLevelRecipe->id,
            'product_item_id' => $variantRawItem->id,
            'qty' => 10,
            'uom' => 'g',
        ]);

        // 1. Disallow negative stock (2 * 10 = 20 > 15 available) -> 422
        $settings = $this->business->settings ?? [];
        $settings['inventory'] = ['allow_negative_stock' => false];
        $this->business->update(['settings' => $settings]);
        $this->business->clearMemoizedFeatures();
        SalesInvoiceSettingResolver::clearCache($this->outlet->id);

        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $recipeProduct->id,
                        'product_item_id' => $recipeVariant->id,
                        'qty' => 2,
                        'price' => 50000,
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->assertEquals(15.0, (float) InventoryBalance::where('inventory_item_id', $variantRawInv->id)->value('current_stock'));

        // 2. Issue qty 1 (1 * 10 = 10 <= 15) -> uses variant recipe, deducts Susu Segar only
        $issueRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $recipeProduct->id,
                        'product_item_id' => $recipeVariant->id,
                        'qty' => 1,
                        'price' => 50000,
                    ],
                ],
            ]);
        $issueRes->assertCreated();
        $txId = (string) $issueRes->json('data.id');

        $this->assertEquals(5.0, (float) InventoryBalance::where('inventory_item_id', $variantRawInv->id)->value('current_stock'));
        $this->assertEquals(100.0, (float) InventoryBalance::where('inventory_item_id', $productRawInv->id)->value('current_stock'));

        $txItem = Transaction::with('items')->findOrFail($txId)->items->first();
        $this->assertTrue((bool) $txItem->metadata['track_inventory']);
        $this->assertTrue((bool) $txItem->metadata['is_recipe']);
        $this->assertEquals(5000.0, (float) $txItem->unit_cogs);
        $this->assertSame(1, InventoryMovement::where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->where('inventory_item_id', $variantRawInv->id)
            ->where('movement_type', InventoryMovementType::RecipeDeduction)
            ->count());

        // 3. Void restores raw ingredient stock via RecipeReturn
        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/void", [
                'reason' => 'Batal uji resep',
            ])
            ->assertOk();

        $this->assertEquals(15.0, (float) InventoryBalance::where('inventory_item_id', $variantRawInv->id)->value('current_stock'));
        $this->assertSame(1, InventoryMovement::where('reference_type', Transaction::class)
            ->where('reference_id', $txId)
            ->where('inventory_item_id', $variantRawInv->id)
            ->where('movement_type', InventoryMovementType::RecipeReturn)
            ->count());

        // 4. Centralized allow_negative_stock = true overrides legacy outlet_settings.sales.allow_negative_stock_b2b = false
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'sales', 'key' => 'allow_negative_stock_b2b'],
            ['value' => 'false']
        );
        $settings['inventory'] = ['allow_negative_stock' => true];
        $this->business->update(['settings' => $settings]);
        SalesInvoiceSettingResolver::clearCache($this->outlet->id);

        $negRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $recipeProduct->id,
                        'product_item_id' => $recipeVariant->id,
                        'qty' => 2,
                        'price' => 50000,
                    ],
                ],
            ]);
        $negRes->assertCreated();
        $this->assertEquals(-5.0, (float) InventoryBalance::where('inventory_item_id', $variantRawInv->id)->value('current_stock'));
    }

    public function test_issue_downgraded_to_submit_approval_does_not_block_on_stock_until_approved(): void
    {
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'sales_invoice', 'key' => 'require_approval'],
            ['value' => 'true']
        );
        $settings = $this->business->settings ?? [];
        $settings['inventory'] = ['allow_negative_stock' => false];
        $this->business->update(['settings' => $settings]);
        SalesInvoiceSettingResolver::clearCache($this->outlet->id);

        InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->inventoryItem->id)
            ->update(['current_stock' => 0, 'total_value' => 0]);

        // Staff submits action=issue -> downgraded to pending_approval without 422 stock block
        $res = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 5,
                        'price' => 100000,
                    ],
                ],
            ]);

        $res->assertCreated();
        $txId = (string) $res->json('data.id');
        $this->assertSame(TransactionStatus::PendingApproval->value, $res->json('data.status'));

        // Supervisor approve while stock is still 0 -> blocked with 422
        $this->actingAs($this->owner, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/approve")
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');

        // Restock -> supervisor approve succeeds and deducts 5 units
        InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->inventoryItem->id)
            ->update(['current_stock' => 10, 'total_value' => 600000]);

        $this->actingAs($this->owner, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices/{$txId}/approve")
            ->assertOk();

        $this->assertSame(TransactionStatus::Completed, Transaction::findOrFail($txId)->status);
        $this->assertEquals(5.0, (float) InventoryBalance::where('inventory_item_id', $this->inventoryItem->id)->value('current_stock'));
    }

    public function test_invoice_index_show_and_payment_persist_payment_term_code_and_payment_metadata(): void
    {
        $createRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/invoices", [
                'outlet_id' => $this->outlet->id,
                'customer_id' => $this->customer->id,
                'invoice_date' => '2026-12-20',
                'due_date' => '2027-01-19',
                'payment_term' => 'credit',
                'payment_term_code' => 'net_30',
                'action' => 'issue',
                'items' => [
                    [
                        'product_id' => $this->product->id,
                        'product_item_id' => $this->productItem->id,
                        'inventory_item_id' => $this->inventoryItem->id,
                        'qty' => 1,
                        'price' => 100000,
                    ],
                ],
                'payment' => [
                    'payment_method_id' => $this->paymentMethod->id,
                    'amount' => 40000,
                    'payment_date' => '2026-12-20',
                    'payment_reference' => 'DP-META-01',
                    'notes' => 'DP awal transfer bank',
                ],
            ]);

        $createRes->assertCreated();
        $txId = (string) $createRes->json('data.id');
        $this->assertSame('net_30', $createRes->json('data.invoice.payment_term_code'));

        $payment = TransactionPayment::where('transaction_id', $txId)->firstOrFail();
        $this->assertSame('2026-12-20', $payment->payment_date?->toDateString());
        $this->assertSame('DP awal transfer bank', $payment->notes);
        $this->assertSame($this->staff->id, $payment->created_by);

        $indexRes = $this->actingAs($this->staff, 'business')
            ->getJson("http://{$this->appDomain}/transactions/invoices");
        $indexRes->assertOk();
        $matched = collect($indexRes->json('transactions.data'))->firstWhere('id', $txId);
        $this->assertNotNull($matched);
        $this->assertSame('net_30', $matched['invoice']['payment_term_code']);

        $showRes = $this->actingAs($this->staff, 'business')
            ->getJson("http://{$this->appDomain}/transactions/invoices/{$txId}");
        $showRes->assertOk();
        $this->assertSame('net_30', $showRes->json('data.invoice.payment_term_code'));
        $this->assertSame('DP awal transfer bank', $showRes->json('data.payments.0.notes'));
        $this->assertSame($this->staff->id, $showRes->json('data.payments.0.created_by'));
        $this->assertNotEmpty($showRes->json('data.payments.0.payment_date'));

        $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/invoices/{$txId}/payments/{$payment->id}/pdf/receipt")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
