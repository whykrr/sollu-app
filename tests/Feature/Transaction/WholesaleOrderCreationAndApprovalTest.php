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
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionTypeEnum;
use App\Events\Transaction\TransactionCompleted;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Feature;
use App\Models\Master\Customer;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WholesaleOrderCreationAndApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected User $staff;

    protected User $supervisor;

    protected Business $business;

    protected Outlet $outlet;

    protected Product $product;

    protected ProductItem $productItem;

    protected Customer $customer;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();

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

        $this->business = Business::create([
            'name' => 'Wholesale Maker Checker Merchant',
            'owner_name' => 'Merchant Owner',
            'email' => 'maker_checker_'.uniqid().'@test.com',
            'phone' => '081234567890',
            'status' => 'active',
            'business_type_id' => $type->id,
            'settings' => [],
        ]);

        $plan = SubscriptionPlan::firstOrCreate(
            ['code' => PlanEnum::PRO->value],
            [
                'name' => 'Paket Pro',
                'price_per_outlet' => 299000,
                'yearly_discount_percent' => 20,
                'is_active' => true,
                'is_public' => true,
            ]
        );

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
        $plan->systemFeatures()->syncWithoutDetaching([$invoiceDebtFeature->id]);

        Subscription::create([
            'business_id' => $this->business->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDay(),
            'expired_at' => now()->addMonth(),
        ]);
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Wholesale Branch Outlet',
        ]);

        // 1. Staff (Maker)
        $this->staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Staff Pembuat Pesanan',
            'email' => 'staff_maker_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $this->staff->outlets()->attach($this->outlet->id);

        // 2. Supervisor (Checker)
        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Supervisor Otorisasi',
            'email' => 'supervisor_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'pin' => bcrypt('123456'),
            'email_verified_at' => now(),
        ]);
        $this->supervisor->outlets()->attach($this->outlet->id);

        setPermissionsTeamId($this->business->id);

        // Permissions
        $permissions = [
            PermissionEnum::TRANSACTION_VIEW->value,
            PermissionEnum::TRANSACTION_CREATE->value,
            PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value,
        ];
        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
        }

        // Staff only has view & create (NO supervisor permission)
        $this->staff->givePermissionTo([
            PermissionEnum::TRANSACTION_VIEW->value,
            PermissionEnum::TRANSACTION_CREATE->value,
        ]);

        // Supervisor has all permissions including validation supervision
        $this->supervisor->givePermissionTo($permissions);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Distributor Grosir Jaya',
            'phone' => '081122334455',
        ]);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Semen Padang 50kg',
            'code' => 'SMP-50',
            'product_type' => ProductTypeEnum::BASIC,
            'has_variant' => false,
            'is_show' => true,
            'sellable' => true,
        ]);

        $this->productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $this->product->id,
            'name' => 'Semen Padang 50kg',
            'sku' => 'SMP-50',
            'item_type' => 'variant_sku',
            'is_show' => true,
            'sellable' => true,
            'is_active' => true,
        ]);
    }

    public function test_staff_creates_wholesale_order_with_price_below_cogs_as_pending_approval(): void
    {
        // COGS modal adalah 65.000, tapi harga jual di-override staf menjadi 50.000 (< COGS)
        $payload = [
            'outlet_id' => $this->outlet->id,
            'channel' => SalesChannelEnum::Wholesale->value,
            'transaction_date' => now()->toDateString(),
            'payment_term' => PaymentTermEnum::Credit->value,
            'payment_term_code' => 'net_30',
            'due_date' => now()->addDays(30)->toDateString(),
            'customer_id' => $this->customer->id,
            'notes' => 'Diskon khusus volume order besar di bawah HPP',
            'submit_for_approval' => true,
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'product_item_id' => $this->productItem->id,
                    'qty' => 100,
                    'price' => 50000,
                    'unit_cogs' => 65000,
                ],
            ],
        ];

        $response = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/sales", $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('message', 'Pesanan penjualan berhasil diajukan untuk persetujuan supervisor.');

        $transactionId = $response->json('data.id');
        $this->assertNotNull($transactionId);

        $transaction = Transaction::with('invoice')->find($transactionId);

        // Verifikasi status adalah pending_approval dan payment_status adalah unpaid
        $this->assertEquals(TransactionStatus::PendingApproval, $transaction->status);
        $this->assertEquals(TransactionPaymentStatus::Unpaid, $transaction->payment_status);

        // Verifikasi belum ada nomor faktur resmi yang diterbitkan
        $this->assertNull($transaction->invoice, 'Transaksi pending approval tidak boleh memiliki nomor faktur resmi sebelum disetujui');
    }

    public function test_supervisor_approves_pending_order_and_issues_invoice(): void
    {
        Event::fake([TransactionCompleted::class]);

        // Buat transaksi pending_approval terlebih dahulu oleh staf
        $transaction = Transaction::create([
            'outlet_id' => $this->outlet->id,
            'customer_id' => $this->customer->id,
            'channel' => SalesChannelEnum::Wholesale,
            'type' => TransactionTypeEnum::Invoice,
            'transaction_number' => 'TRX-TEMP-'.uniqid(),
            'transaction_date' => now(),
            'subtotal' => 5000000,
            'total' => 5000000,
            'balance_due' => 5000000,
            'status' => TransactionStatus::PendingApproval,
            'payment_status' => TransactionPaymentStatus::Unpaid,
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
        ]);

        // Login sebagai supervisor dan setujui transaksi
        $response = $this->actingAs($this->supervisor, 'business')
            ->postJson("http://{$this->appDomain}/transactions/sales/{$transaction->id}/approve");

        $response->assertOk();
        $response->assertJsonPath('message', 'Pesanan penjualan berhasil disetujui dan faktur resmi telah diterbitkan.');

        $transaction->refresh();

        // 1. Verifikasi status berubah menjadi completed
        $this->assertEquals(TransactionStatus::Completed, $transaction->status);

        // 2. Verifikasi nomor faktur resmi telah diterbitkan
        $this->assertNotNull($transaction->invoice);
        $this->assertNotEmpty($transaction->invoice->invoice_number);

        // 3. Verifikasi event TransactionCompleted terpicu
        Event::assertDispatched(TransactionCompleted::class, function ($event) use ($transaction) {
            return $event->transaction->id === $transaction->id;
        });
    }

    public function test_maker_cannot_approve_their_own_pending_order(): void
    {
        // Berikan izin supervisi sementara kepada staf untuk menguji proteksi SoD Maker-Checker
        $this->staff->givePermissionTo(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value);

        // Staf membuat transaksi pending approval
        $transaction = Transaction::create([
            'outlet_id' => $this->outlet->id,
            'customer_id' => $this->customer->id,
            'channel' => SalesChannelEnum::Wholesale,
            'type' => TransactionTypeEnum::Invoice,
            'transaction_number' => 'TRX-SOD-'.uniqid(),
            'transaction_date' => now(),
            'subtotal' => 5000000,
            'total' => 5000000,
            'balance_due' => 5000000,
            'status' => TransactionStatus::PendingApproval,
            'payment_status' => TransactionPaymentStatus::Unpaid,
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
        ]);

        // Staf mencoba menyetujui transaksinya sendiri
        $response = $this->actingAs($this->staff, 'business')
            ->postJson("http://{$this->appDomain}/transactions/sales/{$transaction->id}/approve");

        // Wajib mengembalikan 403 Forbidden karena pelanggaran SoD
        $response->assertStatus(403);
        $this->assertStringContainsString('Pelanggaran SoD', $response->json('message'));

        // Pastikan status transaksi TIDAK berubah
        $this->assertEquals(TransactionStatus::PendingApproval, $transaction->fresh()->status);
    }
}
