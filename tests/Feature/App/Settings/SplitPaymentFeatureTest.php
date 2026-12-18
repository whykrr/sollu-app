<?php

declare(strict_types=1);

namespace Tests\Feature\App\Settings;

use App\Enums\FeatureEnum;
use App\Enums\PlanEnum;
use App\Enums\ShiftStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\OutletSetting;
use App\Models\Sales\Shift;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionPayment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Reports\SalesReportService;
use App\Services\App\Sales\ForceCloseShiftService;
use App\Services\Pos\PosSettingsPayloadBuilder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SplitPaymentFeatureTest extends TestCase
{
    use RefreshDatabase;

    private Business $proBusiness;

    private Outlet $proOutlet;

    private User $proOwner;

    private Business $basicBusiness;

    private Outlet $basicOutlet;

    private User $basicOwner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            [
                'name' => 'Retail',
                'sort_order' => 1,
                'is_visible' => true,
                'features' => array_column(FeatureEnum::cases(), 'value'),
            ]
        );

        // Pro Merchant (has FeatureEnum::SPLIT_PAYMENT)
        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->firstOrFail();
        $this->proBusiness = Business::create([
            'name' => 'Pro Split Merchant',
            'owner_name' => 'Pro Owner',
            'email' => 'pro_split_'.uniqid().'@test.test',
            'phone' => '081234567891',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => ['active_features' => array_column(FeatureEnum::cases(), 'value')],
        ]);
        Subscription::create([
            'business_id' => $this->proBusiness->id,
            'plan_id' => $proPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now()->subDay(),
            'expired_at' => now()->addMonth(),
        ]);
        $this->proOutlet = Outlet::create([
            'business_id' => $this->proBusiness->id,
            'name' => 'Outlet Pro',
            'slug' => 'outlet-pro-'.uniqid(),
            'is_active' => true,
        ]);
        $this->proOwner = User::factory()->create([
            'business_id' => $this->proBusiness->id,
            'is_root_user' => true,
        ]);

        // Basic Merchant (does NOT have FeatureEnum::SPLIT_PAYMENT)
        $basicPlan = SubscriptionPlan::where('code', PlanEnum::BASIC->value)->firstOrFail();
        $this->basicBusiness = Business::create([
            'name' => 'Basic Merchant',
            'owner_name' => 'Basic Owner',
            'email' => 'basic_split_'.uniqid().'@test.test',
            'phone' => '081234567892',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
        ]);
        Subscription::create([
            'business_id' => $this->basicBusiness->id,
            'plan_id' => $basicPlan->id,
            'status' => SubscriptionStatus::Active->value,
            'starts_at' => now()->subDay(),
            'expired_at' => now()->addMonth(),
        ]);
        $this->basicOutlet = Outlet::create([
            'business_id' => $this->basicBusiness->id,
            'name' => 'Outlet Basic',
            'slug' => 'outlet-basic-'.uniqid(),
            'is_active' => true,
        ]);
        $this->basicOwner = User::factory()->create([
            'business_id' => $this->basicBusiness->id,
            'is_root_user' => true,
        ]);
    }

    public function test_pro_merchant_can_configure_split_payment_per_outlet_and_payload_reflects_it(): void
    {
        $response = $this->actingAs($this->proOwner)
            ->put(route('settings.transactions.update'), [
                'outlet_id' => $this->proOutlet->id,
                'enable_split_payment' => true,
                'enable_split_bill' => false,
                'max_split_payments' => 4,
            ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $settings = OutletSetting::where('outlet_id', $this->proOutlet->id)->get();
        $builder = app(PosSettingsPayloadBuilder::class);
        $payload = $builder->buildStructuredSettings($this->proOutlet->fresh('business'), $settings);

        $this->assertTrue($payload['split_payment']['enabled']);
        $this->assertFalse($payload['split_payment']['allow_split_bill']);
        $this->assertSame(4, $payload['split_payment']['max_payments']);
    }

    public function test_basic_merchant_is_blocked_from_enabling_split_payment_and_payload_is_disabled(): void
    {
        $response = $this->actingAs($this->basicOwner)
            ->put(route('settings.transactions.update'), [
                'outlet_id' => $this->basicOutlet->id,
                'enable_split_payment' => true,
                'enable_split_bill' => true,
                'max_split_payments' => 3,
            ]);

        $response->assertForbidden();

        $builder = app(PosSettingsPayloadBuilder::class);
        $payload = $builder->buildStructuredSettings($this->basicOutlet->fresh('business'), collect());

        $this->assertFalse($payload['split_payment']['enabled']);
        $this->assertFalse($payload['split_payment']['allow_split_bill']);
    }

    public function test_shift_closing_breakdown_and_sales_report_accurately_calculate_split_payment_net_amounts(): void
    {
        $cashMethod = PaymentMethod::create([
            'business_id' => $this->proBusiness->id,
            'name' => 'Tunai',
            'type' => 'cash',
            'is_active' => true,
            'is_system' => true,
        ]);
        $qrisMethod = PaymentMethod::create([
            'business_id' => $this->proBusiness->id,
            'name' => 'QRIS',
            'type' => 'qris',
            'is_active' => true,
        ]);

        $shift = Shift::create([
            'outlet_id' => $this->proOutlet->id,
            'user_id' => $this->proOwner->id,
            'shift_number' => 'SHF-SPLIT-01',
            'opening_cash' => 100000,
            'status' => ShiftStatus::Open->value,
        ]);

        // Completed Split Transaction: Total 100.000 = Tunai 60.000 (kembalian 10.000 -> net 50.000) + QRIS 50.000
        $txCompleted = Transaction::create([
            'id' => (string) Str::uuid(),
            'outlet_id' => $this->proOutlet->id,
            'shift_id' => $shift->id,
            'channel' => 'pos',
            'type' => 'walk_in',
            'transaction_number' => 'TRX-SPLIT-01',
            'transaction_date' => now(),
            'subtotal' => 100000,
            'total' => 100000,
            'total_paid' => 100000,
            'balance_due' => 0,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'status' => TransactionStatus::Completed->value,
            'created_by' => $this->proOwner->id,
        ]);
        TransactionPayment::create([
            'transaction_id' => $txCompleted->id,
            'transaction_date' => $txCompleted->transaction_date,
            'payment_method_id' => $cashMethod->id,
            'amount' => 60000,
            'change_amount' => 10000,
            'payment_date' => now(),
        ]);
        TransactionPayment::create([
            'transaction_id' => $txCompleted->id,
            'transaction_date' => $txCompleted->transaction_date,
            'payment_method_id' => $qrisMethod->id,
            'amount' => 50000,
            'change_amount' => 0,
            'payment_reference' => 'QR-991',
            'payment_date' => now(),
        ]);

        // Void Transaction: MUST NOT be counted
        $txVoid = Transaction::create([
            'id' => (string) Str::uuid(),
            'outlet_id' => $this->proOutlet->id,
            'shift_id' => $shift->id,
            'channel' => 'pos',
            'type' => 'walk_in',
            'transaction_number' => 'TRX-VOID-01',
            'transaction_date' => now(),
            'subtotal' => 80000,
            'total' => 80000,
            'total_paid' => 80000,
            'balance_due' => 0,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'status' => TransactionStatus::Void->value,
            'created_by' => $this->proOwner->id,
        ]);
        TransactionPayment::create([
            'transaction_id' => $txVoid->id,
            'transaction_date' => $txVoid->transaction_date,
            'payment_method_id' => $cashMethod->id,
            'amount' => 80000,
            'change_amount' => 0,
            'payment_date' => now(),
        ]);

        // 1. ForceCloseShiftService breakdown & expected_cash
        $shiftService = app(ForceCloseShiftService::class);
        $liveSummary = $shiftService->calculateLiveSummary($shift);

        $this->assertEquals(100000.0, $liveSummary['total_sales']);
        $this->assertEquals(50000.0, $liveSummary['cash_sales']);
        $this->assertEquals(50000.0, $liveSummary['non_cash_sales']);
        $this->assertEquals(150000.0, $liveSummary['expected_cash']); // 100k modal + 50k net cash
        $this->assertCount(2, $liveSummary['payment_breakdown']);
        $this->assertSame('Tunai', $liveSummary['payment_breakdown'][0]['name']);
        $this->assertEquals(50000.0, $liveSummary['payment_breakdown'][0]['total_amount']);
        $this->assertSame('QRIS', $liveSummary['payment_breakdown'][1]['name']);
        $this->assertEquals(50000.0, $liveSummary['payment_breakdown'][1]['total_amount']);

        // 2. SalesReportService net revenue (must subtract change_amount!)
        $reportService = app(SalesReportService::class);
        $summary = $reportService->getPaymentMethodsSummary(
            $this->proBusiness->id,
            [$this->proOutlet->id],
            now()->subHour(),
            now()->addHour()
        );
        $byName = $summary->keyBy('payment_name');
        $this->assertEquals(50000.0, $byName['Tunai']->total_revenue);
        $this->assertEquals(50000.0, $byName['QRIS']->total_revenue);
    }
}
