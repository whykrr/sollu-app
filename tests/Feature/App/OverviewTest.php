<?php

namespace Tests\Feature\App;

use App\Enums\PermissionEnum;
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

class OverviewTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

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
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );

        $this->business = Business::create([
            'name' => 'Merchant Test Business',
            'owner_name' => 'Merchant Owner',
            'email' => 'merchant_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($proPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $proPlan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Merchant User',
            'email' => 'user_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        setPermissionsTeamId($this->business->id);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Test Pusat',
            'is_active' => true,
        ]);
    }

    public function test_guest_cannot_access_overview(): void
    {
        $response = $this->get("http://{$this->appDomain}/");

        $response->assertStatus(302);
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_merchant_can_view_overview_dashboard_with_all_props(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Overview/Index')
            ->has('totalSales')
            ->has('totalTransactions')
            ->has('averageSales')
            ->has('flashSummary')
            ->where('flashSummary.can_view_cost', true)
            ->has('lowStockCount')
            ->has('inventoryHealth')
            ->has('channelBreakdown')
            ->has('financePulse')
            ->has('activeShifts')
            ->has('actionCenter')
            ->has('peakHours')
            ->has('outletPerformance')
            ->has('recentTransactions')
            ->has('capabilities')
            ->has('salesTrend')
            ->has('categorySalesTrend')
            ->has('paymentMethodSummary')
            ->has('mostSoldProducts')
            ->has('lowStockProduct')
            ->has('productNotSold')
            ->has('filters')
            ->where('filters.period', 'today')
            ->where('filters.period_label', 'Hari Ini')
        );
    }

    public function test_staff_without_view_cost_permission_cannot_receive_gross_profit_in_overview(): void
    {
        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Staff',
            'email' => 'kasir_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);
        $staff->outlets()->attach($this->outlet->id);

        $response = $this->actingAs($staff, 'business')
            ->get("http://{$this->appDomain}/");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Overview/Index')
            ->where('flashSummary.can_view_cost', false)
            ->where('flashSummary.total_cogs', null)
            ->where('flashSummary.gross_profit', null)
            ->where('inventoryHealth.total_stock_value', null)
            ->where('capabilities.view_cost', false)
            ->where('capabilities.report_sales', false)
            ->where('capabilities.report_product', false)
            ->where('capabilities.inventory', false)
            ->where('capabilities.cash_flow', false)
            ->where('capabilities.sales_invoice', false)
            ->where('totalSales.now', 0)
            ->where('inventoryHealth.enabled', false)
        );
    }

    public function test_inventory_staff_receives_inventory_capability_without_sales_or_product_reports(): void
    {
        $warehouseStaff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Admin Gudang',
            'email' => 'gudang_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);
        $warehouseStaff->outlets()->attach($this->outlet->id);
        $warehouseStaff->givePermissionTo([
            PermissionEnum::INVENTORY_VIEW->value,
            PermissionEnum::PURCHASE_VIEW->value,
        ]);

        $response = $this->actingAs($warehouseStaff, 'business')
            ->get("http://{$this->appDomain}/");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Overview/Index')
            ->where('capabilities.inventory', true)
            ->where('capabilities.purchase_order', true)
            ->where('capabilities.report_sales', false)
            ->where('capabilities.report_product', false)
            ->where('capabilities.view_cost', false)
            ->where('inventoryHealth.enabled', true)
            ->where('totalSales.now', 0)
            ->where('mostSoldProducts', [])
        );
    }

    public function test_merchant_can_filter_overview_by_period_and_outlet(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/?period=this_month&outlet={$this->outlet->id}");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Overview/Index')
            ->where('filters.period', 'this_month')
            ->where('filters.period_label', 'Bulan Ini')
            ->where('filters.outlet', $this->outlet->id)
        );
    }

    public function test_invalid_filter_period_is_rejected_gracefully(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/?period=invalid_random_preset");

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['period']);
    }

    public function test_overview_respects_user_report_visibility_and_isolates_cache(): void
    {
        $otherUser = User::create([
            'business_id' => $this->business->id,
            'name' => 'Second Owner',
            'email' => 'second_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $this->user->preferences = [
            'report_visibility' => [
                ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value => false,
                ReportVisibilityKeyEnum::OVERVIEW_RECENT_TRANSACTIONS->value => false,
            ],
        ];
        $this->user->save();
        SummaryUser::cacheDelete($this->user->id);

        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Overview/Index')
                ->where('visibility', fn ($vis) => $vis[ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value] === false
                    && $vis[ReportVisibilityKeyEnum::OVERVIEW_RECENT_TRANSACTIONS->value] === false
                    && $vis[ReportVisibilityKeyEnum::OVERVIEW_KPI_SUMMARY->value] === true)
            );

        $this->actingAs($otherUser, 'business')
            ->get("http://{$this->appDomain}/")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Overview/Index')
                ->where('visibility', fn ($vis) => $vis[ReportVisibilityKeyEnum::OVERVIEW_FLASH_SUMMARY->value] === true
                    && $vis[ReportVisibilityKeyEnum::OVERVIEW_RECENT_TRANSACTIONS->value] === true)
            );
    }
}
