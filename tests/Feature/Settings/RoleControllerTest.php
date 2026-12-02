<?php

namespace Tests\Feature\Settings;

use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\RoleTemplateEnum;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Role\RoleProvisioningService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RoleControllerTest extends TestCase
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

    protected function createMerchantUser(): User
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
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $user = User::create([
            'business_id' => $business->id,
            'name' => 'Merchant User',
            'email' => 'user_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        setPermissionsTeamId($business->id);

        Role::create([
            'business_id' => $business->id,
            'name' => 'cashier',
            'label' => 'Kasir',
            'guard_name' => 'business',
            'is_default' => true,
        ]);

        $ownerRole = Role::create([
            'business_id' => $business->id,
            'name' => 'owner',
            'label' => 'Owner',
            'guard_name' => 'business',
            'is_default' => true,
        ]);

        $user->assignRole($ownerRole);
        $user->givePermissionTo(PermissionEnum::ROLE_VIEW->value);

        return $user;
    }

    protected function subscribeBusinessToPlan(User $user, PlanEnum $planEnum = PlanEnum::BASIC): void
    {
        $plan = SubscriptionPlan::where('code', $planEnum->value)->first();
        Subscription::create([
            'business_id' => $user->business_id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'started_at' => Carbon::now()->subDays(1),
            'expired_at' => Carbon::now()->addDays(29),
        ]);
    }

    public function test_unauthenticated_user_cannot_access_role_page(): void
    {
        $response = $this->get("http://{$this->appDomain}/settings/roles");

        $response->assertStatus(302);
    }

    public function test_user_without_permission_cannot_access_role_page(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        $user->syncPermissions([]);
        $user->syncRoles([]);

        $response = $this->actingAs($user, 'business')->get("http://{$this->appDomain}/settings/roles");

        $response->assertRedirect();
        $response->assertSessionHas('failed');
    }

    public function test_user_without_plan_feature_is_redirected_with_feature_locked(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user, PlanEnum::MICRO);
        setPermissionsTeamId($user->business_id);

        $response = $this->actingAs($user, 'business')->get("http://{$this->appDomain}/settings/roles");

        $response->assertRedirect();
        $response->assertSessionHas('feature_locked');
    }

    public function test_authorized_user_can_access_role_page_with_permission_enum(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);

        $response = $this->actingAs($user, 'business')->get("http://{$this->appDomain}/settings/roles");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Role/Index')
            ->has('roles')
            ->has('enums.PermissionEnum')
            ->where('enums.PermissionEnum.ROLE_CREATE', PermissionEnum::ROLE_CREATE->value)
            ->has('enums.PermissionEnum._grouped')
        );
    }

    public function test_user_can_create_custom_role(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);
        $user->givePermissionTo(PermissionEnum::ROLE_CREATE->value);

        $response = $this->actingAs($user, 'business')->post("http://{$this->appDomain}/settings/roles", [
            'label' => 'Staff Keuangan',
            'permissions' => [
                PermissionEnum::REPORT_SALES->value,
                PermissionEnum::REPORT_INVENTORY->value,
            ],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('roles', [
            'business_id' => $user->business_id,
            'label' => 'Staff Keuangan',
            'is_default' => false,
        ]);
    }

    public function test_authorized_user_can_search_roles_by_query(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);

        $response = $this->actingAs($user, 'business')->get("http://{$this->appDomain}/settings/roles?search=Kasir");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Role/Index')
            ->has('roles', 1)
            ->where('roles.0.name', 'cashier')
            ->where('filters.search', 'Kasir')
        );
    }

    public function test_authorized_user_can_view_role_details_with_permissions(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);

        $role = Role::where('business_id', $user->business_id)->first();

        $response = $this->actingAs($user, 'business')->get("http://{$this->appDomain}/settings/roles/{$role->id}");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'id',
            'label',
            'name',
            'is_default',
            'permissions',
        ]);
        $this->assertEquals($role->id, $response->json('id'));
    }

    public function test_user_cannot_view_role_of_another_business(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);

        $otherBusinessId = (string) Str::uuid();
        $otherRole = Role::create([
            'business_id' => $otherBusinessId,
            'name' => 'other-role',
            'label' => 'Other Role',
            'guard_name' => 'business',
            'is_default' => false,
        ]);

        $response = $this->actingAs($user, 'business')->get("http://{$this->appDomain}/settings/roles/{$otherRole->id}");

        $response->assertStatus(403);
    }

    public function test_role_provisioning_service_only_provisions_owner(): void
    {
        $type = BusinessType::firstOrCreate(
            ['code' => 'fnb'],
            ['name' => 'Food & Beverage', 'sort_order' => 1, 'is_visible' => true]
        );

        $business = Business::create([
            'name' => 'New F&B Cafe',
            'owner_name' => 'Cafe Owner',
            'email' => 'cafe_'.uniqid().'@test.test',
            'phone' => '081299887766',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $provisioningService = new RoleProvisioningService;
        $provisioningService->provision($business);

        $roles = Role::where('business_id', $business->id)->get();

        $this->assertCount(1, $roles);
        $this->assertEquals('owner', $roles->first()->name);
        $this->assertTrue((bool) $roles->first()->is_default);
    }

    public function test_user_can_apply_role_template(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);
        $user->givePermissionTo(PermissionEnum::ROLE_CREATE->value);

        $response = $this->actingAs($user, 'business')->post("http://{$this->appDomain}/settings/roles/template", [
            'template_key' => RoleTemplateEnum::CASHIER_FNB->value,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('roles', [
            'business_id' => $user->business_id,
            'label' => RoleTemplateEnum::CASHIER_FNB->label(),
            'is_default' => false,
        ]);

        $createdRole = Role::where('business_id', $user->business_id)
            ->where('label', RoleTemplateEnum::CASHIER_FNB->label())
            ->first();

        $this->assertNotNull($createdRole);
        $this->assertNotEmpty($createdRole->permissions);
    }

    public function test_role_index_includes_permissions_summary_and_templates(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);

        $response = $this->actingAs($user, 'business')->get("http://{$this->appDomain}/settings/roles");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Role/Index')
            ->has('roles')
            ->has('templates')
            ->has('businessType')
            ->has('roles.0.permissions_count')
            ->has('roles.0.summary_groups')
        );
    }

    public function test_user_can_update_owner_role_permissions(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);
        $user->givePermissionTo(PermissionEnum::ROLE_UPDATE->value);

        $ownerRole = Role::where('business_id', $user->business_id)
            ->where('name', 'owner')
            ->first();

        $response = $this->actingAs($user, 'business')->put("http://{$this->appDomain}/settings/roles/{$ownerRole->id}", [
            'label' => 'Owner Custom Label (Ignored for Default)',
            'permissions' => [
                PermissionEnum::PRODUCT_VIEW->value,
                PermissionEnum::TRANSACTION_VIEW->value,
            ],
        ]);

        $response->assertRedirect();
        $this->assertEquals('Owner', $ownerRole->fresh()->label); // label unchanged for is_default
        $this->assertEquals(
            [PermissionEnum::PRODUCT_VIEW->value, PermissionEnum::TRANSACTION_VIEW->value],
            $ownerRole->fresh()->permissions->pluck('name')->sort()->values()->toArray()
        );
    }

    public function test_user_cannot_delete_default_owner_role(): void
    {
        $user = $this->createMerchantUser();
        $this->subscribeBusinessToPlan($user);
        setPermissionsTeamId($user->business_id);
        $user->givePermissionTo(PermissionEnum::ROLE_DELETE->value);

        $ownerRole = Role::where('business_id', $user->business_id)
            ->where('name', 'owner')
            ->first();

        $response = $this->actingAs($user, 'business')->delete("http://{$this->appDomain}/settings/roles/{$ownerRole->id}");

        $response->assertStatus(403);
        $this->assertDatabaseHas('roles', ['id' => $ownerRole->id]);
    }
}
