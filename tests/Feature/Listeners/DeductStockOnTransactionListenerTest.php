<?php

declare(strict_types=1);

namespace Tests\Feature\Listeners;

use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionStatus;
use App\Events\Transaction\TransactionCompleted;
use App\Listeners\Inventory\DeductStockOnTransactionListener;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductRecipeItem;
use App\Models\Master\RecipeVersion;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeductStockOnTransactionListenerTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $cashier;

    protected Uom $uom;

    protected InventoryCostingService $costingService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'fnb'],
            [
                'name' => 'F&B and Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::PRODUCT_BOM->value,
                ],
            ]
        );

        $this->business = Business::create([
            'name' => 'Deduction Test Business',
            'owner_name' => 'F&B Owner',
            'email' => 'deduct_test_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::PRODUCT_BOM->value,
                ],
            ],
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Senopati',
            'is_active' => true,
        ]);

        $this->cashier = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Cashier Senopati',
            'email' => 'senopati_cashier_'.uniqid().'@test.com',
            'is_root_user' => false,
        ]);

        $this->uom = Uom::first() ?? Uom::create(['code' => 'pcs', 'name' => 'Pieces']);
        $this->costingService = app(InventoryCostingService::class);
    }

    public function test_deduct_stock_listener_deducts_retail_item_and_creates_moving_average_movement(): void
    {
        // 1. Setup produk retail
        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kaos Polos Cotton',
            'product_type' => 'basic',
            'sku' => 'TSHIRT-001',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'name' => 'Kaos Polos Cotton',
            'item_type' => 'variant_sku',
            'sku' => 'TSHIRT-001',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $invItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'name' => 'Kaos Polos Cotton',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        // Berikan stok awal 10 pcs @ Rp 50.000
        $this->costingService->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $invItem,
            qty: 10.0,
            unitCost: 50000.0,
            movementType: InventoryMovementType::Adjustment,
            description: 'Saldo Awal Kaos'
        );

        // 2. Buat Transaksi Penjualan 3 pcs
        $transaction = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::POS,
            'transaction_number' => 'TRX-RETAIL-'.uniqid(),
            'transaction_date' => now(),
            'subtotal' => 300000.0,
            'total' => 300000.0,
            'total_paid' => 300000.0,
            'balance_due' => 0.0,
            'status' => TransactionStatus::Completed,
            'created_by' => $this->cashier->id,
        ]);

        $transaction->items()->create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'product_item_id' => $productItem->id,
            'inventory_item_id' => $invItem->id,
            'product_name' => 'Kaos Polos Cotton',
            'sku' => 'TSHIRT-001',
            'price' => 100000.0,
            'qty' => 3.0,
            'subtotal' => 300000.0,
        ]);

        // 3. Jalankan Listener
        $listener = app(DeductStockOnTransactionListener::class);
        $this->assertSame('inventory', $listener->queue);
        $this->assertTrue($listener->afterCommit);

        $listener->handle(new TransactionCompleted($transaction));

        // 4. Verifikasi sisa stok = 7
        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $invItem->id)
            ->first();

        $this->assertNotNull($balance);
        $this->assertEquals(7.0, (float) $balance->current_stock);

        // 5. Verifikasi terbentuknya inventory movement bertipe Sale
        $movement = InventoryMovement::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $invItem->id)
            ->where('movement_type', InventoryMovementType::Sale)
            ->first();

        $this->assertNotNull($movement);
        $this->assertEquals(3.0, abs((float) $movement->qty_change));
        $this->assertSame($this->cashier->id, $movement->created_by);
    }

    public function test_deduct_stock_listener_deducts_raw_materials_for_fnb_bom_product(): void
    {
        // 1. Bahan Baku 1: Biji Kopi
        $bijiKopiItem = ProductItem::create([
            'business_id' => $this->business->id,
            'name' => 'Biji Kopi Espresso',
            'item_type' => 'raw_material',
            'sku' => 'RAW-COFFEE-BEAN',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $invBijiKopi = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $bijiKopiItem->id,
            'name' => 'Biji Kopi Espresso',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        // Saldo Awal Biji Kopi: 100 gr
        $this->costingService->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $invBijiKopi,
            qty: 100.0,
            unitCost: 200.0,
            movementType: InventoryMovementType::Adjustment
        );

        // Bahan Baku 2: Susu Segar
        $susuItem = ProductItem::create([
            'business_id' => $this->business->id,
            'name' => 'Susu Segar',
            'item_type' => 'raw_material',
            'sku' => 'RAW-MILK',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $invSusu = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $susuItem->id,
            'name' => 'Susu Segar',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        // Saldo Awal Susu: 500 ml
        $this->costingService->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $invSusu,
            qty: 500.0,
            unitCost: 50.0,
            movementType: InventoryMovementType::Adjustment
        );

        // 2. Menu F&B: Kopi Susu dengan Resep BOM aktif
        $kopiSusuProduct = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Susu Gula Aren',
            'product_type' => 'basic',
            'sku' => 'BEV-KOPI-SUSU',
            'track_inventory' => false, // Decoupled: menu F&B tidak dilacak langsung melainkan via BOM
            'has_recipe' => true,
            'is_active' => true,
        ]);

        $recipeVersion = RecipeVersion::create([
            'product_id' => $kopiSusuProduct->id,
            'version_number' => 1,
            'is_active' => true,
        ]);

        // Komposisi: 15 gr Biji Kopi & 100 ml Susu per 1 cup Kopi Susu
        ProductRecipeItem::create([
            'recipe_version_id' => $recipeVersion->id,
            'product_item_id' => $bijiKopiItem->id,
            'qty' => 15.0,
            'uom' => 'gr',
        ]);
        ProductRecipeItem::create([
            'recipe_version_id' => $recipeVersion->id,
            'product_item_id' => $susuItem->id,
            'qty' => 100.0,
            'uom' => 'ml',
        ]);

        // 3. Transaksi: Pembelian 2 cup Kopi Susu
        $transaction = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::POS,
            'transaction_number' => 'TRX-FNB-'.uniqid(),
            'transaction_date' => now(),
            'subtotal' => 40000.0,
            'total' => 40000.0,
            'total_paid' => 40000.0,
            'balance_due' => 0.0,
            'status' => TransactionStatus::Completed,
            'created_by' => $this->cashier->id,
        ]);

        $transaction->items()->create([
            'business_id' => $this->business->id,
            'product_id' => $kopiSusuProduct->id,
            'product_name' => 'Kopi Susu Gula Aren',
            'sku' => 'BEV-KOPI-SUSU',
            'price' => 20000.0,
            'qty' => 2.0,
            'subtotal' => 40000.0,
        ]);

        // 4. Jalankan Listener
        $listener = app(DeductStockOnTransactionListener::class);
        $listener->handle(new TransactionCompleted($transaction));

        // 5. Verifikasi pemotongan proporsional
        // Biji Kopi: 100 - (15 * 2) = 70 gr
        $balBijiKopi = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $invBijiKopi->id)
            ->first();
        $this->assertEquals(70.0, (float) $balBijiKopi->current_stock);

        // Susu: 500 - (100 * 2) = 300 ml
        $balSusu = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $invSusu->id)
            ->first();
        $this->assertEquals(300.0, (float) $balSusu->current_stock);

        // Verifikasi movement bertipe RecipeDeduction
        $coffeeMovement = InventoryMovement::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $invBijiKopi->id)
            ->where('movement_type', InventoryMovementType::RecipeDeduction)
            ->first();
        $this->assertNotNull($coffeeMovement);
        $this->assertEquals(30.0, abs((float) $coffeeMovement->qty_change));
    }

    public function test_deduct_stock_listener_short_circuits_service_products(): void
    {
        // 1. Produk Tipe Jasa
        $serviceProduct = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Jasa Cuci Sepatu Deep Clean',
            'product_type' => 'service',
            'sku' => 'SRV-SHOES-CLEAN',
            'track_inventory' => false,
            'has_recipe' => false,
            'is_active' => true,
        ]);

        $transaction = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::POS,
            'transaction_number' => 'TRX-SRV-'.uniqid(),
            'transaction_date' => now(),
            'subtotal' => 75000.0,
            'total' => 75000.0,
            'total_paid' => 75000.0,
            'balance_due' => 0.0,
            'status' => TransactionStatus::Completed,
            'created_by' => $this->cashier->id,
        ]);

        $transaction->items()->create([
            'business_id' => $this->business->id,
            'product_id' => $serviceProduct->id,
            'product_name' => 'Jasa Cuci Sepatu Deep Clean',
            'sku' => 'SRV-SHOES-CLEAN',
            'price' => 75000.0,
            'qty' => 1.0,
            'subtotal' => 75000.0,
            'metadata' => [
                'track_inventory' => false,
            ],
        ]);

        $movementCountBefore = InventoryMovement::count();

        // 2. Jalankan Listener
        $listener = app(DeductStockOnTransactionListener::class);
        $listener->handle(new TransactionCompleted($transaction));

        // 3. Verifikasi zero movement tercatat di inventori
        $movementCountAfter = InventoryMovement::count();
        $this->assertSame($movementCountBefore, $movementCountAfter, 'Produk jasa wajib short-circuit dan tidak membuat movement inventori.');
    }
}
