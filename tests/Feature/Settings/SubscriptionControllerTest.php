<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\PermissionEnum;
use App\Enums\SubscriptionInvoice\Status as InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Invoice\CompleteInvoiceService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SubscriptionControllerTest extends TestCase
{
    use RefreshDatabase;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.page_paths' => [resource_path('js/Pages/App')]]);
        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');
    }

    protected function createMerchantUser(bool $isRoot = false): User
    {
        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => 'Merchant Test Business',
            'owner_name' => 'Merchant Owner',
            'email' => 'merchant_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'has_used_trial' => false,
            'business_type_id' => $type->id,
        ]);

        $user = User::create([
            'business_id' => $business->id,
            'name' => 'Merchant User',
            'email' => 'user_'.uniqid().'@test.test',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'is_root_user' => $isRoot,
        ]);

        setPermissionsTeamId($business->id);

        return $user;
    }

    public function test_merchant_can_checkout_trial_plan_without_creating_invoice_and_activates_immediately(): void
    {
        Notification::fake();

        $user = $this->createMerchantUser(true);
        $business = $user->business;

        $outlet = Outlet::create([
            'business_id' => $business->id,
            'name' => 'Cabang Utama',
            'is_main_outlet' => true,
            'is_active' => true,
        ]);

        $trialPlan = SubscriptionPlan::create([
            'code' => 'micro-trial-checkout',
            'name' => 'Paket Mikro',
            'price_per_outlet' => 59000,
            'yearly_discount_percent' => 20,
            'max_outlets' => 1,
            'has_trial' => true,
            'trial_duration_days' => 14,
            'is_active' => true,
            'is_public' => true,
        ]);
        SubscriptionPlan::clearCache();

        $response = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/subscriptions/subscribe", [
                'plan_id' => $trialPlan->id,
                'use_trial' => true,
            ]);

        $response->assertRedirect(route('overview'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::TRIAL_ACTIVATED_SUCCESS);

        // Must NOT create any invoice for trial checkout
        $this->assertDatabaseCount('invoices', 0);

        $this->assertTrue($business->fresh()->has_used_trial);

        $subscription = $business->subscriptions()->first();
        $this->assertNotNull($subscription);
        $this->assertTrue($subscription->is_trial);
        $this->assertEquals(SubscriptionStatus::Active, $subscription->status);
        $this->assertDatabaseHas('subscription_outlets', [
            'subscription_id' => $subscription->id,
            'outlet_id' => $outlet->id,
        ]);
    }

    public function test_merchant_cannot_use_trial_twice_due_to_one_trial_policy(): void
    {
        $user = $this->createMerchantUser(true);
        $business = $user->business;
        $business->update(['has_used_trial' => true]);

        $trialPlan = SubscriptionPlan::create([
            'code' => 'second-trial-attempt',
            'name' => 'Paket Basic',
            'price_per_outlet' => 129000,
            'yearly_discount_percent' => 20,
            'has_trial' => true,
            'trial_duration_days' => 14,
            'is_active' => true,
            'is_public' => true,
        ]);
        SubscriptionPlan::clearCache();

        $response = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/subscriptions/subscribe", [
                'plan_id' => $trialPlan->id,
                'use_trial' => true,
            ]);

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::FAILED->value);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_canceling_unpaid_initial_paid_invoice_preserves_trial_eligibility_while_paying_locks_it(): void
    {
        Notification::fake();

        $user = $this->createMerchantUser(true);
        $business = $user->business;

        Outlet::create([
            'business_id' => $business->id,
            'name' => 'Cabang Utama',
            'is_main_outlet' => true,
            'is_active' => true,
        ]);

        $plan = SubscriptionPlan::create([
            'code' => 'paid-or-trial-plan',
            'name' => 'Paket Basic',
            'price_per_outlet' => 100000,
            'yearly_discount_percent' => 0,
            'has_trial' => true,
            'trial_duration_days' => 14,
            'is_active' => true,
            'is_public' => true,
        ]);
        SubscriptionPlan::clearCache();

        // Step 1: Merchant selects Paid directly on Checkout
        $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/subscriptions/subscribe", [
                'plan_id' => $plan->id,
                'use_trial' => false,
                'billing_cycle' => 'monthly',
                'payment_method' => 'manual',
            ])
            ->assertRedirect();

        $firstInvoice = $business->invoices()->first();
        $firstSub = $business->subscriptions()->first();
        $this->assertNotNull($firstInvoice);
        $this->assertEquals(SubscriptionStatus::Pending, $firstSub->status);
        $this->assertFalse($business->fresh()->has_used_trial);

        // Step 2: Merchant cancels the unpaid initial invoice -> subscription canceled & trial still eligible!
        $this->actingAs($user, 'business')
            ->delete(route('settings.billing.invoices.cancel', $firstInvoice->invoice_number))
            ->assertRedirect(route('settings.billing.index'));

        $this->assertEquals(InvoiceStatus::Void, $firstInvoice->fresh()->status);
        $this->assertEquals(SubscriptionStatus::Canceled, $firstSub->fresh()->status);
        $this->assertFalse($business->fresh()->has_used_trial);

        // Step 3: Merchant creates Paid invoice again and completes payment -> has_used_trial permanently true
        $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/subscriptions/subscribe", [
                'plan_id' => $plan->id,
                'use_trial' => false,
                'billing_cycle' => 'monthly',
                'payment_method' => 'manual',
            ]);

        $secondInvoice = $business->invoices()->where('status', 'open')->latest()->first();
        $this->assertNotNull($secondInvoice);

        app(CompleteInvoiceService::class)->execute($secondInvoice);

        $this->assertTrue($business->fresh()->has_used_trial);
    }

    public function test_merchant_cannot_subscribe_to_foreign_custom_plan(): void
    {
        $user = $this->createMerchantUser();
        $user->givePermissionTo(PermissionEnum::BUSINESS_SUBSCRIPTION->value);

        $type = BusinessType::first();
        $otherBusiness = Business::create([
            'name' => 'Other Business',
            'owner_name' => 'Other Owner',
            'email' => 'other_'.uniqid().'@test.test',
            'phone' => '081299998888',
            'status' => 'active',
            'business_type_id' => $type->id,
        ]);

        $foreignCustomPlan = SubscriptionPlan::create([
            'code' => 'other-custom-plan',
            'name' => 'Other Custom Plan',
            'price_per_outlet' => 750000,
            'yearly_discount_percent' => 0,
            'is_active' => true,
            'is_public' => false,
            'business_id' => $otherBusiness->id,
        ]);

        SubscriptionPlan::clearCache();

        $response = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/subscriptions/subscribe", [
                'plan_id' => $foreignCustomPlan->id,
                'billing_cycle' => 'monthly',
                'payment_method' => 'manual',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::FAILED->value, 'Anda tidak memiliki akses ke paket langganan ini.');
    }

    public function test_merchant_with_custom_plan_cannot_subscribe_to_unassigned_public_plan(): void
    {
        $user = $this->createMerchantUser();
        $user->givePermissionTo(PermissionEnum::BUSINESS_SUBSCRIPTION->value);
        $business = $user->business;

        SubscriptionPlan::create([
            'code' => 'my-assigned-plan',
            'name' => 'My Assigned Plan',
            'price_per_outlet' => 600000,
            'yearly_discount_percent' => 0,
            'is_active' => true,
            'is_public' => false,
            'business_id' => $business->id,
        ]);

        $publicPlan = SubscriptionPlan::whereNull('business_id')->where('is_public', true)->first();
        SubscriptionPlan::clearCache();

        $response = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/subscriptions/subscribe", [
                'plan_id' => $publicPlan->id,
                'billing_cycle' => 'monthly',
                'payment_method' => 'manual',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::FAILED->value, 'Bisnis Anda terikat pada paket kustom khusus. Silakan pilih paket yang tersedia untuk akun Anda.');
    }

    public function test_merchant_can_subscribe_to_own_assigned_custom_plan(): void
    {
        $user = $this->createMerchantUser();
        $user->givePermissionTo(PermissionEnum::BUSINESS_SUBSCRIPTION->value);
        $business = $user->business;

        $ownCustomPlan = SubscriptionPlan::create([
            'code' => 'exclusive-biz-plan',
            'name' => 'Exclusive Biz Plan',
            'price_per_outlet' => 550000,
            'yearly_discount_percent' => 0,
            'is_active' => true,
            'is_public' => false,
            'business_id' => $business->id,
        ]);

        SubscriptionPlan::clearCache();

        $response = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/subscriptions/subscribe", [
                'plan_id' => $ownCustomPlan->id,
                'billing_cycle' => 'monthly',
                'payment_method' => 'manual',
            ]);

        $response->assertRedirect(route('settings.billing.index'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $this->assertDatabaseHas('subscriptions', [
            'business_id' => $business->id,
            'plan_id' => $ownCustomPlan->id,
            'billing_cycle' => 'monthly',
        ]);
    }
}
