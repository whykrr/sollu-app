<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\FeatureEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Helpers\SummaryUser;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\OutletSetting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\CashFlow\CashFlowSettingResolver;
use App\Services\App\SalesInvoice\SalesInvoiceSettingResolver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TransactionSettingTest extends TestCase
{
    use RefreshDatabase;

    protected string $appDomain;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.testing.page_paths' => [
            resource_path('js/Pages'),
            resource_path('js/Pages/App'),
        ]]);

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');
        SalesInvoiceSettingResolver::clearCache();
        CashFlowSettingResolver::clearCache();

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );
        $type->update([
            'features' => array_values(array_unique(array_merge($type->features ?? [], [
                FeatureEnum::POS->value,
                FeatureEnum::SALES_INVOICE->value,
                FeatureEnum::CASH_FLOW->value,
                FeatureEnum::FEATURE_PERSONALIZATION->value,
            ]))),
        ]);
        BusinessType::clearCache();

        $this->business = Business::create([
            'name' => 'Settings Store',
            'owner_name' => 'Owner',
            'email' => 'settings_'.uniqid().'@test.com',
            'phone' => '081288887777',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SALES_INVOICE->value,
                    FeatureEnum::CASH_FLOW->value,
                ],
            ],
        ]);

        $plan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        Subscription::create([
            'business_id' => $this->business->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDay(),
            'expired_at' => now()->addMonth(),
        ]);

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Utama',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner',
            'email' => 'owner_set_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);
    }

    public function test_settings_transactions_renders_and_legacy_sales_url_redirects(): void
    {
        $this->actingAs($this->owner, 'business')
            ->get("http://{$this->appDomain}/settings/sales?tab=invoices")
            ->assertRedirect(route('settings.transactions.index', ['tab' => 'invoices']));

        $this->actingAs($this->owner, 'business')
            ->get("http://{$this->appDomain}/settings/transactions?tab=cash_flow")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Sales/Index')
                ->where('initialTab', 'cash_flow')
                ->has('salesInvoiceSettings')
                ->has('cashFlowSettings')
            );
    }

    public function test_update_sales_invoice_and_cash_flow_settings_and_enforce_feature_gate(): void
    {
        $this->actingAs($this->owner, 'business')
            ->put("http://{$this->appDomain}/settings/transactions", [
                'outlet_id' => $this->outlet->id,
                'sales_invoice' => [
                    'invoice_prefix' => 'FKT',
                    'default_due_days' => 30,
                    'default_tax_mode' => 'inclusive',
                    'require_approval' => true,
                ],
                'cash_flow' => [
                    'cash_flow_prefix' => 'BK',
                    'sync_shift_cash_logs' => true,
                    'sync_shift_deposits' => true,
                    'allow_link_to_active_shift' => false,
                ],
            ])
            ->assertRedirect();

        $this->assertSame('FKT', OutletSetting::where('outlet_id', $this->outlet->id)->where('category', 'sales_invoice')->where('key', 'invoice_prefix')->value('value'));
        $this->assertSame('BK', OutletSetting::where('outlet_id', $this->outlet->id)->where('category', 'cash_flow')->where('key', 'cash_flow_prefix')->value('value'));

        // Disable CASH_FLOW feature -> updating cash_flow settings must return 403
        $this->business->update([
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SALES_INVOICE->value,
                ],
            ],
        ]);
        Business::clearCache($this->business->id);
        SummaryUser::cacheDelete($this->owner->id);

        $this->actingAs($this->owner, 'business')
            ->put("http://{$this->appDomain}/settings/transactions", [
                'outlet_id' => $this->outlet->id,
                'cash_flow' => [
                    'cash_flow_prefix' => 'HACK',
                ],
            ])
            ->assertForbidden();
    }
}
