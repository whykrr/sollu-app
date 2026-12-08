<?php

declare(strict_types=1);

namespace Tests\Feature\Transactions;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ShiftCashLogType;
use App\Enums\ShiftStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\Transactions\ExportCashTransactionsJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\OutletSetting;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Transactions\CashCategory;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use App\Services\App\CashFlow\CashFlowSettingResolver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CashFlowTest extends TestCase
{
    use RefreshDatabase;

    protected string $appDomain;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected User $staff;

    protected PaymentMethod $cashMethod;

    protected PaymentMethod $bankMethod;

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.testing.page_paths' => [
            resource_path('js/Pages'),
            resource_path('js/Pages/App'),
        ]]);

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');
        CashFlowSettingResolver::clearCache();

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true]
        );
        $type->update([
            'features' => array_values(array_unique(array_merge($type->features ?? [], [
                FeatureEnum::POS->value,
                FeatureEnum::SHIFT_CASHIER->value,
                FeatureEnum::CASH_FLOW->value,
            ]))),
        ]);
        BusinessType::clearCache();

        $this->business = Business::create([
            'name' => 'Kafe Kopi Sejahtera',
            'owner_name' => 'Owner Kafe',
            'email' => 'kafe_'.uniqid().'@test.com',
            'phone' => '081234567899',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::SHIFT_CASHIER->value,
                    FeatureEnum::CASH_FLOW->value,
                ],
            ],
        ]);

        $plan = SubscriptionPlan::where('code', PlanEnum::BASIC->value)->first()
            ?? SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($plan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Kemang',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner Kafe',
            'email' => 'owner_kafe_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $this->staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Admin Keuangan',
            'email' => 'finance_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'is_root_user' => false,
            'email_verified_at' => now(),
        ]);
        $this->staff->outlets()->attach($this->outlet->id);

        setPermissionsTeamId($this->business->id);
        $this->staff->givePermissionTo([
            PermissionEnum::CASH_FLOW_VIEW->value,
            PermissionEnum::CASH_FLOW_CREATE->value,
            PermissionEnum::CASH_FLOW_UPDATE->value,
            PermissionEnum::CASH_FLOW_DELETE->value,
            PermissionEnum::CASH_FLOW_VOID->value,
            PermissionEnum::CASH_FLOW_CATEGORY_MANAGE->value,
        ]);

        $this->cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'type' => 'cash',
            'is_system' => true,
            'is_active' => true,
        ]);

        $this->bankMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Bank Mandiri',
            'type' => 'bank_transfer',
            'is_active' => true,
        ]);
    }

    public function test_index_seeds_default_categories_and_executes_bounded_queries(): void
    {
        DB::enableQueryLog();
        $response = $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/cash-flows");
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Transactions/CashFlows/Index')
            ->has('summary', fn ($s) => $s->hasAll(['total_cash_in', 'total_cash_out', 'net_cash_flow', 'pending_count']))
            ->has('categories', 13)
        );
        $this->assertLessThan(25, $queryCount);
    }

    public function test_hybrid_shift_integration_links_active_shift_and_prevents_double_count(): void
    {
        $openShift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'user_id' => $this->owner->id,
            'shift_number' => 'SH-HYBRID-001',
            'opening_cash' => 300000,
            'status' => ShiftStatus::Open->value,
        ]);

        // 1. Direct POS cash log (should appear in CashFlow ledger when sync_shift_cash_logs = true)
        ShiftCashLog::create([
            'shift_id' => $openShift->id,
            'type' => ShiftCashLogType::CashOut->value,
            'amount' => 25000,
            'description' => 'Beli es batu kasir',
        ]);

        // Ensure categories exist
        $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/cash-flows")
            ->assertOk();

        $expenseCategory = CashCategory::where('business_id', $this->business->id)
            ->where('type', CashFlowTypeEnum::CashOut->value)
            ->firstOrFail();

        // 2. Backoffice Cash Out linked to active shift (must create 1 CashTransaction + 1 linked ShiftCashLog)
        $res = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/cash-flows", [
                'outlet_id' => $this->outlet->id,
                'cash_category_id' => $expenseCategory->id,
                'payment_method_id' => $this->cashMethod->id,
                'shift_id' => $openShift->id,
                'link_to_active_shift' => true,
                'amount' => 75000,
                'counterparty_name' => 'Kurir Air Galon',
                'description' => 'Bayar air galon dari laci kasir',
                'action' => 'post',
            ]);

        $res->assertCreated();
        $cashTxId = $res->json('data.id');
        $this->assertSame($openShift->id, $res->json('data.shift_id'));
        $this->assertNotNull($res->json('data.shift_cash_log_id'));
        $this->assertEquals(2, ShiftCashLog::where('shift_id', $openShift->id)->count());

        // 3. Query Cash Flow JSON -> must have 2 entries (1 manual linked + 1 direct POS log, NO double-count!)
        $ledgerRes = $this->actingAs($this->staff, 'business')
            ->getJson("http://{$this->appDomain}/transactions/cash-flows");

        $ledgerRes->assertOk();
        $this->assertEquals(2, $ledgerRes->json('entries.total'));
        $this->assertEquals(100000.0, (float) $ledgerRes->json('summary.total_cash_out'));

        // 4. Download Voucher PDF
        $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/cash-flows/{$cashTxId}/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // 5. Close shift -> Voiding the linked CashTransaction must be blocked to preserve closed shift reconciliation
        $openShift->update(['status' => ShiftStatus::Closed->value, 'closed_at' => now()]);
        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/cash-flows/{$cashTxId}/void", [
                'reason' => 'Salah input',
            ])
            ->assertStatus(422);
    }

    public function test_attachment_and_approval_thresholds_with_sod(): void
    {
        Storage::fake('public');

        $this->actingAs($this->staff, 'business')
            ->get("http://{$this->appDomain}/transactions/cash-flows")
            ->assertOk();

        $expenseCategory = CashCategory::where('business_id', $this->business->id)
            ->where('type', CashFlowTypeEnum::CashOut->value)
            ->firstOrFail();

        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'cash_flow', 'key' => 'require_attachment'],
            ['value' => true]
        );
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'cash_flow', 'key' => 'attachment_threshold_amount'],
            ['value' => 100000]
        );
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'cash_flow', 'key' => 'require_approval'],
            ['value' => true]
        );
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'cash_flow', 'key' => 'approval_threshold_amount'],
            ['value' => 200000]
        );
        CashFlowSettingResolver::clearCache($this->outlet->id);

        // Missing attachment when amount >= 100,000 -> 422
        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/cash-flows", [
                'outlet_id' => $this->outlet->id,
                'cash_category_id' => $expenseCategory->id,
                'payment_method_id' => $this->bankMethod->id,
                'amount' => 250000,
                'action' => 'post',
            ])
            ->assertStatus(422);

        // With valid attachment & amount >= 200,000 -> routed to pending_approval
        $res = $this->actingAs($this->staff, 'business')
            ->post("http://{$this->appDomain}/transactions/cash-flows", [
                'outlet_id' => $this->outlet->id,
                'cash_category_id' => $expenseCategory->id,
                'payment_method_id' => $this->bankMethod->id,
                'amount' => 250000,
                'attachment' => UploadedFile::fake()->image('nota.jpg'),
                'action' => 'post',
            ]);

        $res->assertRedirect();
        $cashTx = CashTransaction::latest('created_at')->firstOrFail();
        $this->assertSame(CashFlowStatusEnum::PendingApproval, $cashTx->status);
        $this->assertTrue($cashTx->requires_approval);

        // Maker-Checker: staff cannot approve own submission even with permission
        $this->staff->givePermissionTo(PermissionEnum::CASH_FLOW_APPROVE->value);
        $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/cash-flows/{$cashTx->id}/approve")
            ->assertForbidden();

        // Owner approves -> Posted
        $approveRes = $this->actingAs($this->owner, 'business')
            ->postJson("http://{$this->appDomain}/transactions/cash-flows/{$cashTx->id}/approve");
        $approveRes->assertOk();
        $this->assertSame(CashFlowStatusEnum::Posted->value, $approveRes->json('data.status'));
    }

    public function test_custom_categories_and_export_and_tenant_isolation(): void
    {
        Queue::fake();

        $catRes = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/cash-flows/categories", [
                'type' => 'cash_out',
                'name' => 'Biaya Kemasan Premium',
                'code' => 'PACK',
            ]);

        $catRes->assertCreated();
        $catId = $catRes->json('data.id');

        $this->actingAs($this->staff, 'business')
            ->getJson("http://{$this->appDomain}/transactions/cash-flows/export")
            ->assertOk();

        Queue::assertPushed(ExportCashTransactionsJob::class);

        // Delete custom category works
        $this->actingAs($this->staff, 'business')
            ->deleteJson("http://{$this->appDomain}/transactions/cash-flows/categories/{$catId}")
            ->assertOk();

        // Tenant isolation
        $otherBiz = Business::create([
            'name' => 'Other Cafe',
            'owner_name' => 'Other',
            'email' => 'other_cafe_'.uniqid().'@test.com',
            'phone' => '081111111222',
            'status' => 'active',
            'business_type_id' => $this->business->business_type_id,
        ]);
        $otherOutlet = Outlet::create(['business_id' => $otherBiz->id, 'name' => 'Other', 'is_active' => true]);
        $otherCat = CashCategory::create([
            'business_id' => $otherBiz->id,
            'type' => CashFlowTypeEnum::CashIn->value,
            'name' => 'Modal Lain',
        ]);
        $otherCashTx = CashTransaction::create([
            'business_id' => $otherBiz->id,
            'outlet_id' => $otherOutlet->id,
            'cash_category_id' => $otherCat->id,
            'reference_number' => 'KAS/OTHER/0001',
            'type' => CashFlowTypeEnum::CashIn->value,
            'source' => CashFlowSourceEnum::Manual->value,
            'transaction_date' => now(),
            'amount' => 100000,
            'status' => CashFlowStatusEnum::Posted->value,
        ]);

        $this->actingAs($this->staff, 'business')
            ->getJson("http://{$this->appDomain}/transactions/cash-flows/{$otherCashTx->id}")
            ->assertForbidden();
    }
}
