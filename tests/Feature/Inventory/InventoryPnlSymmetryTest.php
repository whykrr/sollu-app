<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PlanEnum;
use App\Enums\StockTransferMode;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\StockAdjustmentService;
use App\Services\App\Inventory\StockTransferService;
use App\Services\App\Reports\ProfitLossReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryPnlSymmetryTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outletA;

    protected Outlet $outletB;

    protected User $owner;

    protected InventoryItem $item;

    protected StockAdjustmentService $adjService;

    protected StockTransferService $transferService;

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
                FeatureEnum::STOCK_TRANSFERS->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Symmetry Biz',
            'owner_name' => 'Owner Sym',
            'email' => 'sym_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                    FeatureEnum::STOCK_TRANSFERS->value,
                ],
                'inventory_sod' => ['enabled' => false],
                'inventory_transfer' => ['transfer_mode' => StockTransferMode::TWO_STEP->value],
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

        $this->outletA = Outlet::create(['business_id' => $this->business->id, 'name' => 'Origin', 'is_active' => true]);
        $this->outletB = Outlet::create(['business_id' => $this->business->id, 'name' => 'Dest', 'is_active' => true]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner Sym',
            'email' => $this->business->email,
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);
        $this->owner->outlets()->attach([$this->outletA->id, $this->outletB->id]);

        $uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $prod = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Susu UHT',
            'product_type' => 'basic',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prod->id,
            'name' => 'Susu UHT',
            'sku' => 'SUSU-001',
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->item = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'name' => 'Susu UHT',
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outletA->id,
            'inventory_item_id' => $this->item->id,
            'current_stock' => 50,
            'average_cost' => 10000,
            'last_cost' => 10000,
            'total_value' => 500000,
        ]);

        $this->adjService = app(StockAdjustmentService::class);
        $this->transferService = app(StockTransferService::class);
        $this->pnlService = app(ProfitLossReportService::class);
    }

    public function test_waste_hits_pnl_and_voiding_both_waste_and_adjustment_in_nets_to_zero(): void
    {
        // 1. Waste -5 @ 10,000 = +50,000 OPEX
        $waste = $this->adjService->create([
            'outlet_id' => $this->outletA->id,
            'is_draft' => false,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'reason' => AdjustmentReason::Waste->value, 'qty_change' => -5],
            ],
        ], $this->owner);

        $pnl1 = $this->getPnlSummary();
        $this->assertEqualsWithDelta(50000.0, (float) $pnl1['waste_cost'], 0.01);

        // 2. Void Waste -> cancels OPEX to 0
        $this->adjService->void($waste->fresh(), $this->owner, 'Salah input waste');
        $pnl2 = $this->getPnlSummary();
        $this->assertEqualsWithDelta(0.0, (float) $pnl2['waste_cost'], 0.01);

        // 3. AdjustmentIn +4 @ 10,000 = -40,000 recovery, then Void -> cancels to 0 (NOT falsely booked as extra loss)
        $adjIn = $this->adjService->create([
            'outlet_id' => $this->outletA->id,
            'is_draft' => false,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'reason' => AdjustmentReason::Correction->value, 'qty_change' => 4, 'unit_cost' => 10000],
            ],
        ], $this->owner);

        $pnl3 = $this->getPnlSummary();
        $this->assertEqualsWithDelta(-40000.0, (float) $pnl3['waste_cost'], 0.01);

        $this->adjService->void($adjIn->fresh(), $this->owner, 'Salah input masuk');
        $pnl4 = $this->getPnlSummary();
        $this->assertEqualsWithDelta(0.0, (float) $pnl4['waste_cost'], 0.01);
    }

    public function test_two_step_transfer_shortage_books_transit_loss_and_void_reverses_both_stock_and_pnl(): void
    {
        $transfer = $this->transferService->createTransfer([
            'from_outlet_id' => $this->outletA->id,
            'to_outlet_id' => $this->outletB->id,
            'submit_action' => 'submit',
            'items' => [
                ['inventory_item_id' => $this->item->id, 'qty' => 10],
            ],
        ], $this->owner);

        $transferItem = $transfer->items()->firstOrFail();

        // Receive only 8 out of 10 => 2 units lost in transit (2 * 10,000 = 20,000)
        $this->transferService->completeTransfer($transfer, [
            'items' => [
                [
                    'id' => $transferItem->id,
                    'qty_received' => 8,
                    'difference_reason' => 'Pecah di perjalanan',
                ],
            ],
        ], $this->owner);

        $this->assertSame(
            1,
            InventoryMovement::where('movement_type', InventoryMovementType::TransitLoss->value)
                ->where('reference_id', $transfer->id)
                ->count()
        );

        // Origin stock must be 40 (50 - 10), Dest = 8, Transit loss P&L = 20,000
        $this->assertEqualsWithDelta(40.0, (float) InventoryBalance::where('outlet_id', $this->outletA->id)->value('current_stock'), 0.0001);
        $this->assertEqualsWithDelta(8.0, (float) InventoryBalance::where('outlet_id', $this->outletB->id)->value('current_stock'), 0.0001);
        $this->assertEqualsWithDelta(20000.0, (float) $this->getPnlSummary()['transit_loss_cost'], 0.01);

        // Sum of qty_change on origin ledger matches current_stock (40)
        $sumOriginLedger = (float) InventoryMovement::where('outlet_id', $this->outletA->id)
            ->where('inventory_item_id', $this->item->id)
            ->sum('qty_change');
        $this->assertEqualsWithDelta(-10.0, $sumOriginLedger, 0.0001);

        // Voiding completed transfer restores FULL 10 to origin (50), 0 at dest, and transit_loss_cost back to 0!
        $this->transferService->voidTransfer($transfer->fresh(), ['void_reason' => 'Batal kirim'], $this->owner);

        $this->assertEqualsWithDelta(50.0, (float) InventoryBalance::where('outlet_id', $this->outletA->id)->value('current_stock'), 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) InventoryBalance::where('outlet_id', $this->outletB->id)->value('current_stock'), 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $this->getPnlSummary()['transit_loss_cost'], 0.01);
    }

    /**
     * @return array<string, mixed>
     */
    private function getPnlSummary(): array
    {
        return $this->pnlService->getReport(
            $this->business->id,
            [$this->outletA->id, $this->outletB->id],
            now()->startOfDay(),
            now()->endOfDay(),
            ['include_cash_flow' => false]
        )['summary'];
    }
}
