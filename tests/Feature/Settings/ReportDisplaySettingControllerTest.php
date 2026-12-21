<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\AuditModuleEnum;
use App\Enums\PlanEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Enums\SubscriptionStatus;
use App\Helpers\SummaryUser;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportDisplaySettingControllerTest extends TestCase
{
    use RefreshDatabase;

    protected string $appDomain;

    protected Business $business;

    protected User $rootUser;

    protected User $staffUser;

    protected Outlet $outlet;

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
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $this->business = Business::create([
            'name' => 'Report Display Business',
            'owner_name' => 'Owner',
            'email' => 'owner_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        // Gunakan paket Micro untuk memastikan fitur terbuka di semua paket (tanpa FEATURE_PERSONALIZATION)
        $microPlan = SubscriptionPlan::where('code', PlanEnum::MICRO->value)->first()
            ?? SubscriptionPlan::first();
        if ($microPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $microPlan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Utama',
            'is_active' => true,
        ]);

        $this->rootUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'Root Owner',
            'email' => 'root_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $this->staffUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff User',
            'email' => 'staff_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);
        $this->staffUser->outlets()->attach($this->outlet->id);
    }

    public function test_staff_user_can_view_and_save_personal_report_display_even_on_micro_plan(): void
    {
        $response = $this->actingAs($this->staffUser, 'business')
            ->get("http://{$this->appDomain}/settings/report-display?tab=business");

        $response->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/ReportDisplay/Index')
                ->where('canManageBusiness', false)
                ->where('activeTab', 'user')
                ->where('isBusinessCustomized', false)
                ->has('groups', 3)
            );

        $updateResponse = $this->actingAs($this->staffUser, 'business')
            ->put("http://{$this->appDomain}/settings/report-display/user", [
                'visibility' => [
                    ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value => false,
                    ReportVisibilityKeyEnum::OVERVIEW_PEAK_HOURS->value => false,
                ],
            ]);

        $updateResponse->assertRedirect();

        $this->staffUser->refresh();
        $this->assertSame([
            ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value => false,
            ReportVisibilityKeyEnum::OVERVIEW_PEAK_HOURS->value => false,
        ], $this->staffUser->preferences['report_visibility']);

        $this->assertArrayNotHasKey('preferences', $this->staffUser->toArray());

        $cachedSummary = SummaryUser::make($this->staffUser)->cached();
        $this->assertFalse($cachedSummary['report_visibility'][ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value]);
        $this->assertFalse($cachedSummary['report_visibility'][ReportVisibilityKeyEnum::OVERVIEW_PEAK_HOURS->value]);
        $this->assertTrue($cachedSummary['report_visibility'][ReportVisibilityKeyEnum::REPORTS_SALES->value]);

        $this->assertDatabaseHas('activity_logs', [
            'business_id' => $this->business->id,
            'module' => AuditModuleEnum::SETTINGS->value,
            'action' => 'report_display.user_saved',
        ]);
    }

    public function test_staff_user_cannot_modify_or_reset_business_defaults(): void
    {
        $this->actingAs($this->staffUser, 'business')
            ->put("http://{$this->appDomain}/settings/report-display/business", [
                'visibility' => [ReportVisibilityKeyEnum::REPORTS_SALES->value => false],
            ])
            ->assertForbidden();

        $this->actingAs($this->staffUser, 'business')
            ->delete("http://{$this->appDomain}/settings/report-display/business")
            ->assertForbidden();
    }

    public function test_hybrid_business_default_and_user_override_resolution_and_reset(): void
    {
        // Root user menyembunyikan Promo dan Flash Summary di Default Bisnis
        $this->actingAs($this->rootUser, 'business')
            ->put("http://{$this->appDomain}/settings/report-display/business", [
                'visibility' => [
                    ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value => false,
                    ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value => false,
                ],
            ])
            ->assertRedirect();

        $this->business->refresh();
        $this->assertFalse($this->business->settings['report_visibility'][ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value]);

        // Staff tanpa override otomatis mewarisi Default Bisnis
        SummaryUser::cacheDelete($this->staffUser->id);
        $staffSummary = SummaryUser::make($this->staffUser)->cached();
        $this->assertFalse($staffSummary['report_visibility'][ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value]);
        $this->assertFalse($staffSummary['report_visibility'][ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value]);

        // Staff mengaktifkan kembali Promo di Preferensi Saya (override menang atas Default Bisnis)
        $this->actingAs($this->staffUser, 'business')
            ->put("http://{$this->appDomain}/settings/report-display/user", [
                'visibility' => [
                    ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value => true,
                    ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value => false,
                ],
            ])
            ->assertRedirect();

        $this->staffUser->refresh();
        $this->assertSame(
            [ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value => true],
            $this->staffUser->preferences['report_visibility']
        );

        $staffAfterOverride = SummaryUser::make($this->staffUser)->cached();
        $this->assertTrue($staffAfterOverride['report_visibility'][ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value]);
        $this->assertFalse($staffAfterOverride['report_visibility'][ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value]);

        // Reset user -> kembali ke Default Bisnis
        $this->actingAs($this->staffUser, 'business')
            ->delete("http://{$this->appDomain}/settings/report-display/user")
            ->assertRedirect();

        $this->staffUser->refresh();
        $this->assertNull($this->staffUser->preferences);
        $this->assertFalse(
            SummaryUser::make($this->staffUser)->cached()['report_visibility'][ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value]
        );

        // Reset Default Bisnis -> kembali semua tampil
        $this->actingAs($this->rootUser, 'business')
            ->delete("http://{$this->appDomain}/settings/report-display/business")
            ->assertRedirect();

        $this->business->refresh();
        $this->staffUser->unsetRelation('business');
        $this->assertArrayNotHasKey('report_visibility', $this->business->settings ?? []);
        $this->assertTrue(
            SummaryUser::make($this->staffUser)->cached()['report_visibility'][ReportVisibilityKeyEnum::REPORTS_PROMOTIONS->value]
        );
    }

    public function test_validation_rejects_unknown_keys_and_non_boolean_values(): void
    {
        $this->actingAs($this->rootUser, 'business')
            ->put("http://{$this->appDomain}/settings/report-display/user", [
                'visibility' => [
                    'unknown.fake_key' => false,
                ],
            ])
            ->assertSessionHasErrors(['visibility.unknown.fake_key']);

        $this->actingAs($this->rootUser, 'business')
            ->put("http://{$this->appDomain}/settings/report-display/business", [
                'visibility' => [
                    ReportVisibilityKeyEnum::REPORTS_SALES->value => 'bukan-boolean',
                ],
            ])
            ->assertSessionHasErrors(['visibility.'.ReportVisibilityKeyEnum::REPORTS_SALES->value]);
    }
}
