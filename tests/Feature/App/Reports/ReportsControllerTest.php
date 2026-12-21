<?php

namespace Tests\Feature\App\Reports;

use App\Constants\ResourceMessage;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ReportVisibilityKeyEnum;
use App\Enums\SubscriptionStatus;
use App\Helpers\SummaryUser;
use App\Jobs\Reports\ExportCashierReportJob;
use App\Jobs\Reports\ExportProductReportJob;
use App\Jobs\Reports\ExportPromotionReportJob;
use App\Jobs\Reports\ExportSalesReportJob;
use App\Jobs\Reports\ExportStockReportJob;
use App\Jobs\Reports\Pdf\ExportCashierReportPdfJob;
use App\Jobs\Reports\Pdf\ExportProductReportPdfJob;
use App\Jobs\Reports\Pdf\ExportPromotionReportPdfJob;
use App\Jobs\Reports\Pdf\ExportSalesReportPdfJob;
use App\Jobs\Reports\Pdf\ExportStockReportPdfJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReportsControllerTest extends TestCase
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

        $reportFeatures = [
            FeatureEnum::REPORT_SALES->value,
            FeatureEnum::REPORT_PRODUCT->value,
            FeatureEnum::REPORT_INVENTORY->value,
            FeatureEnum::REPORT_SHIFT->value,
            FeatureEnum::PROMO_REPORTS->value,
        ];

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => $reportFeatures,
            ]
        );

        $this->business = Business::create([
            'name' => 'Reports Test Business',
            'owner_name' => 'Owner Reports',
            'email' => 'reports_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => $reportFeatures,
            ],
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
            'name' => 'Report Admin',
            'email' => 'admin_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        setPermissionsTeamId($this->business->id);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Utama',
            'is_active' => true,
        ]);
    }

    public function test_sales_report_index_and_exports(): void
    {
        Queue::fake();

        // 1. Index
        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/sales?period=this_month&outlet={$this->outlet->id}");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Sales/Index')
            ->has('summary')
            ->has('dailySales')
            ->has('paymentMethods')
            ->has('filters')
            ->where('filters.period', 'this_month')
            ->where('filters.outlet', $this->outlet->id)
        );

        // 2. Export CSV
        $csvResponse = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/sales/export-csv", [
                'period' => 'this_month',
                'outlet' => $this->outlet->id,
            ]);

        $csvResponse->assertRedirect();
        $csvResponse->assertSessionHas('success', ResourceMessage::EXPORT_PROCESSING);
        Queue::assertPushed(ExportSalesReportJob::class);

        // 3. Export PDF
        $pdfResponse = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/sales/export-pdf", [
                'period' => 'this_month',
                'outlet' => $this->outlet->id,
            ]);

        $pdfResponse->assertRedirect();
        $pdfResponse->assertSessionHas('success', ResourceMessage::EXPORT_PROCESSING);
        Queue::assertPushed(ExportSalesReportPdfJob::class);
    }

    public function test_products_report_index_and_exports(): void
    {
        Queue::fake();

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/products?period=this_month");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Products/Index')
            ->has('summary')
            ->has('products')
            ->has('filters')
        );

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/products/export-csv", ['period' => 'this_month'])
            ->assertRedirect();
        Queue::assertPushed(ExportProductReportJob::class);

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/products/export-pdf", ['period' => 'this_month'])
            ->assertRedirect();
        Queue::assertPushed(ExportProductReportPdfJob::class);
    }

    public function test_stocks_report_index_and_exports(): void
    {
        Queue::fake();

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/stocks?period=this_month");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Stocks/Index')
            ->has('summary')
            ->has('stocks')
            ->has('filters')
        );

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/stocks/export-csv", ['period' => 'this_month'])
            ->assertRedirect();
        Queue::assertPushed(ExportStockReportJob::class);

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/stocks/export-pdf", ['period' => 'this_month'])
            ->assertRedirect();
        Queue::assertPushed(ExportStockReportPdfJob::class);
    }

    public function test_cashiers_report_index_and_exports(): void
    {
        Queue::fake();

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/cashiers?period=this_month");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Cashiers/Index')
            ->has('summary')
            ->has('shifts')
            ->has('filters')
        );

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/cashiers/export-csv", ['period' => 'this_month'])
            ->assertRedirect();
        Queue::assertPushed(ExportCashierReportJob::class);

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/cashiers/export-pdf", ['period' => 'this_month'])
            ->assertRedirect();
        Queue::assertPushed(ExportCashierReportPdfJob::class);
    }

    public function test_promotions_report_index_and_exports(): void
    {
        Queue::fake();

        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/promotions?period=this_month");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Promotions/Index')
            ->has('summary')
            ->has('promotions')
            ->has('filters')
        );

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/promotions/export-csv", ['period' => 'this_month'])
            ->assertRedirect();
        Queue::assertPushed(ExportPromotionReportJob::class);

        $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/reports/promotions/export-pdf", ['period' => 'this_month'])
            ->assertRedirect();
        Queue::assertPushed(ExportPromotionReportPdfJob::class);
    }

    public function test_cannot_access_reports_for_outlet_of_another_merchant(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Foreign Business',
            'owner_name' => 'Foreign Owner',
            'email' => 'foreign_'.uniqid().'@test.test',
            'phone' => '081234567899',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $this->business->business_type_id,
        ]);

        $foreignOutlet = Outlet::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Foreign Outlet',
            'is_active' => true,
        ]);

        // Attempting to filter reports with foreign outlet must abort 403
        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/sales?period=this_month&outlet={$foreignOutlet->id}");

        $response->assertStatus(403);
    }

    public function test_sales_report_supports_tab_sort_and_pagination_params(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/sales?period=this_month&tab=payment&sort=total_revenue&direction=asc&perpage=50");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Sales/Index')
            ->where('filters.tab', 'payment')
            ->where('filters.sort', 'total_revenue')
            ->where('filters.direction', 'asc')
            ->where('paymentMethods.per_page', 50)
            ->where('dailySales.per_page', 50)
        );
    }

    public function test_reports_default_per_page_is_20_and_preserve_search_and_sort(): void
    {
        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/products?period=this_month&search=Kopi&sort=total_sales&direction=asc")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Products/Index')
                ->where('filters.search', 'Kopi')
                ->where('filters.sort', 'total_sales')
                ->where('filters.direction', 'asc')
                ->where('products.per_page', 20)
            );

        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/cashiers?period=this_month&search=Budi&sort=difference&direction=asc")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Cashiers/Index')
                ->where('filters.search', 'Budi')
                ->where('filters.sort', 'difference')
                ->where('filters.direction', 'asc')
                ->where('shifts.per_page', 20)
            );

        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/promotions?period=this_month&search=PROMO&sort=total_discount_given&direction=asc")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Promotions/Index')
                ->where('filters.search', 'PROMO')
                ->where('filters.sort', 'total_discount_given')
                ->where('filters.direction', 'asc')
                ->where('promotions.per_page', 20)
            );
    }

    public function test_stocks_report_hides_cost_when_user_lacks_inventory_view_cost_permission(): void
    {
        Permission::firstOrCreate([
            'name' => PermissionEnum::REPORT_INVENTORY->value,
            'guard_name' => 'business',
        ]);

        $staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff Gudang',
            'email' => 'staff_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);
        $staff->givePermissionTo(PermissionEnum::REPORT_INVENTORY->value);

        $response = $this->actingAs($staff, 'business')
            ->get("http://{$this->appDomain}/reports/stocks?period=this_month&sort=closing_asset_value&direction=desc");

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Stocks/Index')
            ->where('canViewCost', false)
            ->where('summary.total_asset_value', null)
            ->where('filters.sort', 'item_name')
            ->where('filters.direction', 'asc')
            ->where('stocks.per_page', 20)
        );
    }

    public function test_hidden_report_remains_accessible_with_banner_flag_and_skips_summary(): void
    {
        $this->user->preferences = [
            'report_visibility' => [
                ReportVisibilityKeyEnum::REPORTS_SALES->value => false,
                ReportVisibilityKeyEnum::REPORTS_SALES_SUMMARY->value => false,
                ReportVisibilityKeyEnum::REPORTS_PRODUCTS_SUMMARY->value => false,
                ReportVisibilityKeyEnum::REPORTS_STOCKS_SUMMARY->value => false,
                ReportVisibilityKeyEnum::REPORTS_CASHIERS_SUMMARY->value => false,
                ReportVisibilityKeyEnum::REPORTS_PROMOTIONS_SUMMARY->value => false,
            ],
        ];
        $this->user->save();
        SummaryUser::cacheDelete($this->user->id);

        $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/reports/sales?period=this_month")
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Sales/Index')
                ->where('showSummary', false)
                ->where('isHiddenFromMenu', true)
                ->where('summary', null)
            );

        foreach (['products', 'stocks', 'cashiers', 'promotions'] as $segment) {
            $this->actingAs($this->user, 'business')
                ->get("http://{$this->appDomain}/reports/{$segment}?period=this_month")
                ->assertStatus(200)
                ->assertInertia(fn (Assert $page) => $page
                    ->where('showSummary', false)
                    ->where('isHiddenFromMenu', false)
                    ->where('summary', null)
                );
        }
    }
}
