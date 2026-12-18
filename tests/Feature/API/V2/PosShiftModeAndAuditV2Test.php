<?php

declare(strict_types=1);

namespace Tests\Feature\API\V2;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\PosIdleLockPolicyEnum;
use App\Enums\ShiftModeEnum;
use App\Enums\SubscriptionStatus;
use App\Http\Resources\Sales\TransactionResource;
use App\Models\Audit\ActivityLog;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\Sales\Transaction;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Sales\ForceCloseShiftService;
use App\Services\Pos\PosDeviceAuthCacheService;
use App\Services\Pos\PosSupervisorAuthService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosShiftModeAndAuditV2Test extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private OutletDevice $device;

    private User $cashierA;

    private User $cashierB;

    private User $supervisor;

    private PaymentMethod $cashMethod;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['queue.default' => 'sync']);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Shift Mode Merchant',
            'owner_name' => 'Owner SM',
            'email' => 'sm_'.uniqid().'@test.test',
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
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet SM',
            'is_active' => true,
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'POS SM Terminal',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-sm-dev-001',
            'hardware_fingerprint' => 'pos-sm-sig-secret-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        setPermissionsTeamId($this->business->id);

        $this->cashierA = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir A',
            'email' => 'kasir_a_'.uniqid().'@test.test',
            'password' => 'password',
            'pin' => '111222',
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->cashierA->id);
        $this->cashierA->givePermissionTo([
            PermissionEnum::TRANSACTION_CREATE->value,
            PermissionEnum::TRANSACTION_VIEW->value,
        ]);

        $this->cashierB = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir B',
            'email' => 'kasir_b_'.uniqid().'@test.test',
            'password' => 'password',
            'pin' => '333444',
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->cashierB->id);
        $this->cashierB->givePermissionTo([
            PermissionEnum::TRANSACTION_CREATE->value,
            PermissionEnum::TRANSACTION_VIEW->value,
        ]);

        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor SM',
            'email' => 'spv_sm_'.uniqid().'@test.test',
            'password' => 'password',
            'pin' => '998877',
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->supervisor->id);
        $this->supervisor->givePermissionTo([
            PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
            PermissionEnum::TRANSACTION_VIEW->value,
            PermissionEnum::TRANSACTION_VOID->value,
            PermissionEnum::SETTING_SALES->value,
        ]);

        $this->cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'type' => 'cash',
            'is_active' => true,
        ]);
        $this->cashMethod->outlets()->attach($this->outlet->id, ['is_enabled' => true]);
    }

    /**
     * @return array<string, string>
     */
    private function posHeaders(): array
    {
        return [
            'X-DEVICE-UUID' => $this->device->client_device_uuid,
            'X-HARDWARE-SIGNATURE' => $this->device->hardware_fingerprint,
            'Accept' => 'application/json',
        ];
    }

    public function test_sync_pull_exposes_shift_mode_defaults(): void
    {
        Sanctum::actingAs($this->device);

        $defaultPull = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');

        $defaultPull->assertOk()
            ->assertJsonPath('data.snapshot.settings.shift_mode', ShiftModeEnum::SharedDrawer->value)
            ->assertJsonPath('data.snapshot.settings.idle_lock_policy', PosIdleLockPolicyEnum::Off->value)
            ->assertJsonPath('data.snapshot.settings.idle_lock_timeout_minutes', 5)
            ->assertJsonPath('data.snapshot.settings.require_explicit_payment_method', false);
    }

    public function test_web_settings_update_persists_shift_mode_and_syncs_to_pos(): void
    {
        $owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner SM',
            'email' => 'owner_sm_'.uniqid().'@test.test',
            'password' => 'password',
            'is_root_user' => true,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($owner)
            ->put(route('settings.transactions.update'), [
                'outlet_id' => $this->outlet->id,
                'shift_mode' => ShiftModeEnum::Dedicated->value,
                'idle_lock_policy' => PosIdleLockPolicyEnum::AfterIdle->value,
                'idle_lock_timeout_minutes' => 10,
                'require_explicit_payment_method' => true,
            ])
            ->assertRedirect();

        Sanctum::actingAs($this->device);
        $updatedPull = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');

        $updatedPull->assertOk()
            ->assertJsonPath('data.snapshot.settings.shift_mode', ShiftModeEnum::Dedicated->value)
            ->assertJsonPath('data.snapshot.settings.idle_lock_policy', PosIdleLockPolicyEnum::AfterIdle->value)
            ->assertJsonPath('data.snapshot.settings.idle_lock_timeout_minutes', 10)
            ->assertJsonPath('data.snapshot.settings.require_explicit_payment_method', true);
    }

    public function test_shared_drawer_tracks_cash_log_actor_and_force_close_hmac_proof(): void
    {
        Sanctum::actingAs($this->device);

        $shiftId = (string) Str::uuid();
        $cashLogId = (string) Str::uuid();
        $authorizedAt = now()->toIso8601String();
        $authProof = app(PosSupervisorAuthService::class)->generateProof(
            hardwareFingerprint: $this->device->hardware_fingerprint,
            outletDeviceId: $this->device->id,
            action: 'shift.force_close',
            entityId: $shiftId,
            supervisorId: $this->supervisor->id,
            authorizedAtIso: $authorizedAt,
        );

        $response = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'shift-open-'.$shiftId,
                        'type' => 'shift.open',
                        'entity_id' => $shiftId,
                        'occurred_at' => now()->subHour()->toIso8601String(),
                        'payload' => [
                            'shift_id' => $shiftId,
                            'user_id' => $this->cashierA->id,
                            'opening_cash' => 200000,
                        ],
                    ],
                    [
                        'idempotency_key' => 'cash-log-'.$cashLogId,
                        'type' => 'shift.cash_log',
                        'entity_id' => $cashLogId,
                        'occurred_at' => now()->subMinutes(30)->toIso8601String(),
                        'payload' => [
                            'id' => $cashLogId,
                            'shift_id' => $shiftId,
                            'user_id' => $this->cashierB->id,
                            'type' => 'cash_out',
                            'amount' => 50000,
                            'note' => 'Beli es batu',
                        ],
                    ],
                    [
                        'idempotency_key' => 'audit-switch-'.Str::uuid(),
                        'type' => 'pos.audit_event',
                        'entity_id' => (string) Str::uuid(),
                        'occurred_at' => now()->subMinutes(40)->toIso8601String(),
                        'payload' => [
                            'event_type' => 'shift.cashier_switched',
                            'user_id' => $this->cashierB->id,
                            'shift_id' => $shiftId,
                            'description' => 'Pergantian kasir dari Kasir A ke Kasir B',
                            'metadata' => [
                                'from_user_id' => $this->cashierA->id,
                                'to_user_id' => $this->cashierB->id,
                            ],
                        ],
                    ],
                    [
                        'idempotency_key' => 'shift-close-'.$shiftId,
                        'type' => 'shift.close',
                        'entity_id' => $shiftId,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'shift_id' => $shiftId,
                            'user_id' => $this->cashierA->id,
                            'closed_by' => $this->cashierB->id,
                            'closing_cash' => 150000,
                            'expected_cash' => 150000,
                            'total_sales' => 0,
                            'is_force_closed' => true,
                            'force_closed_reason' => 'Kasir A mendadak pulang',
                            'supervisor_id' => $this->supervisor->id,
                            'supervisor_authorized_at' => $authorizedAt,
                            'supervisor_auth_proof' => $authProof,
                        ],
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.summary.applied', 4)
            ->assertJsonPath('data.summary.rejected', 0);

        $cashLog = ShiftCashLog::findOrFail($cashLogId);
        $this->assertSame($this->cashierB->id, $cashLog->user_id);

        $shift = Shift::findOrFail($shiftId);
        $this->assertTrue($shift->is_force_closed);
        $this->assertSame('Kasir A mendadak pulang', $shift->force_closed_reason);
        $this->assertSame($this->supervisor->id, $shift->closed_by);

        $this->assertDatabaseHas('activity_logs', [
            'business_id' => $this->business->id,
            'action' => 'cash_drawer.out',
            'causer_id' => $this->cashierB->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'business_id' => $this->business->id,
            'action' => 'shift.cashier_switched',
            'causer_id' => $this->cashierB->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'business_id' => $this->business->id,
            'action' => 'shift.force_closed',
            'causer_id' => $this->supervisor->id,
        ]);
    }

    public function test_force_close_rejects_invalid_hmac_proof_and_void_accepts_valid_hmac_proof(): void
    {
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => true]
        );

        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashierA->id,
            'shift_number' => 'SH-HMAC-01',
            'opening_cash' => 100000,
            'status' => 'open',
        ]);

        Sanctum::actingAs($this->device);

        $badClose = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'bad-force-close-'.$shift->id,
                        'type' => 'shift.close',
                        'entity_id' => $shift->id,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'shift_id' => $shift->id,
                            'closing_cash' => 100000,
                            'is_force_closed' => true,
                            'force_closed_reason' => 'Test spoof',
                            'supervisor_id' => $this->supervisor->id,
                            'supervisor_authorized_at' => now()->toIso8601String(),
                            'supervisor_auth_proof' => 'deadbeefinvalidproof',
                        ],
                    ],
                ],
            ]);

        $badClose->assertOk()
            ->assertJsonPath('data.summary.rejected', 1)
            ->assertJsonPath('data.results.0.status', 'rejected');

        // Void with valid device-bound HMAC proof (NO plaintext supervisor_pin)
        $tx = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'outlet_device_id' => $this->device->id,
            'channel' => 'pos',
            'type' => 'walk_in',
            'transaction_number' => 'TRX-HMAC-001',
            'transaction_date' => now(),
            'subtotal' => 25000,
            'total' => 25000,
            'total_paid' => 25000,
            'payment_status' => 'paid',
            'status' => 'completed',
            'created_by' => $this->cashierA->id,
        ]);

        $authorizedAt = now()->toIso8601String();
        $voidProof = app(PosSupervisorAuthService::class)->generateProof(
            hardwareFingerprint: $this->device->hardware_fingerprint,
            outletDeviceId: $this->device->id,
            action: 'transaction.void',
            entityId: $tx->id,
            supervisorId: $this->supervisor->id,
            authorizedAtIso: $authorizedAt,
        );

        $voidResp = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'void-hmac-'.$tx->id,
                        'type' => 'transaction.void',
                        'entity_id' => $tx->id,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'transaction_id' => $tx->id,
                            'user_id' => $this->cashierA->id,
                            'reason' => 'Salah input',
                            'supervisor_id' => $this->supervisor->id,
                            'supervisor_authorized_at' => $authorizedAt,
                            'supervisor_auth_proof' => $voidProof,
                        ],
                    ],
                ],
            ]);

        $voidResp->assertOk()
            ->assertJsonPath('data.summary.applied', 1)
            ->assertJsonPath('data.summary.rejected', 0);

        $this->assertSame('void', $tx->fresh()->status->value);

        // Verify unsupported audit event type is rejected cleanly
        $badAudit = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'bad-audit-'.Str::uuid(),
                        'type' => 'pos.audit_event',
                        'entity_id' => (string) Str::uuid(),
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'event_type' => 'arbitrary.unlisted',
                            'user_id' => $this->cashierA->id,
                        ],
                    ],
                ],
            ]);
        $badAudit->assertOk()->assertJsonPath('data.summary.rejected', 1);
        $this->assertSame(0, ActivityLog::where('action', 'arbitrary.unlisted')->count());
    }

    public function test_transaction_resource_and_shift_breakdown_track_actual_cashier(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashierA->id,
            'shift_number' => 'SH-SHARED-01',
            'opening_cash' => 100000,
            'status' => 'open',
        ]);

        $txB = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'outlet_device_id' => $this->device->id,
            'channel' => 'pos',
            'type' => 'walk_in',
            'transaction_number' => 'TRX-B-001',
            'transaction_date' => now(),
            'subtotal' => 50000,
            'total' => 50000,
            'total_paid' => 50000,
            'payment_status' => 'paid',
            'status' => 'completed',
            'created_by' => $this->cashierB->id,
        ]);

        $txB->load(['creator:id,name', 'shift.user:id,name']);
        $resource = (new TransactionResource($txB))->toArray(Request::create('/'));

        $this->assertSame('Kasir B', $resource['cashier_name']);
        $this->assertSame('Kasir A', $resource['shift_opener_name']);
        $this->assertSame('Kasir B', $resource['creator']['name']);

        $breakdown = app(ForceCloseShiftService::class)->getCashierBreakdown($shift);
        $this->assertCount(1, $breakdown);
        $this->assertSame($this->cashierB->id, $breakdown[0]['user_id']);
        $this->assertSame('Kasir B', $breakdown[0]['name']);
        $this->assertSame(50000.0, $breakdown[0]['total_sales']);
    }
}
