<?php

declare(strict_types=1);

namespace Tests\Feature\Outlet;

use App\Constants\FlashDataVariable;
use App\Enums\PaymentManualValidationStatus;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionInvoice\Status as InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\CockpitUser;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SystemSetting;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OutletQuotaLimitTest extends TestCase
{
    use RefreshDatabase;

    protected string $appDomain;

    protected string $cockpitDomain;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.page_paths' => [resource_path('js/Pages/App')]]);
        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');
        $this->cockpitDomain = config('domain.cockpit', 'cockpit.sollu.test');
    }

    /**
     * @return array{0: User, 1: Business, 2: Outlet, 3: SubscriptionPlan, 4: Subscription}
     */
    protected function createMerchantWithPlanCode(
        string $planCode = PlanEnum::MICRO->value,
        int $activeOutlets = 1,
        bool $isTrial = false,
        ?Carbon $expiredAt = null
    ): array {
        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => 'Quota Test Store',
            'owner_name' => 'Quota Owner',
            'email' => 'quota_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'business_type_id' => $type->id,
        ]);

        $user = User::create([
            'business_id' => $business->id,
            'name' => 'Merchant User',
            'email' => 'user_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);

        $plan = SubscriptionPlan::where('code', $planCode)->firstOrFail();

        $sub = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'is_trial' => $isTrial,
            'started_at' => Carbon::now()->subDays(10),
            'expired_at' => $expiredAt ?? Carbon::now()->addDays(20),
        ]);

        $firstOutlet = null;
        for ($i = 1; $i <= $activeOutlets; $i++) {
            $outlet = Outlet::create([
                'business_id' => $business->id,
                'name' => "Cabang {$i}",
                'slug' => "cabang-{$i}-".uniqid(),
                'is_active' => true,
                'is_main_outlet' => $i === 1,
            ]);

            $sub->subscriptionOutlets()->create([
                'outlet_id' => $outlet->id,
                'activated_at' => now(),
            ]);

            if ($i === 1) {
                $firstOutlet = $outlet;
            }
        }

        return [$user, $business, $firstOutlet, $plan, $sub];
    }

    public function test_seeded_plan_quotas_match_micro_1_basic_5_pro_unlimited(): void
    {
        $micro = SubscriptionPlan::where('code', PlanEnum::MICRO->value)->firstOrFail();
        $basic = SubscriptionPlan::where('code', PlanEnum::BASIC->value)->firstOrFail();
        $pro = SubscriptionPlan::where('code', PlanEnum::PRO->value)->firstOrFail();

        $this->assertEquals(1, $micro->max_outlets);
        $this->assertEquals(5, $basic->max_outlets);
        $this->assertNull($pro->max_outlets);
    }

    public function test_merchant_on_micro_plan_blocked_from_creating_outlet_exceeding_quota(): void
    {
        [$user, $business] = $this->createMerchantWithPlanCode(PlanEnum::MICRO->value, activeOutlets: 1);

        $response = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang 2 Ilegal',
                'phone' => '081298765432',
                'email' => 'cabang2@test.test',
                'address' => 'Jl. Merdeka No. 2',
                'timezone' => 'Asia/Jakarta',
            ]);

        $response->assertSessionHasErrors('name');
        $this->assertEquals(1, $business->outlets()->count());
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_merchant_on_basic_plan_blocked_at_5_outlets_and_directed_to_pro(): void
    {
        [$user, $business] = $this->createMerchantWithPlanCode(PlanEnum::BASIC->value, activeOutlets: 5);

        $response = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang Ke-6',
                'phone' => '081298765432',
                'email' => 'cabang6@test.test',
                'address' => 'Jl. Merdeka No. 6',
            ]);

        $response->assertSessionHasErrors('name');
        $this->assertEquals(5, $business->outlets()->count());

        $indexResponse = $this->actingAs($user, 'business')
            ->get("http://{$this->appDomain}/settings/outlets");

        $indexResponse->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Outlet/Index')
            ->where('outletAdditionEligibility.can_add', false)
            ->where('outletAdditionEligibility.reason', 'quota_exceeded')
            ->where('outletAdditionEligibility.max_outlets', 5)
            ->where('outletAdditionEligibility.active_outlets_count', 5)
        );
    }

    public function test_merchant_on_pro_plan_can_add_more_than_5_outlets(): void
    {
        [$user, $business] = $this->createMerchantWithPlanCode(PlanEnum::PRO->value, activeOutlets: 6);

        $response = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang Ke-7 Pro',
                'phone' => '081298765432',
                'email' => 'cabang7@test.test',
                'address' => 'Jl. Merdeka No. 7',
            ]);

        $response->assertRedirect(route('settings.outlets.checkout'));
        $this->assertEquals(6, $business->outlets()->count());
    }

    public function test_merchant_on_trial_or_grace_period_cannot_add_prorated_outlet(): void
    {
        [$trialUser] = $this->createMerchantWithPlanCode(PlanEnum::BASIC->value, activeOutlets: 1, isTrial: true);

        $trialResponse = $this->actingAs($trialUser, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang Saat Trial',
            ]);

        $trialResponse->assertSessionHasErrors('name');

        [$graceUser] = $this->createMerchantWithPlanCode(
            PlanEnum::BASIC->value,
            activeOutlets: 1,
            isTrial: false,
            expiredAt: Carbon::now()->subDay()
        );

        $graceResponse = $this->actingAs($graceUser, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang Saat Grace',
            ]);

        $graceResponse->assertSessionHasErrors('name');
    }

    public function test_merchant_on_micro_plan_blocked_from_activating_inactive_outlet_when_quota_reached(): void
    {
        [$user, $business] = $this->createMerchantWithPlanCode(PlanEnum::MICRO->value, activeOutlets: 1);

        $inactiveOutlet = Outlet::create([
            'business_id' => $business->id,
            'name' => 'Cabang Nonaktif',
            'slug' => 'cabang-nonaktif',
            'is_active' => false,
            'is_main_outlet' => false,
        ]);

        $response = $this->actingAs($user, 'business')
            ->put("http://{$this->appDomain}/settings/outlets/{$inactiveOutlet->id}/enabled");

        $response->assertSessionHasErrors('error');
        $this->assertFalse((bool) $inactiveOutlet->fresh()->is_active);
    }

    public function test_full_5_step_deferred_outlet_addition_with_manual_verification_and_activation(): void
    {
        Notification::fake();
        Storage::fake('public');

        [$user, $business, $outlet1, $plan, $sub] = $this->createMerchantWithPlanCode(PlanEnum::BASIC->value, activeOutlets: 1);

        // Step 1: Submit new outlet form -> stores draft in session, redirects to checkout
        $prepareResponse = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang Sudirman Baru',
                'phone' => '081298765432',
                'email' => 'sudirman@test.test',
                'address' => 'Jl. Jend. Sudirman Kav 1',
                'timezone' => 'Asia/Jakarta',
            ]);

        $prepareResponse->assertRedirect(route('settings.outlets.checkout'));
        // Status outlet masih belum dibuat
        $this->assertEquals(1, $business->outlets()->count());

        // Step 2 & 3: Enter checkout page with proration details, outlet still NOT created
        $checkoutPageResponse = $this->actingAs($user, 'business')
            ->get("http://{$this->appDomain}/settings/outlets/checkout");

        $checkoutPageResponse->assertStatus(200);
        $checkoutPageResponse->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Outlet/Checkout')
            ->where('draftOutlet.name', 'Cabang Sudirman Baru')
            ->where('proration.is_eligible', true)
            ->where('proration.remaining_days', 20)
            ->where('proration.total_cycle_days', 30)
            ->where('activeOutletsCount', 1)
        );
        $this->assertEquals(1, $business->outlets()->count());

        // Step 4a: Confirm checkout -> creates open prorated invoice, outlet STILL NOT created
        $confirmResponse = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets", [
                'payment_method' => 'manual',
            ]);

        $invoice = $business->invoices()->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(InvoiceStatus::Open, $invoice->status);
        $confirmResponse->assertRedirect(route('settings.billing.index', ['open_invoice' => $invoice->invoice_number]));
        $this->assertEquals(1, $business->outlets()->count());

        // Concurrent checkout blocked while pending invoice exists
        $secondAttempt = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang Ganda',
            ]);
        $secondAttempt->assertSessionHasErrors('name');

        // Step 4b: Upload manual payment proof
        $uploadResponse = $this->actingAs($user, 'business')
            ->post("http://{$this->appDomain}/settings/billing/invoices/{$invoice->invoice_number}/upload-proof", [
                'payment_proof' => UploadedFile::fake()->image('bukti.jpg', 400, 400),
            ]);

        $uploadResponse->assertRedirect();
        $this->assertDatabaseHas('payment_manual_validations', [
            'invoice_id' => $invoice->id,
            'validation_status' => PaymentManualValidationStatus::Pending->value,
        ]);
        // Still NOT created while pending admin review
        $this->assertEquals(1, $business->outlets()->count());

        // Step 5: Cockpit admin approves manual payment -> Outlet created & active!
        $admin = CockpitUser::create([
            'name' => 'Cockpit Admin',
            'email' => 'cockpit_outlet_test@sollu.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);

        $approveResponse = $this->actingAs($admin, 'cockpit')
            ->withServerVariables(['HTTP_HOST' => $this->cockpitDomain])
            ->post("http://{$this->cockpitDomain}/invoices/{$invoice->id}/approve");

        $approveResponse->assertRedirect();
        $approveResponse->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $this->assertEquals(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertEquals(2, $business->outlets()->count());

        $newOutlet = Outlet::where('business_id', $business->id)
            ->where('name', 'Cabang Sudirman Baru')
            ->first();

        $this->assertNotNull($newOutlet);
        $this->assertTrue($newOutlet->is_active);
        $this->assertDatabaseHas('subscription_outlets', [
            'subscription_id' => $sub->id,
            'outlet_id' => $newOutlet->id,
            'deactivated_at' => null,
        ]);
    }

    public function test_checkout_validates_midtrans_toggle_and_multi_tenant_isolation(): void
    {
        [$userA, $businessA] = $this->createMerchantWithPlanCode(PlanEnum::BASIC->value, activeOutlets: 1);
        [$userB, $businessB] = $this->createMerchantWithPlanCode(PlanEnum::BASIC->value, activeOutlets: 1);

        // Disable Midtrans globally
        SystemSetting::set('midtrans_enabled', '0', 'payment');

        $this->actingAs($userA, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang Tenant A',
            ])
            ->assertRedirect(route('settings.outlets.checkout'));

        // Submitting midtrans when disabled fails
        $this->actingAs($userA, 'business')
            ->post("http://{$this->appDomain}/settings/outlets", [
                'payment_method' => 'midtrans',
            ])
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::FAILED->value);

        $this->assertDatabaseCount('invoices', 0);

        // Confirm with manual for Tenant A
        $this->actingAs($userA, 'business')
            ->post("http://{$this->appDomain}/settings/outlets", [
                'payment_method' => 'manual',
            ])
            ->assertRedirect();

        $invoiceA = $businessA->invoices()->firstOrFail();

        // Tenant B cannot view or cancel Tenant A's invoice
        $this->actingAs($userB, 'business')
            ->get("http://{$this->appDomain}/settings/billing/invoices/{$invoiceA->invoice_number}")
            ->assertNotFound();

        $this->actingAs($userB, 'business')
            ->delete("http://{$this->appDomain}/settings/billing/invoices/{$invoiceA->invoice_number}/cancel")
            ->assertNotFound();

        // User without outlet.create permission is forbidden
        $staff = User::create([
            'business_id' => $businessB->id,
            'name' => 'Staff No Create',
            'email' => 'staff_nocreate_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => false,
        ]);
        setPermissionsTeamId($businessB->id);
        $staff->givePermissionTo(PermissionEnum::OUTLET_VIEW->value);

        $this->actingAs($staff, 'business')
            ->post("http://{$this->appDomain}/settings/outlets/checkout", [
                'name' => 'Cabang Terlarang',
            ])
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::FAILED->value);
    }
}
