<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Constants\FlashDataVariable;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Enums\RoleTemplateEnum;
use App\Enums\SubscriptionStatus;
use App\Helpers\SummaryUser;
use App\Jobs\Reports\ExportProfitLossReportJob;
use App\Jobs\Reports\Pdf\ExportProfitLossReportPdfJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Notifications\DocumentExportCompleted;
use App\Notifications\ExcelExportCompleted;
use App\Services\App\Reports\ProfitLossReportService;
use App\Services\Auth\UserPermissionCacheService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProfitLossReportControllerTest extends TestCase
{
    use RefreshDatabase;

    protected BusinessType $businessType;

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

        $this->businessType = BusinessType::factory()->create([
            'code' => 'minimarket',
        ]);
    }

    private function createMerchantWithPlan(string $planCode, bool $isRoot = false): array
    {
        $business = Business::create([
            'name' => 'Business '.uniqid(),
            'owner_name' => 'Owner',
            'email' => 'owner_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $this->businessType->id,
        ]);

        $plan = SubscriptionPlan::where('code', $planCode)->firstOrFail();
        Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDay(),
            'expired_at' => now()->addMonth(),
        ]);

        $outlet = Outlet::create([
            'business_id' => $business->id,
            'name' => 'Outlet Utama',
            'is_active' => true,
        ]);

        $user = User::create([
            'business_id' => $business->id,
            'name' => 'User '.uniqid(),
            'email' => 'user_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => $isRoot,
            'email_verified_at' => now(),
        ]);

        return [$business, $outlet, $user];
    }

    public function test_role_templates_restrict_profit_loss_permission_to_owner_and_finance(): void
    {
        $this->assertContains(
            PermissionEnum::REPORT_PROFIT_LOSS->value,
            RoleTemplateEnum::OWNER->permissions()
        );
        $this->assertContains(
            PermissionEnum::REPORT_PROFIT_LOSS->value,
            RoleTemplateEnum::FINANCE_ACCOUNTING->permissions()
        );
        $this->assertNotContains(
            PermissionEnum::REPORT_PROFIT_LOSS->value,
            RoleTemplateEnum::MANAGER_FNB->permissions()
        );
        $this->assertNotContains(
            PermissionEnum::REPORT_PROFIT_LOSS->value,
            RoleTemplateEnum::STORE_MANAGER_RETAIL->permissions()
        );
        $this->assertNotContains(
            PermissionEnum::REPORT_PROFIT_LOSS->value,
            RoleTemplateEnum::CASHIER_FNB->permissions()
        );
    }

    public function test_authorized_finance_user_on_basic_plan_can_view_profit_loss_report(): void
    {
        [$business, $outlet, $user] = $this->createMerchantWithPlan(PlanEnum::BASIC->value, false);

        setPermissionsTeamId($business->id);
        $financeRole = Role::create([
            'business_id' => $business->id,
            'name' => 'finance-test',
            'label' => 'Staf Keuangan',
            'guard_name' => 'business',
        ]);
        $financeRole->syncPermissions([PermissionEnum::REPORT_PROFIT_LOSS->value]);
        $user->assignRole($financeRole);
        $user->outlets()->attach($outlet->id);

        $response = $this->actingAs($user)
            ->get("http://{$this->appDomain}/reports/profit-loss");

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/ProfitLoss/Index')
                ->has('filters')
                ->has('periodInfo')
                ->has('summary')
                ->has('statement')
                ->has('dailyBreakdown')
                ->has('categoryBreakdown')
            );
    }

    public function test_user_without_profit_loss_permission_is_forbidden(): void
    {
        [$business, $outlet, $user] = $this->createMerchantWithPlan(PlanEnum::PRO->value, false);

        setPermissionsTeamId($business->id);
        $managerRole = Role::create([
            'business_id' => $business->id,
            'name' => 'manager-test',
            'label' => 'Manajer Outlet',
            'guard_name' => 'business',
        ]);
        $managerRole->syncPermissions([PermissionEnum::REPORT_SALES->value]);
        $user->assignRole($managerRole);
        $user->outlets()->attach($outlet->id);

        $this->actingAs($user)
            ->get("http://{$this->appDomain}/reports/profit-loss")
            ->assertRedirect()
            ->assertSessionHas(FlashDataVariable::FAILED->value);

        $this->actingAs($user)
            ->getJson("http://{$this->appDomain}/reports/profit-loss")
            ->assertForbidden();
    }

    public function test_micro_plan_blocks_profit_loss_report_via_advanced_reports_feature_gate(): void
    {
        [$business, $outlet, $user] = $this->createMerchantWithPlan(PlanEnum::MICRO->value, true);
        $user->outlets()->attach($outlet->id);

        $response = $this->actingAs($user)
            ->getJson("http://{$this->appDomain}/reports/profit-loss");

        $response->assertForbidden()
            ->assertJson([
                'is_feature_locked' => true,
            ]);
    }

    public function test_export_endpoints_require_both_profit_loss_and_export_permissions_and_dispatch_jobs(): void
    {
        Queue::fake();

        [$business, $outlet, $user] = $this->createMerchantWithPlan(PlanEnum::PRO->value, false);
        setPermissionsTeamId($business->id);

        $role = Role::create([
            'business_id' => $business->id,
            'name' => 'finance-no-export',
            'label' => 'Keuangan Tanpa Ekspor',
            'guard_name' => 'business',
        ]);
        $role->syncPermissions([PermissionEnum::REPORT_PROFIT_LOSS->value]);
        $user->assignRole($role);
        $user->outlets()->attach($outlet->id);

        $this->actingAs($user)
            ->postJson("http://{$this->appDomain}/reports/profit-loss/export-pdf")
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson("http://{$this->appDomain}/reports/profit-loss/export-csv")
            ->assertForbidden();

        // Grant REPORT_EXPORT as well
        $role->syncPermissions([
            PermissionEnum::REPORT_PROFIT_LOSS->value,
            PermissionEnum::REPORT_EXPORT->value,
        ]);
        app(UserPermissionCacheService::class)->clearUserPermissions($user);

        $this->actingAs($user)
            ->post("http://{$this->appDomain}/reports/profit-loss/export-pdf", [
                'channel' => 'pos',
                'include_cash_flow' => '1',
            ])
            ->assertRedirect();

        $this->actingAs($user)
            ->post("http://{$this->appDomain}/reports/profit-loss/export-csv", [
                'channel' => 'wholesale',
                'include_cash_flow' => '0',
            ])
            ->assertRedirect();

        Queue::assertPushed(ExportProfitLossReportPdfJob::class, function (ExportProfitLossReportPdfJob $job): bool {
            return $job->channel === 'pos' && $job->includeCashFlow === true;
        });

        Queue::assertPushed(ExportProfitLossReportJob::class, function (ExportProfitLossReportJob $job): bool {
            return $job->channel === 'wholesale' && $job->includeCashFlow === false;
        });
    }

    public function test_export_jobs_generate_pdf_and_xlsx_files_and_notify_user(): void
    {
        Storage::fake('public');
        Notification::fake();

        [, $outlet, $user] = $this->createMerchantWithPlan(PlanEnum::PRO->value, true);
        $user->outlets()->attach($outlet->id);

        $service = app(ProfitLossReportService::class);
        $startDate = Carbon::now()->startOfMonth();
        $endDate = Carbon::now()->endOfDay();

        (new ExportProfitLossReportJob($user, [$outlet->id], $startDate, $endDate))->handle($service);
        (new ExportProfitLossReportPdfJob($user, [$outlet->id], $startDate, $endDate))->handle($service);

        $files = Storage::disk('public')->files('exports');
        $this->assertCount(2, $files);
        $this->assertTrue(collect($files)->contains(fn (string $f) => str_ends_with($f, '.xlsx')));
        $this->assertTrue(collect($files)->contains(fn (string $f) => str_ends_with($f, '.pdf')));

        Notification::assertSentTo($user, ExcelExportCompleted::class);
        Notification::assertSentTo($user, DocumentExportCompleted::class);
    }

    public function test_hidden_profit_loss_summary_returns_null_while_statement_tab_remains_intact(): void
    {
        [, $outlet, $user] = $this->createMerchantWithPlan(PlanEnum::PRO->value, true);
        $user->outlets()->attach($outlet->id);
        $user->preferences = [
            'report_visibility' => [
                ReportVisibilityKeyEnum::REPORTS_PROFIT_LOSS->value => false,
                ReportVisibilityKeyEnum::REPORTS_PROFIT_LOSS_SUMMARY->value => false,
            ],
        ];
        $user->save();
        SummaryUser::cacheDelete($user->id);

        $this->actingAs($user)
            ->get("http://{$this->appDomain}/reports/profit-loss?period=this_month&tab=statement")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/ProfitLoss/Index')
                ->where('showSummary', false)
                ->where('isHiddenFromMenu', true)
                ->where('summary', null)
                ->has('statement')
            );

        $this->actingAs($user)
            ->get("http://{$this->appDomain}/reports/profit-loss?period=this_month&tab=daily")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/ProfitLoss/Index')
                ->where('showSummary', false)
                ->where('isHiddenFromMenu', true)
                ->where('summary', null)
                ->where('statement', [])
            );
    }
}
