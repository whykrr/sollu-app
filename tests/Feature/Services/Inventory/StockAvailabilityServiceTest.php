<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\AdjustmentReason;
use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Events\Pos\PosCatalogNudgeEvent;
use App\Exceptions\ExceptionHandler;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Customer;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductPrice;
use App\Models\Outlet;
use App\Models\OutletSetting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\StockAdjustmentService;
use App\Services\App\Inventory\StockAvailabilityService;
use App\Services\App\SalesInvoice\CreateSalesInvoiceService;
use App\Services\App\SalesInvoice\SalesInvoiceSettingResolver;
use App\Services\Pos\PosSettingsPayloadBuilder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockAvailabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected Uom $uom;

    protected InventoryItem $inventoryItem;

    protected Product $product;

    protected ProductItem $productItem;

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
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                    FeatureEnum::SALES_INVOICE->value,
                ],
            ]
        );

        $this->business = Business::create([
            'name' => 'Stock Guard Central Business',
            'owner_name' => 'Owner',
            'email' => 'central_stock_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                    FeatureEnum::SALES_INVOICE->value,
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
            $this->business->clearMemoizedFeatures();
        }

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Pusat',
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create([
            'business_id' => $this->business->id,
            'is_root_user' => true,
        ]);
        setPermissionsTeamId($this->business->id);

        $this->uom = Uom::first() ?? Uom::create(['code' => 'pcs', 'name' => 'Pcs']);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Arabika',
            'code' => 'KOPI-001',
            'product_type' => 'basic',
            'track_inventory' => true,
            'has_recipe' => false,
            'sellable' => true,
            'is_active' => true,
        ]);

        $this->productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'item_type' => 'variant_sku',
            'uom_id' => $this->uom->id,
            'name' => 'Kopi Arabika',
            'sku' => 'KOPI-001',
            'track_inventory' => true,
            'sellable' => true,
            'is_active' => true,
        ]);

        ProductPrice::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'product_item_id' => $this->productItem->id,
            'outlet_id' => null,
            'amount' => 25000,
        ]);

        $this->inventoryItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'product_item_id' => $this->productItem->id,
            'uom_id' => $this->uom->id,
            'name' => 'Kopi Arabika',
            'sku' => 'KOPI-001',
            'track_inventory' => true,
            'is_active' => true,
        ]);
    }

    public function test_it_aggregates_duplicate_sku_demands_and_throws_validation_exception_without_discord_alert(): void
    {
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->inventoryItem->id,
            'current_stock' => 10,
            'average_cost' => 10000,
        ]);

        $service = app(StockAvailabilityService::class);
        $demands = [
            new StockDemandItem($this->inventoryItem->id, 6, 'Kopi Arabika', 'Pcs'),
            new StockDemandItem($this->inventoryItem->id, 6, 'Kopi Arabika', 'Pcs'),
        ];

        try {
            $service->assertAvailable($this->outlet, $demands, lock: false);
            $this->fail('Harusnya gagal karena total permintaan 12 melebihi stok 10.');
        } catch (InsufficientStockException $e) {
            $this->assertInstanceOf(ValidationException::class, $e);
            $this->assertSame(422, $e->status);
            $this->assertArrayHasKey('items', $e->errors());
            $this->assertStringContainsString('diminta: 12 Pcs', $e->getMessage());
            $this->assertStringContainsString('tersedia: 10 Pcs', $e->getMessage());

            // Pastikan exception ini TIDAK pernah memicu Discord error alert
            $handler = new class extends ExceptionHandler
            {
                public function checkDiscord(\Throwable $ex): bool
                {
                    return $this->shouldAlertDiscord($ex);
                }

                protected function isProduction(): bool
                {
                    return true;
                }
            };
            $this->assertFalse($handler->checkDiscord($e));
        }
    }

    public function test_centralized_inventory_setting_overrides_legacy_outlet_settings_and_nudges_pos(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);
        config(['domain.app' => 'app.sollu.test']);

        // Legacy outlet setting mengizinkan stok negatif, tapi belum ada setting sentral
        OutletSetting::create([
            'outlet_id' => $this->outlet->id,
            'category' => 'sales',
            'key' => 'allow_negative_stock',
            'value' => [true],
        ]);
        OutletSetting::create([
            'outlet_id' => $this->outlet->id,
            'category' => 'sales_invoice',
            'key' => 'allow_negative_stock',
            'value' => [true],
        ]);

        $this->assertTrue($this->outlet->fresh()->isNegativeStockAllowed());

        // Simpan pengaturan sentral di Inventory Settings menjadi false (ketat / anti-minus)
        $response = $this->actingAs($this->owner)
            ->put('http://app.sollu.test/settings/inventory/stock', [
                'allow_negative_stock' => false,
            ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $freshOutlet = $this->outlet->fresh();
        $this->assertFalse($freshOutlet->isNegativeStockAllowed());

        // Verifikasi payload POS & SalesInvoice langsung mengikuti pengaturan sentral
        $posPayload = app(PosSettingsPayloadBuilder::class)->buildStructuredSettings($freshOutlet, $freshOutlet->settings);
        $this->assertFalse($posPayload['allow_negative_stock']);

        $invoiceSettings = app(SalesInvoiceSettingResolver::class)->resolve($freshOutlet);
        $this->assertFalse($invoiceSettings['allow_negative_stock']);

        // Pastikan perubahan memicu PosCatalogNudgeEvent ('setting') secara realtime ke POS
        Event::assertDispatched(PosCatalogNudgeEvent::class, function (PosCatalogNudgeEvent $event) {
            $entities = is_array($event->entityType) ? $event->entityType : [$event->entityType];

            return (string) $event->outletId === (string) $this->outlet->id
                && in_array('setting', $entities, true);
        });
    }

    public function test_stock_adjustment_throws_validation_exception_when_insufficient_and_respects_central_setting(): void
    {
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->inventoryItem->id,
            'current_stock' => 3,
            'average_cost' => 10000,
        ]);

        $adjService = app(StockAdjustmentService::class);

        // 1. Default anti-minus: wajib melempar InsufficientStockException (ValidationException 422), BUKAN \Exception generik
        try {
            $adjService->create([
                'outlet_id' => $this->outlet->id,
                'is_draft' => false,
                'items' => [
                    [
                        'inventory_item_id' => $this->inventoryItem->id,
                        'reason' => AdjustmentReason::Waste->value,
                        'qty_change' => -5,
                    ],
                ],
            ], $this->owner);
            $this->fail('Harusnya gagal dengan InsufficientStockException.');
        } catch (InsufficientStockException $e) {
            $this->assertInstanceOf(ValidationException::class, $e);
            $this->assertArrayHasKey('items', $e->errors());
        }

        // 2. Saat central allow_negative_stock diaktifkan, pengurangan stok menjadi minus diizinkan
        $this->business->update([
            'settings' => [
                ...($this->business->settings ?? []),
                'inventory' => ['allow_negative_stock' => true],
            ],
        ]);

        $adj = $adjService->create([
            'outlet_id' => $this->outlet->id,
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $this->inventoryItem->id,
                    'reason' => AdjustmentReason::Waste->value,
                    'qty_change' => -5,
                ],
            ],
        ], $this->owner);

        $this->assertEquals(-2.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $this->inventoryItem->id)->value('current_stock'));
        $this->assertCount(1, $adj->items);
    }

    public function test_sales_invoice_rejects_duplicate_sku_exceeding_stock_with_validation_error(): void
    {
        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->inventoryItem->id,
            'current_stock' => 5,
            'average_cost' => 10000,
        ]);

        // Pastikan setting negatif nonaktif secara sentral
        $this->business->update([
            'settings' => [
                ...($this->business->settings ?? []),
                'inventory' => ['allow_negative_stock' => false],
            ],
        ]);

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan Uji',
            'phone' => '08123456780',
        ]);

        $createInvoiceService = app(CreateSalesInvoiceService::class);

        $this->expectException(InsufficientStockException::class);

        $createInvoiceService->execute([
            'outlet_id' => $this->outlet->id,
            'customer_id' => $customer->id,
            'action' => 'issue',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_item_id' => $this->productItem->id,
                    'inventory_item_id' => $this->inventoryItem->id,
                    'qty' => 3,
                    'price' => 25000,
                ],
                [
                    'product_id' => $this->product->id,
                    'product_item_id' => $this->productItem->id,
                    'inventory_item_id' => $this->inventoryItem->id,
                    'qty' => 3,
                    'price' => 25000,
                ],
            ],
        ], $this->owner);
    }

    public function test_inventory_costing_service_initializes_balance_atomically_when_missing(): void
    {
        $costingService = app(InventoryCostingService::class);

        $costingService->recordIncomingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->inventoryItem,
            qty: 10,
            unitCost: 12000,
            movementType: InventoryMovementType::AdjustmentIn,
            user: $this->owner,
        );

        $costingService->recordOutgoingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->inventoryItem,
            qty: 4,
            movementType: InventoryMovementType::Sale,
            user: $this->owner,
        );

        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->inventoryItem->id)
            ->firstOrFail();

        $this->assertEquals(6.0, (float) $balance->current_stock);
        $this->assertEquals(12000.0, (float) $balance->average_cost);
    }

    public function test_permission_exists_in_enum(): void
    {
        $this->assertSame('business.view', PermissionEnum::BUSINESS_VIEW->value);
    }
}
