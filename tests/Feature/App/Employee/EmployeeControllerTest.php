<?php

namespace Tests\Feature\App\Employee;

use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Jobs\Employee\ExportEmployeeJob;
use App\Jobs\Employee\ImportEmployeeJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Employee\EmployeeService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class EmployeeControllerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

    protected Role $role;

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
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => [FeatureEnum::EMPLOYEE_MANAGEMENT->value]]
        );

        $this->business = Business::create([
            'name' => 'Test Business',
            'owner_name' => 'Business Owner',
            'email' => 'owner_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [FeatureEnum::EMPLOYEE_MANAGEMENT->value],
            ],
        ]);

        $basicPlan = SubscriptionPlan::where('code', PlanEnum::BASIC->value)->first();
        if ($basicPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $basicPlan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner User',
            'email' => 'user_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Main Outlet',
            'is_main_outlet' => true,
        ]);

        $this->user->outlets()->attach($this->outlet->id);

        setPermissionsTeamId($this->business->id);

        foreach ([
            PermissionEnum::USER_VIEW->value,
            PermissionEnum::USER_CREATE->value,
            PermissionEnum::USER_UPDATE->value,
            PermissionEnum::USER_DELETE->value,
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
            $this->user->givePermissionTo($perm);
        }

        $this->role = Role::firstOrCreate(
            ['business_id' => $this->business->id, 'name' => 'cashier', 'guard_name' => 'business'],
            ['label' => 'Kasir Toko', 'is_default' => false]
        );
    }

    public function test_it_can_render_employee_index_page()
    {
        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/employees")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employee/Index')
                ->has('users.data')
                ->has('params')
                ->has('roles')
            );
    }

    public function test_it_can_get_employee_detail_on_demand_via_show()
    {
        $employee = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Staff Kasir',
            'email' => 'kasir@test.test',
            'is_root_user' => false,
        ]);
        $employee->assignRole('cashier');
        $employee->outlets()->attach($this->outlet->id);

        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/employees/{$employee->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $employee->id)
            ->assertJsonPath('data.name', 'Staff Kasir')
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'name',
                    'email',
                    'roles',
                    'outlets',
                ],
            ]);
    }

    public function test_it_prevents_viewing_other_tenant_employee()
    {
        $otherBusiness = Business::create([
            'name' => 'Other Merchant',
            'owner_name' => 'Other Owner',
            'email' => 'other_'.uniqid().'@test.test',
            'phone' => '08999999999',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $this->business->business_type_id,
        ]);

        $otherEmployee = User::factory()->create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other Staff',
        ]);

        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/employees/{$otherEmployee->id}")
            ->assertForbidden();
    }

    public function test_it_can_create_new_employee()
    {
        Notification::fake();

        $payload = [
            'name' => 'Karyawan Baru',
            'has_web_access' => true,
            'email' => 'baru_'.uniqid().'@test.test',
            'phone' => '081298765432',
            'role' => 'cashier',
            'outlets' => [$this->outlet->id],
            'pin' => '123456',
        ];

        $response = $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->post("http://{$this->appDomain}/employees", $payload);

        $response->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::CREATE_SUCCESS)
            ->assertSessionHas(FlashDataVariable::EMPLOYEE_CREDENTIALS->value);

        $credentials = session(FlashDataVariable::EMPLOYEE_CREDENTIALS->value);
        $this->assertSame('Karyawan Baru', $credentials['name']);
        $this->assertSame($payload['email'], $credentials['email']);
        $this->assertSame('created', $credentials['mode']);
        $this->assertNotEmpty($credentials['password']);

        $matchedCity = collect(EmployeeService::INDONESIAN_CITIES)
            ->contains(fn (string $city) => preg_match('/^'.preg_quote($city, '/').'\d{4}$/', $credentials['password']) === 1);
        $this->assertTrue($matchedCity, 'Default password must match IndonesianCity + 4 digits format.');

        $employee = User::where('business_id', $this->business->id)
            ->where('email', $payload['email'])
            ->first();

        $this->assertNotNull($employee);
        $this->assertFalse($employee->is_root_user);
        $this->assertTrue(Hash::check($credentials['password'], $employee->password));

        Notification::assertNothingSent();
    }

    public function test_it_can_update_existing_employee()
    {
        $employee = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Old Name',
            'is_root_user' => false,
        ]);
        $employee->assignRole('cashier');
        $employee->outlets()->attach($this->outlet->id);

        $payload = [
            'name' => 'Updated Name',
            'email' => $employee->email,
            'phone' => '081299998888',
            'role' => 'cashier',
            'outlets' => [$this->outlet->id],
            'pin' => '654321',
        ];

        $response = $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->put("http://{$this->appDomain}/employees/{$employee->id}", $payload);

        $response->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::UPDATE_SUCCESS);

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'name' => 'Updated Name',
            'phone' => '081299998888',
        ]);
    }

    public function test_it_can_soft_delete_restore_and_destroy_employee()
    {
        $employee = User::factory()->create([
            'business_id' => $this->business->id,
            'is_root_user' => false,
        ]);

        // 1. Soft Delete
        $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->delete("http://{$this->appDomain}/employees/{$employee->id}")
            ->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::DELETE_SUCCESS);

        $this->assertSoftDeleted('users', ['id' => $employee->id]);

        // 2. Restore
        $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->put("http://{$this->appDomain}/employees/{$employee->id}/restore")
            ->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::RESTORE_SUCCESS);

        $this->assertDatabaseHas('users', ['id' => $employee->id, 'deleted_at' => null]);

        // 3. Permanent Destroy
        $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->delete("http://{$this->appDomain}/employees/{$employee->id}/destroy")
            ->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::PURGE_SUCCESS);

        $this->assertDatabaseMissing('users', ['id' => $employee->id]);
    }

    public function test_prevents_deleting_root_user_via_controller()
    {
        $response = $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->delete("http://{$this->appDomain}/employees/{$this->user->id}");

        $response->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::FAILED->value);

        $this->assertDatabaseHas('users', ['id' => $this->user->id, 'deleted_at' => null]);
    }

    public function test_it_dispatches_export_employee_job(): void
    {
        Queue::fake();

        $response = $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->get("http://{$this->appDomain}/employees/export?search=Kasir&role=cashier");

        $response->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::EXPORT_PROCESSING);

        Queue::assertPushed(ExportEmployeeJob::class, function (ExportEmployeeJob $job) {
            return $job->getModuleName() === 'Pegawai';
        });
    }

    public function test_it_downloads_import_template_excel(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/employees/import/template");

        $response->assertOk();
        $response->assertHeader('content-disposition');
    }

    public function test_it_handles_employee_excel_import(): void
    {
        Queue::fake();
        Storage::fake('local');

        $file = UploadedFile::fake()->create('employees.xlsx', 100, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $response = $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->post("http://{$this->appDomain}/employees/import", [
                'file' => $file,
            ]);

        $response->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::IMPORT_PROCESSING);

        Queue::assertPushed(ImportEmployeeJob::class);
    }

    public function test_it_can_create_cashier_without_email(): void
    {
        $payload = [
            'name' => 'Kasir Tanpa Email',
            'email' => null,
            'phone' => null,
            'has_web_access' => false,
            'role' => 'cashier',
            'outlets' => [$this->outlet->id],
            'pin' => '123456',
        ];

        $response = $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->post("http://{$this->appDomain}/employees", $payload);

        $response->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::CREATE_SUCCESS)
            ->assertSessionMissing(FlashDataVariable::EMPLOYEE_CREDENTIALS->value);

        $this->assertDatabaseHas('users', [
            'business_id' => $this->business->id,
            'name' => 'Kasir Tanpa Email',
            'email' => null,
            'password' => null,
            'is_root_user' => false,
        ]);
    }

    public function test_it_allows_same_email_in_different_businesses(): void
    {
        // 1. Create employee in Business A
        $sharedEmail = 'budi_turnover@test.test';

        User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Budi di Bisnis A',
            'email' => $sharedEmail,
            'is_root_user' => false,
        ]);

        // 2. Set up Business B
        $businessB = Business::create([
            'name' => 'Business B',
            'owner_name' => 'Owner B',
            'email' => 'owner_b_'.uniqid().'@test.test',
            'phone' => '087711223344',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $this->business->business_type_id,
            'settings' => ['active_features' => [FeatureEnum::EMPLOYEE_MANAGEMENT->value]],
        ]);

        $basicPlan = SubscriptionPlan::where('code', PlanEnum::BASIC->value)->first();
        if ($basicPlan) {
            Subscription::create([
                'business_id' => $businessB->id,
                'plan_id' => $basicPlan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $businessB->clearMemoizedFeatures();

        $ownerB = User::create([
            'business_id' => $businessB->id,
            'name' => 'Owner B',
            'email' => 'owner_b_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $outletB = Outlet::create([
            'business_id' => $businessB->id,
            'name' => 'Outlet B',
            'is_main_outlet' => true,
        ]);
        $ownerB->outlets()->attach($outletB->id);

        setPermissionsTeamId($businessB->id);
        foreach ([
            PermissionEnum::USER_VIEW->value,
            PermissionEnum::USER_CREATE->value,
        ] as $perm) {
            $ownerB->givePermissionTo($perm);
        }

        Role::firstOrCreate(
            ['business_id' => $businessB->id, 'name' => 'cashier', 'guard_name' => 'business'],
            ['label' => 'Kasir Toko B', 'is_default' => false]
        );

        // 3. Register Budi in Business B using the SAME email
        $payload = [
            'name' => 'Budi Pindah ke Bisnis B',
            'email' => $sharedEmail,
            'phone' => '089988776655',
            'role' => 'cashier',
            'outlets' => [$outletB->id],
            'pin' => '654321',
        ];

        $response = $this->actingAs($ownerB, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->post("http://{$this->appDomain}/employees", $payload);

        $response->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::CREATE_SUCCESS)
            ->assertSessionHas(FlashDataVariable::EMPLOYEE_CREDENTIALS->value);

        // Verify both exist with the same email in different businesses
        $this->assertEquals(2, User::where('email', $sharedEmail)->count());
    }

    public function test_it_prevents_duplicate_email_in_same_business(): void
    {
        $existingEmail = 'kasir1@test.test';

        User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Kasir 1',
            'email' => $existingEmail,
            'is_root_user' => false,
        ]);

        $payload = [
            'name' => 'Kasir 2 Duplikat',
            'email' => $existingEmail,
            'role' => 'cashier',
            'outlets' => [$this->outlet->id],
            'pin' => '123456',
        ];

        $response = $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->post("http://{$this->appDomain}/employees", $payload);

        $response->assertSessionHasErrors('email');
    }

    public function test_it_resets_employee_password_via_endpoint_without_sending_email(): void
    {
        Notification::fake();

        $employee = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Staf Reset',
            'email' => 'reset.staf@test.test',
            'password' => 'old_pass_123',
            'is_root_user' => false,
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->postJson("http://{$this->appDomain}/employees/{$employee->id}/reset-password");

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Kata sandi berhasil direset.',
            ]);

        $newPassword = $response->json('password');
        $this->assertNotEmpty($newPassword);
        $this->assertTrue(Hash::check($newPassword, $employee->fresh()->password));

        Notification::assertNothingSent();
    }

    public function test_it_prevents_resetting_employee_password_from_another_business(): void
    {
        $type = BusinessType::first();
        $otherBusiness = Business::create([
            'name' => 'Other Business',
            'owner_name' => 'Other Owner',
            'email' => 'other_owner_'.uniqid().'@test.test',
            'phone' => '08'.random_int(100000000, 999999999),
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $otherEmployee = User::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Staf Other Business',
            'email' => 'staf.other@test.test',
            'password' => 'pass123',
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($this->user, 'business')
            ->postJson("http://{$this->appDomain}/employees/{$otherEmployee->id}/reset-password");

        $response->assertForbidden();
    }

    public function test_it_prevents_resetting_root_user_password_via_endpoint(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->postJson("http://{$this->appDomain}/employees/{$this->user->id}/reset-password");

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Kata sandi Akun Utama tidak dapat direset melalui menu pegawai.',
            ]);
    }

    public function test_it_excludes_root_user_from_employee_index(): void
    {
        $staff = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Regular Staff',
            'is_root_user' => false,
        ]);

        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/employees")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employee/Index')
                ->where('users.data', fn ($users) => collect($users)->every(fn ($u) => $u['is_root_user'] === false)
                    && collect($users)->pluck('id')->contains($staff->id)
                    && ! collect($users)->pluck('id')->contains($this->user->id)
                )
            );
    }

    public function test_it_returns_404_when_viewing_root_user_via_show(): void
    {
        $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/employees/{$this->user->id}")
            ->assertNotFound();
    }

    public function test_it_aborts_403_when_updating_root_user(): void
    {
        $payload = [
            'name' => 'Attempt Update Root',
            'email' => 'attempt@test.test',
            'role' => 'cashier',
            'outlets' => [$this->outlet->id],
        ];

        $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->put("http://{$this->appDomain}/employees/{$this->user->id}", $payload)
            ->assertForbidden();
    }

    public function test_it_flashes_default_password_when_activating_web_access_on_update(): void
    {
        Notification::fake();

        $cashier = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Awal',
            'email' => null,
            'password' => null,
            'is_root_user' => false,
        ]);
        $cashier->assignRole('cashier');
        $cashier->outlets()->attach($this->outlet->id);

        $payload = [
            'name' => 'Kasir Upgrade Web',
            'has_web_access' => true,
            'email' => 'upgrade.web@test.test',
            'phone' => '081233334444',
            'role' => 'cashier',
            'outlets' => [$this->outlet->id],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->from("http://{$this->appDomain}/employees")
            ->put("http://{$this->appDomain}/employees/{$cashier->id}", $payload);

        $response->assertRedirect("http://{$this->appDomain}/employees")
            ->assertSessionHas(FlashDataVariable::SUCCESS->value, ResourceMessage::UPDATE_SUCCESS)
            ->assertSessionHas(FlashDataVariable::EMPLOYEE_CREDENTIALS->value);

        $credentials = session(FlashDataVariable::EMPLOYEE_CREDENTIALS->value);
        $this->assertSame('activated', $credentials['mode']);
        $this->assertSame('upgrade.web@test.test', $credentials['email']);
        $this->assertTrue(Hash::check($credentials['password'], $cashier->fresh()->password));

        Notification::assertNothingSent();
    }

    public function test_it_allows_authorized_non_root_user_to_reset_password_and_forbids_unauthorized_user(): void
    {
        $targetEmployee = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Target Staf',
            'email' => 'target@test.test',
            'password' => 'old_pass_123',
            'is_root_user' => false,
        ]);

        // 1. Non-root user WITHOUT user.update permission is forbidden
        $unauthorizedRole = Role::firstOrCreate(
            ['business_id' => $this->business->id, 'name' => 'viewer', 'guard_name' => 'business'],
            ['label' => 'Viewer', 'is_default' => false]
        );
        $unauthorizedRole->givePermissionTo(PermissionEnum::USER_VIEW->value);

        $viewerUser = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Viewer User',
            'email' => 'viewer@test.test',
            'is_root_user' => false,
        ]);
        $viewerUser->assignRole('viewer');

        $this->actingAs($viewerUser, 'business')
            ->postJson("http://{$this->appDomain}/employees/{$targetEmployee->id}/reset-password")
            ->assertForbidden();

        // 2. Non-root user WITH user.update permission can reset password
        $managerRole = Role::firstOrCreate(
            ['business_id' => $this->business->id, 'name' => 'hr_manager', 'guard_name' => 'business'],
            ['label' => 'HR Manager', 'is_default' => false]
        );
        $managerRole->givePermissionTo(PermissionEnum::USER_UPDATE->value);

        $managerUser = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'HR Manager User',
            'email' => 'hr@test.test',
            'is_root_user' => false,
        ]);
        $managerUser->assignRole('hr_manager');

        $response = $this->actingAs($managerUser, 'business')
            ->postJson("http://{$this->appDomain}/employees/{$targetEmployee->id}/reset-password");

        $response->assertOk()
            ->assertJson(['success' => true]);

        $this->assertTrue(Hash::check($response->json('password'), $targetEmployee->fresh()->password));
    }

    public function test_it_returns_422_when_resetting_password_for_employee_without_web_access(): void
    {
        $cashier = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Tanpa Web',
            'email' => null,
            'password' => null,
            'is_root_user' => false,
        ]);

        $this->actingAs($this->user, 'business')
            ->postJson("http://{$this->appDomain}/employees/{$cashier->id}/reset-password")
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Pegawai ini belum memiliki akses dashboard web dan alamat email.',
            ]);
    }
}
