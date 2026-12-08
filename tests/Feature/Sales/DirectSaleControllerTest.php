<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\ShiftStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionTypeEnum;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\Customer;
use App\Models\Outlet;
use App\Models\Sales\Shift;
use App\Models\Sales\Transaction;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DirectSaleControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

    protected Customer $customer;

    protected Shift $shift;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.testing.page_paths' => [
            resource_path('js/Pages'),
            resource_path('js/Pages/App'),
        ]]);

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [FeatureEnum::POS->value, FeatureEnum::SALES_INVOICE->value],
            ]
        );
        $type->update([
            'features' => array_values(array_unique(array_merge($type->features ?? [], [
                FeatureEnum::POS->value,
                FeatureEnum::SALES_INVOICE->value,
            ]))),
        ]);
        BusinessType::clearCache();

        $this->business = Business::create([
            'name' => 'Test POS Merchant',
            'owner_name' => 'Merchant Owner',
            'email' => 'pos_test_'.uniqid().'@test.com',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SALES_INVOICE->value,
                ],
            ],
        ]);

        $plan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first()
            ?? SubscriptionPlan::where('code', PlanEnum::BASIC->value)->first()
            ?? SubscriptionPlan::first();

        if ($plan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'POS Test Outlet',
            'is_active' => true,
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Andi',
            'email' => 'kasir_andi_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->user->outlets()->attach($this->outlet->id);

        setPermissionsTeamId($this->business->id);
        $permission = Permission::firstOrCreate([
            'name' => PermissionEnum::TRANSACTION_VIEW->value,
            'guard_name' => 'business',
        ]);
        $invoicePerm = Permission::firstOrCreate([
            'name' => PermissionEnum::SALES_INVOICE_VIEW->value,
            'guard_name' => 'business',
        ]);
        $this->user->givePermissionTo([$permission, $invoicePerm]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Budi Pelanggan',
            'phone' => '081299998888',
        ]);

        $this->shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'user_id' => $this->user->id,
            'shift_number' => 'SHF/202612/0001',
            'opening_cash' => 100000,
            'status' => ShiftStatus::Open->value,
        ]);
    }

    public function test_it_renders_direct_sales_index_and_excludes_wholesale_transactions(): void
    {
        Transaction::create([
            'outlet_id' => $this->outlet->id,
            'customer_id' => $this->customer->id,
            'shift_id' => $this->shift->id,
            'channel' => SalesChannelEnum::POS->value,
            'type' => TransactionTypeEnum::WalkIn->value,
            'transaction_number' => 'TRX/POS/0001',
            'transaction_date' => now(),
            'total' => 75000,
            'total_paid' => 75000,
            'balance_due' => 0,
            'status' => TransactionStatus::Completed->value,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        Transaction::create([
            'outlet_id' => $this->outlet->id,
            'customer_id' => $this->customer->id,
            'channel' => SalesChannelEnum::Wholesale->value,
            'type' => TransactionTypeEnum::Invoice->value,
            'transaction_number' => 'TRX/WS/0001',
            'transaction_date' => now(),
            'total' => 500000,
            'balance_due' => 500000,
            'status' => TransactionStatus::Completed->value,
            'payment_status' => TransactionPaymentStatus::Unpaid->value,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/transactions/direct-sales");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Transactions/DirectSales/Index')
            ->has('transactions.data', 1)
            ->where('transactions.data.0.transaction_number', 'TRX/POS/0001')
            ->has('filters')
            ->has('outlets')
        );
    }

    public function test_it_filters_direct_sales_by_type_status_and_search(): void
    {
        Transaction::create([
            'outlet_id' => $this->outlet->id,
            'customer_id' => $this->customer->id,
            'shift_id' => $this->shift->id,
            'channel' => SalesChannelEnum::POS->value,
            'type' => TransactionTypeEnum::DineIn->value,
            'transaction_number' => 'TRX/POS/DINE01',
            'transaction_date' => now(),
            'total' => 120000,
            'total_paid' => 120000,
            'balance_due' => 0,
            'status' => TransactionStatus::Completed->value,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        Transaction::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $this->shift->id,
            'channel' => SalesChannelEnum::POS->value,
            'type' => TransactionTypeEnum::TakeAway->value,
            'transaction_number' => 'TRX/POS/VOID01',
            'transaction_date' => now(),
            'total' => 50000,
            'total_paid' => 0,
            'balance_due' => 0,
            'status' => TransactionStatus::Void->value,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/direct-sales?type=dine_in")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.transaction_number', 'TRX/POS/DINE01');

        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/direct-sales?status=void")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.transaction_number', 'TRX/POS/VOID01');

        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/direct-sales?search=Andi")
            ->assertOk()
            ->assertJsonPath('total', 2);

        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/direct-sales?search=Budi")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.transaction_number', 'TRX/POS/DINE01');
    }

    public function test_it_shows_direct_sale_detail_and_enforces_channel_and_tenant_isolation(): void
    {
        $posTransaction = Transaction::create([
            'outlet_id' => $this->outlet->id,
            'customer_id' => $this->customer->id,
            'shift_id' => $this->shift->id,
            'channel' => SalesChannelEnum::POS->value,
            'type' => TransactionTypeEnum::WalkIn->value,
            'transaction_number' => 'TRX/POS/DETAIL01',
            'transaction_date' => now(),
            'total' => 95000,
            'total_paid' => 100000,
            'balance_due' => 0,
            'status' => TransactionStatus::Completed->value,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $wholesaleTransaction = Transaction::create([
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::Wholesale->value,
            'type' => TransactionTypeEnum::Invoice->value,
            'transaction_number' => 'TRX/WS/DETAIL01',
            'transaction_date' => now(),
            'total' => 300000,
            'balance_due' => 300000,
            'status' => TransactionStatus::Completed->value,
            'payment_status' => TransactionPaymentStatus::Unpaid->value,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        // Valid Direct Sale (POS) detail
        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/direct-sales/{$posTransaction->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $posTransaction->id)
            ->assertJsonPath('data.shift.shift_number', 'SHF/202612/0001');

        // Wholesale transaction cannot be accessed via /transactions/direct-sales/{id}
        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/direct-sales/{$wholesaleTransaction->id}")
            ->assertNotFound();

        // Direct sale transaction cannot be accessed via /transactions/invoices/{id}
        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/invoices/{$posTransaction->id}")
            ->assertNotFound();

        // Tenant isolation
        $otherBusiness = Business::create([
            'name' => 'Other Business',
            'owner_name' => 'Other Owner',
            'email' => 'other_'.uniqid().'@test.com',
            'phone' => '081200001111',
            'status' => 'active',
            'business_type_id' => $this->business->business_type_id,
        ]);
        $otherOutlet = Outlet::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other Outlet',
            'is_active' => true,
        ]);
        $otherPosTx = Transaction::create([
            'outlet_id' => $otherOutlet->id,
            'channel' => SalesChannelEnum::POS->value,
            'type' => TransactionTypeEnum::WalkIn->value,
            'transaction_number' => 'TRX/POS/OTHER01',
            'transaction_date' => now(),
            'total' => 40000,
            'total_paid' => 40000,
            'balance_due' => 0,
            'status' => TransactionStatus::Completed->value,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/direct-sales/{$otherPosTx->id}")
            ->assertForbidden();
    }

    public function test_legacy_pos_and_sales_urls_return_404(): void
    {
        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/transactions/pos")
            ->assertNotFound();

        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/sales/pos")
            ->assertNotFound();

        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/sales/shifts")
            ->assertNotFound();
    }
}
