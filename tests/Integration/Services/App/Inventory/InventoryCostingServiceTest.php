<?php

namespace Tests\Integration\Services\App\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryCostingServiceTest extends TestCase
{
    use RefreshDatabase;

    protected InventoryCostingService $service;

    protected Business $business;

    protected User $user;

    protected Outlet $outlet;

    protected InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(InventoryCostingService::class);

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

        $this->item = InventoryItem::firstOrCreate([
            'business_id' => $this->business->id,
        ], [
            'name' => 'Biji Kopi Arabika',
            'sku' => 'KOPI-001',
            'item_type' => 'raw_material',
        ]);
    }

    public function test_it_records_incoming_stock_and_updates_moving_average_balance()
    {
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            10000.0,
            InventoryMovementType::Purchase,
            null,
            'PO-001'
        );

        $balance = InventoryBalance::where('business_id', $this->business->id)
            ->where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->item->id)
            ->first();

        $this->assertNotNull($balance);
        $this->assertEquals(10.0, $balance->current_stock);
        $this->assertEquals(10000.0, $balance->average_cost);
        $this->assertEquals(100000.0, $balance->total_value);
        $this->assertEquals(10000.0, $balance->last_cost);

        $movement = InventoryMovement::where('inventory_item_id', $this->item->id)->first();
        $this->assertNotNull($movement);
        $this->assertEquals(10.0, $movement->qty_change);
        $this->assertEquals(10000.0, $movement->unit_cost);
        $this->assertEquals(100000.0, $movement->total_cost);
    }

    public function test_it_calculates_weighted_moving_average_on_consecutive_purchases()
    {
        // Batch 1: 10 units @ Rp 10.000
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            10000.0,
            InventoryMovementType::Purchase,
            null,
            'PO-001'
        );

        // Batch 2: 10 units @ Rp 20.000
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            20000.0,
            InventoryMovementType::Purchase,
            null,
            'PO-002'
        );

        $balance = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(20.0, $balance->current_stock);
        $this->assertEquals(15000.0, $balance->average_cost); // (100k + 200k) / 20 = 15k
        $this->assertEquals(300000.0, $balance->total_value);
        $this->assertEquals(20000.0, $balance->last_cost);
    }

    public function test_it_consumes_stock_under_moving_average_regardless_of_legacy_business_settings()
    {
        // Simulasi tenant lama yang masih menyimpan 'fifo' di JSON settings
        $this->business->settings = array_merge($this->business->settings ?? [], [
            'inventory_costing_method' => 'fifo',
        ]);
        $this->business->save();

        // Batch 1: 10 units @ Rp 10.000
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            10000.0,
            InventoryMovementType::Purchase,
            null,
            'PO-001'
        );

        // Batch 2: 10 units @ Rp 20.000 (Avg: 15.000)
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            20000.0,
            InventoryMovementType::Purchase,
            null,
            'PO-002'
        );

        // Consume 10 units @ Average 15.000 = 150.000
        $costResult = $this->service->recordOutgoingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            InventoryMovementType::Sale,
            null,
            'INV-001'
        );

        $this->assertEquals(150000.0, $costResult['total_cogs']);
        $this->assertEquals(15000.0, $costResult['unit_cogs']);

        $balance = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(10.0, $balance->current_stock);
        $this->assertEquals(150000.0, $balance->total_value);
        $this->assertEquals(15000.0, $balance->average_cost);
    }

    public function test_it_weights_zero_cost_existing_stock_with_new_purchase_under_pure_moving_average()
    {
        // Stok awal 10 unit bernilai Rp 0
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            0.0,
            InventoryMovementType::InitialStock,
            null,
            'INIT-ZERO'
        );

        // Pembelian baru 10 unit @ Rp 10.000 -> total nilai 100.000 / 20 = 5.000
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            10000.0,
            InventoryMovementType::Purchase,
            null,
            'PO-003'
        );

        $balance = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(20.0, (float) $balance->current_stock);
        $this->assertEquals(5000.0, (float) $balance->average_cost);
        $this->assertEquals(100000.0, (float) $balance->total_value);
        $this->assertEquals(10000.0, (float) $balance->last_cost);
    }

    public function test_it_resets_moving_average_when_incoming_stock_replenishes_zero_or_negative_stock()
    {
        // Stok awal 2 unit @ Rp 10.000
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            2.0,
            10000.0,
            InventoryMovementType::InitialStock,
            null,
            'INIT'
        );

        // Penjualan offline menyebabkan stok menjadi -3
        $this->service->recordOutgoingStock(
            $this->business,
            $this->outlet,
            $this->item,
            5.0,
            InventoryMovementType::Sale,
            null,
            'POS-OFFLINE'
        );

        $balanceAfterSale = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(-3.0, (float) $balanceAfterSale->current_stock);
        $this->assertEquals(0.0, (float) $balanceAfterSale->total_value);
        $this->assertEquals(10000.0, (float) $balanceAfterSale->average_cost);

        // Pembelian masuk 10 unit @ Rp 12.000 -> currentStock <= 0, average_cost reset ke 12.000
        $this->service->recordIncomingStock(
            $this->business,
            $this->outlet,
            $this->item,
            10.0,
            12000.0,
            InventoryMovementType::Purchase,
            null,
            'PO-REPLENISH'
        );

        $balanceReplenished = InventoryBalance::where('inventory_item_id', $this->item->id)->first();
        $this->assertEquals(7.0, (float) $balanceReplenished->current_stock);
        $this->assertEquals(12000.0, (float) $balanceReplenished->average_cost);
        $this->assertEquals(84000.0, (float) $balanceReplenished->total_value);
    }
}
