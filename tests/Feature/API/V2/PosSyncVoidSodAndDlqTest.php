<?php

declare(strict_types=1);

namespace Tests\Feature\API\V2;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionStatus;
use App\Models\Audit\ActivityLog;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\Pos\PosSyncDeadLetter;
use App\Models\Sales\Transaction;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Pos\PosDeviceAuthCacheService;
use App\Services\Pos\PosSupervisorAuthService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosSyncVoidSodAndDlqTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private OutletDevice $device;

    private User $cashier;

    private User $voidSupervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Void DLQ Merchant',
            'owner_name' => 'Owner DLQ',
            'email' => 'void_dlq_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => array_column(FeatureEnum::cases(), 'value'),
                'inventory_sod' => ['enabled' => true, 'allow_owner_bypass' => true],
            ],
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
            'name' => 'Outlet DLQ',
            'is_active' => true,
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'POS DLQ Terminal',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-dlq-dev-001',
            'hardware_fingerprint' => 'pos-dlq-sig-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        setPermissionsTeamId($this->business->id);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'name' => 'Kasir DLQ',
            'email' => 'kasir_dlq_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('123456'),
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->cashier->id);
        $this->cashier->givePermissionTo([
            PermissionEnum::TRANSACTION_CREATE->value,
            PermissionEnum::TRANSACTION_VOID->value,
        ]);

        $this->voidSupervisor = User::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'name' => 'Spv Void Only',
            'email' => 'spv_void_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('654321'),
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->voidSupervisor->id);
        $this->voidSupervisor->givePermissionTo([PermissionEnum::TRANSACTION_VOID->value]);

        Sanctum::actingAs($this->device);
    }

    private function posHeaders(): array
    {
        return [
            'X-DEVICE-UUID' => 'pos-dlq-dev-001',
            'X-HARDWARE-SIGNATURE' => 'pos-dlq-sig-001',
        ];
    }

    private function createTx(): Transaction
    {
        return Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'channel' => 'pos',
            'type' => 'walk_in',
            'transaction_number' => 'TRX-DLQ-'.Str::random(5),
            'transaction_date' => now()->subHour(),
            'subtotal' => 20000,
            'total' => 20000,
            'total_paid' => 20000,
            'payment_status' => 'paid',
            'status' => 'completed',
            'created_by' => $this->cashier->id,
        ]);
    }

    public function test_offline_void_succeeds_when_supervisor_pin_disabled_even_with_double_auth_plan(): void
    {
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => false]
        );

        $tx = $this->createTx();
        $occurredAt = now()->subMinutes(15)->toIso8601String();

        $resp = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [[
                    'idempotency_key' => 'void-off-'.$tx->id,
                    'type' => 'transaction.void',
                    'entity_id' => $tx->id,
                    'occurred_at' => $occurredAt,
                    'payload' => [
                        'transaction_id' => $tx->id,
                        'user_id' => $this->cashier->id,
                        'reason' => 'Salah input item',
                    ],
                ]],
            ]);

        $resp->assertOk()
            ->assertJsonPath('data.summary.applied', 1)
            ->assertJsonPath('data.summary.rejected', 0);

        $this->assertSame(TransactionStatus::Void, $tx->fresh()->status);
    }

    public function test_offline_void_accepts_supervisor_with_transaction_void_permission_hmac_proof(): void
    {
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => true]
        );

        $tx = $this->createTx();
        $authAt = now()->subMinutes(10)->toIso8601String();
        $proof = app(PosSupervisorAuthService::class)->generateProof(
            hardwareFingerprint: $this->device->hardware_fingerprint,
            outletDeviceId: $this->device->id,
            action: 'transaction.void',
            entityId: $tx->id,
            supervisorId: $this->voidSupervisor->id,
            authorizedAtIso: $authAt,
        );

        $resp = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [[
                    'idempotency_key' => 'void-hmac-perm-'.$tx->id,
                    'type' => 'transaction.void',
                    'entity_id' => $tx->id,
                    'occurred_at' => $authAt,
                    'payload' => [
                        'transaction_id' => $tx->id,
                        'user_id' => $this->cashier->id,
                        'reason' => 'Pembatalan pelanggan',
                        'supervisor_id' => $this->voidSupervisor->id,
                        'supervisor_authorized_at' => $authAt,
                        'supervisor_auth_proof' => $proof,
                    ],
                ]],
            ]);

        $resp->assertOk()
            ->assertJsonPath('data.summary.applied', 1)
            ->assertJsonPath('data.summary.rejected', 0);

        $this->assertSame(TransactionStatus::Void, $tx->fresh()->status);
        $this->assertSame($this->voidSupervisor->id, $tx->fresh()->voided_by);
    }

    public function test_offline_void_force_accepts_soft_policy_drift_and_logs_anomaly(): void
    {
        // Admin turned enable_supervisor_pin ON after the offline void occurred without supervisor.
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => true]
        );

        $tx = $this->createTx();
        $occurredAt = now()->subMinutes(20)->toIso8601String();

        $resp = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [[
                    'idempotency_key' => 'void-drift-'.$tx->id,
                    'type' => 'transaction.void',
                    'entity_id' => $tx->id,
                    'occurred_at' => $occurredAt,
                    'payload' => [
                        'transaction_id' => $tx->id,
                        'user_id' => $this->cashier->id,
                        'reason' => 'Drift test',
                    ],
                ]],
            ]);

        $resp->assertOk()
            ->assertJsonPath('data.summary.applied', 1)
            ->assertJsonPath('data.summary.rejected', 0);

        $this->assertSame(TransactionStatus::Void, $tx->fresh()->status);
        $this->assertTrue(
            ActivityLog::where('outlet_id', $this->outlet->id)
                ->where('action', 'sync.policy_anomaly')
                ->exists()
        );
    }

    public function test_hard_failure_persists_server_dead_letter_and_artisan_cli_can_replay_after_dependency_arrives(): void
    {
        $txId = (string) Str::uuid();
        $idemKey = 'void-dlq-'.$txId;

        $resp = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [[
                    'idempotency_key' => $idemKey,
                    'type' => 'transaction.void',
                    'entity_id' => $txId,
                    'occurred_at' => now()->toIso8601String(),
                    'payload' => [
                        'transaction_id' => $txId,
                        'user_id' => $this->cashier->id,
                        'reason' => 'Missing parent test',
                    ],
                ]],
            ]);

        $resp->assertOk()
            ->assertJsonPath('data.summary.rejected', 1)
            ->assertJsonPath('data.results.0.error_code', 'DEPENDENCY_MISSING')
            ->assertJsonPath('data.results.0.retryable', true);

        $dlqId = $resp->json('data.results.0.dead_letter_id');
        $this->assertNotEmpty($dlqId);
        $this->assertNotEmpty($resp->json('data.results.0.trace_id'));

        $dlq = PosSyncDeadLetter::find($dlqId);
        $this->assertNotNull($dlq);
        $this->assertSame(PosSyncDeadLetter::STATUS_PENDING, $dlq->status);

        // Now create the missing transaction and replay via Artisan CLI
        $tx = new Transaction([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'channel' => 'pos',
            'type' => 'walk_in',
            'transaction_number' => 'TRX-REPLAY-001',
            'transaction_date' => now()->subMinute(),
            'subtotal' => 10000,
            'total' => 10000,
            'total_paid' => 10000,
            'payment_status' => 'paid',
            'status' => 'completed',
            'created_by' => $this->cashier->id,
        ]);
        $tx->id = $txId;
        $tx->save();

        $this->artisan('pos:dead-letters', ['action' => 'replay', 'id' => $dlqId])
            ->assertSuccessful();

        $this->assertSame(PosSyncDeadLetter::STATUS_REPLAYED, $dlq->fresh()->status);
        $this->assertSame(TransactionStatus::Void, $tx->fresh()->status);
    }
}
