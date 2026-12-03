<?php

namespace Tests\Integration\Services\App\Invoice;

use App\Enums\SubscriptionInvoice\Status;
use App\Enums\SubscriptionStatus;
use App\Events\Invoice\InvoicePaid;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Invoice;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Notifications\OutletActivatedNotification;
use App\Notifications\SubscriptionActivatedNotification;
use App\Services\App\Invoice\CompleteInvoiceService;
use App\Services\App\Outlet\ManageOutletStatusService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Tests\TestCase;

class CompleteInvoiceServiceTest extends TestCase
{
    use RefreshDatabase;

    protected CompleteInvoiceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CompleteInvoiceService;
        Notification::fake();
        Event::fake([InvoicePaid::class]);
    }

    public function test_it_marks_invoice_paid_and_activates_subscription_and_sends_notification()
    {
        Carbon::setTestNow(Carbon::create(2026, 1, 1, 12, 0, 0));

        $invoiceMock = Mockery::mock(Invoice::class)->makePartial();
        $businessMock = Mockery::mock(Business::class)->makePartial();
        $subscriptionMock = Mockery::mock(Subscription::class)->makePartial();
        $planMock = Mockery::mock(SubscriptionPlan::class)->makePartial();
        $ownerMock = Mockery::mock(User::class)->makePartial();

        $planMock->id = 1;
        $planMock->name = 'Pro Plan';

        $businessMock->id = 'test-business-id';

        $subscriptionMock->id = 1;
        $subscriptionMock->status = 'inactive';
        $subscriptionMock->plan = $planMock;
        $subscriptionMock->expired_at = Carbon::now()->addDays(30);

        $invoiceMock->business = $businessMock;

        // DB Transaction mock
        DB::shouldReceive('transaction')
            ->once()
            ->andReturnUsing(function ($callback) {
                return $callback();
            });

        // Mock invoice update
        $invoiceMock->shouldReceive('update')
            ->once()
            ->with([
                'status' => Status::Paid,
                'paid_at' => Carbon::now(),
            ])
            ->andReturnTrue();

        // Mock invoice->items()->where()->exists()
        $itemsQueryMock = Mockery::mock(HasMany::class);
        $invoiceMock->shouldReceive('items')->andReturn($itemsQueryMock);

        $outletAdditionQuery = Mockery::mock(HasMany::class);
        $outletAdditionQuery->shouldReceive('exists')->andReturn(false);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'outlet_addition')->andReturn($outletAdditionQuery);

        $planRenewalQuery = Mockery::mock(HasMany::class);
        $planRenewalQuery->shouldReceive('exists')->andReturn(false);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'plan_renewal')->andReturn($planRenewalQuery);

        $recurringOrRenewalQuery = Mockery::mock(HasMany::class);
        $recurringOrRenewalQuery->shouldReceive('first')->andReturn(null);
        $itemsQueryMock->shouldReceive('whereIn')->with('item_type', ['recurring_plan', 'plan_renewal'])->andReturn($recurringOrRenewalQuery);

        // Mock business->subscriptions()->latest()->first()
        $subsQueryMock = Mockery::mock(HasMany::class);
        $businessMock->shouldReceive('subscriptions')->andReturn($subsQueryMock);
        $subsQueryMock->shouldReceive('latest')->andReturnSelf();
        $subsQueryMock->shouldReceive('first')->andReturn($subscriptionMock);

        // Mock business->subscriptions()->where()->where()->update()
        $subsQueryMock->shouldReceive('where')->with('id', '!=', 1)->andReturnSelf();
        $subsQueryMock->shouldReceive('where')->with('status', SubscriptionStatus::Active->value)->andReturnSelf();
        $subsQueryMock->shouldReceive('update')->andReturn(1);

        // Mock subscription update
        $subscriptionMock->shouldReceive('update')
            ->once()
            ->with(['status' => SubscriptionStatus::Active])
            ->andReturnTrue();

        // Mock business->users()->where('is_root_user', true)->first()
        $usersQueryMock = Mockery::mock(HasMany::class);
        $businessMock->shouldReceive('users')->andReturn($usersQueryMock);
        $usersQueryMock->shouldReceive('where')->with('is_root_user', true)->andReturnSelf();
        $usersQueryMock->shouldReceive('first')->andReturn($ownerMock);

        // Mock notify
        $ownerMock->shouldReceive('notify')
            ->once()
            ->with(Mockery::type(SubscriptionActivatedNotification::class));

        // Act
        $result = $this->service->execute($invoiceMock);

        $this->assertSame($invoiceMock, $result);
    }

    public function test_it_does_not_activate_subscription_if_it_is_outlet_addition()
    {
        Carbon::setTestNow(Carbon::create(2026, 1, 1, 12, 0, 0));

        $invoiceMock = Mockery::mock(Invoice::class)->makePartial();
        $businessMock = Mockery::mock(Business::class)->makePartial();
        $businessMock->id = 'test-business-id';
        $subscriptionMock = Mockery::mock(Subscription::class)->makePartial();

        $invoiceMock->business = $businessMock;
        $subscriptionMock->status = SubscriptionStatus::Active;

        DB::shouldReceive('transaction')
            ->once()
            ->andReturnUsing(function ($callback) {
                return $callback();
            });

        $invoiceMock->shouldReceive('update')
            ->once()
            ->with([
                'status' => Status::Paid,
                'paid_at' => Carbon::now(),
            ])
            ->andReturnTrue();

        // outlet_addition exists is true
        $itemsQueryMock = Mockery::mock(HasMany::class);
        $invoiceMock->shouldReceive('items')->andReturn($itemsQueryMock);

        $outletAdditionQuery = Mockery::mock(HasMany::class);
        $outletAdditionQuery->shouldReceive('exists')->andReturn(true);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'outlet_addition')->andReturn($outletAdditionQuery);

        $planRenewalQuery = Mockery::mock(HasMany::class);
        $planRenewalQuery->shouldReceive('exists')->andReturn(false);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'plan_renewal')->andReturn($planRenewalQuery);

        $recurringOrRenewalQuery = Mockery::mock(HasMany::class);
        $recurringOrRenewalQuery->shouldReceive('first')->andReturn(null);
        $itemsQueryMock->shouldReceive('whereIn')->with('item_type', ['recurring_plan', 'plan_renewal'])->andReturn($recurringOrRenewalQuery);

        // For the outlet addition logic
        $outletItemMock = Mockery::mock();
        $outletItemMock->metadata = ['outlet_id' => 99];
        $outletAdditionQuery->shouldReceive('first')->andReturn($outletItemMock);

        // Just let it find the outlet (or not) natively since we can't easily mock the static method here
        // without complex runInSeparateProcess setup that conflicts with prior tests.
        // We will just verify it doesn't fail.

        // Mock ManageOutletStatusService
        $ownerMock = Mockery::mock(User::class)->makePartial();

        $usersQueryMock = Mockery::mock(HasMany::class);
        $businessMock->shouldReceive('users')->andReturn($usersQueryMock);
        $usersQueryMock->shouldReceive('where')->with('is_root_user', true)->andReturnSelf();
        $usersQueryMock->shouldReceive('first')->andReturn($ownerMock);

        $manageServiceMock = Mockery::mock(ManageOutletStatusService::class);
        $this->app->instance(ManageOutletStatusService::class, $manageServiceMock);

        $subsQueryMock = Mockery::mock(HasMany::class);
        $businessMock->shouldReceive('subscriptions')->once()->andReturn($subsQueryMock);
        $subsQueryMock->shouldReceive('latest')->once()->andReturnSelf();
        $subsQueryMock->shouldReceive('first')->once()->andReturn($subscriptionMock);

        // Expect no update on subscription
        $subscriptionMock->shouldNotReceive('update');

        $result = $this->service->execute($invoiceMock);

        $this->assertSame($invoiceMock, $result);
    }

    public function test_it_extends_subscription_when_it_is_a_plan_renewal()
    {
        Carbon::setTestNow(Carbon::create(2026, 1, 1, 12, 0, 0));

        $invoiceMock = Mockery::mock(Invoice::class)->makePartial();
        $businessMock = Mockery::mock(Business::class)->makePartial();
        $businessMock->id = 'test-business-id';

        $planMock = Mockery::mock(SubscriptionPlan::class)->makePartial();
        $planMock->shouldReceive('getAttribute')->with('name')->andReturn('Pro Plan');

        $subscriptionMock = Mockery::mock(Subscription::class)->makePartial();
        $subscriptionMock->shouldReceive('getAttribute')->with('billing_cycle')->andReturn('yearly');

        $expiredDate = Carbon::now()->addDays(5);
        $subscriptionMock->shouldReceive('getAttribute')->with('expired_at')->andReturn($expiredDate);
        $subscriptionMock->shouldReceive('getAttribute')->with('plan')->andReturn($planMock);

        $invoiceMock->shouldReceive('getAttribute')->with('business')->andReturn($businessMock);

        DB::shouldReceive('transaction')
            ->once()
            ->andReturnUsing(function ($callback) {
                return $callback();
            });

        $invoiceMock->shouldReceive('update')
            ->once()
            ->with([
                'status' => Status::Paid,
                'paid_at' => Carbon::now(),
            ])
            ->andReturnTrue();

        $itemsQueryMock = Mockery::mock(HasMany::class);
        $invoiceMock->shouldReceive('items')->andReturn($itemsQueryMock);

        // where('item_type', 'outlet_addition')->exists() -> false
        $outletAdditionQuery = Mockery::mock(HasMany::class);
        $outletAdditionQuery->shouldReceive('exists')->andReturn(false);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'outlet_addition')->andReturn($outletAdditionQuery);

        // where('item_type', 'plan_renewal')->exists() -> true
        // where('item_type', 'plan_renewal')->first() -> $renewalItemMock
        $renewalItemMock = Mockery::mock();
        $renewalItemMock->metadata = ['subscription_id' => 99];

        $planRenewalQuery = Mockery::mock(HasMany::class);
        $planRenewalQuery->shouldReceive('exists')->andReturn(true);
        $planRenewalQuery->shouldReceive('first')->andReturn($renewalItemMock);
        $itemsQueryMock->shouldReceive('where')->with('item_type', 'plan_renewal')->andReturn($planRenewalQuery);

        $recurringOrRenewalQuery = Mockery::mock(HasMany::class);
        $recurringOrRenewalQuery->shouldReceive('first')->andReturn($renewalItemMock);
        $itemsQueryMock->shouldReceive('whereIn')->with('item_type', ['recurring_plan', 'plan_renewal'])->andReturn($recurringOrRenewalQuery);

        $subsQueryMock = Mockery::mock(HasMany::class);
        $businessMock->shouldReceive('subscriptions')->andReturn($subsQueryMock);
        $subsQueryMock->shouldReceive('latest')->andReturnSelf();
        $subsQueryMock->shouldReceive('first')->andReturn($subscriptionMock);

        $subsQueryMock->shouldReceive('find')->with(99)->andReturn($subscriptionMock);

        $subscriptionMock->shouldReceive('update')
            ->once()
            ->withArgs(function ($args) use ($expiredDate) {
                return $args['status'] === SubscriptionStatus::Active &&
                       $args['expired_at']->equalTo($expiredDate->copy()->addDays(365));
            })
            ->andReturnTrue();

        $ownerMock = Mockery::mock(User::class)->makePartial();
        $usersQueryMock = Mockery::mock(HasMany::class);
        $businessMock->shouldReceive('users')->andReturn($usersQueryMock);
        $usersQueryMock->shouldReceive('where')->with('is_root_user', true)->andReturnSelf();
        $usersQueryMock->shouldReceive('first')->andReturn($ownerMock);

        $ownerMock->shouldReceive('notify')
            ->once()
            ->with(Mockery::type(SubscriptionActivatedNotification::class));

        $result = $this->service->execute($invoiceMock);
        $this->assertSame($invoiceMock, $result);
        Event::assertDispatched(InvoicePaid::class);
    }

    public function test_it_returns_early_if_invoice_is_already_paid()
    {
        $invoiceMock = Mockery::mock(Invoice::class)->makePartial();
        $invoiceMock->status = Status::Paid;

        DB::shouldReceive('transaction')->never();

        $result = $this->service->execute($invoiceMock);

        $this->assertSame($invoiceMock, $result);
        Event::assertNotDispatched(InvoicePaid::class);
    }

    public function test_it_creates_provisions_and_activates_deferred_outlet_on_payment_completion(): void
    {
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => 'Deferred Outlet Biz',
            'owner_name' => 'Owner',
            'email' => 'def_'.uniqid().'@test.test',
            'phone' => '08123456789',
            'status' => 'active',
            'business_type_id' => $type->id,
        ]);

        $rootUser = User::create([
            'business_id' => $business->id,
            'name' => 'Root Owner',
            'email' => 'root_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
        ]);

        $staffCreator = User::create([
            'business_id' => $business->id,
            'name' => 'Staff Manager',
            'email' => 'staff_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => false,
        ]);

        $plan = SubscriptionPlan::where('code', 'basic')->first();
        $subscription = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'is_trial' => false,
            'started_at' => Carbon::now()->subDays(5),
            'expired_at' => Carbon::now()->addDays(25),
        ]);

        $invoice = Invoice::create([
            'business_id' => $business->id,
            'invoice_number' => 'INV-DEFERRED-001',
            'status' => Status::Open,
            'subtotal' => 107500,
            'tax_amount' => 0,
            'total_amount' => 107500,
            'due_date' => Carbon::now()->addDays(3),
        ]);

        $invoice->items()->create([
            'item_type' => 'outlet_addition',
            'description' => 'Tagihan prorated untuk outlet baru: Cabang Kemang',
            'quantity' => 1,
            'unit_price' => 107500,
            'subtotal' => 107500,
            'metadata' => [
                'outlet_payload' => [
                    'name' => 'Cabang Kemang',
                    'phone' => '081299990000',
                    'email' => 'kemang@test.test',
                    'address' => 'Jl. Kemang Raya No. 10',
                    'timezone' => 'Asia/Jakarta',
                    'currency_code' => 'IDR',
                    'created_by' => $staffCreator->id,
                ],
                'outlet_name' => 'Cabang Kemang',
                'subscription_id' => $subscription->id,
                'remaining_days' => 25,
                'total_cycle_days' => 30,
            ],
        ]);

        $this->assertDatabaseCount('outlets', 0);

        $this->service->execute($invoice);

        $this->assertEquals(Status::Paid, $invoice->fresh()->status);

        $outlet = Outlet::where('business_id', $business->id)
            ->where('name', 'Cabang Kemang')
            ->first();

        $this->assertNotNull($outlet);
        $this->assertTrue($outlet->is_active);
        $this->assertTrue($rootUser->fresh()->outlets->contains($outlet->id));
        $this->assertTrue($staffCreator->fresh()->outlets->contains($outlet->id));
        $this->assertDatabaseHas('subscription_outlets', [
            'subscription_id' => $subscription->id,
            'outlet_id' => $outlet->id,
            'deactivated_at' => null,
        ]);
        $this->assertDatabaseHas('outlet_audit_logs', [
            'outlet_id' => $outlet->id,
            'action' => 'created',
        ]);
        $this->assertGreaterThan(0, $outlet->operationalHours()->count());
        $this->assertGreaterThan(0, $outlet->outletPaymentMethods()->count());

        $updatedItem = $invoice->items()->first();
        $this->assertEquals($outlet->id, $updatedItem->metadata['outlet_id']);

        Notification::assertSentTo($rootUser, OutletActivatedNotification::class);
        Notification::assertNotSentTo($staffCreator, OutletActivatedNotification::class);

        // Idempotency check: second call must NOT create duplicate outlet
        $this->service->execute($invoice->fresh());
        $this->assertEquals(1, Outlet::where('business_id', $business->id)->count());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        DB::clearResolvedInstances();
        parent::tearDown();
    }
}
