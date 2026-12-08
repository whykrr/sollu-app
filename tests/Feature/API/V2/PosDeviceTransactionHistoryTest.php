<?php

declare(strict_types=1);

namespace Tests\Feature\API\V2;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\ShiftStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionTypeEnum;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Master\PaymentMethod;
use App\Models\Master\Product;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\Sales\Shift;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\Sales\TransactionPayment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Pos\PosDeviceAuthCacheService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosDeviceTransactionHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private OutletDevice $deviceA;

    private OutletDevice $deviceB;

    private User $cashier;

    private PaymentMethod $cashMethod;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Hybrid History Merchant',
            'owner_name' => 'Owner Hybrid',
            'email' => 'hybrid_'.uniqid().'@test.test',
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
            'name' => 'Outlet Hybrid',
            'is_active' => true,
        ]);

        $this->deviceA = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Kasir A',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'dev-a-uuid',
            'hardware_fingerprint' => 'dev-a-sig',
            'is_active' => true,
        ]);

        $this->deviceB = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Kasir B',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'dev-b-uuid',
            'hardware_fingerprint' => 'dev-b-sig',
            'is_active' => true,
        ]);

        app(PosDeviceAuthCacheService::class)->putDevice($this->deviceA);
        app(PosDeviceAuthCacheService::class)->putDevice($this->deviceB);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'name' => 'Kasir Hybrid',
            'email' => 'kasir_hybrid_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('112233'),
            'email_verified_at' => now(),
        ]);

        $this->cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'type' => 'cash',
            'is_system' => true,
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Hitam',
            'code' => 'KOPI-01',
            'product_type' => ProductTypeEnum::BASIC->value,
            'track_inventory' => false,
            'is_show' => true,
            'sellable' => true,
        ]);
    }

    private function createSampleTx(
        string $number,
        ?string $shiftId,
        ?string $outletDeviceId,
        Carbon $date,
        string $status = 'completed',
        float $total = 25000,
        string $channel = 'pos',
    ): Transaction {
        $tx = Transaction::create([
            'id' => (string) Str::uuid(),
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shiftId,
            'outlet_device_id' => $outletDeviceId,
            'channel' => SalesChannelEnum::tryFrom($channel) ?? SalesChannelEnum::POS,
            'type' => TransactionTypeEnum::WalkIn,
            'transaction_number' => $number,
            'transaction_date' => $date,
            'subtotal' => $total,
            'total' => $total,
            'total_paid' => $total,
            'balance_due' => 0,
            'payment_status' => TransactionPaymentStatus::Paid,
            'status' => TransactionStatus::tryFrom($status) ?? TransactionStatus::Completed,
            'created_by' => $this->cashier->id,
        ]);

        TransactionItem::create([
            'id' => (string) Str::uuid(),
            'transaction_id' => $tx->id,
            'product_id' => $this->product->id,
            'product_name' => 'Kopi Hitam',
            'price' => $total,
            'qty' => 1,
            'subtotal' => $total,
        ]);

        TransactionPayment::create([
            'id' => (string) Str::uuid(),
            'transaction_id' => $tx->id,
            'payment_method_id' => $this->cashMethod->id,
            'amount' => $total,
            'change_amount' => 0,
        ]);

        return $tx;
    }

    public function test_it_returns_closed_shift_and_shiftless_transactions_strictly_for_same_device(): void
    {
        $closedShiftA = Shift::create([
            'id' => (string) Str::uuid(),
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->deviceA->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 1,
            'opening_cash' => 100000,
            'closing_cash' => 150000,
            'status' => ShiftStatus::Closed->value,
            'closed_at' => now()->subDays(5),
        ]);

        $closedShiftB = Shift::create([
            'id' => (string) Str::uuid(),
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->deviceB->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 2,
            'opening_cash' => 100000,
            'closing_cash' => 150000,
            'status' => ShiftStatus::Closed->value,
            'closed_at' => now()->subDays(5),
        ]);

        // Device A: closed-shift tx (even with null tx.outlet_device_id) + shiftless tx with device A id
        $this->createSampleTx('TRX/DEV-A/0001', $closedShiftA->id, null, now()->subDays(5));
        $this->createSampleTx('TRX/DEV-A/0002', null, $this->deviceA->id, now()->subDays(1));
        // Device B: must NOT leak into Device A history
        $this->createSampleTx('TRX/DEV-B/0001', $closedShiftB->id, $this->deviceB->id, now()->subDays(2));

        Sanctum::actingAs($this->deviceA);

        $response = $this->withHeaders([
            'X-DEVICE-UUID' => 'dev-a-uuid',
            'X-HARDWARE-SIGNATURE' => 'dev-a-sig',
        ])->getJson('http://api.sollu.test/v2/pos/transactions');

        $response->assertOk()
            ->assertHeader('X-API-Version', 'v2')
            ->assertJsonPath('data.meta.total', 2);

        $numbers = collect($response->json('data.transactions'))->pluck('transaction_number')->all();
        $this->assertEqualsCanonicalizing(['TRX/DEV-A/0001', 'TRX/DEV-A/0002'], $numbers);
    }

    public function test_it_filters_by_date_search_channel_status_and_paginates(): void
    {
        $targetDate = now()->subDays(10)->startOfDay()->addHours(14);
        $this->createSampleTx('TRX/OLD/0001', null, $this->deviceA->id, $targetDate, 'completed', 50000, 'pos');
        $this->createSampleTx('TRX/OLD/0002', null, $this->deviceA->id, $targetDate->copy()->addMinutes(15), 'void', 30000, 'pos');
        $this->createSampleTx('TRX/TODAY/0003', null, $this->deviceA->id, now(), 'completed', 75000, 'wholesale');

        Sanctum::actingAs($this->deviceA);
        $headers = [
            'X-DEVICE-UUID' => 'dev-a-uuid',
            'X-HARDWARE-SIGNATURE' => 'dev-a-sig',
        ];

        $dateStr = $targetDate->format('Y-m-d');
        $byDateAndStatus = $this->withHeaders($headers)
            ->getJson("http://api.sollu.test/v2/pos/transactions?date={$dateStr}&status=paid");

        $byDateAndStatus->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.transactions.0.transaction_number', 'TRX/OLD/0001');

        $paginated = $this->withHeaders($headers)
            ->getJson('http://api.sollu.test/v2/pos/transactions?per_page=2&page=1');

        $paginated->assertOk()
            ->assertJsonPath('data.meta.total', 3)
            ->assertJsonPath('data.meta.has_more', true)
            ->assertJsonCount(2, 'data.transactions');
    }

    public function test_single_device_outlet_recovers_legacy_transactions_without_device_id(): void
    {
        $this->deviceB->delete();
        $this->createSampleTx('TRX/LEGACY/0001', null, null, now()->subDays(20));

        Sanctum::actingAs($this->deviceA);

        $response = $this->withHeaders([
            'X-DEVICE-UUID' => 'dev-a-uuid',
            'X-HARDWARE-SIGNATURE' => 'dev-a-sig',
        ])->getJson('http://api.sollu.test/v2/pos/transactions');

        $response->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.transactions.0.transaction_number', 'TRX/LEGACY/0001');
    }

    public function test_it_filters_by_payment_method_id(): void
    {
        $qrisMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'name' => 'QRIS Test',
            'type' => 'qris',
            'is_active' => true,
        ]);

        $txCash = $this->createSampleTx('TRX/PM/0001', null, $this->deviceA->id, now(), 'completed', 50000);
        $txSplit = $this->createSampleTx('TRX/PM/0002', null, $this->deviceA->id, now(), 'completed', 80000);
        TransactionPayment::create([
            'transaction_id' => $txSplit->id,
            'payment_method_id' => $qrisMethod->id,
            'amount' => 30000,
            'change_amount' => 0,
            'payment_date' => now(),
        ]);

        Sanctum::actingAs($this->deviceA);
        $headers = [
            'X-DEVICE-UUID' => 'dev-a-uuid',
            'X-HARDWARE-SIGNATURE' => 'dev-a-sig',
        ];

        $qrisResponse = $this->withHeaders($headers)
            ->getJson("http://api.sollu.test/v2/pos/transactions?payment_method_id={$qrisMethod->id}");

        $qrisResponse->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.transactions.0.transaction_number', 'TRX/PM/0002');

        $cashResponse = $this->withHeaders($headers)
            ->getJson("http://api.sollu.test/v2/pos/transactions?payment_method_id={$this->cashMethod->id}");

        $cashResponse->assertOk()
            ->assertJsonPath('data.meta.total', 2);

        $this->assertNotNull($txCash->id);
    }
}
