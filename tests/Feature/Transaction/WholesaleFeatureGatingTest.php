<?php

declare(strict_types=1);

namespace Tests\Feature\Transaction;

use App\Enums\FeatureEnum;
use App\Enums\PaymentTermEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SubscriptionStatus;
use App\Helpers\SummaryUser;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Feature;
use App\Models\Master\Customer;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WholesaleFeatureGatingTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outlet;

    protected Product $product;

    protected ProductItem $productItem;

    protected Customer $customer;

    protected SubscriptionPlan $plan;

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
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => [FeatureEnum::POS->value, FeatureEnum::INVOICE_DEBT->value],
            ]
        );
        $type->update([
            'features' => array_values(array_unique(array_merge($type->features ?? [], [FeatureEnum::POS->value, FeatureEnum::INVOICE_DEBT->value]))),
        ]);
        BusinessType::clearCache();

        $this->business = Business::create([
            'name' => 'Wholesale Gating Merchant',
            'owner_name' => 'Owner Gating',
            'email' => 'gating_'.uniqid().'@test.com',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [],
        ]);

        // Start with basic plan WITHOUT invoice_debt
        $this->plan = SubscriptionPlan::firstOrCreate(
            ['code' => PlanEnum::BASIC->value],
            [
                'name' => 'Paket Basic',
                'price_per_outlet' => 129000,
                'yearly_discount_percent' => 20,
                'is_active' => true,
                'is_public' => true,
            ]
        );

        // Ensure invoice_debt is detached from this plan initially
        $invoiceDebtFeature = Feature::firstOrCreate(
            ['code' => FeatureEnum::INVOICE_DEBT->value],
            [
                'name' => 'Faktur & Piutang Wholesale',
                'module' => 'sales',
                'group' => 'pos_and_transactions',
                'group_label' => 'Penjualan & Kasir',
                'sort_order' => 45,
                'is_active' => true,
            ]
        );
        $this->plan->systemFeatures()->detach($invoiceDebtFeature->id);

        Subscription::create([
            'business_id' => $this->business->id,
            'plan_id' => $this->plan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDay(),
            'expired_at' => now()->addMonth(),
        ]);

        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Gating Outlet',
        ]);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff Gating',
            'email' => 'staff_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->user->outlets()->attach($this->outlet->id);

        setPermissionsTeamId($this->business->id);

        $permissions = [
            PermissionEnum::TRANSACTION_VIEW->value,
            PermissionEnum::TRANSACTION_CREATE->value,
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
        }
        $this->user->givePermissionTo($permissions);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Customer Wholesale',
            'phone' => '081298765432',
        ]);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Produk Wholesale Gating',
            'code' => 'PWG-01',
            'product_type' => ProductTypeEnum::BASIC,
            'has_variant' => false,
            'is_show' => true,
            'sellable' => true,
        ]);

        $this->productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'name' => 'Produk Wholesale Gating',
            'sku' => 'PWG-01',
            'item_type' => 'variant_sku',
            'is_show' => true,
            'sellable' => true,
            'is_active' => true,
        ]);
    }

    public function test_access_to_wholesale_index_is_forbidden_when_plan_lacks_invoice_debt(): void
    {
        $response = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/sales");

        $response->assertStatus(403);
        $response->assertJsonPath('is_feature_locked', true);
    }

    public function test_post_wholesale_transaction_is_blocked_without_invoice_debt_feature(): void
    {
        $payload = [
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::Wholesale->value,
            'transaction_date' => now()->toDateString(),
            'payment_term' => PaymentTermEnum::Credit->value,
            'due_date' => now()->addDays(14)->toDateString(),
            'customer_id' => $this->customer->id,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_item_id' => $this->productItem->id,
                    'qty' => 5,
                    'price' => 50000,
                ],
            ],
        ];

        $response = $this->actingAs($this->user, 'business')
            ->postJson("http://{$this->appDomain}/transactions/sales", $payload);

        $response->assertStatus(403);
        $response->assertJsonPath('is_feature_locked', true);
    }

    public function test_access_and_creation_succeeds_when_business_has_invoice_debt_feature(): void
    {
        $invoiceDebtFeature = Feature::where('code', FeatureEnum::INVOICE_DEBT->value)->first();
        $this->plan->systemFeatures()->syncWithoutDetaching([$invoiceDebtFeature->id]);
        $this->business->clearMemoizedFeatures();
        Cache::flush();
        SummaryUser::cacheDelete($this->user->id);

        // 1. GET access should succeed
        $indexResponse = $this->actingAs($this->user, 'business')
            ->getJson("http://{$this->appDomain}/transactions/sales");

        $indexResponse->assertOk();

        // 2. POST creation should succeed
        $payload = [
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::Wholesale->value,
            'transaction_date' => now()->toDateString(),
            'payment_term' => PaymentTermEnum::Credit->value,
            'due_date' => now()->addDays(14)->toDateString(),
            'customer_id' => $this->customer->id,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_item_id' => $this->productItem->id,
                    'qty' => 5,
                    'price' => 50000,
                ],
            ],
        ];

        $storeResponse = $this->actingAs($this->user, 'business')
            ->postJson("http://{$this->appDomain}/transactions/sales", $payload);

        $storeResponse->assertStatus(201);
        $this->assertDatabaseHas('transactions', [
            'outlet_id' => $this->outlet->id,
            'customer_id' => $this->customer->id,
        ]);
    }
}
