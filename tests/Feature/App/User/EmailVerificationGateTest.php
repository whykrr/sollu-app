<?php

declare(strict_types=1);

namespace Tests\Feature\App\User;

use App\Constants\AuthorizationMessage;
use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Notifications\EmailVerifiedNotification;
use App\Notifications\VerifyEmailBusiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmailVerificationGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.testing.page_paths' => [
            resource_path('js/Pages'),
            resource_path('js/Pages/App'),
        ]]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    protected function createUnverifiedMerchant(string $email = 'unverified@merchant.test'): array
    {
        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => 'Toko Belum Verifikasi',
            'owner_name' => 'Owner Unverified',
            'email' => $email,
            'phone' => '081234560001',
            'status' => 'active',
            'has_used_trial' => false,
            'business_type_id' => $type->id,
        ]);

        $user = User::create([
            'business_id' => $business->id,
            'name' => 'Owner Unverified',
            'email' => $email,
            'email_verified_at' => null,
            'password' => bcrypt('password123'),
            'is_root_user' => true,
        ]);

        return [$user, $business];
    }

    public function test_unverified_user_is_gated_from_overview_and_billing_routes_to_verification_notice(): void
    {
        [$user] = $this->createUnverifiedMerchant();

        $this->actingAs($user, 'business')
            ->get(route('overview'))
            ->assertRedirect(route('verification.notice'));

        $this->actingAs($user, 'business')
            ->get(route('settings.billing.plans'))
            ->assertRedirect(route('verification.notice'));

        $this->actingAs($user, 'business')
            ->getJson(route('api.internal.notifications.index'))
            ->assertStatus(403)
            ->assertJson([
                'message' => AuthorizationMessage::EMAIL_UNVERIFIED,
            ]);
    }

    public function test_verification_notice_page_renders_for_unverified_user_and_redirects_verified_user(): void
    {
        [$user] = $this->createUnverifiedMerchant('verify.page@merchant.test');

        $this->actingAs($user, 'business')
            ->get(route('verification.notice'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('User/VerifyEmail', false)
                ->where('email', 'verify.page@merchant.test')
            );

        $user->markEmailAsVerified();

        $this->actingAs($user, 'business')
            ->get(route('verification.notice'))
            ->assertRedirect(route('overview'));
    }

    public function test_unverified_user_can_resend_verification_email_and_poll_status(): void
    {
        Notification::fake();

        [$user] = $this->createUnverifiedMerchant('poll@merchant.test');

        $this->actingAs($user, 'business')
            ->getJson(route('verification.status'))
            ->assertOk()
            ->assertExactJson(['verified' => false]);

        $this->actingAs($user, 'business')
            ->post(route('verification.send'))
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::EMAIL_VERIFICATION_SENT);

        Notification::assertSentTo($user, VerifyEmailBusiness::class);

        $user->markEmailAsVerified();

        $this->actingAs($user, 'business')
            ->getJson(route('verification.status'))
            ->assertOk()
            ->assertExactJson(['verified' => true]);
    }

    public function test_clicking_signed_verification_link_in_same_session_verifies_user_and_unlocks_plan_picker_on_overview(): void
    {
        Notification::fake();

        [$user] = $this->createUnverifiedMerchant('same.session@merchant.test');

        SubscriptionPlan::create([
            'code' => 'micro-picker',
            'name' => 'Paket Mikro',
            'price_per_outlet' => 59000,
            'yearly_discount_percent' => 20,
            'has_trial' => true,
            'trial_duration_days' => 14,
            'is_active' => true,
            'is_public' => true,
        ]);
        SubscriptionPlan::clearCache();

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        $response = $this->actingAs($user, 'business')->get($signedUrl);

        $response->assertRedirect(route('overview'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::EMAIL_VERIFIED_SUCCESS);

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        Notification::assertSentTo($user, EmailVerifiedNotification::class);

        // Accessing overview now succeeds and exposes Interactive Plan Picker state
        $this->actingAs($user->fresh(), 'business')
            ->get(route('overview'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscription_lock.is_locked', true)
                ->where('subscription_lock.lock_reason', 'no_subscription')
                ->where('subscription_lock.can_use_trial', true)
                ->has('subscription_lock.available_plans', 1)
            );
    }

    public function test_clicking_signed_verification_link_on_different_device_without_session_verifies_email_and_redirects_to_login(): void
    {
        Notification::fake();

        [$user] = $this->createUnverifiedMerchant('cross.device@merchant.test');

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        // Opened as unauthenticated guest (e.g. on smartphone)
        $response = $this->get($signedUrl);

        $response->assertRedirect(route('login'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::EMAIL_VERIFIED_LOGIN_PROMPT);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        Notification::assertSentTo($user, EmailVerifiedNotification::class);
    }

    public function test_signed_verification_link_with_tampered_hash_is_rejected(): void
    {
        [$user] = $this->createUnverifiedMerchant('tampered@merchant.test');

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1('wrong-email@merchant.test'),
            ]
        );

        $this->get($signedUrl)->assertStatus(403);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }
}
