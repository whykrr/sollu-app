<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Transaction;

use App\DTOs\Transaction\CreateTransactionDTO;
use App\DTOs\Transaction\CreateTransactionItemDTO;
use App\Enums\ProductTypeEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionTypeEnum;
use App\Events\Transaction\TransactionCompleted;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\PaymentMethod;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\App\Transaction\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransactionSyncTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected OutletDevice $device;

    protected User $user;

    protected PaymentMethod $cashMethod;

    protected Product $product;

    protected ProductItem $productItem;

    protected TransactionService $transactionService;

    protected function setUp(): void
    {
        parent::setUp();

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $this->business = Business::create([
            'name' => 'Sync Merchant',
            'owner_name' => 'Owner',
            'email' => 'sync_'.uniqid().'@test.com',
            'phone' => '081200009',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Sync',
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Kasir Device 1',
            'device_type' => 'pos_terminal',
            'is_active' => true,
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Sync',
            'email' => 'kasir_sync_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'code' => 'cash',
            'type' => 'cash',
            'is_system' => true,
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Es Kopi Susu',
            'product_type' => ProductTypeEnum::BASIC,
            'track_inventory' => false,
            'is_active' => true,
        ]);

        $this->productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'sku' => 'KOPI-001',
            'name' => 'Regular',
            'item_type' => 'variant_sku',
            'track_inventory' => false,
            'is_active' => true,
        ]);

        $this->transactionService = app(TransactionService::class);

        Event::fake([TransactionCompleted::class]);
    }

    public function test_sync_offline_transaction_populates_business_id_and_matching_transaction_date(): void
    {
        $offlineId = (string) Str::uuid();

        $tx = $this->transactionService->syncOfflineTransaction([
            'offline_id' => $offlineId,
            'is_offline' => true,
            'transaction_number' => 'TRX/2026.12.04/OS.POS/0001',
            'cashier_id' => $this->user->id,
            'subtotal' => 50000,
            'discount_amount' => 5000,
            'tax_amount' => 0,
            'service_charge_amount' => 0,
            'total' => 45000,
            'payment_status' => 'paid',
            'status' => 'completed',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_item_id' => $this->productItem->id,
                    'product_name' => 'Es Kopi Susu',
                    'price' => 25000,
                    'qty' => 2,
                    'discount_amount' => 0,
                    'subtotal' => 50000,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => $this->cashMethod->id,
                    'amount' => 50000,
                    'change_amount' => 5000,
                ],
            ],
            'promos' => [
                [
                    'promo_name' => 'Diskon Offline',
                    'discount_type' => 'fixed',
                    'discount_value' => 5000,
                    'discount_amount' => 5000,
                ],
            ],
        ], $this->device);

        $this->assertSame($offlineId, $tx->id);
        $this->assertSame($this->business->id, $tx->business_id);
        $this->assertNotNull($tx->transaction_date);

        $tx->load(['items', 'payments', 'promos']);

        $this->assertCount(1, $tx->items);
        $this->assertSame($this->business->id, $tx->items->first()->business_id);
        $this->assertEquals($tx->transaction_date, $tx->items->first()->transaction_date);

        $this->assertCount(1, $tx->payments);
        $this->assertEquals($tx->transaction_date, $tx->payments->first()->transaction_date);

        $this->assertCount(1, $tx->promos);
        $this->assertEquals($tx->transaction_date, $tx->promos->first()->transaction_date);
    }

    public function test_sync_offline_transaction_handles_soft_deleted_product_and_cash_fallback(): void
    {
        $this->product->delete();

        $tx = $this->transactionService->syncOfflineTransaction([
            'offline_id' => (string) Str::uuid(),
            'is_offline' => true,
            'cashier_id' => $this->user->id,
            'subtotal' => 25000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'service_charge_amount' => 0,
            'total' => 25000,
            'payment_status' => 'paid',
            'status' => 'completed',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_item_id' => $this->productItem->id,
                    'product_name' => 'Es Kopi Susu (Deleted)',
                    'price' => 25000,
                    'qty' => 1,
                    'discount_amount' => 0,
                    'subtotal' => 25000,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => (string) Str::uuid(),
                    'amount' => 25000,
                    'change_amount' => 0,
                ],
            ],
        ], $this->device);

        $tx->load(['items', 'payments']);

        $this->assertSame($this->product->id, $tx->items->first()->product_id);
        $this->assertSame($this->cashMethod->id, $tx->payments->first()->payment_method_id);
    }

    public function test_sync_offline_transactions_batch_populates_required_fields_and_fallbacks(): void
    {
        $this->product->delete();

        $results = $this->transactionService->syncOfflineTransactionsBatch([
            [
                'offline_id' => (string) Str::uuid(),
                'is_offline' => true,
                'transaction_number' => 'TRX/2026.12.04/OS.POS/0010',
                'cashier_id' => $this->user->id,
                'subtotal' => 25000,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'service_charge_amount' => 0,
                'total' => 25000,
                'payment_status' => 'paid',
                'status' => 'completed',
                'items' => [
                    [
                        'product_id' => null,
                        'product_item_id' => $this->productItem->id,
                        'product_name' => 'Es Kopi Susu',
                        'price' => 25000,
                        'qty' => 1,
                        'discount_amount' => 0,
                        'subtotal' => 25000,
                    ],
                ],
                'payments' => [
                    [
                        'payment_method_id' => null,
                        'amount' => 25000,
                        'change_amount' => 0,
                    ],
                ],
                'promos' => [
                    [
                        'promo_name' => 'Batch Promo',
                        'discount_type' => 'fixed',
                        'discount_value' => 0,
                        'discount_amount' => 0,
                    ],
                ],
            ],
        ], $this->device);

        $this->assertCount(1, $results);

        /** @var Transaction $tx */
        $tx = $results[0]->load(['items', 'payments', 'promos']);

        $this->assertSame($this->business->id, $tx->business_id);
        $this->assertSame($this->business->id, $tx->items->first()->business_id);
        $this->assertSame($this->product->id, $tx->items->first()->product_id);
        $this->assertEquals($tx->transaction_date, $tx->items->first()->transaction_date);
        $this->assertSame($this->cashMethod->id, $tx->payments->first()->payment_method_id);
        $this->assertEquals($tx->transaction_date, $tx->payments->first()->transaction_date);
        $this->assertEquals($tx->transaction_date, $tx->promos->first()->transaction_date);
    }

    public function test_create_transaction_populates_transaction_date_on_items_and_payments(): void
    {
        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::POS,
            type: TransactionTypeEnum::WalkIn,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->product->id,
                    qty: 1.0,
                    price: 25000.0,
                    productItemId: $this->productItem->id,
                    productName: 'Es Kopi Susu',
                ),
            ],
            payments: [
                [
                    'payment_method_id' => $this->cashMethod->id,
                    'amount' => 25000.0,
                ],
            ],
        );

        $tx = $this->transactionService->createTransaction($dto, $this->outlet, $this->user);
        $tx->load(['items', 'payments']);

        $this->assertNotNull($tx->transaction_date);
        $this->assertEquals($tx->transaction_date, $tx->items->first()->transaction_date);
        $this->assertEquals($tx->transaction_date, $tx->payments->first()->transaction_date);
    }
}
