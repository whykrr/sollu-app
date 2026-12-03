<?php

declare(strict_types=1);

namespace Tests\Integration\Services\App;

use App\Enums\SubscriptionInvoice\Status;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Invoice;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\App\Subscription\BillingEngine;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class BillingEngineTest extends TestCase
{
    use RefreshDatabase;

    protected BillingEngine $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new BillingEngine;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function createBusiness(): Business
    {
        $this->seed(DatabaseSeeder::class);
        $businessType = BusinessType::firstOrCreate(
            ['code' => 'fnb'],
            ['name' => 'F&B', 'sort_order' => 1, 'is_visible' => true]
        );

        return Business::create([
            'business_type_id' => $businessType->id,
            'name' => 'Test Business',
            'owner_name' => 'John Doe',
            'email' => 'test_'.uniqid().'@business.com',
            'phone' => '08123456789',
        ]);
    }

    public function test_it_calculates_prorated_cost_and_generates_deferred_outlet_addition_invoice(): void
    {
        $business = $this->createBusiness();
        $plan = SubscriptionPlan::where('code', 'basic')->first() ?? SubscriptionPlan::first();

        $now = Carbon::now()->startOfDay();
        Carbon::setTestNow($now);
        $subscription = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'is_trial' => false,
            'started_at' => $now->copy()->subDays(10),
            'expired_at' => $now->copy()->addDays(20),
        ]);

        $price = (float) $plan->price_per_outlet;
        $expected = (int) round((20 / 30) * $price, 0);

        $details = $this->service->calculateOutletProrationDetails($subscription);
        $this->assertTrue($details['is_eligible']);
        $this->assertEquals(20, $details['remaining_days']);
        $this->assertEquals(30, $details['total_cycle_days']);
        $this->assertEquals($expected, $details['prorated_amount']);
        $this->assertEquals((float) $expected, $this->service->calculateProratedCost($subscription));

        $invoice = $this->service->generateOutletAdditionInvoice($business, $subscription, [
            'name' => 'Cabang Prorate Baru',
            'phone' => '081234567890',
            'email' => 'cabang@test.test',
            'address' => 'Jl. Sudirman No. 1',
            'timezone' => 'Asia/Jakarta',
            'currency_code' => 'IDR',
        ], 'user-uuid-1');

        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertEquals($business->id, $invoice->business_id);
        $this->assertEquals((float) $expected, $invoice->total_amount);
        $this->assertEquals(Status::Open, $invoice->status);
        $this->assertDatabaseCount('outlets', 0);

        $item = $invoice->items()->first();
        $this->assertEquals('outlet_addition', $item->item_type);
        $this->assertEquals('Cabang Prorate Baru', $item->metadata['outlet_payload']['name']);
        $this->assertEquals('user-uuid-1', $item->metadata['outlet_payload']['created_by']);
        $this->assertEquals(20, $item->metadata['remaining_days']);
        $this->assertEquals(30, $item->metadata['total_cycle_days']);
    }

    public function test_it_uses_ceil_minimum_one_day_when_less_than_24_hours_remain(): void
    {
        $business = $this->createBusiness();
        $plan = SubscriptionPlan::where('code', 'basic')->first() ?? SubscriptionPlan::first();

        $now = Carbon::create(2026, 6, 1, 18, 0, 0);
        Carbon::setTestNow($now);

        $subscription = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'is_trial' => false,
            'started_at' => $now->copy()->subDays(29),
            'expired_at' => $now->copy()->addHours(5),
        ]);

        $details = $this->service->calculateOutletProrationDetails($subscription);
        $expected = (int) round((1 / 30) * (float) $plan->price_per_outlet, 0);

        $this->assertTrue($details['is_eligible']);
        $this->assertEquals(1, $details['remaining_days']);
        $this->assertEquals($expected, $details['prorated_amount']);
        $this->assertGreaterThan(0, $details['prorated_amount']);
    }

    public function test_it_uses_cycle_duration_after_renewal_and_rejects_trial_or_grace_period(): void
    {
        $business = $this->createBusiness();
        $plan = SubscriptionPlan::where('code', 'basic')->first() ?? SubscriptionPlan::first();

        $now = Carbon::now()->startOfDay();
        Carbon::setTestNow($now);

        // Renewed monthly subscription (started 45 days ago, 15 days remaining)
        $renewedSub = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'is_trial' => false,
            'started_at' => $now->copy()->subDays(45),
            'expired_at' => $now->copy()->addDays(15),
        ]);

        $details = $this->service->calculateOutletProrationDetails($renewedSub);
        $this->assertEquals(30, $details['total_cycle_days']);
        $this->assertEquals(15, $details['remaining_days']);
        $this->assertEquals((int) round(0.5 * (float) $plan->price_per_outlet, 0), $details['prorated_amount']);

        // Trial subscription is ineligible
        $trialSub = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'is_trial' => true,
            'started_at' => $now,
            'expired_at' => $now->copy()->addDays(14),
        ]);

        $trialDetails = $this->service->calculateOutletProrationDetails($trialSub);
        $this->assertFalse($trialDetails['is_eligible']);
        $this->assertEquals('trial_not_allowed', $trialDetails['ineligible_reason']);

        // Grace period subscription is ineligible
        $graceSub = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'is_trial' => false,
            'started_at' => $now->copy()->subDays(31),
            'expired_at' => $now->copy()->subDay(),
        ]);

        $graceDetails = $this->service->calculateOutletProrationDetails($graceSub);
        $this->assertFalse($graceDetails['is_eligible']);
        $this->assertEquals('subscription_expired_or_grace', $graceDetails['ineligible_reason']);

        $this->expectException(InvalidArgumentException::class);
        $this->service->generateOutletAdditionInvoice($business, $graceSub, ['name' => 'Grace Outlet']);
    }

    public function test_it_generates_recurring_invoice(): void
    {
        $business = $this->createBusiness();
        $plan = SubscriptionPlan::first() ?? SubscriptionPlan::factory()->create();

        $now = Carbon::now()->startOfDay();
        Carbon::setTestNow($now);
        $subscription = Subscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'yearly',
            'started_at' => $now->copy()->subDays(10),
            'expired_at' => $now->copy()->addDays(355),
        ]);

        $outlet1 = Outlet::create(['business_id' => $business->id, 'name' => 'Outlet 1']);
        $outlet2 = Outlet::create(['business_id' => $business->id, 'name' => 'Outlet 2']);

        $subscription->subscriptionOutlets()->create(['outlet_id' => $outlet1->id]);
        $subscription->subscriptionOutlets()->create(['outlet_id' => $outlet2->id]);

        $invoice = $this->service->generateRecurringInvoice($business, $subscription);

        $this->assertInstanceOf(Invoice::class, $invoice);
        $price = (float) $plan->price_per_outlet;
        $yearlyPrice = $price * 12;
        $discount = $yearlyPrice * ((float) $plan->yearly_discount_percent / 100);
        $netPrice = round($yearlyPrice - $discount, 2);
        $expected = 2 * $netPrice;
        $this->assertEquals($expected, $invoice->total_amount);
        $this->assertCount(1, $invoice->items);
        $this->assertEquals(2, $invoice->items[0]->quantity);
    }
}
