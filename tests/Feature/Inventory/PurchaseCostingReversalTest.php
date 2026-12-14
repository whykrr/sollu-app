<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseCostingReversalTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_moving_average_unwind_restores_original_average_cost(): void
    {
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(['code' => 'retail'], ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => []]);
        $business = Business::create([
            'name' => 'Costing Unwind Biz',
            'owner_name' => 'Owner',
            'email' => 'unwind_'.uniqid().'@test.com',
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
        $product = Product::create(['business_id' => $business->id, 'name' => 'Beras', 'product_type' => 'basic', 'track_inventory' => true, 'is_active' => true]);
        $pi = ProductItem::create(['business_id' => $business->id, 'product_id' => $product->id, 'name' => 'Beras', 'sku' => 'BRS-001', 'item_type' => 'variant_sku', 'track_inventory' => true, 'is_active' => true]);
        $item = InventoryItem::create(['business_id' => $business->id, 'product_item_id' => $pi->id, 'name' => 'Beras', 'uom_id' => $uom->id, 'is_active' => true]);

        $costing = app(InventoryCostingService::class);

        // Batch 1: 10 units @ 10,000 => avg 10,000, value 100,000
        $costing->recordIncomingStock($business, $outlet, $item, 10, 10000, InventoryMovementType::Purchase, user: $user);

        // Batch 2 (erroneous GR): 10 units @ 20,000 => avg 15,000, value 300,000
        $costing->recordIncomingStock($business, $outlet, $item, 10, 20000, InventoryMovementType::Purchase, user: $user);

        $mid = InventoryBalance::where('outlet_id', $outlet->id)->where('inventory_item_id', $item->id)->firstOrFail();
        $this->assertEqualsWithDelta(15000.0, (float) $mid->average_cost, 0.01);

        // Void / Return Batch 2 at its original cost (20,000) => avg MUST unwind back to 10,000, value 100,000!
        $costing->reverseIncomingAtOriginalCost($business, $outlet, $item, 10, 20000, InventoryMovementType::PurchaseVoid, user: $user);

        $after = $mid->fresh();
        $this->assertEqualsWithDelta(10.0, (float) $after->current_stock, 0.0001);
        $this->assertEqualsWithDelta(10000.0, (float) $after->average_cost, 0.01);
        $this->assertEqualsWithDelta(100000.0, (float) $after->total_value, 0.01);
    }
}
