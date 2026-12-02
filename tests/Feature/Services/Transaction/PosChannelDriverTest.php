<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Transaction;

use App\DTOs\Transaction\CreateTransactionDTO;
use App\DTOs\Transaction\CreateTransactionItemDTO;
use App\Enums\ProductTypeEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionTypeEnum;
use App\Events\Transaction\TransactionCompleted;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\PaymentMethod;
use App\Models\Master\Product;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\App\Transaction\Drivers\PosChannelDriver;
use App\Services\App\Transaction\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosChannelDriverTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $user;

    protected PaymentMethod $cashMethod;

    protected PaymentMethod $qrisMethod;

    protected Product $retailProduct;

    protected Product $foodProduct;

    protected Product $serviceProduct;

    protected TransactionService $transactionService;

    protected PosChannelDriver $posDriver;

    protected function setUp(): void
    {
        parent::setUp();

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $this->business = Business::create([
            'name' => 'POS Merchant',
            'owner_name' => 'Owner',
            'email' => 'pos_'.uniqid().'@test.com',
            'phone' => '081200002',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi & Toko Utama',
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir 1',
            'email' => 'kasir_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'code' => 'cash',
            'type' => 'cash',
            'is_active' => true,
        ]);

        $this->qrisMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'QRIS BCA',
            'code' => 'qris_bca',
            'type' => 'qris',
            'is_active' => true,
        ]);

        $this->retailProduct = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Snack Keripik',
            'product_type' => ProductTypeEnum::BASIC,
            'is_active' => true,
        ]);

        $this->foodProduct = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Susu Gula Aren',
            'product_type' => ProductTypeEnum::BASIC,
            'is_active' => true,
        ]);

        $this->serviceProduct = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Jasa Cuci Sepatu',
            'product_type' => ProductTypeEnum::BASIC,
            'is_active' => true,
        ]);

        $this->transactionService = app(TransactionService::class);
        $this->posDriver = app(PosChannelDriver::class);

        Event::fake([TransactionCompleted::class]);
    }

    public function test_pos_driver_calculates_and_stores_transaction_with_multi_industry_metadata(): void
    {
        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::POS,
            type: TransactionTypeEnum::DineIn,
            transactionDate: now(),
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->retailProduct->id,
                    qty: 2.0,
                    price: 15000.0,
                    productName: 'Snack Keripik',
                    sku: 'SNK-01',
                    metadata: ['industry' => 'retail', 'barcode' => '8991234567']
                ),
                new CreateTransactionItemDTO(
                    productId: $this->foodProduct->id,
                    qty: 1.0,
                    price: 25000.0,
                    productName: 'Kopi Susu Gula Aren',
                    metadata: [
                        'industry' => 'fnb',
                        'table_number' => 'Meja 07',
                        'modifiers' => [
                            ['name' => 'Less Sugar', 'extra_price' => 0],
                            ['name' => 'Oat Milk', 'extra_price' => 5000],
                        ],
                    ]
                ),
                new CreateTransactionItemDTO(
                    productId: $this->serviceProduct->id,
                    qty: 1.0,
                    price: 50000.0,
                    productName: 'Jasa Cuci Sepatu',
                    metadata: [
                        'industry' => 'services',
                        'technician_id' => 'tech-001',
                        'technician_name' => 'Ahmad Teknisi',
                    ]
                ),
            ],
            payments: [
                [
                    'payment_method_id' => $this->cashMethod->id,
                    'amount' => 105000.0,
                ],
            ]
        );

        $transaction = $this->transactionService->createTransaction($dto, $this->outlet, $this->user);

        $this->assertInstanceOf(Transaction::class, $transaction);
        $this->assertSame(SalesChannelEnum::POS, $transaction->channel);
        $this->assertEquals(105000.0, (float) $transaction->subtotal);
        $this->assertEquals(105000.0, (float) $transaction->total);
        $this->assertEquals(105000.0, (float) $transaction->total_paid);
        $this->assertEquals(0.0, (float) $transaction->balance_due);
        $this->assertSame(TransactionPaymentStatus::Paid, $transaction->payment_status);

        $this->assertCount(3, $transaction->items);

        $retailItem = $transaction->items->firstWhere('product_id', $this->retailProduct->id);
        $this->assertNotNull($retailItem);
        $this->assertIsArray($retailItem->metadata);
        $this->assertSame('retail', $retailItem->metadata['industry']);

        $fnbItem = $transaction->items->firstWhere('product_id', $this->foodProduct->id);
        $this->assertNotNull($fnbItem);
        $this->assertIsArray($fnbItem->metadata);
        $this->assertSame('Meja 07', $fnbItem->metadata['table_number']);
        $this->assertCount(2, $fnbItem->metadata['modifiers']);

        $serviceItem = $transaction->items->firstWhere('product_id', $this->serviceProduct->id);
        $this->assertNotNull($serviceItem);
        $this->assertIsArray($serviceItem->metadata);
        $this->assertSame('Ahmad Teknisi', $serviceItem->metadata['technician_name']);
    }

    public function test_pos_driver_strict_idempotency_prevents_duplicate_records(): void
    {
        $offlineId = (string) Str::uuid();

        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::POS,
            offlineId: $offlineId,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->retailProduct->id,
                    qty: 1.0,
                    price: 15000.0,
                    productName: 'Snack Keripik'
                ),
            ],
            payments: [
                [
                    'payment_method_id' => $this->cashMethod->id,
                    'amount' => 15000.0,
                ],
            ]
        );

        $firstCall = $this->transactionService->createTransaction($dto, $this->outlet, $this->user);
        $this->assertSame($offlineId, $firstCall->id);

        // Second call with same offline_id
        $secondCall = $this->transactionService->createTransaction($dto, $this->outlet, $this->user);

        $this->assertSame($firstCall->id, $secondCall->id);
        $this->assertSame(1, Transaction::where('outlet_id', $this->outlet->id)->where('id', $offlineId)->count());
    }

    public function test_pos_driver_handles_split_payment_correctly(): void
    {
        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::POS,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->retailProduct->id,
                    qty: 4.0,
                    price: 25000.0,
                    productName: 'Snack Keripik Besar'
                ),
            ],
            payments: [
                [
                    'payment_method_id' => $this->cashMethod->id,
                    'amount' => 50000.0,
                    'payment_reference' => 'CASH-001',
                ],
                [
                    'payment_method_id' => $this->qrisMethod->id,
                    'amount' => 50000.0,
                    'payment_reference' => 'QRIS-REF-9988',
                ],
            ]
        );

        $transaction = $this->transactionService->createTransaction($dto, $this->outlet, $this->user);

        $this->assertEquals(100000.0, (float) $transaction->total);
        $this->assertEquals(100000.0, (float) $transaction->total_paid);
        $this->assertEquals(0.0, (float) $transaction->balance_due);
        $this->assertSame(TransactionPaymentStatus::Paid, $transaction->payment_status);

        $this->assertCount(2, $transaction->payments);
        $this->assertEquals(50000.0, (float) $transaction->payments[0]->amount);
        $this->assertEquals(50000.0, (float) $transaction->payments[1]->amount);
    }
}
