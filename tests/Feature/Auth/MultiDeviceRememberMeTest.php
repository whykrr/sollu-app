<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Audit\ActivityLog;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\CockpitUser;
use App\Models\User;
use App\Models\UserRememberToken;
use App\Services\App\Employee\EmployeeService;
use App\Services\Auth\RememberTokenService;
use App\Support\Auth\UserAgentParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultiDeviceRememberMeTest extends TestCase
{
    use RefreshDatabase;

    private function createMerchantUser(string $email = 'owner@sollu.test', string $password = 'password123', bool $isRoot = true): User
    {
        $suffix = Str::lower(Str::random(6));
        $type = BusinessType::create([
            'name' => "F&B {$suffix}",
            'code' => "fnb_{$suffix}",
            'is_visible' => true,
        ]);

        $business = Business::create([
            'name' => "Merchant {$suffix}",
            'owner_name' => 'Test Owner',
            'email' => "biz_{$suffix}@sollu.test",
            'phone' => '0812'.random_int(10000000, 99999999),
            'business_type_id' => $type->id,
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
        ]);

        return User::create([
            'business_id' => $business->id,
            'name' => 'Test Merchant User',
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'is_root_user' => $isRoot,
        ]);
    }

    private function createCockpitUser(string $email = 'admin@sollu.test', string $password = 'password123'): CockpitUser
    {
        return CockpitUser::create([
            'name' => 'Cockpit Admin',
            'email' => $email,
            'password' => Hash::make($password),
            'status' => 'active',
        ]);
    }

    public function test_user_agent_parser_detects_common_devices(): void
    {
        $macChrome = UserAgentParser::parse('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36');
        $this->assertSame('Chrome', $macChrome['browser']);
        $this->assertSame('macOS', $macChrome['platform']);
        $this->assertSame('desktop', $macChrome['device_type']);
        $this->assertSame('Chrome di macOS', $macChrome['device_name']);

        $iphoneSafari = UserAgentParser::parse('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1');
        $this->assertSame('Safari', $iphoneSafari['browser']);
        $this->assertSame('iPhone', $iphoneSafari['platform']);
        $this->assertSame('mobile', $iphoneSafari['device_type']);

        $ipad = UserAgentParser::parse('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Safari/604.1');
        $this->assertSame('iPad', $ipad['platform']);
        $this->assertSame('tablet', $ipad['device_type']);

        $winEdge = UserAgentParser::parse('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0');
        $this->assertSame('Edge', $winEdge['browser']);
        $this->assertSame('Windows', $winEdge['platform']);
        $this->assertSame('desktop', $winEdge['device_type']);
    }

    public function test_multi_device_persistence_logout_on_device_b_keeps_device_a_alive(): void
    {
        $appHost = config('domain.app', 'app.sollu.test');
        $user = $this->createMerchantUser('multi@sollu.test', 'password123');
        $recallerName = Auth::guard('business')->getRecallerName();

        // Login Device A (macOS Chrome)
        $loginA = $this->withServerVariables([
            'HTTP_HOST' => $appHost,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36',
        ])->post("http://{$appHost}/login", [
            'email' => 'multi@sollu.test',
            'password' => 'password123',
            'remember' => true,
        ]);

        $loginA->assertRedirect(route('overview'));
        $cookieA = $loginA->getCookie($recallerName);
        $this->assertNotNull($cookieA);
        $tokenAId = session('auth_remember_token_id_business');
        $this->assertNotNull($tokenAId);

        // Reset session & guard to simulate Device B (iPhone Safari)
        $this->flushSession();
        Auth::forgetGuards();

        $loginB = $this->withServerVariables([
            'HTTP_HOST' => $appHost,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Version/17.0 Mobile/15E148 Safari/604.1',
        ])->post("http://{$appHost}/login", [
            'email' => 'multi@sollu.test',
            'password' => 'password123',
            'remember' => true,
        ]);

        $loginB->assertRedirect(route('overview'));
        $cookieB = $loginB->getCookie($recallerName);
        $this->assertNotNull($cookieB);
        $tokenBId = session('auth_remember_token_id_business');
        $this->assertNotSame($tokenAId, $tokenBId);

        $this->assertSame(
            2,
            UserRememberToken::query()->forOwner($user, 'business')->active()->count()
        );

        // Logout on Device B
        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $cookieB->getValue()])
            ->delete("http://{$appHost}/logout")
            ->assertRedirect(route('login'));

        $this->assertNotNull(UserRememberToken::find($tokenBId)->revoked_at);
        $this->assertNull(UserRememberToken::find($tokenAId)->revoked_at);

        // Device A HTTP session expired -> recall with cookieA MUST still work
        $this->flushSession();
        Auth::forgetGuards();

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $cookieA->getValue()])
            ->get("http://{$appHost}/");

        $this->assertTrue(Auth::guard('business')->check());
        $this->assertSame($user->id, Auth::guard('business')->id());
    }

    public function test_token_rotation_sliding_expiry_and_absolute_cap(): void
    {
        $appHost = config('domain.app', 'app.sollu.test');
        $this->createMerchantUser('rotate@sollu.test', 'password123');
        $recallerName = Auth::guard('business')->getRecallerName();

        $login = $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->post("http://{$appHost}/login", [
                'email' => 'rotate@sollu.test',
                'password' => 'password123',
                'remember' => true,
            ]);

        $initialCookieValue = $login->getCookie($recallerName)->getValue();
        $tokenId = session('auth_remember_token_id_business');
        $token = UserRememberToken::findOrFail($tokenId);
        $initialHash = $token->validator_hash;
        $initialAbsolute = $token->absolute_expires_at->copy();

        // Advance time 10 days -> recall should slide expires_at but keep absolute_expires_at
        $this->travel(10)->days();
        $this->flushSession();
        Auth::forgetGuards();

        $recall = $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $initialCookieValue])
            ->get("http://{$appHost}/");

        $this->assertTrue(Auth::guard('business')->check());
        $rotatedCookie = $recall->getCookie($recallerName);
        $this->assertNotNull($rotatedCookie);
        $this->assertNotSame($initialCookieValue, $rotatedCookie->getValue());

        $token->refresh();
        $this->assertNotSame($initialHash, $token->validator_hash);
        $this->assertSame($initialHash, $token->previous_validator_hash);
        $this->assertTrue($token->previous_validator_expires_at->isFuture());
        $this->assertEquals($initialAbsolute->timestamp, $token->absolute_expires_at->timestamp);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $token->expires_at->timestamp, 60);

        // Advance in active steps (T+35, T+60, T+80) -> expires_at slides up to absolute cap T+90
        $cookieValue = $rotatedCookie->getValue();
        foreach ([25, 25, 20] as $days) {
            $this->travel($days)->days();
            $this->flushSession();
            Auth::forgetGuards();

            $stepResp = $this->withServerVariables(['HTTP_HOST' => $appHost])
                ->withCookies([$recallerName => $cookieValue])
                ->get("http://{$appHost}/");

            $this->assertTrue(Auth::guard('business')->check());
            $cookieValue = $stepResp->getCookie($recallerName)->getValue();
        }

        $token->refresh();
        $this->assertEquals($initialAbsolute->timestamp, $token->expires_at->timestamp);
    }

    public function test_grace_window_allows_parallel_request_without_theft_detection(): void
    {
        $appHost = config('domain.app', 'app.sollu.test');
        $user = $this->createMerchantUser('grace@sollu.test', 'password123');
        $recallerName = Auth::guard('business')->getRecallerName();

        $login = $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->post("http://{$appHost}/login", [
                'email' => 'grace@sollu.test',
                'password' => 'password123',
                'remember' => true,
            ]);

        $oldCookieValue = $login->getCookie($recallerName)->getValue();
        $tokenId = session('auth_remember_token_id_business');

        // First recall rotates token
        $this->flushSession();
        Auth::forgetGuards();

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $oldCookieValue])
            ->get("http://{$appHost}/");

        $this->assertTrue(Auth::guard('business')->check());
        $rotatedHash = UserRememberToken::findOrFail($tokenId)->validator_hash;

        // Second parallel request 5 seconds later with old cookie -> allowed inside 20s grace window
        $this->travel(5)->seconds();
        $this->flushSession();
        Auth::forgetGuards();

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $oldCookieValue])
            ->get("http://{$appHost}/");

        $this->assertTrue(Auth::guard('business')->check());
        $this->assertSame($user->id, Auth::guard('business')->id());

        $token = UserRememberToken::findOrFail($tokenId);
        $this->assertNull($token->revoked_at);
        $this->assertSame($rotatedHash, $token->validator_hash);
    }

    public function test_replay_outside_grace_window_triggers_theft_detection_and_revokes_token(): void
    {
        $appHost = config('domain.app', 'app.sollu.test');
        $user = $this->createMerchantUser('theft@sollu.test', 'password123');
        $recallerName = Auth::guard('business')->getRecallerName();

        $login = $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->post("http://{$appHost}/login", [
                'email' => 'theft@sollu.test',
                'password' => 'password123',
                'remember' => true,
            ]);

        $oldCookieValue = $login->getCookie($recallerName)->getValue();
        $tokenId = session('auth_remember_token_id_business');

        // Legitimate recall rotates token
        $this->flushSession();
        Auth::forgetGuards();

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $oldCookieValue])
            ->get("http://{$appHost}/");

        // Attacker replays old cookie after grace window (> 20s)
        $this->travel(30)->seconds();
        $this->flushSession();
        Auth::forgetGuards();

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $oldCookieValue])
            ->get("http://{$appHost}/");

        $this->assertFalse(Auth::guard('business')->check());

        $token = UserRememberToken::findOrFail($tokenId);
        $this->assertNotNull($token->revoked_at);
        $this->assertTrue(Cache::get(RememberTokenService::revokedTokenCacheKey($tokenId)));

        $this->assertTrue(
            ActivityLog::query()
                ->where('business_id', $user->business_id)
                ->where('action', 'auth.remember_token_theft_detected')
                ->exists()
        );
    }

    public function test_max_devices_fifo_evicts_least_recently_used_token(): void
    {
        $service = app(RememberTokenService::class);
        $user = $this->createMerchantUser('fifo@sollu.test', 'password123');

        $issuedTokens = [];
        for ($i = 1; $i <= 11; $i++) {
            $result = $service->issue($user, 'business', null, 43200, 90, 10);
            $result['record']->forceFill([
                'last_used_at' => now()->subMinutes(100 - $i),
            ])->save();
            $issuedTokens[] = $result['record'];
        }

        // First token (oldest last_used_at) must be evicted
        $oldest = $issuedTokens[0]->fresh();
        $this->assertNotNull($oldest->revoked_at);
        $this->assertTrue(Cache::get(RememberTokenService::revokedTokenCacheKey($oldest->id)));

        $this->assertSame(
            10,
            UserRememberToken::query()->forOwner($user, 'business')->active()->count()
        );
    }

    public function test_change_password_revokes_other_devices_instantly_and_keeps_current_device(): void
    {
        $appHost = config('domain.app', 'app.sollu.test');
        $user = $this->createMerchantUser('pwd@sollu.test', 'oldpassword123');
        $recallerName = Auth::guard('business')->getRecallerName();

        // Login Device B first
        $loginB = $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->post("http://{$appHost}/login", [
                'email' => 'pwd@sollu.test',
                'password' => 'oldpassword123',
                'remember' => true,
            ]);
        $tokenBId = session('auth_remember_token_id_business');
        $sessionBIssuedAt = session('auth_session_issued_at_business');
        $cookieB = $loginB->getCookie($recallerName)->getValue();

        // Login Device A
        $this->flushSession();
        Auth::forgetGuards();

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->post("http://{$appHost}/login", [
                'email' => 'pwd@sollu.test',
                'password' => 'oldpassword123',
                'remember' => true,
            ]);
        $tokenAId = session('auth_remember_token_id_business');

        // Device A changes password
        $changeResp = $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->put(route('settings.account.profile.save.password'), [
                'current_password' => 'oldpassword123',
                'new_password' => 'newpassword456',
                'new_password_confirmation' => 'newpassword456',
            ]);

        $changeResp->assertRedirect();
        $newCookieA = $changeResp->getCookie($recallerName);
        $this->assertNotNull($newCookieA);

        // Token B is revoked, Token A is still active
        $this->assertNotNull(UserRememberToken::find($tokenBId)->revoked_at);
        $this->assertNull(UserRememberToken::find($tokenAId)->revoked_at);

        // Device A stays authenticated immediately
        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->get(route('settings.account.profile'))
            ->assertOk();

        // Device A can recall after HTTP session expires using new rotated cookie
        $this->flushSession();
        Auth::forgetGuards();

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $newCookieA->getValue()])
            ->get("http://{$appHost}/");

        $this->assertTrue(Auth::guard('business')->check());
        $this->assertSame($user->id, Auth::guard('business')->id());

        // Device B active HTTP session is instantly kicked by EnsureDeviceSessionIsValid
        $this->flushSession();
        Auth::forgetGuards();

        $this->actingAs($user, 'business')
            ->withSession([
                'auth_remember_token_id_business' => $tokenBId,
                'auth_session_issued_at_business' => $sessionBIssuedAt,
            ])
            ->withServerVariables(['HTTP_HOST' => $appHost])
            ->get(route('overview'))
            ->assertRedirect(route('login'));

        // Device B remember cookie can no longer recall
        $this->flushSession();
        Auth::forgetGuards();

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->withCookies([$recallerName => $cookieB])
            ->get("http://{$appHost}/");

        $this->assertFalse(Auth::guard('business')->check());
    }

    public function test_forgot_password_and_employee_actions_revoke_all_devices(): void
    {
        $service = app(RememberTokenService::class);
        $employeeService = app(EmployeeService::class);
        $appHost = config('domain.app', 'app.sollu.test');

        // 1. ForgotPassword reset revokes all tokens
        $user = $this->createMerchantUser('resetme@sollu.test', 'password123', false);
        $token1 = $service->issue($user, 'business')['record'];
        $resetToken = Password::createToken($user);

        $this->withServerVariables(['HTTP_HOST' => $appHost])
            ->post(route('password.reset.attempt'), [
                'email' => $user->email,
                'token' => $resetToken,
                'password' => 'newpass1234',
                'password_confirmation' => 'newpass1234',
            ])
            ->assertRedirect(route('login'));

        $this->assertNotNull($token1->fresh()->revoked_at);

        // 2. EmployeeService::resetPassword revokes all tokens
        $token2 = $service->issue($user, 'business')['record'];
        $employeeService->resetPassword($user);
        $this->assertNotNull($token2->fresh()->revoked_at);

        // 3. EmployeeService::update disabling has_web_access revokes all tokens
        $token3 = $service->issue($user, 'business')['record'];
        $employeeService->update($user, ['has_web_access' => false]);
        $this->assertNotNull($token3->fresh()->revoked_at);

        // 4. EmployeeService::delete revokes all tokens
        $token4 = $service->issue($user, 'business')['record'];
        $employeeService->delete($user);
        $this->assertNotNull($token4->fresh()->revoked_at);
    }

    public function test_device_management_endpoints_and_owner_isolation_for_app_and_cockpit(): void
    {
        $service = app(RememberTokenService::class);
        $appHost = config('domain.app', 'app.sollu.test');
        $cockpitHost = config('domain.cockpit', 'cockpit.sollu.test');

        $userA = $this->createMerchantUser('usera@sollu.test', 'password123');
        $userB = $this->createMerchantUser('userb@sollu.test', 'password123');

        $tokenACurrent = $service->issue($userA, 'business')['record'];
        $tokenAOther = $service->issue($userA, 'business')['record'];
        $tokenBOther = $service->issue($userB, 'business')['record'];

        // User A cannot revoke User B's token (404)
        $this->actingAs($userA, 'business')
            ->withSession(['auth_remember_token_id_business' => $tokenACurrent->id])
            ->withServerVariables(['HTTP_HOST' => $appHost])
            ->delete(route('settings.account.devices.revoke', $tokenBOther->id))
            ->assertNotFound();

        $this->assertNull($tokenBOther->fresh()->revoked_at);

        // User A can revoke their own other device
        $this->actingAs($userA, 'business')
            ->withSession(['auth_remember_token_id_business' => $tokenACurrent->id])
            ->withServerVariables(['HTTP_HOST' => $appHost])
            ->delete(route('settings.account.devices.revoke', $tokenAOther->id))
            ->assertRedirect();

        $this->assertNotNull($tokenAOther->fresh()->revoked_at);
        $this->assertNull($tokenACurrent->fresh()->revoked_at);

        // User A revoke other devices keeps current device intact
        $tokenAOther2 = $service->issue($userA, 'business')['record'];
        $this->actingAs($userA, 'business')
            ->withSession(['auth_remember_token_id_business' => $tokenACurrent->id])
            ->withServerVariables(['HTTP_HOST' => $appHost])
            ->delete(route('settings.account.devices.revoke-others'))
            ->assertRedirect();

        $this->assertNotNull($tokenAOther2->fresh()->revoked_at);
        $this->assertNull($tokenACurrent->fresh()->revoked_at);

        // Cockpit device management endpoints + password change
        $admin = $this->createCockpitUser('cockpit_mgr@sollu.test', 'oldadmin123');
        $cockpitCurrent = $service->issue($admin, 'cockpit')['record'];
        $cockpitOther = $service->issue($admin, 'cockpit')['record'];

        $listResp = $this->actingAs($admin, 'cockpit')
            ->withSession(['auth_remember_token_id_cockpit' => $cockpitCurrent->id])
            ->withServerVariables(['HTTP_HOST' => $cockpitHost])
            ->getJson(route('cockpit.profile.devices.index'))
            ->assertOk();

        $this->assertCount(2, $listResp->json('devices'));

        // Cannot revoke current device via API (422)
        $this->actingAs($admin, 'cockpit')
            ->withSession(['auth_remember_token_id_cockpit' => $cockpitCurrent->id])
            ->withServerVariables(['HTTP_HOST' => $cockpitHost])
            ->deleteJson(route('cockpit.profile.devices.revoke', $cockpitCurrent->id))
            ->assertStatus(422);

        // Revoke single other cockpit device
        $this->actingAs($admin, 'cockpit')
            ->withSession(['auth_remember_token_id_cockpit' => $cockpitCurrent->id])
            ->withServerVariables(['HTTP_HOST' => $cockpitHost])
            ->deleteJson(route('cockpit.profile.devices.revoke', $cockpitOther->id))
            ->assertOk();

        $this->assertNotNull($cockpitOther->fresh()->revoked_at);

        // Cockpit password change revokes other device and keeps current
        $cockpitOther2 = $service->issue($admin, 'cockpit')['record'];
        $this->actingAs($admin, 'cockpit')
            ->withSession(['auth_remember_token_id_cockpit' => $cockpitCurrent->id])
            ->withServerVariables(['HTTP_HOST' => $cockpitHost])
            ->put(route('cockpit.profile.password.update'), [
                'current_password' => 'oldadmin123',
                'new_password' => 'newadmin456',
                'new_password_confirmation' => 'newadmin456',
            ])
            ->assertRedirect();

        $this->assertNotNull($cockpitOther2->fresh()->revoked_at);
        $this->assertNull($cockpitCurrent->fresh()->revoked_at);
    }

    public function test_pulse_guard_supports_multi_device_remember_and_instant_revocation(): void
    {
        $service = app(RememberTokenService::class);
        $admin = $this->createCockpitUser('pulse_admin@sollu.test', 'password123');
        $pulseHost = config('pulse.domain') ?: config('domain.cockpit', 'cockpit.sollu.test');

        $loginA = $this->withServerVariables(['HTTP_HOST' => $pulseHost])
            ->post(route('pulse.login.attempt'), [
                'email' => 'pulse_admin@sollu.test',
                'password' => 'password123',
                'remember' => true,
            ]);
        $loginA->assertRedirect();
        $tokenAId = session('auth_remember_token_id_pulse');
        $this->assertNotNull($tokenAId);

        $this->flushSession();
        Auth::forgetGuards();

        $loginB = $this->withServerVariables(['HTTP_HOST' => $pulseHost])
            ->post(route('pulse.login.attempt'), [
                'email' => 'pulse_admin@sollu.test',
                'password' => 'password123',
                'remember' => true,
            ]);
        $loginB->assertRedirect();
        $tokenBId = session('auth_remember_token_id_pulse');

        $this->assertNotSame($tokenAId, $tokenBId);
        $this->assertSame(
            2,
            UserRememberToken::query()->forOwner($admin, 'pulse')->active()->count()
        );

        // Revoking token A terminates its session
        $service->revokeById($tokenAId, 'pulse', $admin);
        $this->assertTrue($service->isSessionRevoked('pulse', $admin->id, $tokenAId, $service->nowMs()));
        $this->assertFalse($service->isSessionRevoked('pulse', $admin->id, $tokenBId, $service->nowMs()));
    }

    public function test_prune_command_removes_only_stale_tokens(): void
    {
        $service = app(RememberTokenService::class);
        $user = $this->createMerchantUser('prune@sollu.test', 'password123');

        $active = $service->issue($user, 'business')['record'];

        $expired = $service->issue($user, 'business')['record'];
        $expired->forceFill([
            'expires_at' => now()->subDays(10),
        ])->save();

        $revokedOld = $service->issue($user, 'business')['record'];
        $revokedOld->forceFill([
            'revoked_at' => now()->subDays(35),
        ])->save();

        $revokedRecent = $service->issue($user, 'business')['record'];
        $revokedRecent->forceFill([
            'revoked_at' => now()->subDays(5),
        ])->save();

        $this->artisan('auth:prune-remember-tokens')
            ->assertSuccessful();

        $this->assertDatabaseHas('user_remember_tokens', ['id' => $active->id]);
        $this->assertDatabaseHas('user_remember_tokens', ['id' => $revokedRecent->id]);
        $this->assertDatabaseMissing('user_remember_tokens', ['id' => $expired->id]);
        $this->assertDatabaseMissing('user_remember_tokens', ['id' => $revokedOld->id]);
    }
}
