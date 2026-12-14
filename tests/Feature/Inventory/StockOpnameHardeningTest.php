<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PlanEnum;
use App\Enums\StockOpnameStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\StockOpnameService;
use App\Services\App\Reports\ProfitLossReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockOpnameHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected InventoryItem $item;

    protected StockOpnameService $opnameService;

    protected InventoryCostingService $costingService;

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
                FeatureEnum::STOCK_OPNAME->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Opname Hardening Biz',
            'owner_name' => 'Owner OP',
            'email' => 'op_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_OPNAME->value,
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

        $this->outlet = Outlet::create(['business_id' => $this->business->id, 'name' => 'Outlet OP', 'is_active' => true]);
        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner OP',
            'email' => $this->business->email,
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);
        $this->owner->outlets()->attach($this->outlet->id);

        $uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $prod = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Gula Pasir',
            'product_type' => 'basic',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prod->id,
            'name' => 'Gula Pasir',
            'sku' => 'GULA-001',
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->item = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'name' => 'Gula Pasir',
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->item->id,
            'current_stock' => 20,
            'average_cost' => 10000,
            'last_cost' => 10000,
            'total_value' => 200000,
        ]);

        $this->opnameService = app(StockOpnameService::class);
        $this->costingService = app(InventoryCostingService::class);
        $this->pnlService = app(ProfitLossReportService::class);
    }

    public function test_live_reconciliation_prevents_double_deduction_when_sale_occurs_mid_opname(): void
    {
        // 1. Start opname while system_qty = 20 (client tries spoofing system_qty = 999 -> server ignores!)
        $opname = $this->opnameService->createOpname([
            'outlet_id' => $this->outlet->id,
            'is_blind_count' => true,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'system_qty' => 999, 'actual_qty' => 18],
            ],
        ], $this->owner);

        $this->assertEqualsWithDelta(20.0, (float) $opname->items()->first()->system_qty, 0.0001);

        // Ensure strict timestamp ordering > snapshot_at
        sleep(1);

        // 2. While opname is in progress, a sale deducts 3 units (20 -> 17)
        $this->costingService->recordOutgoingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->item,
            qty: 3,
            movementType: InventoryMovementType::Sale,
            user: $this->owner,
        );

        // 3. Approve opname (counted 18 at snapshot time vs 20 => true deficit is -2, NOT +1!)
        $this->opnameService->completeOpname($opname->fresh(), [], $this->owner);

        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->item->id)
            ->firstOrFail();

        // Final stock must be 17 - 2 = 15!
        $this->assertEqualsWithDelta(15.0, (float) $balance->current_stock, 0.0001);

        $opnameItem = $opname->items()->first();
        $this->assertEqualsWithDelta(-3.0, (float) $opnameItem->concurrent_movement_delta, 0.0001);
        $this->assertEqualsWithDelta(17.0, (float) $opnameItem->live_system_qty_at_approval, 0.0001);
        $this->assertEqualsWithDelta(-2.0, (float) $opnameItem->difference_qty, 0.0001);

        // 4. Void opname restores stock back to 17 and P&L opname deficit nets to 0
        $this->opnameService->voidOpname($opname->fresh(), $this->owner, 'Hitung ulang');

        $this->assertSame(StockOpnameStatus::Voided, $opname->fresh()->status);
        $this->assertEqualsWithDelta(17.0, (float) $balance->fresh()->current_stock, 0.0001);

        $pnl = $this->pnlService->getReport(
            $this->business->id,
            [$this->outlet->id],
            now()->startOfDay(),
            now()->endOfDay(),
            ['include_cash_flow' => false]
        )['summary'];
        $this->assertEqualsWithDelta(0.0, (float) $pnl['opname_deficit_cost'], 0.01);
    }

    public function test_blind_count_masks_system_qty_in_show_endpoint_while_in_progress(): void
    {
        $opname = $this->opnameService->createOpname([
            'outlet_id' => $this->outlet->id,
            'is_blind_count' => true,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'actual_qty' => 20],
            ],
        ], $this->owner);

        $res = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opnames.show', $opname->id));

        $res->assertOk();
        $this->assertNull($res->json('items.0.system_qty'));
        $this->assertNull($res->json('items.0.difference_qty'));
    }
}
