<?php

declare(strict_types=1);

namespace Tests\Integration\Services\App\Reports;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\Transactions\CashCategory;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use App\Services\App\Reports\ProfitLossReportService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProfitLossReportServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ProfitLossReportService $service;

    protected Business $business;

    protected User $user;

    protected Outlet $outlet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ProfitLossReportService;

        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $this->business = Business::create([
            'name' => 'Test Business',
            'owner_name' => 'Owner',
            'email' => 'owner_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Test User',
            'email' => 'user_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Main Outlet',
            'is_active' => true,
        ]);
    }

    public function test_it_calculates_psak_multi_step_profit_and_loss_accurately(): void
    {
        $category = ProductCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Minuman Kopi',
        ]);

        $product = Product::create([
            'business_id' => $this->business->id,
            'product_category_id' => $category->id,
            'product_type' => 'basic',
            'name' => 'Kopi Latte',
            'sku' => 'LATTE-001',
            'price' => 25000,
        ]);

        $invItem = InventoryItem::firstOrCreate([
            'business_id' => $this->business->id,
        ], [
            'name' => 'Biji Kopi Espresso',
            'sku' => 'ESPR-001',
            'item_type' => 'raw_material',
        ]);

        $now = Carbon::now()->startOfDay()->addHours(10);

        // 1. Transaksi Penjualan POS Selesai:
        // subtotal 50.000 - diskon 5.000 = net_sales 45.000
        // + service_charge 2.500 + shipping_fee 3.000 = total_operating_revenue 50.500
        // + tax_amount 4.500 (Memo only) => total 55.000
        $transaction = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::POS,
            'transaction_number' => 'TRX-PL-001',
            'transaction_date' => $now,
            'subtotal' => 50000,
            'discount_amount' => 5000,
            'tax_amount' => 4500,
            'service_charge_amount' => 2500,
            'shipping_fee' => 3000,
            'total' => 55000,
            'status' => TransactionStatus::Completed,
            'payment_status' => TransactionPaymentStatus::Paid,
            'created_at' => $now,
        ]);

        TransactionItem::create([
            'transaction_id' => $transaction->id,
            'transaction_date' => $now,
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'inventory_item_id' => $invItem->id,
            'product_name' => 'Kopi Latte',
            'price' => 25000,
            'qty' => 2,
            'discount_amount' => 5000,
            'subtotal' => 45000,
            'unit_cogs' => 10000,
            'cogs_amount' => 20000,
        ]);

        // 2. Beban Persediaan (Waste 10k + Opname Deficit 5k - Opname Surplus 2k = 13k)
        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $invItem->id,
            'movement_type' => 'adjustment_out',
            'qty_change' => -1,
            'stock_before' => 10,
            'stock_after' => 9,
            'unit_cost' => 10000,
            'total_cost' => 10000,
            'created_at' => $now,
        ]);

        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $invItem->id,
            'movement_type' => 'opname_deficit',
            'qty_change' => -0.5,
            'stock_before' => 9,
            'stock_after' => 8.5,
            'unit_cost' => 10000,
            'total_cost' => 5000,
            'created_at' => $now,
        ]);

        InventoryMovement::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $invItem->id,
            'movement_type' => 'opname_surplus',
            'qty_change' => 0.2,
            'stock_before' => 8.5,
            'stock_after' => 8.7,
            'unit_cost' => 10000,
            'total_cost' => 2000,
            'created_at' => $now,
        ]);

        // 3. Arus Kas: OPEX 12.000 (Posted), Pendapatan Lain 4.000 (Posted), Modal 100.000 (CAPITAL - harus diabaikan), Draft 99.000 (harus diabaikan)
        $rentCategory = CashCategory::create([
            'business_id' => $this->business->id,
            'type' => CashFlowTypeEnum::CashOut,
            'code' => 'RENT',
            'name' => 'Sewa Tempat',
            'sort_order' => 10,
        ]);
        $otherIncomeCategory = CashCategory::create([
            'business_id' => $this->business->id,
            'type' => CashFlowTypeEnum::CashIn,
            'code' => 'RENT_IN',
            'name' => 'Pendapatan Komisi',
            'sort_order' => 20,
        ]);
        $capitalCategory = CashCategory::create([
            'business_id' => $this->business->id,
            'type' => CashFlowTypeEnum::CashIn,
            'code' => 'CAPITAL',
            'name' => 'Tambahan Modal',
            'sort_order' => 30,
        ]);

        CashTransaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'cash_category_id' => $rentCategory->id,
            'reference_number' => 'CF-OUT-1',
            'type' => CashFlowTypeEnum::CashOut,
            'source' => CashFlowSourceEnum::Manual,
            'transaction_date' => $now,
            'amount' => 12000,
            'status' => CashFlowStatusEnum::Posted,
        ]);
        CashTransaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'cash_category_id' => $rentCategory->id,
            'reference_number' => 'CF-OUT-DRAFT',
            'type' => CashFlowTypeEnum::CashOut,
            'source' => CashFlowSourceEnum::Manual,
            'transaction_date' => $now,
            'amount' => 99000,
            'status' => CashFlowStatusEnum::Draft,
        ]);
        CashTransaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'cash_category_id' => $otherIncomeCategory->id,
            'reference_number' => 'CF-IN-1',
            'type' => CashFlowTypeEnum::CashIn,
            'source' => CashFlowSourceEnum::Manual,
            'transaction_date' => $now,
            'amount' => 4000,
            'status' => CashFlowStatusEnum::Posted,
        ]);
        CashTransaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'cash_category_id' => $capitalCategory->id,
            'reference_number' => 'CF-CAP-1',
            'type' => CashFlowTypeEnum::CashIn,
            'source' => CashFlowSourceEnum::Manual,
            'transaction_date' => $now,
            'amount' => 100000,
            'status' => CashFlowStatusEnum::Posted,
        ]);

        $startDate = $now->copy()->startOfDay();
        $endDate = $now->copy()->endOfDay();

        $report = $this->service->getReport(
            $this->business->id,
            [$this->outlet->id],
            $startDate,
            $endDate,
            ['all_tabs' => true]
        );

        $summary = $report['summary'];

        // Assert Revenue (Exclude Tax!)
        $this->assertSame(50000.0, $summary['gross_sales']);
        $this->assertSame(5000.0, $summary['total_discounts']);
        $this->assertSame(45000.0, $summary['net_sales']);
        $this->assertSame(2500.0, $summary['total_service_charge']);
        $this->assertSame(3000.0, $summary['total_shipping_fee']);
        $this->assertSame(50500.0, $summary['total_operating_revenue']);
        $this->assertSame(4500.0, $summary['total_tax']); // Memo only

        // Assert COGS & Gross Profit (50.500 - 20.000 = 30.500)
        $this->assertSame(20000.0, $summary['total_cogs']);
        $this->assertSame(30500.0, $summary['gross_profit']);

        // Assert Inventory Loss (10k + 5k - 2k = 13k) & Cash OPEX (12k) => Total OPEX 25k
        $this->assertSame(13000.0, $summary['net_inventory_loss']);
        $this->assertSame(12000.0, $summary['total_cash_expenses']);
        $this->assertSame(25000.0, $summary['total_operating_expenses']);

        // Assert EBIT (30.500 - 25.000 = 5.500) & Net Profit (5.500 + 4.000 = 9.500; CAPITAL 100k excluded!)
        $this->assertSame(5500.0, $summary['operating_profit']);
        $this->assertSame(4000.0, $summary['total_other_income']);
        $this->assertSame(9500.0, $summary['net_profit']);

        // Assert Category Breakdown
        $categories = $report['category_breakdown']->items();
        $this->assertCount(1, $categories);
        $this->assertSame('Minuman Kopi', $categories[0]['category_name']);
        $this->assertSame(20000.0, $categories[0]['total_cogs']);
        $this->assertSame(25000.0, $categories[0]['gross_profit']);

        // Assert Toggle include_cash_flow = false excludes OPEX Kas & Other Income
        $grossOnly = $this->service->getReport(
            $this->business->id,
            [$this->outlet->id],
            $startDate,
            $endDate,
            ['include_cash_flow' => false]
        );
        $this->assertSame(0.0, $grossOnly['summary']['total_cash_expenses']);
        $this->assertSame(0.0, $grossOnly['summary']['total_other_income']);
        $this->assertSame(17500.0, $grossOnly['summary']['net_profit']); // 30.500 - 13.000
    }

    public function test_it_filters_by_channel_and_computes_previous_period_comparison(): void
    {
        $today = Carbon::now()->startOfDay()->addHours(11);
        $yesterday = $today->copy()->subDay();

        // Previous period POS transaction: net 20.000
        Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::POS,
            'transaction_number' => 'TRX-PREV-POS',
            'transaction_date' => $yesterday,
            'subtotal' => 20000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'service_charge_amount' => 0,
            'shipping_fee' => 0,
            'total' => 20000,
            'status' => TransactionStatus::Completed,
            'payment_status' => TransactionPaymentStatus::Paid,
        ]);

        // Current period POS transaction: net 30.000 (+50% vs yesterday)
        Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::POS,
            'transaction_number' => 'TRX-NOW-POS',
            'transaction_date' => $today,
            'subtotal' => 30000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'service_charge_amount' => 0,
            'shipping_fee' => 0,
            'total' => 30000,
            'status' => TransactionStatus::Completed,
            'payment_status' => TransactionPaymentStatus::Paid,
        ]);

        // Current period Wholesale transaction: net 70.000
        Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::Wholesale,
            'transaction_number' => 'TRX-NOW-WS',
            'transaction_date' => $today,
            'subtotal' => 70000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'service_charge_amount' => 0,
            'shipping_fee' => 0,
            'total' => 70000,
            'status' => TransactionStatus::Completed,
            'payment_status' => TransactionPaymentStatus::Paid,
        ]);

        $posReport = $this->service->getReport(
            $this->business->id,
            [$this->outlet->id],
            $today->copy()->startOfDay(),
            $today->copy()->endOfDay(),
            ['channel' => SalesChannelEnum::POS->value]
        );

        $this->assertSame(30000.0, $posReport['summary']['net_sales']);
        $this->assertSame(20000.0, $posReport['summary']['previous']['total_operating_revenue']);
        $this->assertSame(50.0, $posReport['summary']['growth']['operating_revenue_pct']);

        $allReport = $this->service->getReport(
            $this->business->id,
            [$this->outlet->id],
            $today->copy()->startOfDay(),
            $today->copy()->endOfDay()
        );
        $this->assertSame(100000.0, $allReport['summary']['net_sales']);
    }

    public function test_statement_tab_executes_constant_o1_queries_without_tab_overfetching(): void
    {
        $now = Carbon::now()->startOfDay()->addHours(12);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->service->getReport(
            $this->business->id,
            [$this->outlet->id],
            $now->copy()->startOfDay(),
            $now->copy()->endOfDay(),
            ['tab' => 'statement', 'include_cash_flow' => true]
        );

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Statement tab runs strictly 5 O(1) aggregate queries (transactions, items, sales_returns, inventory_movements, cash_transactions)
        $this->assertCount(5, $queries);
    }
}
