<?php

declare(strict_types=1);

namespace Tests\Feature\App\Sales;

use App\Constants\FlashDataVariable;
use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\ShiftCashLogType;
use App\Enums\ShiftStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Audit\ActivityLog;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionPayment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ForceCloseShiftTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected OutletDevice $device;

    protected User $supervisor;

    protected User $cashier;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => [FeatureEnum::SHIFT_CASHIER->value]]
        );

        $this->business = Business::create([
            'name' => 'Force Close Cafe',
            'owner_name' => 'Owner Cafe',
            'email' => 'owner_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => array_column(FeatureEnum::cases(), 'value'),
            ],
        ]);

        $plan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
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
            'name' => 'Outlet Utama',
            'is_active' => true,
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Tablet Kasir 01',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'is_active' => true,
        ]);

        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor Shift',
            'email' => 'spv_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir Pagi',
            'email' => 'cashier_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->supervisor->outlets()->sync([$this->outlet->id]);
        $this->cashier->outlets()->sync([$this->outlet->id]);

        setPermissionsTeamId($this->business->id);
        Permission::firstOrCreate(['name' => PermissionEnum::TRANSACTION_VIEW->value, 'guard_name' => 'business']);
        Permission::firstOrCreate(['name' => PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value, 'guard_name' => 'business']);

        $this->supervisor->givePermissionTo([
            PermissionEnum::TRANSACTION_VIEW->value,
            PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
        ]);
        $this->cashier->givePermissionTo(PermissionEnum::TRANSACTION_VIEW->value);
    }

    public function test_supervisor_can_force_close_open_shift_and_calculate_expected_cash(): void
    {
        $cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'type' => 'cash',
            'is_active' => true,
        ]);
        $qrisMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'QRIS',
            'type' => 'qris',
            'is_active' => true,
        ]);

        $shift = Shift::create([
            'id' => (string) Str::uuid(),
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-FC-001',
            'opening_cash' => 100000,
            'status' => ShiftStatus::Open,
        ]);

        // Cash tx: 75.000 (tendered 100.000, change 25.000) + Non-cash tx: 40.000
        $txCash = Transaction::create([
            'id' => (string) Str::uuid(),
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'cashier_id' => $this->cashier->id,
            'channel' => SalesChannelEnum::POS->value,
            'transaction_number' => 'POS-FC-1',
            'transaction_date' => now(),
            'subtotal' => 75000,
            'total' => 75000,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'status' => TransactionStatus::Completed->value,
        ]);
        TransactionPayment::create([
            'transaction_id' => $txCash->id,
            'payment_method_id' => $cashMethod->id,
            'amount' => 100000,
            'change_amount' => 25000,
            'payment_date' => now(),
        ]);

        $txQris = Transaction::create([
            'id' => (string) Str::uuid(),
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'cashier_id' => $this->cashier->id,
            'channel' => SalesChannelEnum::POS->value,
            'transaction_number' => 'POS-FC-2',
            'transaction_date' => now(),
            'subtotal' => 40000,
            'total' => 40000,
            'payment_status' => TransactionPaymentStatus::Paid->value,
            'status' => TransactionStatus::Completed->value,
        ]);
        TransactionPayment::create([
            'transaction_id' => $txQris->id,
            'payment_method_id' => $qrisMethod->id,
            'amount' => 40000,
            'change_amount' => 0,
            'payment_date' => now(),
        ]);

        ShiftCashLog::create([
            'shift_id' => $shift->id,
            'type' => ShiftCashLogType::CashIn,
            'amount' => 20000,
            'description' => 'Tambah kembalian',
        ]);
        ShiftCashLog::create([
            'shift_id' => $shift->id,
            'type' => ShiftCashLogType::CashOut,
            'amount' => 5000,
            'description' => 'Beli es batu',
        ]);

        // Expected cash: 100.000 + 75.000 + 20.000 - 5.000 = 190.000
        // Total sales: 75.000 + 40.000 = 115.000
        $showJson = $this->actingAs($this->supervisor, 'business')
            ->getJson("http://{$this->appDomain}/transactions/shifts/{$shift->id}");

        $showJson->assertOk()
            ->assertJsonPath('data.outlet_device.id', $this->device->id)
            ->assertJsonPath('data.live_summary.expected_cash', 190000)
            ->assertJsonPath('data.live_summary.total_sales', 115000);

        $response = $this->actingAs($this->supervisor, 'business')
            ->post("http://{$this->appDomain}/transactions/shifts/{$shift->id}/force-close", [
                'closing_cash' => 185000,
                'retained_cash' => 50000,
                'deposited_cash' => 135000,
                'closing_note' => 'Perangkat tablet kasir rusak',
            ]);

        $response->assertRedirect()
            ->assertSessionHas(FlashDataVariable::SUCCESS->value);

        $shift->refresh();
        $this->assertSame(ShiftStatus::Closed, $shift->status);
        $this->assertSame($this->supervisor->id, $shift->closed_by);
        $this->assertEquals(185000.0, (float) $shift->closing_cash);
        $this->assertEquals(50000.0, (float) $shift->retained_cash);
        $this->assertEquals(135000.0, (float) $shift->deposited_cash);
        $this->assertEquals(190000.0, (float) $shift->expected_cash);
        $this->assertEquals(115000.0, (float) $shift->total_sales);
        $this->assertSame('[TUTUP PAKSA BACKOFFICE] Perangkat tablet kasir rusak', $shift->closing_note);

        $this->assertDatabaseHas(ActivityLog::class, [
            'action' => 'shift.force_closed',
            'subject_id' => $shift->id,
            'causer_id' => $this->supervisor->id,
        ]);
    }

    public function test_cashier_without_supervision_permission_cannot_force_close_shift(): void
    {
        $shift = Shift::create([
            'id' => (string) Str::uuid(),
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-FC-UNAUTH',
            'opening_cash' => 100000,
            'status' => ShiftStatus::Open,
        ]);

        $this->actingAs($this->cashier, 'business')
            ->post("http://{$this->appDomain}/transactions/shifts/{$shift->id}/force-close", [
                'closing_cash' => 100000,
                'closing_note' => 'Mencoba tutup paksa tanpa izin',
            ])
            ->assertForbidden();
    }

    public function test_force_close_enforces_tenant_isolation_across_businesses(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Tenant Sebelah',
            'owner_name' => 'Owner Lain',
            'email' => 'other_'.uniqid().'@test.test',
            'phone' => '089876543210',
            'status' => 'active',
            'business_type_id' => $this->business->business_type_id,
        ]);
        $otherOutlet = Outlet::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Outlet Sebelah',
            'is_active' => true,
        ]);
        $otherUser = User::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Kasir Sebelah',
            'email' => 'kasir_other_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $otherShift = Shift::create([
            'id' => (string) Str::uuid(),
            'outlet_id' => $otherOutlet->id,
            'user_id' => $otherUser->id,
            'shift_number' => 'SH-OTHER-01',
            'opening_cash' => 50000,
            'status' => ShiftStatus::Open,
        ]);

        $this->actingAs($this->supervisor, 'business')
            ->post("http://{$this->appDomain}/transactions/shifts/{$otherShift->id}/force-close", [
                'closing_cash' => 50000,
                'closing_note' => 'Cross tenant attempt',
            ])
            ->assertForbidden();
    }
}
