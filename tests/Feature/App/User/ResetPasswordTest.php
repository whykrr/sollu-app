<?php

declare(strict_types=1);

namespace Tests\Feature\App\User;

use App\Constants\FlashDataVariable;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\User;
use App\Notifications\PasswordHasBeenReset;
use App\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ResetPasswordTest extends TestCase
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

    protected function createBusinessUser(string $email = 'doni.wijaya@email.com', ?string $password = 'oldpassword123', string $businessName = 'Toko Doni'): User
    {
        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => $businessName,
            'owner_name' => 'Doni Wijaya',
            'email' => 'biz_'.uniqid().'@test.test',
            'phone' => '08'.random_int(100000000, 999999999),
            'status' => 'active',
            'business_type_id' => $type->id,
        ]);

        return User::create([
            'business_id' => $business->id,
            'name' => 'Doni Wijaya',
            'email' => $email,
            'password' => $password,
            'is_root_user' => $password !== null,
            'email_verified_at' => now(),
        ]);
    }

    public function test_forgot_password_page_can_be_rendered(): void
    {
        $response = $this->get(route('forgot'));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page->component('User/ForgotPassword'));
    }

    public function test_user_can_request_password_reset_link(): void
    {
        Notification::fake();

        $user = $this->createBusinessUser('doni.wijaya@email.com');

        $response = $this->post(route('forgot.email'), [
            'email' => $user->email,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, __(Password::RESET_LINK_SENT));

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $mail = $notification->toMail($user);

            $this->assertStringContainsString('/reset-password', $mail->actionUrl);
            $this->assertStringContainsString('token='.$notification->token, $mail->actionUrl);
            $this->assertStringContainsString('email='.urlencode($user->email), $mail->actionUrl);

            return true;
        });
    }

    public function test_reset_password_page_from_email_link_can_be_rendered(): void
    {
        $user = $this->createBusinessUser('doni.wijaya@email.com');
        $token = Password::createToken($user);

        $response = $this->get(route('password.reset', [
            'token' => $token,
            'email' => $user->email,
        ]));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('User/ResetPassword')
            ->where('token', $token)
            ->where('email', $user->email)
        );
    }

    public function test_reset_password_page_without_query_params_renders_gracefully(): void
    {
        $response = $this->get(route('password.reset'));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('User/ResetPassword')
            ->where('token', '')
            ->where('email', '')
        );
    }

    public function test_user_can_reset_password_with_valid_token_and_login_with_new_password(): void
    {
        Notification::fake();

        $user = $this->createBusinessUser('doni.wijaya@email.com', 'oldpassword123');
        $token = Password::createToken($user);
        Cache::put("auth:user:{$user->id}:info", $user, 3600);

        $response = $this->post(route('password.reset.attempt'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, __(Password::PASSWORD_RESET));

        $user->refresh();
        $this->assertTrue(Hash::check('newpassword123', $user->password));
        $this->assertFalse(Hash::check('oldpassword123', $user->password));
        $this->assertNull(Cache::get("auth:user:{$user->id}:info"));

        Notification::assertSentTo($user, PasswordHasBeenReset::class);

        $loginResponse = $this->post(route('login.attempt'), [
            'email' => $user->email,
            'password' => 'newpassword123',
        ]);

        $loginResponse->assertRedirect(route('overview'));
        $this->assertTrue(Auth::guard('business')->check());
    }

    public function test_password_reset_updates_all_web_accounts_with_same_email_and_skips_pos_only_cashier(): void
    {
        Notification::fake();

        $sharedEmail = 'owner.multi@email.com';
        $cashierUser = $this->createBusinessUser($sharedEmail, null, 'Toko Kasir POS');
        $ownerBusinessA = $this->createBusinessUser($sharedEmail, 'oldpassword123', 'Toko A');
        $ownerBusinessB = $this->createBusinessUser($sharedEmail, 'oldpassword123', 'Toko B');

        $token = Password::createToken($cashierUser);

        $response = $this->post(route('password.reset.attempt'), [
            'token' => $token,
            'email' => $sharedEmail,
            'password' => 'newsecurepass123',
            'password_confirmation' => 'newsecurepass123',
        ]);

        $response->assertRedirect(route('login'));

        $cashierUser->refresh();
        $ownerBusinessA->refresh();
        $ownerBusinessB->refresh();

        $this->assertNull($cashierUser->password);
        $this->assertTrue(Hash::check('newsecurepass123', $ownerBusinessA->password));
        $this->assertTrue(Hash::check('newsecurepass123', $ownerBusinessB->password));
    }

    public function test_user_cannot_reset_password_with_invalid_token(): void
    {
        Notification::fake();

        $user = $this->createBusinessUser('doni.wijaya@email.com', 'oldpassword123');

        $response = $this->from(route('password.reset', [
            'token' => 'invalid-token',
            'email' => $user->email,
        ]))->post(route('password.reset.attempt'), [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ]);

        $response->assertSessionHasErrors(['token' => __(Password::INVALID_TOKEN)]);

        $user->refresh();
        $this->assertTrue(Hash::check('oldpassword123', $user->password));
        Notification::assertNothingSent();
    }

    public function test_password_reset_validates_password_confirmation_and_min_length(): void
    {
        $user = $this->createBusinessUser('doni.wijaya@email.com', 'oldpassword123');
        $token = Password::createToken($user);

        $response = $this->post(route('password.reset.attempt'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'short',
            'password_confirmation' => 'mismatch',
        ]);

        $response->assertSessionHasErrors(['password']);

        $user->refresh();
        $this->assertTrue(Hash::check('oldpassword123', $user->password));
    }
}
