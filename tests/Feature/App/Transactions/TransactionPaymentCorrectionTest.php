<?php

declare(strict_types=1);

namespace Tests\Feature\App\Transactions;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PaymentReferencePolicy;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\Sales\Shift;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionPayment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Pos\PosDeviceAuthCacheService;
use App\Services\Pos\PosSupervisorAuthService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionPaymentCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private OutletDevice $device;

    private User $cashier;

    private User $supervisor;

    private PaymentMethod $cashMethod;

    private PaymentMethod $qrisMethod;

    private PaymentMethod $edcMethod;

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
            'name' => 'Payment Correction Merchant',
            'owner_name' => 'Owner PC',
            'email' => 'pc_'.uniqid().'@test.test',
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
            'name' => 'Outlet PC',
            'is_active' => true,
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'POS PC Terminal',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-pc-dev-001',
            'hardware_fingerprint' => 'pos-pc-sig-secret-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        setPermissionsTeamId($this->business->id);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'name' => 'Kasir PC',
            'email' => 'kasir_pc_'.uniqid().'@test.test',
            'password' => 'password',
            'pin' => '112233',
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->cashier->id);
        $this->cashier->givePermissionTo([
            PermissionEnum::TRANSACTION_CREATE->value,
            PermissionEnum::TRANSACTION_VIEW->value,
        ]);

        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor PC',
            'email' => 'spv_pc_'.uniqid().'@test.test',
            'password' => 'password',
            'pin' => '998877',
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->supervisor->id);
        $this->supervisor->givePermissionTo([
            PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
            PermissionEnum::TRANSACTION_VIEW->value,
            PermissionEnum::TRANSACTION_VOID->value,
        ]);

        $this->cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'type' => 'cash',
            'reference_policy' => PaymentReferencePolicy::HIDDEN,
            'is_active' => true,
        ]);
        $this->cashMethod->outlets()->attach($this->outlet->id, ['is_enabled' => true]);

        $this->qrisMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'QRIS',
            'type' => 'qris',
            'reference_policy' => PaymentReferencePolicy::OPTIONAL,
            'is_active' => true,
        ]);
        $this->qrisMethod->outlets()->attach($this->outlet->id, ['is_enabled' => true]);

        $this->edcMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'EDC BCA',
            'type' => 'edc',
            'reference_policy' => PaymentReferencePolicy::MANDATORY,
            'is_active' => true,
        ]);
        $this->edcMethod->outlets()->attach($this->outlet->id, ['is_enabled' => true]);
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

    private function createSale(Shift $shift, PaymentMethod $method, float $total = 100000, string $status = 'completed'): Transaction
    {
        $now = now();
        $tx = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'outlet_device_id' => $this->device->id,
            'channel' => 'pos',
            'type' => 'walk_in',
            'transaction_number' => 'TRX-'.uniqid(),
            'transaction_date' => $now,
            'subtotal' => $total,
            'total' => $total,
            'total_paid' => $total,
            'payment_status' => 'paid',
            'status' => $status,
            'created_by' => $this->cashier->id,
        ]);

        TransactionPayment::create([
            'transaction_id' => $tx->id,
            'transaction_date' => $now,
            'payment_method_id' => $method->id,
            'amount' => $total,
            'change_amount' => 0,
            'payment_date' => $now,
            'created_by' => $this->cashier->id,
        ]);

        return $tx;
    }

    public function test_pos_cashier_can_correct_open_shift_payment_without_new_permission_when_supervisor_pin_disabled(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-PC-01',
            'opening_cash' => 100000,
            'status' => 'open',
        ]);
        $tx = $this->createSale($shift, $this->cashMethod, 100000);

        Sanctum::actingAs($this->device);

        $response = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'pay-upd-'.$tx->id,
                        'type' => 'transaction.payment_update',
                        'entity_id' => $tx->id,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'transaction_id' => $tx->id,
                            'cashier_id' => $this->cashier->id,
                            'reason' => 'Salah klik Tunai, pelanggan bayar QRIS',
                            'payments' => [
                                [
                                    'payment_method_id' => $this->qrisMethod->id,
                                    'amount' => 100000,
                                    'change_amount' => 0,
                                    'payment_reference' => 'QRIS-123',
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.summary.applied', 1)
            ->assertJsonPath('data.summary.rejected', 0);

        $payments = $tx->fresh()->payments;
        $this->assertCount(1, $payments);
        $this->assertSame($this->qrisMethod->id, $payments->first()->payment_method_id);
        $this->assertSame('QRIS-123', $payments->first()->payment_reference);

        $this->assertDatabaseHas('activity_logs', [
            'business_id' => $this->business->id,
            'subject_id' => $tx->id,
            'action' => 'transaction.payment_corrected',
            'causer_id' => $this->cashier->id,
        ]);
    }

    public function test_pos_requires_supervisor_hmac_proof_when_supervisor_pin_enabled_and_blocks_closed_shift(): void
    {
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'enable_supervisor_pin'],
            ['value' => true]
        );

        $openShift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-PC-OPEN',
            'opening_cash' => 100000,
            'status' => 'open',
        ]);
        $txOpen = $this->createSale($openShift, $this->cashMethod, 75000);

        Sanctum::actingAs($this->device);

        // Without supervisor proof -> rejected
        $missingProof = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'pay-upd-noproof-'.$txOpen->id,
                        'type' => 'transaction.payment_update',
                        'entity_id' => $txOpen->id,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'transaction_id' => $txOpen->id,
                            'cashier_id' => $this->cashier->id,
                            'reason' => 'Ganti metode',
                            'payments' => [
                                ['payment_method_id' => $this->qrisMethod->id, 'amount' => 75000, 'change_amount' => 0],
                            ],
                        ],
                    ],
                ],
            ]);
        $missingProof->assertOk()->assertJsonPath('data.summary.rejected', 1);

        // With valid supervisor HMAC proof + split payment -> applied
        $authorizedAt = now()->toIso8601String();
        $proof = app(PosSupervisorAuthService::class)->generateProof(
            hardwareFingerprint: $this->device->hardware_fingerprint,
            outletDeviceId: $this->device->id,
            action: 'transaction.payment_update',
            entityId: $txOpen->id,
            supervisorId: $this->supervisor->id,
            authorizedAtIso: $authorizedAt,
        );

        $validProof = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'pay-upd-proof-'.$txOpen->id,
                        'type' => 'transaction.payment_update',
                        'entity_id' => $txOpen->id,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'transaction_id' => $txOpen->id,
                            'cashier_id' => $this->cashier->id,
                            'reason' => 'Split Tunai + EDC',
                            'supervisor_id' => $this->supervisor->id,
                            'supervisor_authorized_at' => $authorizedAt,
                            'supervisor_auth_proof' => $proof,
                            'payments' => [
                                ['payment_method_id' => $this->cashMethod->id, 'amount' => 25000, 'change_amount' => 0],
                                ['payment_method_id' => $this->edcMethod->id, 'amount' => 50000, 'change_amount' => 0, 'payment_reference' => 'RRN-9988'],
                            ],
                        ],
                    ],
                ],
            ]);
        $validProof->assertOk()
            ->assertJsonPath('data.summary.applied', 1)
            ->assertJsonPath('data.summary.rejected', 0);

        $this->assertCount(2, $txOpen->fresh()->payments);

        // Closed shift transaction from POS -> rejected
        $closedShift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-PC-CLOSED',
            'opening_cash' => 100000,
            'closing_cash' => 100000,
            'status' => 'closed',
            'closed_at' => now(),
        ]);
        $txClosed = $this->createSale($closedShift, $this->qrisMethod, 50000);
        $closedAuthAt = now()->toIso8601String();
        $closedProof = app(PosSupervisorAuthService::class)->generateProof(
            hardwareFingerprint: $this->device->hardware_fingerprint,
            outletDeviceId: $this->device->id,
            action: 'transaction.payment_update',
            entityId: $txClosed->id,
            supervisorId: $this->supervisor->id,
            authorizedAtIso: $closedAuthAt,
        );

        $closedResp = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'pay-upd-closed-'.$txClosed->id,
                        'type' => 'transaction.payment_update',
                        'entity_id' => $txClosed->id,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'transaction_id' => $txClosed->id,
                            'cashier_id' => $this->cashier->id,
                            'reason' => 'Sudah tutup shift',
                            'supervisor_id' => $this->supervisor->id,
                            'supervisor_authorized_at' => $closedAuthAt,
                            'supervisor_auth_proof' => $closedProof,
                            'payments' => [
                                ['payment_method_id' => $this->edcMethod->id, 'amount' => 50000, 'change_amount' => 0, 'payment_reference' => 'RRN-1'],
                            ],
                        ],
                    ],
                ],
            ]);
        $closedResp->assertOk()->assertJsonPath('data.summary.rejected', 1);
    }

    public function test_backoffice_closed_shift_allows_non_cash_switch_but_blocks_cash_switch(): void
    {
        $closedShift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-BO-CLOSED',
            'opening_cash' => 100000,
            'closing_cash' => 100000,
            'status' => 'closed',
            'closed_at' => now(),
        ]);

        $txNonCash = $this->createSale($closedShift, $this->qrisMethod, 80000);
        $txVoid = $this->createSale($closedShift, $this->qrisMethod, 40000, 'void');

        // 1. Non-Cash -> Cash on closed shift MUST fail (422)
        $this->actingAs($this->supervisor)
            ->putJson(route('transactions.direct-sales.payment-method.update', $txNonCash->id), [
                'reason' => 'Salah catat tunai',
                'payments' => [
                    ['payment_method_id' => $this->cashMethod->id, 'amount' => 80000, 'change_amount' => 0],
                ],
            ])
            ->assertStatus(422);

        // 2. Missing mandatory reference on EDC MUST fail (422)
        $this->actingAs($this->supervisor)
            ->putJson(route('transactions.direct-sales.payment-method.update', $txNonCash->id), [
                'reason' => 'Sebenarnya EDC',
                'payments' => [
                    ['payment_method_id' => $this->edcMethod->id, 'amount' => 80000, 'change_amount' => 0],
                ],
            ])
            ->assertStatus(422);

        // 3. Non-Cash (QRIS) -> Non-Cash (EDC with ref) on closed shift MUST succeed
        $this->actingAs($this->supervisor)
            ->putJson(route('transactions.direct-sales.payment-method.update', $txNonCash->id), [
                'reason' => 'Sebenarnya bayar via EDC BCA',
                'payments' => [
                    [
                        'payment_method_id' => $this->edcMethod->id,
                        'amount' => 80000,
                        'change_amount' => 0,
                        'payment_reference' => 'EDC-778899',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame($this->edcMethod->id, $txNonCash->fresh()->payments->first()->payment_method_id);

        // 4. Void transaction MUST fail (422)
        $this->actingAs($this->supervisor)
            ->putJson(route('transactions.direct-sales.payment-method.update', $txVoid->id), [
                'reason' => 'Ubah transaksi void',
                'payments' => [
                    ['payment_method_id' => $this->qrisMethod->id, 'amount' => 40000, 'change_amount' => 0],
                ],
            ])
            ->assertStatus(422);

        // 5. Detail endpoint returns correction logs & closed-shift flags
        $detail = $this->actingAs($this->supervisor)
            ->getJson(route('transactions.direct-sales.show', $txNonCash->id));

        $detail->assertOk()
            ->assertJsonPath('data.shift_status', 'closed')
            ->assertJsonPath('data.can_switch_cash_type', false)
            ->assertJsonPath('data.can_correct_payment', true)
            ->assertJsonCount(1, 'data.payment_correction_logs');
    }
}
