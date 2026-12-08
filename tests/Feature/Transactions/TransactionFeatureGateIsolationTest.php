<?php

declare(strict_types=1);

namespace Tests\Feature\Transactions;

use App\Enums\FeatureEnum;
use App\Enums\PlanEnum;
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
use Tests\TestCase;

class TransactionFeatureGateIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected string $appDomain;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );
        $type->update([
            'features' => array_values(array_unique(array_merge($type->features ?? [], [
                FeatureEnum::POS->value,
                FeatureEnum::SHIFT_CASHIER->value,
                FeatureEnum::SALES_INVOICE->value,
                FeatureEnum::CASH_FLOW->value,
                FeatureEnum::FEATURE_PERSONALIZATION->value,
            ]))),
        ]);
        BusinessType::clearCache();

        $this->business = Business::create([
            'name' => 'Isolation Test Store',
            'owner_name' => 'Owner',
            'email' => 'isolation_'.uniqid().'@test.com',
            'phone' => '081200009999',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SHIFT_CASHIER->value,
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
            'name' => 'Main Outlet',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner',
            'email' => 'owner_iso_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);
    }

    public function test_disabling_sales_invoice_blocks_invoices_without_affecting_other_modules(): void
    {
        $this->business->update([
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SHIFT_CASHIER->value,
                    FeatureEnum::CASH_FLOW->value,
                ],
            ],
        ]);
        Business::clearCache($this->business->id);
        SummaryUser::cacheDelete($this->owner->id);

        // Sales Invoice blocked with feature lock JSON 403
        $this->actingAs($this->owner, 'business')
            ->getJson("http://{$this->appDomain}/transactions/invoices")
            ->assertStatus(403)
            ->assertJsonPath('is_feature_locked', true)
            ->assertJsonPath('feature', FeatureEnum::SALES_INVOICE->value);

        // Other modules stay 200 OK
        $this->actingAs($this->owner, 'business')
            ->get("http://{$this->appDomain}/transactions/direct-sales")
            ->assertOk();

        $this->actingAs($this->owner, 'business')
            ->get("http://{$this->appDomain}/transactions/shifts")
            ->assertOk();

        $this->actingAs($this->owner, 'business')
            ->get("http://{$this->appDomain}/transactions/cash-flows")
            ->assertOk();
    }

    public function test_disabling_cash_flow_blocks_cash_flows_without_affecting_other_modules(): void
    {
        $this->business->update([
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SHIFT_CASHIER->value,
                    FeatureEnum::SALES_INVOICE->value,
                ],
            ],
        ]);
        Business::clearCache($this->business->id);
        SummaryUser::cacheDelete($this->owner->id);

        // Cash Flow blocked with feature lock JSON 403
        $this->actingAs($this->owner, 'business')
            ->getJson("http://{$this->appDomain}/transactions/cash-flows")
            ->assertStatus(403)
            ->assertJsonPath('is_feature_locked', true)
            ->assertJsonPath('feature', FeatureEnum::CASH_FLOW->value);

        // Other modules stay 200 OK
        $this->actingAs($this->owner, 'business')
            ->get("http://{$this->appDomain}/transactions/direct-sales")
            ->assertOk();

        $this->actingAs($this->owner, 'business')
            ->get("http://{$this->appDomain}/transactions/shifts")
            ->assertOk();

        $this->actingAs($this->owner, 'business')
            ->get("http://{$this->appDomain}/transactions/invoices")
            ->assertOk();
    }
}
