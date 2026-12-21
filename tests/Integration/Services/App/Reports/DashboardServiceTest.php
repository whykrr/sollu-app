<?php

namespace Tests\Integration\Services\App\Reports;

use App\Enums\ReportVisibilityKeyEnum;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\PaymentMethod;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\Sales\TransactionPayment;
use App\Models\User;
use App\Services\App\Reports\DashboardService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardServiceTest extends TestCase
{
    use RefreshDatabase;

    protected DashboardService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new DashboardService;
    }

    protected function createMerchant(string $name): Business
    {
        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        return Business::create([
            'name' => $name,
            'owner_name' => 'Owner '.$name,
            'email' => 'biz_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);
    }

    public function test_it_returns_dashboard_metrics_and_trends_with_tenant_isolation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $businessA = $this->createMerchant('Business Utama');
        $businessId = $businessA->id;

        // Create secondary business to test strict tenant isolation
        $otherBusiness = $this->createMerchant('Competitor Store');

        $outletA = Outlet::create([
            'business_id' => $businessId,
            'name' => 'Outlet Utama',
        ]);

        $outletOther = Outlet::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Outlet Competitor',
        ]);

        $category = ProductCategory::create([
            'business_id' => $businessId,
            'name' => 'Makanan',
        ]);

        $productA = Product::create([
            'business_id' => $businessId,
            'product_category_id' => $category->id,
            'name' => 'Nasi Goreng Spesial',
            'product_type' => 'basic',
            'sellable' => true,
            'is_show' => true,
        ]);

        $paymentMethod = PaymentMethod::create([
            'business_id' => $businessId,
            'name' => 'QRIS',
            'type' => 'digital',
        ]);

        $now = Carbon::now();

        // Transaction for Business A
        $txA = Transaction::create([
            'outlet_id' => $outletA->id,
            'status' => 'completed',
            'subtotal' => 150000,
            'total' => 150000,
            'transaction_number' => 'TRX-001',
            'created_at' => $now,
        ]);

        TransactionItem::create([
            'transaction_id' => $txA->id,
            'product_id' => $productA->id,
            'product_name' => 'Nasi Goreng Spesial',
            'qty' => 3,
            'price' => 50000,
            'subtotal' => 150000,
        ]);

        TransactionPayment::create([
            'transaction_id' => $txA->id,
            'payment_method_id' => $paymentMethod->id,
            'amount' => 150000,
        ]);

        // Transaction for Other Business (MUST NOT LEAK)
        $txOther = Transaction::create([
            'outlet_id' => $outletOther->id,
            'status' => 'completed',
            'subtotal' => 999000,
            'total' => 999000,
            'transaction_number' => 'TRX-OTHER-999',
            'created_at' => $now,
        ]);

        // Inventory item below minimum stock for Business A
        $productItem = ProductItem::create([
            'business_id' => $businessId,
            'name' => 'Beras Premium',
            'item_type' => 'raw_material',
            'track_inventory' => true,
        ]);

        $invItem = InventoryItem::create([
            'business_id' => $businessId,
            'product_item_id' => $productItem->id,
            'minimum_stock' => 10,
        ]);

        DB::table('inventory_balances')->insert([
            'id' => Str::uuid()->toString(),
            'business_id' => $businessId,
            'outlet_id' => $outletA->id,
            'inventory_item_id' => $invItem->id,
            'current_stock' => 4,
            'minimum_stock' => 10,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $startDate = $now->copy()->startOfDay();
        $endDate = $now->copy()->endOfDay();
        $prevStartDate = $now->copy()->subDay()->startOfDay();
        $prevEndDate = $now->copy()->subDay()->endOfDay();

        // 1. Test Metrics & Multi-Tenant Isolation (Semua Outlet)
        $metrics = $this->service->getMetrics($businessId, [], $startDate, $endDate, $prevStartDate, $prevEndDate);
        $this->assertEquals(150000.0, $metrics['totalSales']['now']);
        $this->assertEquals(1, $metrics['totalTransactions']['now']);
        $this->assertEquals(150000.0, $metrics['averageSales']['now']);
        $this->assertEquals(1, $metrics['lowStockCount']);

        // 2. Test Sales Trend (Today)
        $trend = $this->service->getSalesTrend($businessId, [], $startDate, $endDate, $prevStartDate, $prevEndDate, true);
        $this->assertCount(24, $trend['label']);
        $this->assertCount(2, $trend['value']);
        $this->assertEquals('Periode Ini', $trend['value'][0]['title']);

        // 3. Test Category Sales Trend
        $categoryTrend = $this->service->getCategorySalesTrend($businessId, [], $startDate, $endDate);
        $this->assertContains('Makanan', $categoryTrend['label']);
        $this->assertContains(150000.0, $categoryTrend['value']);

        // 4. Test Payment Method Summary
        $paymentSummary = $this->service->getPaymentMethodSummary($businessId, [], $startDate, $endDate);
        $this->assertContains('QRIS', $paymentSummary['label']);
        $this->assertContains(100, $paymentSummary['value']);

        // 5. Test Most Sold Products
        $mostSold = $this->service->getMostSoldProducts($businessId, [], $startDate, $endDate);
        $this->assertCount(1, $mostSold);
        $this->assertEquals('Nasi Goreng Spesial', $mostSold[0]['name']);
        $this->assertEquals(3, $mostSold[0]['total']);
        $this->assertEquals(150000.0, $mostSold[0]['revenue']);

        // 6. Test Low Stock Products
        $lowStock = $this->service->getLowStockProducts($businessId, []);
        $this->assertCount(1, $lowStock);
        $this->assertEquals('Beras Premium', $lowStock[0]['name']);
        $this->assertEquals(4, $lowStock[0]['stock']);
        $this->assertEquals(10, $lowStock[0]['min_stock']);

        // 7. Test Product Not Sold
        $unsoldProduct = Product::create([
            'business_id' => $businessId,
            'name' => 'Es Teh Manis',
            'product_type' => 'basic',
            'sellable' => true,
            'is_show' => true,
        ]);
        $notSold = $this->service->getProductNotSold($businessId, [], $startDate, $endDate);
        $this->assertCount(1, $notSold);
        $this->assertEquals('Es Teh Manis', $notSold[0]['name']);

        // 8. Full getDashboardData Caching Test
        $data = $this->service->getDashboardData($businessId, ['period' => 'today']);
        $this->assertArrayHasKey('totalSales', $data);
        $this->assertArrayHasKey('flashSummary', $data);
        $this->assertArrayHasKey('salesTrend', $data);
        $this->assertArrayHasKey('filters', $data);
        $this->assertEquals('Hari Ini', $data['filters']['period_label']);
    }

    public function test_it_uses_transaction_date_and_calculates_flash_summary_and_net_payments_accurately(): void
    {
        $this->seed(DatabaseSeeder::class);

        $business = $this->createMerchant('Flash Report Biz');
        $outlet = Outlet::create([
            'business_id' => $business->id,
            'name' => 'Outlet Flash',
        ]);
        $product = Product::create([
            'business_id' => $business->id,
            'name' => 'Kopi Susu',
            'product_type' => 'basic',
            'sellable' => true,
            'is_show' => true,
        ]);
        $cashMethod = PaymentMethod::create([
            'business_id' => $business->id,
            'name' => 'Tunai',
            'type' => 'cash',
        ]);

        // Backdated transaction (transaction_date = yesterday, created_at = today)
        // Must count toward yesterday, NOT today!
        $yesterday = Carbon::now()->subDay()->setTime(14, 0);
        Transaction::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'status' => 'completed',
            'subtotal' => 90000,
            'total' => 90000,
            'transaction_number' => 'TRX-BACKDATE',
            'transaction_date' => $yesterday,
            'created_at' => Carbon::now(),
        ]);

        // Today transaction with discount, tax, service charge, COGS, and cash change
        $todayTx = Transaction::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'status' => 'completed',
            'subtotal' => 200000,
            'discount_amount' => 20000,
            'tax_amount' => 18000,
            'service_charge_amount' => 5000,
            'total' => 203000,
            'transaction_number' => 'TRX-TODAY-1',
            'transaction_date' => Carbon::now()->setTime(10, 30),
        ]);

        TransactionItem::create([
            'transaction_id' => $todayTx->id,
            'transaction_date' => $todayTx->transaction_date,
            'business_id' => $business->id,
            'product_id' => $product->id,
            'product_name' => 'Kopi Susu',
            'qty' => 2,
            'price' => 100000,
            'subtotal' => 200000,
            'cogs_amount' => 80000,
        ]);

        TransactionPayment::create([
            'transaction_id' => $todayTx->id,
            'transaction_date' => $todayTx->transaction_date,
            'payment_method_id' => $cashMethod->id,
            'amount' => 250000,
            'change_amount' => 47000,
        ]);

        // Without cost permission: gross_profit must stay null
        $withoutCost = $this->service->getDashboardData($business->id, ['period' => 'today'], [], false);
        $this->assertEquals(203000.0, $withoutCost['totalSales']['now']);
        $this->assertEquals(90000.0, $withoutCost['totalSales']['previous']);
        $this->assertEquals(200000.0, $withoutCost['flashSummary']['gross_sales']);
        $this->assertEquals(20000.0, $withoutCost['flashSummary']['total_discount']);
        $this->assertEquals(18000.0, $withoutCost['flashSummary']['total_tax']);
        $this->assertEquals(5000.0, $withoutCost['flashSummary']['total_service_charge']);
        $this->assertEquals(203000.0, $withoutCost['flashSummary']['net_sales']);
        $this->assertFalse($withoutCost['flashSummary']['can_view_cost']);
        $this->assertNull($withoutCost['flashSummary']['gross_profit']);
        $this->assertNull($withoutCost['flashSummary']['total_cogs']);

        // Net payment must exclude change_amount (250000 - 47000 = 203000)
        $this->assertEquals([203000.0], $withoutCost['paymentMethodSummary']['revenue']);

        // With cost permission: gross_profit & margin are computed accurately
        $withCost = $this->service->getDashboardData($business->id, ['period' => 'today'], [], true);
        $this->assertTrue($withCost['flashSummary']['can_view_cost']);
        $this->assertEquals(80000.0, $withCost['flashSummary']['total_cogs']);
        $this->assertEquals(123000.0, $withCost['flashSummary']['gross_profit']);
        $this->assertEquals(60.6, $withCost['flashSummary']['gross_profit_margin']);
    }

    public function test_it_filters_low_stock_by_active_tracked_per_outlet_balances_and_bounds_queries(): void
    {
        $this->seed(DatabaseSeeder::class);

        $business = $this->createMerchant('Low Stock Biz');
        $outlet = Outlet::create(['business_id' => $business->id, 'name' => 'Outlet 1']);

        // 1. Valid tracked low stock item
        $trackedPi = ProductItem::create([
            'business_id' => $business->id,
            'name' => 'Gula Aren',
            'item_type' => 'raw_material',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $trackedInv = InventoryItem::create([
            'business_id' => $business->id,
            'product_item_id' => $trackedPi->id,
            'minimum_stock' => 10,
            'is_active' => true,
        ]);
        DB::table('inventory_balances')->insert([
            'id' => Str::uuid()->toString(),
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'inventory_item_id' => $trackedInv->id,
            'current_stock' => 2.5,
            'minimum_stock' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Item with minimum_stock = 0 and current_stock = 0 (must NOT trigger false alert)
        $zeroMinPi = ProductItem::create([
            'business_id' => $business->id,
            'name' => 'Item Tanpa Min Stok',
            'item_type' => 'raw_material',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $zeroMinInv = InventoryItem::create([
            'business_id' => $business->id,
            'product_item_id' => $zeroMinPi->id,
            'minimum_stock' => 0,
            'is_active' => true,
        ]);
        DB::table('inventory_balances')->insert([
            'id' => Str::uuid()->toString(),
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'inventory_item_id' => $zeroMinInv->id,
            'current_stock' => 0,
            'minimum_stock' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 3. Untracked item (must NOT trigger alert)
        $untrackedPi = ProductItem::create([
            'business_id' => $business->id,
            'name' => 'Jasa Antar',
            'item_type' => 'variant_sku',
            'track_inventory' => false,
            'is_active' => true,
        ]);
        $untrackedInv = InventoryItem::create([
            'business_id' => $business->id,
            'product_item_id' => $untrackedPi->id,
            'minimum_stock' => 5,
            'is_active' => true,
        ]);
        DB::table('inventory_balances')->insert([
            'id' => Str::uuid()->toString(),
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'inventory_item_id' => $untrackedInv->id,
            'current_stock' => 1,
            'minimum_stock' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Verify query count is O(1) bounded (<= 16 queries across full Executive Hub sections)
        DB::flushQueryLog();
        DB::enableQueryLog();
        $data = $this->service->getDashboardData($business->id, ['period' => 'today'], [$outlet->id], true);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(16, $queryCount);
        $this->assertEquals(1, $data['lowStockCount']);
        $this->assertCount(1, $data['lowStockProduct']);
        $this->assertEquals('Gula Aren', $data['lowStockProduct'][0]['name']);
        $this->assertEquals(2.5, $data['lowStockProduct'][0]['stock']);

        // Cache invalidation check when a new transaction is saved via Eloquent Observer
        Transaction::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'status' => 'completed',
            'subtotal' => 50000,
            'total' => 50000,
            'transaction_number' => 'TRX-NEW-1',
            'transaction_date' => now(),
        ]);

        $refreshed = $this->service->getDashboardData($business->id, ['period' => 'today'], [$outlet->id], true);
        $this->assertEquals(1, $refreshed['totalTransactions']['now']);
        $this->assertEquals(50000.0, $refreshed['totalSales']['now']);
    }

    public function test_it_returns_channel_mix_finance_pulse_active_shifts_action_center_outlet_performance_and_recent_transactions(): void
    {
        $this->seed(DatabaseSeeder::class);

        $business = $this->createMerchant('Executive Cafe Group');
        $owner = User::create([
            'business_id' => $business->id,
            'name' => 'Owner Cafe',
            'email' => 'owner_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
        ]);
        $outletA = Outlet::create(['business_id' => $business->id, 'name' => 'Cabang Pusat']);
        $outletB = Outlet::create(['business_id' => $business->id, 'name' => 'Cabang Selatan']);

        $now = Carbon::now();

        // POS transaction at Outlet A
        Transaction::create([
            'business_id' => $business->id,
            'outlet_id' => $outletA->id,
            'channel' => 'pos',
            'status' => 'completed',
            'subtotal' => 200000,
            'total' => 200000,
            'total_paid' => 200000,
            'balance_due' => 0,
            'transaction_number' => 'POS-101',
            'transaction_date' => $now->copy()->setHour(10)->setMinute(15),
        ]);

        // Wholesale invoice overdue at Outlet B
        $invTx = Transaction::create([
            'business_id' => $business->id,
            'outlet_id' => $outletB->id,
            'channel' => 'wholesale',
            'status' => 'completed',
            'subtotal' => 500000,
            'total' => 500000,
            'total_paid' => 100000,
            'balance_due' => 400000,
            'transaction_number' => 'INV-201',
            'transaction_date' => $now->copy()->setHour(14)->setMinute(0),
        ]);
        DB::table('transaction_invoices')->insert([
            'id' => Str::uuid()->toString(),
            'transaction_id' => $invTx->id,
            'invoice_number' => 'INV-201',
            'invoice_date' => $now->copy()->subDays(10)->toDateString(),
            'due_date' => $now->copy()->subDays(2)->toDateString(),
            'status' => 'completed',
            'created_by' => $owner->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Open Cashier Shift at Outlet A
        DB::table('shifts')->insert([
            'id' => Str::uuid()->toString(),
            'outlet_id' => $outletA->id,
            'user_id' => $owner->id,
            'shift_number' => 'SHF-001',
            'opening_cash' => 300000,
            'total_sales' => 200000,
            'status' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Pending Purchase Order
        DB::table('purchase_orders')->insert([
            'id' => Str::uuid()->toString(),
            'business_id' => $business->id,
            'outlet_id' => $outletA->id,
            'po_number' => 'PO-001',
            'order_date' => $now->toDateString(),
            'status' => 'pending_approval',
            'total_amount' => 150000,
            'created_by' => $owner->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $data = $this->service->getDashboardData($business->id, ['period' => 'today'], [], true);

        $this->assertEquals(700000.0, $data['totalSales']['now']);
        $this->assertEquals(200000.0, $data['channelBreakdown']['pos']['net_sales']);
        $this->assertEquals(500000.0, $data['channelBreakdown']['wholesale']['net_sales']);

        $this->assertEquals('14:00', $data['peakHours']['peak_hour']);
        $this->assertEquals(500000.0, $data['peakHours']['peak_sales']);

        $this->assertTrue($data['financePulse']['receivables']['enabled']);
        $this->assertEquals(400000.0, $data['financePulse']['receivables']['unpaid_amount']);
        $this->assertEquals(400000.0, $data['financePulse']['receivables']['overdue_amount']);
        $this->assertEquals(1, $data['financePulse']['receivables']['overdue_count']);

        $this->assertEquals(1, $data['activeShifts']['open_count']);
        $this->assertEquals('SHF-001', $data['activeShifts']['items'][0]['shift_number']);

        $this->assertEquals(1, $data['actionCenter']['counts']['po_pending']);
        $this->assertEquals(1, $data['actionCenter']['counts']['overdue_invoices']);

        $this->assertCount(2, $data['outletPerformance']);
        $this->assertEquals('Cabang Selatan', $data['outletPerformance'][0]['outlet_name']);
        $this->assertCount(2, $data['recentTransactions']);

        // Capability-isolated caching check: restricted capabilities must not receive receivables/shifts
        $restricted = $this->service->getDashboardData(
            $business->id,
            ['period' => 'today'],
            [$outletA->id],
            false,
            true,
            [
                'view_cost' => false,
                'report_sales' => false,
                'report_product' => false,
                'pos' => true,
                'sales_invoice' => false,
                'cash_flow' => false,
                'shift' => false,
                'inventory' => false,
                'purchase_order' => false,
                'stock_opname' => false,
                'stock_adjustment' => false,
                'stock_transfer' => false,
                'stock_conversion' => false,
                'multi_outlet' => false,
            ]
        );

        $this->assertFalse($restricted['financePulse']['receivables']['enabled']);
        $this->assertFalse($restricted['activeShifts']['enabled']);
        $this->assertEquals(0.0, $restricted['totalSales']['now']);
        $this->assertEmpty($restricted['mostSoldProducts']);
        $this->assertEmpty($restricted['outletPerformance']);
        $this->assertCount(1, $restricted['recentTransactions']);
        $this->assertEquals('POS-101', $restricted['recentTransactions'][0]['transaction_number']);

        // Zero-query RBAC short-circuit check when all dashboard capabilities are blocked
        DB::flushQueryLog();
        DB::enableQueryLog();
        $zeroCap = $this->service->getDashboardData(
            $business->id,
            ['period' => 'today', 'outlet' => $outletA->id],
            [$outletA->id],
            false,
            true,
            [
                'view_cost' => false,
                'report_sales' => false,
                'report_product' => false,
                'pos' => false,
                'sales_invoice' => false,
                'cash_flow' => false,
                'shift' => false,
                'inventory' => false,
                'purchase_order' => false,
                'stock_opname' => false,
                'stock_adjustment' => false,
                'stock_transfer' => false,
                'stock_conversion' => false,
                'multi_outlet' => false,
            ]
        );
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(0.0, $zeroCap['totalSales']['now']);
        $this->assertEmpty($zeroCap['recentTransactions']);
        // Only outlet existence validation runs; zero sales, product, inventory, shift, or cash_flow queries execute
        $this->assertCount(1, $queries);

        // Zero-query visibility short-circuit check when all 13 overview sections are hidden
        $allHidden = array_fill_keys(
            array_map(static fn (ReportVisibilityKeyEnum $c): string => $c->value, ReportVisibilityKeyEnum::overviewCases()),
            false
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $hiddenData = $this->service->getDashboardData(
            $business->id,
            ['period' => 'today', 'outlet' => $outletA->id],
            [$outletA->id],
            true,
            true,
            [],
            $allHidden
        );
        $hiddenQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertEquals(0.0, $hiddenData['totalSales']['now']);
        $this->assertEmpty($hiddenData['recentTransactions']);
        $this->assertFalse($hiddenData['visibility'][ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value]);
        $this->assertCount(1, $hiddenQueries);
    }
}
