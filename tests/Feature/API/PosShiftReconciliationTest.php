<?php

declare(strict_types=1);

namespace Tests\Feature\API;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\Sales\Shift;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Pos\PosDeviceAuthCacheService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosShiftReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected OutletDevice $device;

    protected User $cashier;

    protected array $deviceHeaders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Shift API Merchant',
            'owner_name' => 'Owner',
            'email' => 'shift_api_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => ['active_features' => array_column(FeatureEnum::cases(), 'value')],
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

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Shift API',
            'is_active' => true,
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'POS 01',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-shift-dev-01',
            'hardware_fingerprint' => 'pos-shift-sig-01',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'name' => 'Kasir Shift',
            'email' => 'kasir_shift_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->cashier->id);

        $this->deviceHeaders = [
            'X-DEVICE-UUID' => 'pos-shift-dev-01',
            'X-HARDWARE-SIGNATURE' => 'pos-shift-sig-01',
        ];

        Sanctum::actingAs($this->device, ['pos:access']);
    }

    public function test_open_and_close_shift_records_retained_and_deposited_cash_and_carry_over_discrepancy(): void
    {
        $shift1Id = (string) Str::uuid();
        $openRes1 = $this->withHeaders($this->deviceHeaders)
            ->postJson('http://api.sollu.test/v1/pos/shifts/open', [
                'shift_id' => $shift1Id,
                'user_id' => $this->cashier->id,
                'opening_cash' => 200000,
                'opened_at' => now()->subHours(8)->toIso8601String(),
            ]);

        $openRes1->assertStatus(200);
        $this->assertDatabaseHas('shifts', [
            'id' => $shift1Id,
            'opening_cash' => 200000,
            'status' => 'open',
        ]);

        // Close shift 1 with actual 1.000.000: retain 300.000, deposit 700.000
        $closeRes1 = $this->withHeaders($this->deviceHeaders)
            ->postJson('http://api.sollu.test/v1/pos/shifts/close', [
                'shift_id' => $shift1Id,
                'closing_cash' => 1000000,
                'retained_cash' => 300000,
                'deposited_cash' => 700000,
                'expected_cash' => 995000,
                'total_sales' => 795000,
                'closing_note' => 'Surplus Rp 5rb uang receh',
                'closed_at' => now()->subHours(1)->toIso8601String(),
            ]);

        $closeRes1->assertStatus(200);
        $this->assertDatabaseHas('shifts', [
            'id' => $shift1Id,
            'closing_cash' => 1000000,
            'retained_cash' => 300000,
            'deposited_cash' => 700000,
            'expected_cash' => 995000,
            'total_sales' => 795000,
            'closing_note' => 'Surplus Rp 5rb uang receh',
            'status' => 'closed',
        ]);

        // Open shift 2 carrying over from shift 1 (expected 300k, actual 280k -> -20k discrepancy)
        $shift2Id = (string) Str::uuid();
        $openRes2 = $this->withHeaders($this->deviceHeaders)
            ->postJson('http://api.sollu.test/v1/pos/shifts/open', [
                'shift_id' => $shift2Id,
                'user_id' => $this->cashier->id,
                'previous_shift_id' => $shift1Id,
                'expected_opening_cash' => 300000,
                'opening_cash' => 280000,
                'opening_note' => 'Kurang pecahan 20rb saat serah terima',
            ]);

        $openRes2->assertStatus(200);
        $this->assertDatabaseHas('shifts', [
            'id' => $shift2Id,
            'previous_shift_id' => $shift1Id,
            'expected_opening_cash' => 300000,
            'opening_cash' => 280000,
            'opening_discrepancy' => -20000,
            'opening_note' => 'Kurang pecahan 20rb saat serah terima',
        ]);
    }

    public function test_close_shift_rejects_retained_cash_exceeding_closing_cash(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-VAL-01',
            'opening_cash' => 100000,
            'status' => 'open',
        ]);

        $res = $this->withHeaders($this->deviceHeaders)
            ->postJson('http://api.sollu.test/v1/pos/shifts/close', [
                'shift_id' => $shift->id,
                'closing_cash' => 500000,
                'retained_cash' => 600000,
            ]);

        $res->assertStatus(422);
        $res->assertJsonValidationErrors(['retained_cash']);
    }

    public function test_close_shift_supports_legacy_actual_cash_payload_without_retained_cash(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-LEG-01',
            'opening_cash' => 100000,
            'status' => 'open',
        ]);

        $res = $this->withHeaders($this->deviceHeaders)
            ->postJson('http://api.sollu.test/v1/pos/shifts/close', [
                'actual_cash' => 450000,
            ]);

        $res->assertStatus(200);
        $this->assertDatabaseHas('shifts', [
            'id' => $shift->id,
            'closing_cash' => 450000,
            'retained_cash' => 0,
            'deposited_cash' => 450000,
            'status' => 'closed',
        ]);
    }

    public function test_sync_shifts_persists_all_reconciliation_fields(): void
    {
        $prevId = (string) Str::uuid();
        $shiftId = (string) Str::uuid();

        $res = $this->withHeaders($this->deviceHeaders)
            ->postJson('http://api.sollu.test/v1/pos/shifts/sync', [
                'shifts' => [
                    [
                        'id' => $prevId,
                        'user_id' => $this->cashier->id,
                        'shift_number' => '1',
                        'opening_cash' => 100000,
                        'closing_cash' => 600000,
                        'retained_cash' => 250000,
                        'deposited_cash' => 350000,
                        'expected_cash' => 600000,
                        'total_sales' => 500000,
                        'status' => 'closed',
                        'opened_at' => now()->subDays(1)->toIso8601String(),
                        'closed_at' => now()->subHours(16)->toIso8601String(),
                        'closing_note' => 'Tutup shift kemarin',
                    ],
                    [
                        'id' => $shiftId,
                        'user_id' => $this->cashier->id,
                        'previous_shift_id' => $prevId,
                        'shift_number' => '2',
                        'opening_cash' => 250000,
                        'expected_opening_cash' => 250000,
                        'opening_discrepancy' => 0,
                        'closing_cash' => 900000,
                        'retained_cash' => 300000,
                        'deposited_cash' => 600000,
                        'expected_cash' => 900000,
                        'total_sales' => 650000,
                        'status' => 'closed',
                        'opened_at' => now()->subHours(10)->toIso8601String(),
                        'closed_at' => now()->subHours(2)->toIso8601String(),
                    ],
                ],
            ]);

        $res->assertStatus(200);
        $this->assertDatabaseHas('shifts', [
            'id' => $shiftId,
            'previous_shift_id' => $prevId,
            'expected_opening_cash' => 250000,
            'retained_cash' => 300000,
            'deposited_cash' => 600000,
        ]);
    }

    public function test_close_shift_reconciles_legacy_open_shift_when_client_uuid_differs(): void
    {
        $openedAt = now()->subHours(2);
        $legacyServerShift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-20261204105034',
            'opening_cash' => 500000,
            'status' => 'open',
        ]);
        $legacyServerShift->created_at = $openedAt;
        $legacyServerShift->save();

        $clientUuid = (string) Str::uuid();
        $res = $this->withHeaders($this->deviceHeaders)
            ->postJson('http://api.sollu.test/v1/pos/shifts/close', [
                'shift_id' => $clientUuid,
                'user_id' => $this->cashier->id,
                'opening_cash' => 500000,
                'opened_at' => $openedAt->toIso8601String(),
                'closing_cash' => 625000,
                'retained_cash' => 500000,
                'deposited_cash' => 125000,
                'expected_cash' => 625000,
                'total_sales' => 125000,
            ]);

        $res->assertStatus(200);
        $this->assertDatabaseCount('shifts', 1);
        $this->assertDatabaseHas('shifts', [
            'id' => $legacyServerShift->id,
            'status' => 'closed',
            'closing_cash' => 625000,
            'retained_cash' => 500000,
            'deposited_cash' => 125000,
        ]);
    }

    public function test_sync_merges_orphan_open_shift_and_preserves_opened_at_timestamp(): void
    {
        $openedAt = now()->subHours(3)->startOfSecond();
        $closedAt = now()->subMinutes(10)->startOfSecond();

        $orphanOpen = Shift::create([
            'outlet_id' => $this->outlet->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-20261204090000',
            'opening_cash' => 500000,
            'status' => 'open',
        ]);
        $orphanOpen->created_at = $openedAt;
        $orphanOpen->save();

        $clientUuid = (string) Str::uuid();
        $res = $this->withHeaders($this->deviceHeaders)
            ->postJson('http://api.sollu.test/v1/pos/shifts/sync', [
                'shifts' => [
                    [
                        'id' => $clientUuid,
                        'user_id' => $this->cashier->id,
                        'shift_number' => '1',
                        'opening_cash' => 500000,
                        'closing_cash' => 625000,
                        'retained_cash' => 500000,
                        'deposited_cash' => 125000,
                        'expected_cash' => 625000,
                        'total_sales' => 125000,
                        'status' => 'closed',
                        'opened_at' => $openedAt->toIso8601String(),
                        'closed_at' => $closedAt->toIso8601String(),
                    ],
                ],
            ]);

        $res->assertStatus(200);
        $this->assertDatabaseCount('shifts', 1);
        $this->assertDatabaseMissing('shifts', ['id' => $orphanOpen->id]);

        $merged = Shift::findOrFail($clientUuid);
        $this->assertEquals('closed', $merged->status->value);
        $this->assertEquals('SH-20261204090000', $merged->shift_number);
        $this->assertEquals($openedAt->toIso8601String(), $merged->created_at->toIso8601String());
    }
}
