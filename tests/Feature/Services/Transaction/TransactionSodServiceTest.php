<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Transaction;

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Outlet;
use App\Models\OutletSetting;
use App\Models\Sales\Transaction;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\App\Transaction\TransactionService;
use App\Services\App\Transaction\TransactionSodService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TransactionSodServiceTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $cashier;

    protected User $supervisor;

    protected User $rootUser;

    protected TransactionService $transactionService;

    protected TransactionSodService $sodService;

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
                'features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
            ]
        );

        $this->business = Business::create([
            'name' => 'SoD Test Business',
            'owner_name' => 'Business Owner',
            'email' => 'owner_sod_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::POS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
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
            'name' => 'Outlet SoD Test',
            'is_active' => true,
        ]);

        OutletSetting::updateOrCreate(
            [
                'outlet_id' => $this->outlet->id,
                'category' => 'pos',
                'key' => 'enable_supervisor_pin',
            ],
            ['value' => true]
        );

        // Kasir
        $this->cashier = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Kasir User A',
            'email' => 'cashier_'.uniqid().'@test.com',
            'pin' => Hash::make('123456'),
            'is_root_user' => false,
        ]);

        // Supervisor dengan izin supervisi dan PIN 654321
        $this->supervisor = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor User B',
            'email' => 'supervisor_'.uniqid().'@test.com',
            'pin' => Hash::make('654321'),
            'is_root_user' => false,
        ]);

        setPermissionsTeamId($this->business->id);
        $permission = Permission::firstOrCreate([
            'name' => PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
            'guard_name' => 'web',
        ]);
        $this->supervisor->givePermissionTo($permission);

        // Root User
        $this->rootUser = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Root Superuser',
            'email' => 'root_'.uniqid().'@test.com',
            'is_root_user' => true,
        ]);

        $this->transactionService = app(TransactionService::class);
        $this->sodService = app(TransactionSodService::class);
    }

    protected function createSampleTransaction(): Transaction
    {
        return Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::POS,
            'transaction_number' => 'TRX-TEST-'.uniqid(),
            'transaction_date' => now(),
            'subtotal' => 50000,
            'total' => 50000,
            'total_paid' => 50000,
            'balance_due' => 0,
            'status' => TransactionStatus::Completed,
            'created_by' => $this->cashier->id,
            'updated_by' => $this->cashier->id,
        ]);
    }

    public function test_cashier_cannot_void_their_own_transaction(): void
    {
        $transaction = $this->createSampleTransaction();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Pelanggaran SoD: Anda tidak dapat menyetujui atau mengotorisasi tindakan Anda sendiri.');

        // Kasir mencoba mengesahkan aksi pembatalan transaksi miliknya sendiri
        $this->transactionService->voidTransaction(
            transaction: $transaction,
            user: $this->cashier,
            reason: 'Salah input order',
            notes: null,
            supervisor: $this->cashier,
            supervisorPin: '123456'
        );
    }

    public function test_supervisor_with_valid_pin_authorizes_void_successfully(): void
    {
        $transaction = $this->createSampleTransaction();

        $voidedTx = $this->transactionService->voidTransaction(
            transaction: $transaction,
            user: $this->cashier,
            reason: 'Customer membatalkan pesanan',
            notes: 'Disetujui oleh supervisor jaga',
            supervisor: $this->supervisor,
            supervisorPin: '654321'
        );

        $voidedTx->refresh();

        $this->assertEquals(TransactionStatus::Void, $voidedTx->status);
        $this->assertEquals($this->supervisor->id, $voidedTx->voided_by);
        $this->assertNotNull($voidedTx->voided_at);
        $this->assertEquals('Customer membatalkan pesanan', $voidedTx->void_reason);
    }

    public function test_invalid_supervisor_pin_throws_validation_exception(): void
    {
        $transaction = $this->createSampleTransaction();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('PIN supervisor tidak valid.');

        // Supervisor sah, namun PIN yang dimasukkan salah
        $this->transactionService->voidTransaction(
            transaction: $transaction,
            user: $this->cashier,
            reason: 'Salah pesanan',
            notes: null,
            supervisor: $this->supervisor,
            supervisorPin: '999999' // Wrong PIN
        );
    }

    public function test_root_user_bypasses_all_sod_restrictions_without_pin(): void
    {
        $transaction = $this->createSampleTransaction();

        // Root user langsung mem-void transaksi tanpa supervisor terpisah ataupun PIN
        $voidedTx = $this->transactionService->voidTransaction(
            transaction: $transaction,
            user: $this->rootUser,
            reason: 'Void oleh IT Root Administrator',
            notes: 'Emergency manual void',
            supervisor: null,
            supervisorPin: null
        );

        $voidedTx->refresh();

        $this->assertEquals(TransactionStatus::Void, $voidedTx->status);
        $this->assertEquals($this->rootUser->id, $voidedTx->voided_by);
        $this->assertNotNull($voidedTx->voided_at);
    }

    public function test_cashier_with_void_permission_can_self_void_when_supervisor_pin_disabled(): void
    {
        OutletSetting::updateOrCreate(
            [
                'outlet_id' => $this->outlet->id,
                'category' => 'pos',
                'key' => 'enable_supervisor_pin',
            ],
            ['value' => false]
        );

        $voidPerm = Permission::firstOrCreate([
            'name' => PermissionEnum::TRANSACTION_VOID->value,
            'guard_name' => 'web',
        ]);
        $this->cashier->givePermissionTo($voidPerm);

        $transaction = $this->createSampleTransaction();
        $voidedTx = $this->transactionService->voidTransaction(
            transaction: $transaction,
            user: $this->cashier,
            reason: 'Salah input saat setting PIN nonaktif',
        );

        $this->assertEquals(TransactionStatus::Void, $voidedTx->fresh()->status);
        $this->assertEquals($this->cashier->id, $voidedTx->fresh()->voided_by);
    }

    public function test_supervisor_with_only_transaction_void_permission_can_authorize_void(): void
    {
        $voidOnlySpv = User::factory()->create([
            'business_id' => $this->business->id,
            'name' => 'Void Only Spv',
            'email' => 'void_only_'.uniqid().'@test.com',
            'pin' => Hash::make('111222'),
            'is_root_user' => false,
        ]);
        $voidPerm = Permission::firstOrCreate([
            'name' => PermissionEnum::TRANSACTION_VOID->value,
            'guard_name' => 'web',
        ]);
        $voidOnlySpv->givePermissionTo($voidPerm);

        $transaction = $this->createSampleTransaction();
        $voidedTx = $this->transactionService->voidTransaction(
            transaction: $transaction,
            user: $this->cashier,
            reason: 'Otorisasi supervisor berizin transaction.void',
            supervisor: $voidOnlySpv,
            supervisorPin: '111222',
        );

        $this->assertEquals(TransactionStatus::Void, $voidedTx->fresh()->status);
        $this->assertEquals($voidOnlySpv->id, $voidedTx->fresh()->voided_by);
    }
}
