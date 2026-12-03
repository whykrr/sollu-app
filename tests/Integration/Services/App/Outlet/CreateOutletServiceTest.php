<?php

declare(strict_types=1);

namespace Tests\Integration\Services\App\Outlet;

use App\Enums\SubscriptionInvoice\Status as InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Invoice;
use App\Models\Outlet;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Outlet\CreateOutletService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreateOutletServiceTest extends TestCase
{
    use RefreshDatabase;

    protected CreateOutletService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->service = app(CreateOutletService::class);
    }

    protected function createMerchantUser(bool $isRoot = true): User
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
            'business_type_id' => $type->id,
        ]);

        return User::create([
            'business_id' => $business->id,
            'name' => 'Merchant User',
            'email' => 'user_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'is_root_user' => $isRoot,
        ]);
    }

    public function test_it_rejects_outlet_addition_without_active_subscription(): void
    {
        $user = $this->createMerchantUser();
        $this->actingAs($user);

        $this->expectException(ValidationException::class);

        $this->service->createPendingCheckoutInvoice([
            'name' => 'New Outlet No Sub',
            'address' => 'Test Address',
        ], $user, 'midtrans');
    }

    public function test_it_creates_prorated_invoice_without_creating_outlet_row(): void
    {
        $user = $this->createMerchantUser();
        $business = $user->business;

        $plan = SubscriptionPlan::where('code', 'basic')->first();
        $business->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'is_trial' => false,
            'started_at' => Carbon::now()->subDays(10),
            'expired_at' => Carbon::now()->addDays(20),
        ]);

        $this->actingAs($user);

        $result = $this->service->createPendingCheckoutInvoice([
            'name' => 'Cabang Tertunda',
            'address' => 'Jl. Raya No. 1',
            'phone' => '081234567890',
            'email' => 'cabang@test.test',
        ], $user, 'manual');

        $this->assertFalse($result['auto_completed']);
        $this->assertInstanceOf(Invoice::class, $result['invoice']);
        $this->assertEquals(InvoiceStatus::Open, $result['invoice']->status);

        // Outlet MUST NOT exist in outlets table yet!
        $this->assertDatabaseMissing('outlets', [
            'business_id' => $business->id,
            'name' => 'Cabang Tertunda',
        ]);

        // Manual pending payment created
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $result['invoice']->id,
            'payment_method' => 'manual',
            'status' => 'pending',
        ]);

        $item = $result['invoice']->items()->first();
        $this->assertEquals('outlet_addition', $item->item_type);
        $this->assertEquals('Cabang Tertunda', $item->metadata['outlet_payload']['name']);
    }

    public function test_it_auto_completes_and_provisions_outlet_when_prorated_amount_is_zero(): void
    {
        Notification::fake();

        $user = $this->createMerchantUser();
        $business = $user->business;

        $freePlan = SubscriptionPlan::create([
            'code' => 'custom_zero_plan',
            'name' => 'Custom Free Plan',
            'price_per_outlet' => 0,
            'yearly_discount_percent' => 0,
            'max_outlets' => 5,
            'is_active' => true,
            'is_public' => false,
            'business_id' => $business->id,
        ]);

        $sub = $business->subscriptions()->create([
            'plan_id' => $freePlan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'is_trial' => false,
            'started_at' => Carbon::now()->subDays(5),
            'expired_at' => Carbon::now()->addDays(25),
        ]);

        $this->actingAs($user);

        $result = $this->service->createPendingCheckoutInvoice([
            'name' => 'Cabang Gratis',
            'address' => 'Jl. Gratis No. 1',
        ], $user, 'manual');

        $this->assertTrue($result['auto_completed']);
        $this->assertEquals(InvoiceStatus::Paid, $result['invoice']->status);

        $outlet = Outlet::where('business_id', $business->id)
            ->where('name', 'Cabang Gratis')
            ->first();

        $this->assertNotNull($outlet);
        $this->assertTrue($outlet->is_active);
        $this->assertTrue($user->fresh()->outlets->contains($outlet->id));
        $this->assertDatabaseHas('subscription_outlets', [
            'subscription_id' => $sub->id,
            'outlet_id' => $outlet->id,
            'deactivated_at' => null,
        ]);
    }

    public function test_it_blocks_creating_outlet_when_plan_max_outlets_limit_is_reached(): void
    {
        $user = $this->createMerchantUser();
        $business = $user->business;

        $microPlan = SubscriptionPlan::where('code', 'micro')->first();
        $this->assertEquals(1, $microPlan->max_outlets);

        $business->subscriptions()->create([
            'plan_id' => $microPlan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'is_trial' => false,
            'started_at' => Carbon::now(),
            'expired_at' => Carbon::now()->addMonth(),
        ]);

        $business->outlets()->create([
            'name' => 'Main Existing Outlet',
            'is_active' => true,
            'is_main_outlet' => true,
        ]);

        $this->actingAs($user);

        $this->expectException(ValidationException::class);

        $this->service->createPendingCheckoutInvoice(['name' => 'Second Outlet Attempt'], $user, 'midtrans');
    }
}
