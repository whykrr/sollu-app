<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\PlanEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SalesReturnStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Sales\SalesReturn;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Transactions\CashCategory;
use App\Models\Transactions\CashTransaction;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Reports\ProfitLossReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProfitLossPhase2IntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_statement_and_daily_breakdown_reconcile_with_phase2_metrics_using_bounded_queries(): void
    {
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(['code' => 'retail'], [
            'name' => 'Retail',
            'sort_order' => 1,
            'is_visible' => true,
            'features' => [
                FeatureEnum::POS->value,
                FeatureEnum::SALES_RETURN->value,
                FeatureEnum::CASH_FLOW->value,
                FeatureEnum::INTERNAL_CONSUMPTION->value,
                FeatureEnum::LANDED_COST->value,
            ],
        ]);

        $business = Business::create([
            'name' => 'PnL Phase 2 Biz',
            'owner_name' => 'Owner PnL',
            'email' => 'pnl2_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $proPlan->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => now()->subDay(),
            'expired_at' => now()->addDays(30),
        ]);

        $outlet = Outlet::create(['business_id' => $business->id, 'name' => 'Outlet PnL', 'slug' => 'outlet-pnl-'.uniqid(), 'is_active' => true]);
        $user = User::create(['business_id' => $business->id, 'name' => 'Owner', 'email' => 'opnl_'.uniqid().'@test.com', 'password' => bcrypt('password'), 'is_root_user' => true, 'is_active' => true]);
        $uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $product = Product::create(['business_id' => $business->id, 'name' => 'Prod', 'product_type' => 'basic', 'track_inventory' => true, 'is_active' => true]);
        $pItem = ProductItem::create(['business_id' => $business->id, 'product_id' => $product->id, 'name' => 'Prod', 'sku' => 'PR-'.uniqid(), 'item_type' => 'variant_sku', 'track_inventory' => true, 'is_active' => true]);
        $invItem = InventoryItem::create(['business_id' => $business->id, 'product_item_id' => $pItem->id, 'name' => 'Prod', 'uom_id' => $uom->id, 'track_inventory' => true, 'is_active' => true]);

        // Gross sales 500k, COGS 200k
        $tx = Transaction::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'channel' => SalesChannelEnum::POS,
            'transaction_number' => 'TRX-PNL-1',
            'transaction_date' => now(),
            'subtotal' => 500000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total' => 500000,
            'total_paid' => 500000,
            'balance_due' => 0,
            'payment_status' => TransactionPaymentStatus::Paid,
            'status' => TransactionStatus::Completed,
            'created_by' => $user->id,
        ]);
        TransactionItem::create([
            'business_id' => $business->id,
            'transaction_id' => $tx->id,
            'transaction_date' => $tx->transaction_date,
            'product_id' => $product->id,
            'product_item_id' => $pItem->id,
            'inventory_item_id' => $invItem->id,
            'product_name' => 'Prod',
            'qty' => 5,
            'price' => 100000,
            'subtotal' => 500000,
            'unit_cogs' => 40000,
            'cogs_amount' => 200000,
        ]);

        // Approved Sales Return: net 100k, COGS reversed 40k, scrap loss 40k
        SalesReturn::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'transaction_id' => $tx->id,
            'transaction_date' => $tx->transaction_date,
            'return_number' => 'SR-PNL-1',
            'return_date' => now(),
            'channel' => SalesChannelEnum::POS,
            'status' => SalesReturnStatus::Approved,
            'subtotal_returned' => 100000,
            'discount_returned' => 0,
            'tax_returned' => 0,
            'total_refund_amount' => 100000,
            'total_cogs_reversed' => 40000,
            'total_scrap_loss' => 40000,
            'reason' => 'Rusak',
            'created_by' => $user->id,
        ]);

        // Inventory OPEX movements: Scrap 40k, Internal Consumption 30k, Landed Cost Variance 20k
        InventoryMovement::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'inventory_item_id' => $invItem->id,
            'movement_type' => InventoryMovementType::SalesReturnScrap,
            'accounting_impact' => InventoryAccountingImpact::OperatingPnl,
            'qty_change' => 0,
            'stock_before' => 0,
            'stock_after' => 0,
            'unit_cost' => 40000,
            'total_cost' => 40000,
            'pnl_effect_amount' => 40000,
            'balance_value_after' => 0,
            'created_at' => now(),
        ]);
        InventoryMovement::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'inventory_item_id' => $invItem->id,
            'movement_type' => InventoryMovementType::InternalConsumption,
            'accounting_impact' => InventoryAccountingImpact::OperatingPnl,
            'qty_change' => -1,
            'stock_before' => 1,
            'stock_after' => 0,
            'unit_cost' => 30000,
            'total_cost' => 30000,
            'pnl_effect_amount' => 30000,
            'balance_value_after' => 0,
            'created_at' => now(),
        ]);
        InventoryMovement::create([
            'business_id' => $business->id,
            'outlet_id' => $outlet->id,
            'inventory_item_id' => $invItem->id,
            'movement_type' => InventoryMovementType::LandedCostVariance,
            'accounting_impact' => InventoryAccountingImpact::OperatingPnl,
            'qty_change' => 0,
            'stock_before' => 0,
            'stock_after' => 0,
            'unit_cost' => 20000,
            'total_cost' => 20000,
            'pnl_effect_amount' => 20000,
            'balance_value_after' => 0,
            'created_at' => now(),
        ]);

        // Cash Flow: 100k refund (MUST be excluded) + 50k manual electricity expense (MUST be included)
        $catRefund = CashCategory::create(['id' => (string) Str::uuid(), 'business_id' => $business->id, 'type' => CashFlowTypeEnum::CashOut, 'name' => 'Refund Retur', 'code' => 'SALES_REFUND', 'is_system' => true, 'is_active' => true]);
        $catOps = CashCategory::create(['id' => (string) Str::uuid(), 'business_id' => $business->id, 'type' => CashFlowTypeEnum::CashOut, 'name' => 'Listrik', 'code' => 'ELEC', 'is_system' => false, 'is_active' => true]);

        CashTransaction::create([
            'business_id' => $business->id, 'outlet_id' => $outlet->id, 'cash_category_id' => $catRefund->id,
            'reference_number' => 'CF-RET-1', 'type' => CashFlowTypeEnum::CashOut, 'source' => CashFlowSourceEnum::SalesReturn,
            'transaction_date' => now(), 'amount' => 100000, 'status' => CashFlowStatusEnum::Posted, 'created_by' => $user->id,
        ]);
        CashTransaction::create([
            'business_id' => $business->id, 'outlet_id' => $outlet->id, 'cash_category_id' => $catOps->id,
            'reference_number' => 'CF-OPS-1', 'type' => CashFlowTypeEnum::CashOut, 'source' => CashFlowSourceEnum::Manual,
            'transaction_date' => now(), 'amount' => 50000, 'status' => CashFlowStatusEnum::Posted, 'created_by' => $user->id,
        ]);

        DB::enableQueryLog();
        $report = app(ProfitLossReportService::class)->getReport(
            businessId: $business->id,
            outletIds: [$outlet->id],
            startDate: now()->startOfDay(),
            endDate: now()->endOfDay(),
            filters: ['all_tabs' => true, 'include_cash_flow' => true],
        );
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $s = $report['summary'];
        // Net sales = 500k - 100k = 400k
        $this->assertEquals(400000.0, $s['net_sales']);
        // Net COGS = 200k - 40k + 20k (landed variance) = 180k
        $this->assertEquals(180000.0, $s['total_cogs']);
        // Gross Profit = 400k - 180k = 220k
        $this->assertEquals(220000.0, $s['gross_profit']);
        // OPEX = scrap(40k) + consumption(30k) + cash_elec(50k) = 120k (refund 100k excluded!)
        $this->assertEquals(120000.0, $s['total_operating_expenses']);
        // Net Profit = 220k - 120k = 100k
        $this->assertEquals(100000.0, $s['net_profit']);

        // Daily breakdown MUST reconcile exactly with Statement!
        $daily = $report['daily_breakdown']->items()[0];
        $this->assertEquals(400000.0, $daily['net_sales']);
        $this->assertEquals(180000.0, $daily['cogs_amount']);
        $this->assertEquals(220000.0, $daily['gross_profit']);
        $this->assertEquals(120000.0, $daily['operating_expenses']);
        $this->assertEquals(100000.0, $daily['net_profit']);

        $this->assertLessThan(15, $queryCount, 'ProfitLoss report must stay strictly O(1) bounded queries.');
    }
}
