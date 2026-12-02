<?php

declare(strict_types=1);

namespace Tests\Feature\App\User;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Events\User\BusinessRegistered;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Notifications\VerifyEmailBusiness;
use App\Notifications\WelcomeUser;
use Database\Seeders\Production\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_page_can_be_rendered(): void
    {
        BusinessType::factory()->forType('restaurant')->create();

        $response = $this->get(route('register'));

        $response->assertStatus(200);
    }

    public function test_register_page_displays_only_business_types_without_subscription_plans(): void
    {
        BusinessType::clearCache();

        $type = BusinessType::factory()->create([
            'name' => 'F&B Restaurant',
            'code' => 'fnb',
            'sort_order' => 1,
            'is_visible' => true,
        ]);

        SubscriptionPlan::create([
            'code' => 'micro',
            'name' => 'Paket Mikro',
            'price_per_outlet' => 59000,
            'yearly_discount_percent' => 20,
            'max_outlets' => 1,
            'has_trial' => true,
            'trial_duration_days' => 14,
            'is_active' => true,
            'is_public' => true,
        ]);

        $response = $this->get(route('register', [
            'plan' => 'micro',
            'trial' => 'false',
            'billing_cycle' => 'yearly',
        ]));

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('User/Register', false)
            ->has('business_types', 1)
            ->where('business_types.0.value', $type->id)
            ->missing('plans')
            ->missing('initial_plan_code')
            ->missing('initial_use_trial')
            ->missing('initial_billing_cycle')
        );
    }

    public function test_user_can_register_business_without_plan_and_is_redirected_to_email_verification_gate(): void
    {
        Notification::fake();
        Event::fake([BusinessRegistered::class]);

        $this->seed(RolePermissionSeeder::class);

        $type = BusinessType::factory()->forType('minimarket')->create();

        $payload = [
            'name' => 'Warung Makan Barokah',
            'owner_name' => 'Ahmad Dahlan',
            'outlet_name' => 'Pusat Solo',
            'email' => 'ahmad@barokah.test',
            'phone' => '081234567890',
            'business_type_id' => $type->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ];

        $response = $this->post(route('register.store'), $payload);

        $response->assertRedirect(route('verification.notice'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::REGISTER_SUCCESS);

        $this->assertTrue(Auth::guard('business')->check());
        /** @var User $user */
        $user = Auth::guard('business')->user();
        $this->assertEquals('ahmad@barokah.test', $user->email);
        $this->assertNull($user->email_verified_at);

        // Business has not used trial and has zero subscriptions / invoices at registration
        $this->assertFalse($user->business->has_used_trial);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('invoices', 0);

        Notification::assertSentTo($user, VerifyEmailBusiness::class);
        Notification::assertSentTo($user, WelcomeUser::class);
        Event::assertDispatched(BusinessRegistered::class);
    }

    public function test_registration_validation_fails_with_invalid_data_without_requiring_plan_fields(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => '',
            'email' => 'not-an-email',
            'business_type_id' => 999999,
        ]);

        $response->assertSessionHasErrors([
            'name',
            'owner_name',
            'outlet_name',
            'email',
            'phone',
            'business_type_id',
            'password',
        ]);
        $response->assertSessionDoesntHaveErrors(['plan_id', 'use_trial', 'billing_cycle']);
    }

    public function test_former_employee_can_register_new_business_with_same_email(): void
    {
        Notification::fake();
        Event::fake([BusinessRegistered::class]);
        $this->seed(RolePermissionSeeder::class);

        $type = BusinessType::factory()->forType('minimarket')->create();

        $otherBusiness = Business::create([
            'name' => 'Previous Employer',
            'owner_name' => 'Old Boss',
            'email' => 'boss_'.uniqid().'@test.test',
            'phone' => '081122334455',
            'status' => 'active',
            'business_type_id' => $type->id,
        ]);

        $employeeEmail = 'budi.barista@test.test';
        $employeePhone = '081234567899';

        User::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Budi Barista',
            'email' => $employeeEmail,
            'phone' => $employeePhone,
            'password' => bcrypt('password123'),
            'is_root_user' => false,
        ]);

        $payload = [
            'name' => 'Kopi Budi Senja',
            'owner_name' => 'Budi Mandiri',
            'outlet_name' => 'Kedai Pusat',
            'email' => $employeeEmail,
            'phone' => $employeePhone,
            'business_type_id' => $type->id,
            'password' => 'kopi123456',
            'password_confirmation' => 'kopi123456',
        ];

        $response = $this->post(route('register.store'), $payload);

        $response->assertRedirect(route('verification.notice'));
        $response->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::REGISTER_SUCCESS);

        $this->assertTrue(Auth::guard('business')->check());
        $newRoot = Auth::guard('business')->user();
        $this->assertEquals($employeeEmail, $newRoot->email);
        $this->assertTrue((bool) $newRoot->is_root_user);
        $this->assertNotEquals($otherBusiness->id, $newRoot->business_id);
    }

    public function test_existing_root_owner_cannot_register_new_business_with_same_email(): void
    {
        $type = BusinessType::factory()->forType('minimarket')->create();

        $existingOwnerEmail = 'owner.active@test.test';

        $existingBusiness = Business::create([
            'name' => 'Active Business',
            'owner_name' => 'Active Owner',
            'email' => $existingOwnerEmail,
            'phone' => '081999888777',
            'status' => 'active',
            'business_type_id' => $type->id,
        ]);

        User::create([
            'business_id' => $existingBusiness->id,
            'name' => 'Active Owner',
            'email' => $existingOwnerEmail,
            'phone' => '081999888777',
            'password' => bcrypt('password123'),
            'is_root_user' => true,
        ]);

        $payload = [
            'name' => 'Second Business',
            'owner_name' => 'Active Owner',
            'outlet_name' => 'Second Outlet',
            'email' => $existingOwnerEmail,
            'phone' => '081999888777',
            'business_type_id' => $type->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ];

        $response = $this->post(route('register.store'), $payload);

        $response->assertSessionHasErrors(['email', 'phone']);
    }
}
