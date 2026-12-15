<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Reports\StockAssetReportService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockAssetHistoricalValuationTest extends TestCase
{
    use RefreshDatabase;

    public function test_historical_closing_asset_value_uses_ledger_cutoff_instead_of_current_average_cost(): void
    {
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(['code' => 'retail'], ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => []]);
        $business = Business::create([
            'name' => 'Hist Asset Biz',
            'owner_name' => 'Owner',
            'email' => 'hist_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
        ]);
        $outlet = Outlet::create(['business_id' => $business->id, 'name' => 'Main', 'is_active' => true]);
        $user = User::create([
            'business_id' => $business->id,
            'name' => 'Owner',
            'email' => $business->email,
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $product = Product::create(['business_id' => $business->id, 'name' => 'Minyak', 'product_type' => 'basic', 'track_inventory' => true, 'is_active' => true]);
        $pi = ProductItem::create(['business_id' => $business->id, 'product_id' => $product->id, 'name' => 'Minyak', 'sku' => 'MNY-001', 'item_type' => 'variant_sku', 'track_inventory' => true, 'is_active' => true]);
        $item = InventoryItem::create(['business_id' => $business->id, 'product_item_id' => $pi->id, 'name' => 'Minyak', 'uom_id' => $uom->id, 'is_active' => true]);

        $costing = app(InventoryCostingService::class);

        // Last month: 10 units @ 10,000 => historical closing asset value = 100,000
        $lastMonthDate = Carbon::now()->subMonth()->startOfMonth()->addDays(5);
        $mov1 = $costing->recordIncomingStock($business, $outlet, $item, 10, 10000, InventoryMovementType::Purchase, user: $user, effectiveAt: $lastMonthDate);
        InventoryMovement::where('id', $mov1->id)->update(['created_at' => $lastMonthDate]);

        // This month: 10 units @ 30,000 => current avg cost becomes 20,000
        $costing->recordIncomingStock($business, $outlet, $item, 10, 30000, InventoryMovementType::Purchase, user: $user);

        // Historical report for last month MUST still report closing_asset_value = 100,000 (NOT 10 * 20,000 = 200,000!)
        $report = app(StockAssetReportService::class)->getReport(
            $business->id,
            [$outlet->id],
            Carbon::now()->subMonth()->startOfMonth(),
            Carbon::now()->subMonth()->endOfMonth(),
            [],
            canViewCost: true,
        );

        $row = collect($report['items']->items())->firstWhere('item_id', $item->id);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(10.0, (float) $row->closing_stock, 0.0001);
        $this->assertEqualsWithDelta(100000.0, (float) $row->closing_asset_value, 0.01);
        $this->assertEqualsWithDelta(10000.0, (float) $row->unit_cost, 0.01);
    }
}
