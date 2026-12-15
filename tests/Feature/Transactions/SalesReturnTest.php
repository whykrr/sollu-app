<?php

declare(strict_types=1);

namespace Tests\Feature\Transactions;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SalesReturnDisposition;
use App\Enums\SalesReturnRefundMethod;
use App\Enums\SalesReturnStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Transactions\CashTransaction;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Reports\ProfitLossReportService;
use App\Services\App\Sales\SalesReturnService;
use App\Services\App\Transaction\TransactionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SalesReturnTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected InventoryItem $itemA;

    protected InventoryItem $itemB;

    protected Product $productA;

    protected Product $productB;

    protected ProductItem $productItemA;

    protected ProductItem $productItemB;

    protected SalesReturnService $returnService;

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
                FeatureEnum::POS->value,
                FeatureEnum::SALES_INVOICE->value,
                FeatureEnum::SALES_RETURN->value,
                FeatureEnum::CASH_FLOW->value,
                FeatureEnum::INVENTORY_MANAGEMENT->value,
                FeatureEnum::DOUBLE_AUTHORIZATION->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Sales Return Test Biz',
            'owner_name' => 'Owner SR',
            'email' => 'owner_sr_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SALES_INVOICE->value,
                    FeatureEnum::SALES_RETURN->value,
                    FeatureEnum::CASH_FLOW->value,
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
                'inventory_sod' => [
                    'enabled' => false,
                    'allow_owner_bypass' => true,
                    'rules' => ['sales_return' => true],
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
            'name' => 'Outlet Utama',
            'slug' => 'outlet-utama-'.uniqid(),
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner User',
            'email' => 'sr_user_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
            'is_active' => true,
        ]);
        $this->owner->outlets()->attach($this->outlet->id);

        $uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        [$this->productA, $this->productItemA, $this->itemA] = $this->createTrackedProduct('Produk A', 'SKU-A', $uom->id);
        [$this->productB, $this->productItemB, $this->itemB] = $this->createTrackedProduct('Produk B', 'SKU-B', $uom->id);

        $costing = app(InventoryCostingService::class);
        $costing->recordIncomingStock($this->business, $this->outlet, $this->itemA, 10, 10000, InventoryMovementType::OpeningStock, null, 'Init A', $this->owner);
        $costing->recordIncomingStock($this->business, $this->outlet, $this->itemB, 10, 20000, InventoryMovementType::OpeningStock, null, 'Init B', $this->owner);

        $this->returnService = app(SalesReturnService::class);
        $this->pnlService = app(ProfitLossReportService::class);
    }

    public function test_partial_pos_return_handles_restock_scrap_cash_flow_without_pnl_double_counting_and_void_is_symmetric(): void
    {
        [$tx, $txItemA, $txItemB] = $this->createCompletedTransaction(
            channel: SalesChannelEnum::POS,
            total: 100000,
            totalPaid: 100000,
            balanceDue: 0,
            paymentStatus: TransactionPaymentStatus::Paid,
        );

        // Return 1 A (restock, price 20k, cogs 10k) and 1 B (scrap, price 30k, cogs 20k), post to Cash Flow
        $ret = $this->returnService->create([
            'transaction_id' => $tx->id,
            'refund_method' => SalesReturnRefundMethod::Cash->value,
            'post_to_cash_flow' => true,
            'reason' => 'Barang A dibatalkan, B rusak',
            'is_draft' => false,
            'items' => [
                ['transaction_item_id' => $txItemA->id, 'qty_returned' => 1, 'disposition' => SalesReturnDisposition::Restock->value],
                ['transaction_item_id' => $txItemB->id, 'qty_returned' => 1, 'disposition' => SalesReturnDisposition::Scrap->value],
            ],
        ], $this->owner);

        $this->assertSame(SalesReturnStatus::Approved, $ret->status);
        $this->assertEquals(50000.0, $ret->total_refund_amount);
        $this->assertEquals(0.0, $ret->ar_credit_applied);
        $this->assertEquals(50000.0, $ret->cash_refund_amount);
        $this->assertEquals(30000.0, $ret->total_cogs_reversed);
        $this->assertEquals(20000.0, $ret->total_scrap_loss);
        $this->assertNotNull($ret->cash_transaction_id);

        // Item A restocked (+1 -> 11), Item B NOT restocked (still 10)
        $this->assertEquals(11.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $this->itemA->id)->value('current_stock'));
        $this->assertEquals(10.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $this->itemB->id)->value('current_stock'));

        // CashTransaction created with source = sales_return
        $cashTx = CashTransaction::find($ret->cash_transaction_id);
        $this->assertSame(CashFlowSourceEnum::SalesReturn, $cashTx->source);
        $this->assertEquals(50000.0, (float) $cashTx->amount);

        // Check P&L: NO double-counting of Cash Flow refund in OPEX!
        $report = $this->pnlService->getReport(
            businessId: $this->business->id,
            outletIds: [$this->outlet->id],
            startDate: now()->startOfDay(),
            endDate: now()->endOfDay(),
            filters: ['include_cash_flow' => true],
        );

        $summary = $report['summary'];
        $this->assertEquals(50000.0, $summary['sales_returns']);
        $this->assertEquals(50000.0, $summary['net_sales']); // 100k - 50k
        $this->assertEquals(30000.0, $summary['cogs_return_reversal']);
        $this->assertEquals(20000.0, $summary['sales_return_scrap_cost']);
        $this->assertEquals(0.0, $summary['total_cash_expenses']); // CashFlow refund MUST be excluded!

        // Anti over-return check
        try {
            $this->returnService->create([
                'transaction_id' => $tx->id,
                'refund_method' => SalesReturnRefundMethod::Cash->value,
                'reason' => 'Retur berlebih',
                'is_draft' => false,
                'items' => [
                    ['transaction_item_id' => $txItemA->id, 'qty_returned' => 2, 'disposition' => SalesReturnDisposition::Restock->value],
                ],
            ], $this->owner);
            $this->fail('Expected ValidationException for over-return');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // Void transaction guard while active return exists
        try {
            app(TransactionService::class)->voidTransaction($tx, $this->owner, 'Test void');
            $this->fail('Expected InvalidArgumentException when voiding transaction with active return');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($ret->return_number, $e->getMessage());
        }

        // Void SalesReturn reverses stock, scrap P&L, and CashTransaction
        $voided = $this->returnService->void($ret, $this->owner, 'Salah input retur');
        $this->assertSame(SalesReturnStatus::Voided, $voided->status);
        $this->assertEquals(10.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $this->itemA->id)->value('current_stock'));
        $this->assertSame(CashFlowStatusEnum::Void, $cashTx->fresh()->status);
        $netScrap = (float) InventoryMovement::where('reference_id', $ret->id)
            ->where('movement_type', InventoryMovementType::SalesReturnScrap->value)
            ->sum('pnl_effect_amount');
        $this->assertEquals(0.0, $netScrap);
    }

    public function test_unpaid_invoice_return_reduces_ar_balance_due_first(): void
    {
        [$tx, $txItemA] = $this->createCompletedTransaction(
            channel: SalesChannelEnum::Wholesale,
            total: 100000,
            totalPaid: 0,
            balanceDue: 100000,
            paymentStatus: TransactionPaymentStatus::Unpaid,
        );

        $ret = $this->returnService->create([
            'transaction_id' => $tx->id,
            'refund_method' => SalesReturnRefundMethod::CreditNote->value,
            'reason' => 'Sebagian retur faktur',
            'is_draft' => false,
            'items' => [
                ['transaction_item_id' => $txItemA->id, 'qty_returned' => 2, 'disposition' => SalesReturnDisposition::Restock->value],
            ],
        ], $this->owner);

        $this->assertEquals(40000.0, $ret->total_refund_amount);
        $this->assertEquals(40000.0, $ret->ar_credit_applied);
        $this->assertEquals(0.0, $ret->cash_refund_amount);
        $tx->refresh();
        $this->assertEquals(60000.0, (float) $tx->balance_due);
        $this->assertSame(TransactionPaymentStatus::Partial, $tx->payment_status);

        // Void restores AR balance due
        $this->returnService->void($ret, $this->owner, 'Batal nota kredit');
        $tx->refresh();
        $this->assertEquals(100000.0, (float) $tx->balance_due);
        $this->assertSame(TransactionPaymentStatus::Unpaid, $tx->payment_status);
    }

    public function test_basic_plan_is_blocked_from_sales_returns_endpoint(): void
    {
        $basicPlan = SubscriptionPlan::where('code', PlanEnum::BASIC->value)->first();
        Subscription::where('business_id', $this->business->id)->update(['plan_id' => $basicPlan->id]);
        Business::clearCache($this->business->id);
        $this->business->refresh();

        $this->actingAs($this->owner, 'business')
            ->getJson(route('transactions.sales-returns.index'))
            ->assertStatus(403);
    }

    public function test_non_root_user_cannot_access_or_return_other_outlet_transaction_and_search_accepts_query_alias(): void
    {
        $otherOutlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Cabang B',
            'slug' => 'outlet-cabang-b-'.uniqid(),
            'is_active' => true,
        ]);

        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff Cabang B',
            'email' => 'sr_staff_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => false,
            'is_active' => true,
        ]);
        $staff->outlets()->attach($otherOutlet->id);
        setPermissionsTeamId($this->business->id);
        $staff->givePermissionTo([
            PermissionEnum::SALES_RETURN_VIEW->value,
            PermissionEnum::SALES_RETURN_CREATE->value,
        ]);

        [$txOutletA, $txItemA] = $this->createCompletedTransaction(
            channel: SalesChannelEnum::POS,
            total: 100000,
            totalPaid: 100000,
            balanceDue: 0,
            paymentStatus: TransactionPaymentStatus::Paid,
        );

        // Non-root staff at Outlet B cannot search Outlet A explicitly
        $this->actingAs($staff, 'business')
            ->getJson(route('transactions.sales-returns.search-transactions', [
                'outlet_id' => $this->outlet->id,
                'query' => $txOutletA->transaction_number,
            ]))
            ->assertStatus(403);

        // Non-root staff at Outlet B cannot open transaction preview from Outlet A
        $this->actingAs($staff, 'business')
            ->getJson(route('transactions.sales-returns.transactions.preview', $txOutletA->id))
            ->assertStatus(403);

        // Non-root staff at Outlet B cannot create return for Outlet A transaction (403)
        $this->actingAs($staff, 'business')
            ->post(route('transactions.sales-returns.store'), [
                'transaction_id' => $txOutletA->id,
                'refund_method' => SalesReturnRefundMethod::Cash->value,
                'reason' => 'Percobaan lintas outlet',
                'is_draft' => true,
                'items' => [
                    ['transaction_item_id' => $txItemA->id, 'qty_returned' => 1, 'disposition' => SalesReturnDisposition::Restock->value],
                ],
            ])
            ->assertStatus(403);

        // Root owner can search with `query` alias (AsyncSelectField compatibility) and receives label/description
        $this->actingAs($this->owner, 'business')
            ->getJson(route('transactions.sales-returns.search-transactions', [
                'query' => $txOutletA->transaction_number,
                'limit' => 10,
            ]))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $txOutletA->id,
                'label' => $txOutletA->transaction_number,
            ]);
    }

    /**
     * @return array{0: Product, 1: ProductItem, 2: InventoryItem}
     */
    private function createTrackedProduct(string $name, string $sku, string $uomId): array
    {
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => $name,
            'product_type' => 'basic',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'name' => $name,
            'sku' => $sku.'-'.uniqid(),
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $invItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'name' => $name,
            'uom_id' => $uomId,
            'track_inventory' => true,
            'is_active' => true,
        ]);

        return [$product, $productItem, $invItem];
    }

    /**
     * @return array{0: Transaction, 1: TransactionItem, 2: TransactionItem}
     */
    private function createCompletedTransaction(
        SalesChannelEnum $channel,
        float $total,
        float $totalPaid,
        float $balanceDue,
        TransactionPaymentStatus $paymentStatus,
    ): array {
        $tx = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => $channel,
            'transaction_number' => 'TRX-'.uniqid(),
            'transaction_date' => now(),
            'subtotal' => $total,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total' => $total,
            'total_paid' => $totalPaid,
            'balance_due' => $balanceDue,
            'payment_status' => $paymentStatus,
            'status' => TransactionStatus::Completed,
            'created_by' => $this->owner->id,
        ]);

        $itemA = TransactionItem::create([
            'business_id' => $this->business->id,
            'transaction_id' => $tx->id,
            'transaction_date' => $tx->transaction_date,
            'product_id' => $this->productA->id,
            'product_item_id' => $this->productItemA->id,
            'inventory_item_id' => $this->itemA->id,
            'product_name' => $this->productA->name,
            'qty' => 2,
            'price' => 20000,
            'discount_amount' => 0,
            'subtotal' => 40000,
            'unit_cogs' => 10000,
            'cogs_amount' => 20000,
        ]);

        $itemB = TransactionItem::create([
            'business_id' => $this->business->id,
            'transaction_id' => $tx->id,
            'transaction_date' => $tx->transaction_date,
            'product_id' => $this->productB->id,
            'product_item_id' => $this->productItemB->id,
            'inventory_item_id' => $this->itemB->id,
            'product_name' => $this->productB->name,
            'qty' => 2,
            'price' => 30000,
            'discount_amount' => 0,
            'subtotal' => 60000,
            'unit_cogs' => 20000,
            'cogs_amount' => 40000,
        ]);

        return [$tx, $itemA, $itemB];
    }
}
