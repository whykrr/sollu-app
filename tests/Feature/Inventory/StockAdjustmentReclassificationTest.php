<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\FeatureEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockAdjustment;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\StockAdjustmentReclassificationService;
use App\Services\App\Inventory\StockAdjustmentService;
use App\Services\App\Inventory\StockOpeningBalanceService;
use App\Services\App\Reports\ProfitLossReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockAdjustmentReclassificationTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected User $staff;

    protected InventoryItem $item;

    protected StockAdjustmentService $adjService;

    protected StockAdjustmentReclassificationService $reclassService;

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
                FeatureEnum::STOCK_ADJUSTMENTS->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Reclass Test Biz',
            'owner_name' => 'Owner RC',
            'email' => 'owner_rc_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                ],
                'inventory_sod' => ['enabled' => false],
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
            'name' => 'Outlet RC',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner RC',
            'email' => $this->business->email,
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);
        $this->owner->outlets()->attach($this->outlet->id);

        $this->staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff RC',
            'email' => 'staff_rc_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $this->staff->outlets()->attach($this->outlet->id);

        $uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Teh Botol',
            'product_type' => 'basic',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'name' => 'Teh Botol',
            'sku' => 'TEH-001',
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->item = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'name' => 'Teh Botol',
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->item->id,
            'current_stock' => 100,
            'average_cost' => 10000,
            'last_cost' => 10000,
            'total_value' => 1000000,
        ]);

        $this->adjService = app(StockAdjustmentService::class);
        $this->reclassService = app(StockAdjustmentReclassificationService::class);
        $this->pnlService = app(ProfitLossReportService::class);
    }

    public function test_bulk_reclassification_clears_pnl_without_changing_stock_and_supports_undo(): void
    {
        $adj1 = $this->adjService->create([
            'outlet_id' => $this->outlet->id,
            'is_draft' => false,
            'notes' => 'Koreksi migrasi 1',
            'items' => [
                ['inventory_item_id' => $this->item->id, 'reason' => AdjustmentReason::Correction->value, 'qty_change' => -10],
            ],
        ], $this->owner);

        $adj2 = $this->adjService->create([
            'outlet_id' => $this->outlet->id,
            'is_draft' => false,
            'notes' => 'Koreksi migrasi 2',
            'items' => [
                ['inventory_item_id' => $this->item->id, 'reason' => AdjustmentReason::Correction->value, 'qty_change' => -5],
            ],
        ], $this->owner);

        // Before reclassification: stock = 85, P&L waste_cost = 150,000
        $beforeReport = $this->pnlService->getReport(
            $this->business->id,
            [$this->outlet->id],
            now()->startOfDay(),
            now()->endOfDay(),
            ['include_cash_flow' => false]
        );
        $this->assertEqualsWithDelta(150000.0, (float) $beforeReport['summary']['waste_cost'], 0.01);

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });

        $result = $this->reclassService->reclassifyAsOpeningEquity(
            [$adj1->id, $adj2->id],
            'Koreksi salah input stok awal saat migrasi toko',
            $this->owner,
        );

        $this->assertSame(2, $result['reclassified_count']);
        $this->assertEqualsWithDelta(150000.0, $result['total_pnl_cleared'], 0.01);
        $this->assertLessThan(15, $queryCount, "Expected O(1) bounded queries, got {$queryCount}");

        // Physical stock and HPP MUST remain unchanged
        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->item->id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(85.0, (float) $balance->current_stock, 0.0001);
        $this->assertEqualsWithDelta(10000.0, (float) $balance->average_cost, 0.0001);

        // After reclassification: P&L waste_cost = 0, memo shows -150,000
        $afterReport = $this->pnlService->getReport(
            $this->business->id,
            [$this->outlet->id],
            now()->startOfDay(),
            now()->endOfDay(),
            ['include_cash_flow' => false]
        );
        $this->assertEqualsWithDelta(0.0, (float) $afterReport['summary']['waste_cost'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $afterReport['summary']['net_profit'], 0.01);
        $this->assertEqualsWithDelta(-150000.0, (float) $afterReport['summary']['opening_equity_adjustment'], 0.01);

        // Undo reclassification on adj1 restores 100,000 back to P&L
        $this->reclassService->revertToOperatingPnl($adj1->fresh(), 'Ternyata susut operasional', $this->owner);

        $revertedReport = $this->pnlService->getReport(
            $this->business->id,
            [$this->outlet->id],
            now()->startOfDay(),
            now()->endOfDay(),
            ['include_cash_flow' => false]
        );
        $this->assertEqualsWithDelta(100000.0, (float) $revertedReport['summary']['waste_cost'], 0.01);
        $this->assertEqualsWithDelta(-50000.0, (float) $revertedReport['summary']['opening_equity_adjustment'], 0.01);

        // Headers & movements match
        $this->assertSame(InventoryAccountingImpact::OperatingPnl, $adj1->fresh()->accounting_impact);
        $this->assertSame(InventoryAccountingImpact::OpeningEquity, $adj2->fresh()->accounting_impact);
        $this->assertSame(
            InventoryAccountingImpact::OperatingPnl,
            InventoryMovement::where('reference_type', StockAdjustment::class)->where('reference_id', $adj1->id)->first()->accounting_impact
        );
    }

    public function test_unauthorized_user_and_locked_outlet_block_reclassification(): void
    {
        $adj = $this->adjService->create([
            'outlet_id' => $this->outlet->id,
            'is_draft' => false,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'reason' => AdjustmentReason::Correction->value, 'qty_change' => -2],
            ],
        ], $this->owner);

        try {
            $this->reclassService->reclassifyAsOpeningEquity([$adj->id], 'Coba bypass', $this->staff);
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        app(StockOpeningBalanceService::class)->lockOutlet($this->outlet, $this->owner, 'Sudah tutup migrasi');

        $this->expectException(\DomainException::class);
        $this->reclassService->reclassifyAsOpeningEquity([$adj->id], 'Coba saat terkunci', $this->owner);
    }
}
