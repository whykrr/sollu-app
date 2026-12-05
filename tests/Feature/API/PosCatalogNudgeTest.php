<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Enums\ProductTypeEnum;
use App\Events\Pos\PosCatalogNudgeEvent;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\ModifierGroup;
use App\Models\Master\ModifierOption;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductPrice;
use App\Models\Outlet;
use App\Models\Uom;
use App\Services\App\Master\ModifierService;
use App\Services\App\Master\ProductService;
use App\Services\Pos\PosNudgeQueueService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PosCatalogNudgeTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'description' => 'Retail Business Type']
        );

        $this->business = Business::create([
            'name' => 'Test Business Nudge',
            'owner_name' => 'Nudge Owner',
            'email' => 'nudge_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'business_type_id' => $type->id,
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Nudge A',
            'address' => 'Jl. Nudge 1',
            'phone' => '08123456789',
        ]);
    }

    public function test_product_update_dispatches_pos_catalog_nudge_event(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);

        $product = Product::create([
            'business_id' => $this->business->id,
            'code' => 'NUDGE-001',
            'name' => 'Test Nudge Product',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
        ]);

        DB::table('outlet_product')->insert([
            'outlet_id' => $this->outlet->id,
            'product_id' => $product->id,
            'is_enabled' => true,
            'is_available' => true,
        ]);

        // Trigger update to verify observer
        $product->update(['name' => 'Test Nudge Product Updated']);

        Event::assertDispatched(PosCatalogNudgeEvent::class, function (PosCatalogNudgeEvent $event) {
            $entities = (array) $event->entityType;

            return (string) $event->outletId === (string) $this->outlet->id
                && in_array('product', $entities, true);
        });
    }

    public function test_product_item_update_dispatches_pos_catalog_nudge_event(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);

        $uom = Uom::where('code', 'PCS')->first() ?? Uom::firstOrCreate(['code' => 'PCS_NUDGE'], ['name' => 'Pieces']);

        $product = Product::create([
            'business_id' => $this->business->id,
            'code' => 'NUDGE-002',
            'name' => 'Test Item Nudge Product',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
        ]);

        DB::table('outlet_product')->insert([
            'outlet_id' => $this->outlet->id,
            'product_id' => $product->id,
            'is_enabled' => true,
            'is_available' => true,
        ]);

        $item = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'item_type' => 'variant_sku',
            'uom_id' => $uom->id,
            'name' => 'Test Variant Item',
            'sku' => 'SKU-NUDGE-01',
            'is_active' => true,
            'sellable' => true,
        ]);

        $item->update(['name' => 'Test Variant Item Updated']);

        Event::assertDispatched(PosCatalogNudgeEvent::class, function (PosCatalogNudgeEvent $event) {
            $entities = (array) $event->entityType;

            return (string) $event->outletId === (string) $this->outlet->id
                && in_array('product_item', $entities, true);
        });
    }

    public function test_inventory_balance_update_dispatches_pos_catalog_nudge_event(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);

        $uom = Uom::where('code', 'PCS')->first() ?? Uom::firstOrCreate(['code' => 'PCS_NUDGE'], ['name' => 'Pieces']);

        $inventoryItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'uom_id' => $uom->id,
            'name' => 'Raw Item For Stock',
            'sku' => 'RAW-001',
        ]);

        $balance = InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $inventoryItem->id,
            'current_stock' => 10,
            'minimum_stock' => 2,
            'average_cost' => 5000,
            'last_cost' => 5000,
            'total_value' => 50000,
        ]);

        $balance->update(['current_stock' => 8]);

        Event::assertDispatched(PosCatalogNudgeEvent::class, function (PosCatalogNudgeEvent $event) {
            $entities = (array) $event->entityType;

            return (string) $event->outletId === (string) $this->outlet->id
                && in_array('inventory_balance', $entities, true);
        });
    }

    public function test_product_price_update_dispatches_pos_catalog_nudge_event(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);

        $product = Product::create([
            'business_id' => $this->business->id,
            'code' => 'NUDGE-003',
            'name' => 'Test Price Nudge Product',
            'product_type' => ProductTypeEnum::BASIC,
            'is_show' => true,
            'sellable' => true,
        ]);

        DB::table('outlet_product')->insert([
            'outlet_id' => $this->outlet->id,
            'product_id' => $product->id,
            'is_enabled' => true,
            'is_available' => true,
        ]);

        $price = ProductPrice::create([
            'product_id' => $product->id,
            'outlet_id' => $this->outlet->id,
            'amount' => 15000,
        ]);

        $price->update(['amount' => 18000]);

        Event::assertDispatched(PosCatalogNudgeEvent::class, function (PosCatalogNudgeEvent $event) {
            $entities = (array) $event->entityType;

            return (string) $event->outletId === (string) $this->outlet->id
                && in_array('product_price', $entities, true);
        });
    }

    public function test_multiple_model_updates_are_aggregated_into_single_nudge_event(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);
        PosNudgeQueueService::$deferInTests = true;

        try {
            $uom = Uom::where('code', 'PCS')->first() ?? Uom::firstOrCreate(['code' => 'PCS_NUDGE'], ['name' => 'Pieces']);

            $product = Product::create([
                'business_id' => $this->business->id,
                'code' => 'NUDGE-004',
                'name' => 'Test Aggregated Product',
                'product_type' => ProductTypeEnum::BASIC,
                'is_show' => true,
                'sellable' => true,
            ]);

            DB::table('outlet_product')->insert([
                'outlet_id' => $this->outlet->id,
                'product_id' => $product->id,
                'is_enabled' => true,
                'is_available' => true,
            ]);

            $item = ProductItem::create([
                'business_id' => $this->business->id,
                'product_id' => $product->id,
                'item_type' => 'variant_sku',
                'uom_id' => $uom->id,
                'name' => 'Test Item Aggregated',
                'is_active' => true,
                'sellable' => true,
            ]);

            $price = ProductPrice::create([
                'product_id' => $product->id,
                'product_item_id' => $item->id,
                'outlet_id' => $this->outlet->id,
                'amount' => 20000,
            ]);

            // Now perform multiple updates in one go (simulating request saving product, item, price)
            $product->update(['name' => 'Test Aggregated Product Updated']);
            $item->update(['name' => 'Test Item Aggregated Updated']);
            $price->update(['amount' => 25000]);

            $queue = app(PosNudgeQueueService::class);
            $this->assertTrue($queue->hasPendingSignals());

            // Flush the queue
            $queue->flush();

            // Assert exactly 1 event dispatched for this outlet
            Event::assertDispatched(PosCatalogNudgeEvent::class, 1);
            Event::assertDispatched(PosCatalogNudgeEvent::class, function (PosCatalogNudgeEvent $event) {
                $entities = (array) $event->entityType;

                return (string) $event->outletId === (string) $this->outlet->id
                    && in_array('product', $entities, true)
                    && in_array('product_item', $entities, true)
                    && in_array('product_price', $entities, true);
            });
        } finally {
            PosNudgeQueueService::$deferInTests = false;
        }
    }

    public function test_pos_catalog_nudge_event_structure_and_payload(): void
    {
        $event = new PosCatalogNudgeEvent($this->outlet->id, ['product', 'product_price']);

        $this->assertEquals('pos.catalog.nudge', $event->broadcastAs());

        $channels = $event->broadcastOn();
        $this->assertCount(1, $channels);
        $this->assertEquals("private-outlet.{$this->outlet->id}.pos", $channels[0]->name);

        $payload = $event->broadcastWith();
        $this->assertEquals('pos.catalog.nudge', $payload['event']);
        $this->assertEquals($this->outlet->id, $payload['outlet_id']);
        $this->assertEquals('product,product_price', $payload['entity_type']);
        $this->assertEquals(['product', 'product_price'], $payload['entities']);
        $this->assertArrayHasKey('timestamp', $payload);
    }

    public function test_pos_catalog_nudge_event_implements_should_rescue(): void
    {
        $event = new PosCatalogNudgeEvent($this->outlet->id, ['product']);
        $this->assertInstanceOf(ShouldRescue::class, $event);
    }

    public function test_flush_handles_broadcast_exception_gracefully(): void
    {
        PosNudgeQueueService::$deferInTests = true;

        try {
            Event::listen(PosCatalogNudgeEvent::class, function (): void {
                throw new BroadcastException('cURL error 7: Failed to connect to 127.0.0.1:8088');
            });

            Log::shouldReceive('warning')
                ->once()
                ->withArgs(function (string $message, array $context): bool {
                    return str_contains($message, 'cURL error 7')
                        && (string) $context['outlet_id'] === (string) $this->outlet->id
                        && in_array('product', $context['entities'], true);
                });

            $queue = app(PosNudgeQueueService::class);
            $queue->queueSignal($this->outlet->id, 'product');

            // Should not throw an exception even though Event::listen throws BroadcastException
            $queue->flush();
            $this->assertFalse($queue->hasPendingSignals());
        } finally {
            PosNudgeQueueService::$deferInTests = false;
        }
    }

    public function test_outlet_product_toggle_and_modifier_group_update_dispatch_nudge_events(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);

        $productService = app(ProductService::class);
        $modifierService = app(ModifierService::class);

        $product = $productService->createProduct([
            'business_id' => $this->business->id,
            'name' => 'Thai Tea',
            'code' => 'THAI-01',
            'product_type' => 'basic',
            'base_price' => 20000,
            'has_modifier' => true,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $this->outlet->id, 'is_enabled' => true, 'is_available' => true],
            ],
        ]);

        $group = ModifierGroup::create([
            'business_id' => $this->business->id,
            'name' => 'Level Es',
            'selection_type' => 'single',
            'max_select' => 1,
            'is_required' => false,
        ]);
        ModifierOption::create([
            'modifier_group_id' => $group->id,
            'name' => 'Normal Ice',
            'additional_price' => 0,
        ]);
        $product->modifierGroups()->sync([$group->id]);

        // Clear prior creation events by checking fresh updates after travel
        $this->travel(2)->seconds();
        $oldUpdatedAt = $group->fresh()->updated_at;

        // 1. Toggle outlet_product only (without modifying product columns)
        $productService->updateProduct($product->fresh(), [
            'name' => 'Thai Tea',
            'code' => 'THAI-01',
            'base_price' => 20000,
            'has_modifier' => true,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $this->outlet->id, 'is_enabled' => false, 'is_available' => false],
            ],
        ]);

        Event::assertDispatched(PosCatalogNudgeEvent::class, function (PosCatalogNudgeEvent $event) {
            $entities = (array) $event->entityType;

            return (string) $event->outletId === (string) $this->outlet->id
                && in_array('product', $entities, true);
        });

        // Re-enable outlet so ModifierGroupObserver resolves this outlet
        $product->outlets()->syncWithoutDetaching([
            $this->outlet->id => ['is_enabled' => true, 'is_available' => true],
        ]);

        // 2. Update ModifierGroup options only -> touches group updated_at and dispatches 'modifier' nudge
        $modifierService->updateGroup($group->fresh(), [
            'name' => 'Level Es',
            'selection_type' => 'single',
            'max_select' => 1,
            'is_required' => false,
            'options' => [
                ['name' => 'Less Ice', 'additional_price' => 0, 'is_default' => true],
            ],
        ]);

        $this->assertTrue($group->fresh()->updated_at->isAfter($oldUpdatedAt));
        Event::assertDispatched(PosCatalogNudgeEvent::class, function (PosCatalogNudgeEvent $event) {
            $entities = (array) $event->entityType;

            return (string) $event->outletId === (string) $this->outlet->id
                && in_array('modifier', $entities, true);
        });
    }
}
