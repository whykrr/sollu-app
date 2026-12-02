<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Transaction;

use App\DTOs\Transaction\CreateTransactionDTO;
use App\DTOs\Transaction\CreateTransactionItemDTO;
use App\Enums\PaymentTermEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionStatus;
use App\Events\Transaction\TransactionCompleted;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\Customer;
use App\Models\Master\Product;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Transaction\Drivers\WholesaleChannelDriver;
use App\Services\App\Transaction\TransactionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class WholesaleChannelDriverTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $user;

    protected Customer $customer;

    protected Product $product;

    protected TransactionService $transactionService;

    protected WholesaleChannelDriver $wholesaleDriver;

    protected function setUp(): void
    {
        parent::setUp();

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $this->business = Business::create([
            'name' => 'Wholesale Merchant',
            'owner_name' => 'Owner',
            'email' => 'ws_'.uniqid().'@test.com',
            'phone' => '081200003',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Gudang Distribusi Utama',
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Sales B2B',
            'email' => 'sales_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'PT Sumber Rejeki',
            'phone' => '081199999',
            'email' => 'rejeki@sumber.com',
        ]);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Semen Instan 40kg',
            'product_type' => ProductTypeEnum::BASIC,
            'is_active' => true,
        ]);

        $this->transactionService = app(TransactionService::class);
        $this->wholesaleDriver = app(WholesaleChannelDriver::class);
    }

    public function test_wholesale_driver_calculates_due_date_for_net_terms(): void
    {
        $txDate = Carbon::create(2026, 11, 1, 10, 0, 0);

        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::Wholesale,
            transactionDate: $txDate,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->product->id,
                    qty: 50.0,
                    price: 80000.0,
                    productName: 'Semen Instan 40kg'
                ),
            ],
            customerId: $this->customer->id,
            paymentTerm: PaymentTermEnum::Credit,
            paymentTermCode: 'net_30',
        );

        $transaction = $this->transactionService->createTransaction($dto, $this->outlet, $this->user);

        $this->assertNotNull($transaction->invoice);
        $this->assertSame(PaymentTermEnum::Credit, $transaction->invoice->payment_term);
        $this->assertSame('net_30', $transaction->invoice->payment_term_code);

        $expectedDueDate = $txDate->copy()->addDays(30)->format('Y-m-d');
        $actualDueDate = $transaction->invoice->due_date?->format('Y-m-d');
        $this->assertSame($expectedDueDate, $actualDueDate);
    }

    public function test_wholesale_driver_generates_dynamic_invoice_number_atomically(): void
    {
        $txDate = Carbon::create(2026, 11, 1, 10, 0, 0);

        $dto1 = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::Wholesale,
            transactionDate: $txDate,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->product->id,
                    qty: 10.0,
                    price: 80000.0,
                    productName: 'Semen Instan 40kg'
                ),
            ],
            customerId: $this->customer->id,
        );

        $dto2 = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::Wholesale,
            transactionDate: $txDate,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->product->id,
                    qty: 20.0,
                    price: 80000.0,
                    productName: 'Semen Instan 40kg'
                ),
            ],
            customerId: $this->customer->id,
        );

        $tx1 = $this->transactionService->createTransaction($dto1, $this->outlet, $this->user);
        $tx2 = $this->transactionService->createTransaction($dto2, $this->outlet, $this->user);

        $this->assertNotNull($tx1->invoice);
        $this->assertNotNull($tx2->invoice);

        $inv1 = $tx1->invoice->invoice_number;
        $inv2 = $tx2->invoice->invoice_number;

        // Sequence must increment: .../0001 then .../0002
        $this->assertStringEndsWith('/0001', $inv1);
        $this->assertStringEndsWith('/0002', $inv2);
    }

    public function test_wholesale_driver_dispatches_transaction_completed_event(): void
    {
        Event::fake([TransactionCompleted::class]);

        $dto = new CreateTransactionDTO(
            outletId: $this->outlet->id,
            channel: SalesChannelEnum::Wholesale,
            items: [
                new CreateTransactionItemDTO(
                    productId: $this->product->id,
                    qty: 5.0,
                    price: 80000.0,
                    productName: 'Semen Instan 40kg'
                ),
            ],
            customerId: $this->customer->id,
            status: TransactionStatus::Completed,
        );

        $transaction = $this->transactionService->createTransaction($dto, $this->outlet, $this->user);

        Event::assertDispatched(TransactionCompleted::class, function (TransactionCompleted $event) use ($transaction) {
            return $event->transaction->id === $transaction->id;
        });
    }
}
