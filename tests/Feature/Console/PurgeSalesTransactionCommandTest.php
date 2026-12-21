<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PlanEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SalesReturnDisposition;
use App\Enums\SalesReturnRefundMethod;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionTypeEnum;
use App\Models\Audit\ActivityLog;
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
use App\Models\Outlet;
use App\Models\Sales\SalesReturn;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Reports\SalesReportService;
use App\Services\App\Reports\StockAssetReportService;
use App\Services\App\Sales\SalesReturnService;
use App\Services\App\SalesInvoice\CreateSalesInvoiceService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurgeSalesTransactionCommandTest extends TestCase
{
    use RefreshDatabase;

    protected BusinessType $businessType;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected Customer $customer;

    protected PaymentMethod $cashMethod;

    protected Product $product;

    protected ProductItem $productItem;

    protected InventoryItem $inventoryItem;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->businessType = BusinessType::firstOrCreate(['code' => 'retail'], [
            'name' => 'Retail',
            'sort_order' => 1,
            'is_visible' => true,
            'features' => [
                FeatureEnum::POS->value,
                FeatureEnum::SALES_INVOICE->value,
                FeatureEnum::SALES_RETURN->value,
                FeatureEnum::CASH_FLOW->value,
                FeatureEnum::INVENTORY_MANAGEMENT->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Toko Purge Test',
            'owner_name' => 'Owner Purge',
            'email' => 'purge_'.uniqid().'@test.com',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $this->businessType->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SALES_INVOICE->value,
                    FeatureEnum::SALES_RETURN->value,
                    FeatureEnum::CASH_FLOW->value,
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                ],
                'inventory_sod' => [
                    'enabled' => false,
                    'allow_owner_bypass' => true,
                ],
            ],
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($proPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $proPlan->id,
                'status' => SubscriptionStatus::Active,
                'starts_at' => now()->subDay(),
                'expired_at' => now()->addDays(30),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Utama',
            'slug' => 'outlet-utama-'.uniqid(),
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner Purge',
            'email' => 'owner_purge_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
            'is_active' => true,
        ]);
        $this->owner->outlets()->attach($this->outlet->id);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan Uji',
            'phone' => '081299998888',
            'address' => 'Jl. Merdeka No. 1',
        ]);

        $this->cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'type' => 'cash',
            'is_active' => true,
        ]);

        $uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Test',
            'code' => 'KOPI-TST',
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
            'name' => 'Kopi Test',
            'sku' => 'KOPI-TST-1',
            'track_inventory' => true,
            'is_active' => true,
            'sellable' => true,
            'is_show' => true,
        ]);

        ProductPrice::create([
            'product_id' => $this->product->id,
            'product_item_id' => $this->productItem->id,
            'outlet_id' => $this->outlet->id,
            'amount' => 25000,
        ]);

        $this->inventoryItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $this->productItem->id,
            'uom_id' => $uom->id,
            'name' => 'Kopi Test',
            'track_inventory' => true,
            'is_active' => true,
        ]);
    }

    public function test_dry_run_previews_affected_records_without_mutating_data(): void
    {
        $costing = app(InventoryCostingService::class);
        $costing->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->inventoryItem,
            qty: 10,
            unitCost: 10000,
            movementType: InventoryMovementType::OpeningStock,
            description: 'Stok awal test',
            user: $this->owner,
            effectiveAt: now()->subHours(3),
        );

        [$tx, $return] = $this->createIssuedInvoiceAndReturn();
        $invoiceNumber = (string) $tx->invoice->invoice_number;

        $this->artisan('sales:purge-transaction', [
            'identifier' => $invoiceNumber,
            '--business' => $this->business->id,
        ])
            ->expectsOutputToContain('DRY-RUN')
            ->assertSuccessful();

        $this->assertDatabaseHas('transactions', ['id' => $tx->id]);
        $this->assertDatabaseHas('transaction_invoices', ['transaction_id' => $tx->id]);
        $this->assertDatabaseHas('sales_returns', ['id' => $return->id]);
        $this->assertDatabaseHas('cash_transactions', ['id' => $return->cash_transaction_id]);
        $this->assertEquals(
            7.0,
            (float) InventoryBalance::where('outlet_id', $this->outlet->id)
                ->where('inventory_item_id', $this->inventoryItem->id)
                ->value('current_stock')
        );
    }

    public function test_force_purges_invoice_return_cash_flow_movements_and_replays_subsequent_stock(): void
    {
        $costing = app(InventoryCostingService::class);
        $costing->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->inventoryItem,
            qty: 10,
            unitCost: 10000,
            movementType: InventoryMovementType::OpeningStock,
            description: 'Stok awal test',
            user: $this->owner,
            effectiveAt: now()->subHours(4),
        );

        [$tx, $return] = $this->createIssuedInvoiceAndReturn();
        $invoiceNumber = (string) $tx->invoice->invoice_number;

        // Backdate movement timestamps so subsequent purchase sits chronologically after them
        InventoryMovement::where('reference_type', Transaction::class)
            ->where('reference_id', $tx->id)
            ->update(['effective_at' => now()->subHours(3)]);
        InventoryMovement::where('reference_type', SalesReturn::class)
            ->where('reference_id', $return->id)
            ->update(['effective_at' => now()->subHours(2)]);

        // Subsequent purchase: +5 @ 14,000
        $subsequentMovement = $costing->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->inventoryItem,
            qty: 5,
            unitCost: 14000,
            movementType: InventoryMovementType::Purchase,
            description: 'Pembelian lanjutan',
            user: $this->owner,
            effectiveAt: now()->subHour(),
        );
        $subsequentMovementId = $subsequentMovement->id;

        $this->artisan('sales:purge-transaction', [
            'identifier' => $invoiceNumber,
            '--business' => $this->business->id,
            '--force' => true,
            '--no-interaction' => true,
        ])
            ->expectsOutputToContain('EXECUTE PURGE')
            ->assertSuccessful();

        $this->assertDatabaseMissing('transactions', ['id' => $tx->id]);
        $this->assertDatabaseMissing('transaction_invoices', ['transaction_id' => $tx->id]);
        $this->assertDatabaseMissing('transaction_items', ['transaction_id' => $tx->id]);
        $this->assertDatabaseMissing('transaction_payments', ['transaction_id' => $tx->id]);
        $this->assertDatabaseMissing('sales_returns', ['id' => $return->id]);
        $this->assertDatabaseMissing('sales_return_items', ['sales_return_id' => $return->id]);
        $this->assertDatabaseMissing('cash_transactions', ['id' => $return->cash_transaction_id]);
        $this->assertDatabaseMissing('inventory_movements', [
            'reference_type' => Transaction::class,
            'reference_id' => $tx->id,
        ]);
        $this->assertDatabaseMissing('inventory_movements', [
            'reference_type' => SalesReturn::class,
            'reference_id' => $return->id,
        ]);

        $auditCount = ActivityLog::where('business_id', $this->business->id)
            ->where(function ($q) use ($tx, $return): void {
                $q->where(fn ($s) => $s->where('subject_type', Transaction::class)->where('subject_id', $tx->id))
                    ->orWhere(fn ($s) => $s->where('subject_type', SalesReturn::class)->where('subject_id', $return->id));
            })
            ->count();
        $this->assertSame(0, $auditCount);

        // Subsequent movement & InventoryBalance replayed: 10 @ 10k + 5 @ 14k = 15 @ 11,333.3333 (value 170,000)
        $subsequentMovement = InventoryMovement::findOrFail($subsequentMovementId);
        $this->assertEquals(10.0, (float) $subsequentMovement->stock_before);
        $this->assertEquals(15.0, (float) $subsequentMovement->stock_after);

        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->inventoryItem->id)
            ->firstOrFail();
        $this->assertEquals(15.0, (float) $balance->current_stock);
        $this->assertEquals(170000.0, round((float) $balance->total_value, 2));
        $this->assertEquals(round(170000.0 / 15.0, 2), round((float) $balance->average_cost, 2));

        // Reports are completely clean of the purged sale & return
        $salesSummary = app(SalesReportService::class)->getSummary(
            $this->business->id,
            [$this->outlet->id],
            now()->subDay(),
            now()->addDay(),
        );
        $this->assertSame(0, $salesSummary['total_transactions']);
        $this->assertEquals(0.0, $salesSummary['net_sales']);

        $stockReport = app(StockAssetReportService::class)->getReport(
            $this->business->id,
            [$this->outlet->id],
            now()->subDay(),
            now()->addDay(),
        );
        $row = collect($stockReport['items']->items())->firstWhere('item_id', $this->inventoryItem->id);
        $this->assertNotNull($row);
        $this->assertEquals(15.0, (float) $row->stock_in);
        $this->assertEquals(0.0, (float) $row->stock_out);
        $this->assertEquals(15.0, (float) $row->closing_stock);
    }

    public function test_rejects_ambiguous_identifier_across_businesses_unless_business_option_given(): void
    {
        $otherBiz = Business::create([
            'name' => 'Toko Lain',
            'owner_name' => 'Owner Lain',
            'email' => 'other_'.uniqid().'@test.com',
            'phone' => '081200000000',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $this->businessType->id,
        ]);
        $otherOutlet = Outlet::create([
            'business_id' => $otherBiz->id,
            'name' => 'Outlet Lain',
            'slug' => 'outlet-lain-'.uniqid(),
            'is_active' => true,
        ]);

        $sharedNumber = 'TRX-SHARED-001';
        $tx1 = $this->createMinimalTransaction($this->business->id, $this->outlet->id, $sharedNumber);
        $tx2 = $this->createMinimalTransaction($otherBiz->id, $otherOutlet->id, 'TRX-OTHER-002');

        DB::table('transaction_invoices')->insert([
            'id' => (string) Str::uuid(),
            'transaction_id' => $tx2->id,
            'transaction_date' => $tx2->getRawOriginal('transaction_date'),
            'invoice_number' => $sharedNumber,
            'invoice_date' => now()->toDateString(),
            'payment_term' => 'cash',
            'status' => TransactionStatus::Completed->value,
            'created_by' => $this->owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('sales:purge-transaction', [
            'identifier' => $sharedNumber,
            '--force' => true,
            '--no-interaction' => true,
        ])->assertFailed();

        $this->assertDatabaseHas('transactions', ['id' => $tx1->id]);
        $this->assertDatabaseHas('transactions', ['id' => $tx2->id]);

        $this->artisan('sales:purge-transaction', [
            'identifier' => $sharedNumber,
            '--business' => $otherBiz->id,
            '--force' => true,
            '--no-interaction' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('transactions', ['id' => $tx1->id]);
        $this->assertDatabaseMissing('transactions', ['id' => $tx2->id]);
    }

    public function test_returns_failure_when_transaction_is_not_found(): void
    {
        $this->artisan('sales:purge-transaction', [
            'identifier' => 'INV/9999/NOT-FOUND',
        ])->assertFailed();
    }

    /**
     * @return array{0: Transaction, 1: SalesReturn}
     */
    private function createIssuedInvoiceAndReturn(): array
    {
        $invoiceService = app(CreateSalesInvoiceService::class);
        $tx = $invoiceService->execute([
            'outlet_id' => $this->outlet->id,
            'customer_id' => $this->customer->id,
            'payment_term' => 'cash',
            'action' => 'issue',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_item_id' => $this->productItem->id,
                    'qty' => 4,
                    'price' => 25000,
                ],
            ],
            'payment' => [
                'payment_method_id' => $this->cashMethod->id,
                'amount' => 100000,
                'change_amount' => 0,
            ],
        ], $this->owner);

        /** @var TransactionItem $txItem */
        $txItem = $tx->items->firstOrFail();

        $returnService = app(SalesReturnService::class);
        $return = $returnService->create([
            'transaction_id' => $tx->id,
            'refund_method' => SalesReturnRefundMethod::Cash->value,
            'payment_method_id' => $this->cashMethod->id,
            'post_to_cash_flow' => true,
            'reason' => 'Retur testing',
            'is_draft' => false,
            'items' => [
                [
                    'transaction_item_id' => $txItem->id,
                    'qty_returned' => 1,
                    'disposition' => SalesReturnDisposition::Restock->value,
                ],
            ],
        ], $this->owner);

        return [$tx->fresh(['invoice', 'outlet.business']), $return->fresh()];
    }

    private function createMinimalTransaction(string $businessId, string $outletId, string $number): Transaction
    {
        $now = now();
        $id = (string) Str::uuid();

        DB::table('transactions')->insert([
            'id' => $id,
            'business_id' => $businessId,
            'outlet_id' => $outletId,
            'channel' => SalesChannelEnum::Wholesale->value,
            'type' => TransactionTypeEnum::Invoice->value,
            'transaction_number' => $number,
            'transaction_date' => $now,
            'subtotal' => 10000,
            'total' => 10000,
            'total_paid' => 0,
            'balance_due' => 10000,
            'payment_status' => TransactionPaymentStatus::Unpaid->value,
            'status' => TransactionStatus::Completed->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Transaction::findOrFail($id);
    }
}
