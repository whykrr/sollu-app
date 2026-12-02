<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Transaction;

use App\DTOs\Transaction\CreateTransactionDTO;
use App\DTOs\Transaction\CreateTransactionItemDTO;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SubscriptionStatus;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Product;
use App\Models\Outlet;
use App\Models\OutletSetting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Transaction\Drivers\PosChannelDriver;
use App\Services\App\Transaction\StockGuardService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StockGuardServiceTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $cashier;

    protected User $supervisor;

    protected InventoryItem $inventoryItem;

    protected Product $product;

    protected StockGuardService $stockGuardService;

    protected PosChannelDriver $posDriver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                ],
            ]
        );

        $this->business = Business::create([
            'name' => 'Stock Guard Test Business',
            'owner_name' => 'Store Owner',
            'email' => 'owner_guard_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                ],
            ],
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($proPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $proPlan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Main Outlet Guard',
            'is_active' => true,
        ]);

        $uom = Uom::first() ?? Uom::create(['code' => 'pcs', 'name' => 'Pieces']);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Barang Habis',
            'product_type' => 'basic',
            'sku' => 'SKU-OUT-OF-STOCK',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $this->inventoryItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'name' => 'Barang Habis',
            'sku' => 'SKU-OUT-OF-STOCK',
            'uom_id' => $uom->id,
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $this->cashier = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Jaga',
            'email' => 'guard_cashier_'.uniqid().'@test.com',
            'is_root_user' => false,
        ]);

        $this->supervisor = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor Shift',
            'email' => 'guard_supervisor_'.uniqid().'@test.com',
            'pin' => Hash::make('888888'),
            'is_root_user' => false,
        ]);

        setPermissionsTeamId($this->business->id);
        $permission = Permission::firstOrCreate([
            'name' => PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
            'guard_name' => 'web',
        ]);
        $this->supervisor->givePermissionTo($permission);

        $this->stockGuardService = app(StockGuardService::class);
        $this->posDriver = app(PosChannelDriver::class);
    }

    public function test_stock_guard_blocks_checkout_when_negative_stock_disabled_without_supervision(): void
    {
        // Set outlet allow_sell_negative_stock = false
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'sales', 'key' => 'allow_sell_negative_stock'],
            ['value' => json_encode(false)]
        );

        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::POS,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->product->id,
                    qty: 2.0,
                    price: 25000.0,
                    inventoryItemId: $this->inventoryItem->id,
                    productName: 'Barang Habis'
                ),
            ],
            payments: [
                ['amount' => 50000.0],
            ]
        );

        $this->expectException(InsufficientStockException::class);
        $this->expectExceptionMessage('Stok Barang Habis tidak mencukupi (Tersedia: 0, Diminta: 2) dan memerlukan otorisasi supervisor.');

        // Mencoba validate tanpa supervisor PIN
        $this->posDriver->validate($dto, $this->outlet, $this->cashier);
    }

    public function test_stock_guard_allows_checkout_when_supervisor_pin_is_provided(): void
    {
        // Set outlet allow_sell_negative_stock = false
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'sales', 'key' => 'allow_sell_negative_stock'],
            ['value' => json_encode(false)]
        );

        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::POS,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->product->id,
                    qty: 1.0,
                    price: 25000.0,
                    inventoryItemId: $this->inventoryItem->id,
                    productName: 'Barang Habis'
                ),
            ],
            payments: [
                ['amount' => 25000.0],
            ],
            metadata: [
                'supervisor_id' => $this->supervisor->id,
                'supervisor_pin' => '888888',
            ]
        );

        // Validasi tidak boleh melempar exception karena supervisor PIN valid disertakan
        $this->posDriver->validate($dto, $this->outlet, $this->cashier);
        $this->assertTrue(true, 'Checkout berhasil divalidasi dengan otorisasi supervisor.');
    }

    public function test_stock_guard_allows_checkout_automatically_when_negative_stock_enabled(): void
    {
        // Set outlet allow_sell_negative_stock = true
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'sales', 'key' => 'allow_sell_negative_stock'],
            ['value' => json_encode(true)]
        );

        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::POS,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->product->id,
                    qty: 5.0,
                    price: 25000.0,
                    inventoryItemId: $this->inventoryItem->id,
                    productName: 'Barang Habis'
                ),
            ],
            payments: [
                ['amount' => 125000.0],
            ]
        );

        // Lolos otomatis tanpa PIN
        $this->posDriver->validate($dto, $this->outlet, $this->cashier);
        $this->assertTrue(true, 'Checkout otomatis diizinkan saat allow_sell_negative_stock aktif.');
    }
}
