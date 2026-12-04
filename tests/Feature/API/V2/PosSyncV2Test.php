<?php

declare(strict_types=1);

namespace Tests\Feature\API\V2;

use App\Enums\DeviceTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\ProductTypeEnum;
use App\Enums\PromotionStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Customer;
use App\Models\Master\PaymentMethod;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\Pos\PosSyncIdempotencyKey;
use App\Models\Pos\PosSyncLog;
use App\Models\Promotion\Promotion;
use App\Models\Sales\Shift;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Sales\ForceCloseShiftService;
use App\Services\Pos\PosDeviceAuthCacheService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosSyncV2Test extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Outlet $outlet;

    private OutletDevice $device;

    private User $cashier;

    private User $supervisor;

    private PaymentMethod $cashMethod;

    private InventoryItem $inventoryItem;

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
            'name' => 'Sync V2 Merchant',
            'owner_name' => 'Owner V2',
            'email' => 'sync_v2_'.uniqid().'@test.test',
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
            'name' => 'Outlet V2',
            'is_active' => true,
        ]);

        $this->device = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'POS V2 Terminal',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-v2-dev-001',
            'hardware_fingerprint' => 'pos-v2-sig-001',
            'is_active' => true,
        ]);
        app(PosDeviceAuthCacheService::class)->putDevice($this->device);

        setPermissionsTeamId($this->business->id);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'name' => 'Kasir V2',
            'email' => 'kasir_v2_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('112233'),
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($this->cashier->id);
        $this->cashier->givePermissionTo(PermissionEnum::TRANSACTION_CREATE->value);
        $this->cashier->givePermissionTo(PermissionEnum::TRANSACTION_VIEW->value);

        $this->supervisor = User::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'name' => 'Supervisor V2',
            'email' => 'spv_v2_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('998877'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);
        $this->outlet->users()->attach($this->supervisor->id);

        $this->cashMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'Tunai',
            'type' => 'cash',
            'is_active' => true,
        ]);
        $this->cashMethod->outlets()->attach($this->outlet->id);

        $uom = Uom::where('code', 'Pcs')->first()
            ?? Uom::first()
            ?? Uom::create(['code' => 'Pcs', 'name' => 'Pieces']);

        $this->inventoryItem = InventoryItem::create([
            'business_id' => $this->business->id,
            'name' => 'Teh Melati',
            'sku' => 'TEH-001',
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Teh Melati',
            'code' => 'TEH-001',
            'product_type' => ProductTypeEnum::BASIC->value,
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
        ]);
        $this->product->outlets()->attach($this->outlet->id, ['is_enabled' => true, 'is_available' => true]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->inventoryItem->id,
            'current_stock' => 10.0,
            'average_cost' => 5000,
            'last_cost' => 5000,
            'total_value' => 50000,
        ]);
    }

    private function posHeaders(): array
    {
        return [
            'X-DEVICE-UUID' => 'pos-v2-dev-001',
            'X-HARDWARE-SIGNATURE' => 'pos-v2-sig-001',
        ];
    }

    public function test_v2_push_processes_fifo_shift_and_transaction_with_idempotency_and_returns_balances(): void
    {
        Sanctum::actingAs($this->device);

        $shiftId = (string) Str::uuid();
        $txId = (string) Str::uuid();
        $offlineOccurredAt = now()->subHours(2)->toIso8601String();

        $payload = [
            'batch_id' => (string) Str::uuid(),
            'app_version' => '2.0.0',
            'operations' => [
                [
                    'idempotency_key' => 'op-shift-open-1',
                    'type' => 'shift.open',
                    'entity_id' => $shiftId,
                    'occurred_at' => now()->subHours(3)->toIso8601String(),
                    'payload' => [
                        'shift_id' => $shiftId,
                        'user_id' => $this->cashier->id,
                        'opening_cash' => 150000,
                    ],
                ],
                [
                    'idempotency_key' => 'op-tx-create-1',
                    'type' => 'transaction.create',
                    'entity_id' => $txId,
                    'occurred_at' => $offlineOccurredAt,
                    'payload' => [
                        'offline_id' => $txId,
                        'shift_id' => $shiftId,
                        'cashier_id' => $this->cashier->id,
                        'transaction_number' => 'POS-V2-0001',
                        'subtotal' => 20000,
                        'total' => 20000,
                        'status' => 'completed',
                        'payment_status' => 'paid',
                        'items' => [
                            [
                                'product_id' => $this->product->id,
                                'inventory_item_id' => $this->inventoryItem->id,
                                'product_name' => 'Teh Melati',
                                'price' => 10000,
                                'qty' => 2,
                                'subtotal' => 20000,
                            ],
                        ],
                        'payments' => [
                            [
                                'payment_method_id' => $this->cashMethod->id,
                                'amount' => 20000,
                                'change_amount' => 0,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', $payload);

        $response->assertOk()
            ->assertHeader('X-API-Version', 'v2')
            ->assertJsonPath('data.summary.applied', 2)
            ->assertJsonPath('data.summary.rejected', 0)
            ->assertJsonPath('data.updated_inventory_balances.0.inventory_item_id', $this->inventoryItem->id)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', 8);

        $this->assertDatabaseHas('shifts', ['id' => $shiftId, 'status' => 'open']);
        $this->assertDatabaseHas('transactions', ['id' => $txId, 'transaction_number' => 'POS-V2-0001']);
        $this->assertSame(2, PosSyncIdempotencyKey::count());
        $this->assertSame(0, PosSyncLog::count()); // Clean batch creates no noise log

        // Replay exact same payload → idempotent duplicate, stock MUST stay 8
        $replay = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', $payload);

        $replay->assertOk()
            ->assertJsonPath('data.summary.applied', 0)
            ->assertJsonPath('data.summary.duplicate', 2);

        $balance = InventoryBalance::where('inventory_item_id', $this->inventoryItem->id)->first();
        $this->assertEquals(8.0, (float) $balance->current_stock);
    }

    public function test_v2_push_isolates_partial_failures_and_logs_to_pos_sync_logs(): void
    {
        Sanctum::actingAs($this->device);

        $shiftId = (string) Str::uuid();
        $missingShiftId = (string) Str::uuid();

        $response = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'batch_id' => (string) Str::uuid(),
                'operations' => [
                    [
                        'idempotency_key' => 'op-valid-shift',
                        'type' => 'shift.open',
                        'entity_id' => $shiftId,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'shift_id' => $shiftId,
                            'user_id' => $this->cashier->id,
                            'opening_cash' => 50000,
                        ],
                    ],
                    [
                        'idempotency_key' => 'op-invalid-cashlog',
                        'type' => 'shift.cash_log',
                        'entity_id' => (string) Str::uuid(),
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'shift_id' => $missingShiftId, // does not exist → rejected
                            'type' => 'cash_in',
                            'amount' => 10000,
                        ],
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.summary.applied', 1)
            ->assertJsonPath('data.summary.rejected', 1)
            ->assertJsonPath('data.results.0.status', 'applied')
            ->assertJsonPath('data.results.1.status', 'rejected')
            ->assertJsonPath('data.results.1.error_code', 'VALIDATION_ERROR');

        // Valid shift was NOT rolled back by the sibling failure
        $this->assertDatabaseHas('shifts', ['id' => $shiftId]);
        $this->assertDatabaseHas('pos_sync_logs', [
            'outlet_id' => $this->outlet->id,
            'status' => 'partial',
            'applied_ops' => 1,
            'failed_ops' => 1,
        ]);
    }

    public function test_v2_push_force_accepts_negative_stock_and_records_anomaly_log(): void
    {
        Sanctum::actingAs($this->device);

        $txId = (string) Str::uuid();

        $response = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'batch_id' => (string) Str::uuid(),
                'operations' => [
                    [
                        'idempotency_key' => 'op-oversell-tx',
                        'type' => 'transaction.create',
                        'entity_id' => $txId,
                        'occurred_at' => now()->subMinutes(10)->toIso8601String(),
                        'payload' => [
                            'offline_id' => $txId,
                            'cashier_id' => $this->cashier->id,
                            'transaction_number' => 'POS-V2-OVER-1',
                            'subtotal' => 150000,
                            'total' => 150000,
                            'status' => 'completed',
                            'payment_status' => 'paid',
                            'items' => [
                                [
                                    'product_id' => $this->product->id,
                                    'inventory_item_id' => $this->inventoryItem->id,
                                    'product_name' => 'Teh Melati',
                                    'price' => 10000,
                                    'qty' => 15, // exceeds stock 10 → -5
                                    'subtotal' => 150000,
                                ],
                            ],
                            'payments' => [
                                [
                                    'payment_method_id' => $this->cashMethod->id,
                                    'amount' => 150000,
                                    'change_amount' => 0,
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.summary.applied', 1)
            ->assertJsonPath('data.summary.anomalies', 1)
            ->assertJsonPath('data.updated_inventory_balances.0.current_stock', -5);

        $this->assertDatabaseHas('pos_sync_logs', [
            'outlet_id' => $this->outlet->id,
            'status' => 'anomaly',
            'anomaly_count' => 1,
        ]);
    }

    public function test_v2_pull_supports_full_snapshot_and_complete_delta_with_server_cursor(): void
    {
        Sanctum::actingAs($this->device);

        // 1. Full pull
        $fullResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');

        $fullResp->assertOk()
            ->assertHeader('X-API-Version', 'v2')
            ->assertJsonPath('data.mode', 'full')
            ->assertJsonStructure([
                'data' => ['mode', 'server_cursor', 'snapshot'],
            ]);

        $cursor = (string) $fullResp->json('data.server_cursor');

        // 2. Create a new category after cursor
        $this->travel(5)->seconds();
        $category = ProductCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Minuman Dingin V2',
            'sort_order' => 1,
        ]);

        // 3. Delta pull picks up category & returns new cursor
        $deltaResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor).'&entities=category');

        $deltaResp->assertOk()
            ->assertJsonPath('data.mode', 'delta')
            ->assertJsonPath('data.changes.categories.0.id', $category->id);
    }

    public function test_v2_pull_complete_delta_without_entity_filter_includes_payment_methods_promos_customers_and_employees(): void
    {
        Sanctum::actingAs($this->device);

        $fullResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');

        $fullResp->assertOk();
        $cursor = (string) $fullResp->json('data.server_cursor');

        $this->travel(5)->seconds();

        $qrisMethod = PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'QRIS Static V2',
            'type' => 'qris',
            'qr_image_path' => 'payment_methods/qr_codes/test-qris.png',
            'is_active' => true,
        ]);

        $promo = Promotion::create([
            'business_id' => $this->business->id,
            'name' => 'Diskon V2',
            'application_mode' => 'automatic',
            'target_scope' => 'transaction',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'max_discount_amount' => 25000,
            'applies_to_all_outlets' => true,
            'status' => PromotionStatus::Active->value,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(7)->toDateString(),
            'created_by' => $this->supervisor->id,
        ]);

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Pelanggan V2',
            'phone' => '081299998888',
            'email' => 'pelanggan@test.test',
            'is_active' => true,
        ]);

        $newCashier = User::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'name' => 'Kasir Baru V2',
            'email' => 'kasir_baru_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'pin' => Hash::make('445566'),
            'email_verified_at' => now(),
        ]);
        $this->outlet->users()->attach($newCashier->id);

        $deltaResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor));

        $deltaResp->assertOk()
            ->assertJsonPath('data.mode', 'delta')
            ->assertJsonPath('data.changes.payment_methods.0.id', $qrisMethod->id)
            ->assertJsonPath('data.changes.promos.0.id', $promo->id)
            ->assertJsonPath('data.changes.customers.0.id', $customer->id)
            ->assertJsonPath('data.changes.employees.0.id', $newCashier->id);

        $pmPayload = $deltaResp->json('data.changes.payment_methods.0');
        $this->assertArrayHasKey('qr_image_url', $pmPayload);
        $this->assertArrayNotHasKey('qr_image_path', $pmPayload);
        $this->assertStringContainsString('payment_methods/qr_codes/test-qris.png', (string) $pmPayload['qr_image_url']);
    }

    public function test_push_records_outlet_device_and_cash_log_description_and_pull_restores_open_shift_graph(): void
    {
        Sanctum::actingAs($this->device);

        $shiftId = (string) Str::uuid();
        $cashLogId = (string) Str::uuid();
        $txId = (string) Str::uuid();

        // Device A pushes shift.open + shift.cash_in + transaction.create
        $pushResp = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'batch_id' => (string) Str::uuid(),
                'app_version' => '1.3.0',
                'operations' => [
                    [
                        'idempotency_key' => 'op-rec-shift-open',
                        'type' => 'shift.open',
                        'entity_id' => $shiftId,
                        'occurred_at' => now()->subMinutes(30)->toIso8601String(),
                        'payload' => [
                            'shift_id' => $shiftId,
                            'user_id' => $this->cashier->id,
                            'opening_cash' => 250000,
                            'shift_number' => '1',
                        ],
                    ],
                    [
                        'idempotency_key' => 'op-rec-cash-in',
                        'type' => 'shift.cash_log',
                        'entity_id' => $cashLogId,
                        'occurred_at' => now()->subMinutes(20)->toIso8601String(),
                        'payload' => [
                            'id' => $cashLogId,
                            'shift_id' => $shiftId,
                            'type' => 'cash_in',
                            'amount' => 50000,
                            'note' => 'Tambah modal receh',
                        ],
                    ],
                    [
                        'idempotency_key' => 'op-rec-tx-1',
                        'type' => 'transaction.create',
                        'entity_id' => $txId,
                        'occurred_at' => now()->subMinutes(10)->toIso8601String(),
                        'payload' => [
                            'offline_id' => $txId,
                            'shift_id' => $shiftId,
                            'cashier_id' => $this->cashier->id,
                            'transaction_number' => 'POS-REC-0001',
                            'subtotal' => 20000,
                            'total' => 20000,
                            'status' => 'completed',
                            'payment_status' => 'paid',
                            'items' => [
                                [
                                    'product_id' => $this->product->id,
                                    'inventory_item_id' => $this->inventoryItem->id,
                                    'product_name' => $this->product->name,
                                    'price' => 20000,
                                    'qty' => 1,
                                    'subtotal' => 20000,
                                ],
                            ],
                            'payments' => [
                                [
                                    'payment_method_id' => $this->cashMethod->id,
                                    'amount' => 20000,
                                    'change_amount' => 0,
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

        $pushResp->assertOk()
            ->assertJsonPath('data.summary.rejected', 0);

        $this->assertDatabaseHas('shifts', [
            'id' => $shiftId,
            'outlet_device_id' => $this->device->id,
            'status' => 'open',
        ]);
        $this->assertDatabaseHas('shift_cash_logs', [
            'id' => $cashLogId,
            'shift_id' => $shiftId,
            'description' => 'Tambah modal receh',
        ]);

        // Another device at the same outlet also has an open shift; it must NEVER bleed into Device A's recovery
        $deviceB = OutletDevice::create([
            'outlet_id' => $this->outlet->id,
            'device_name' => 'Kasir B',
            'device_type' => DeviceTypeEnum::POS_TERMINAL->value,
            'client_device_uuid' => 'pos-v2-dev-002',
            'hardware_fingerprint' => 'pos-v2-sig-002',
            'is_active' => true,
        ]);
        $shiftBId = (string) Str::uuid();
        Shift::create([
            'id' => $shiftBId,
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $deviceB->id,
            'user_id' => $this->supervisor->id,
            'shift_number' => '99',
            'opening_cash' => 100000,
            'status' => 'open',
        ]);

        // Simulate wipe/reinstall: Device A calls full pull
        $fullResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');

        $fullResp->assertOk()
            ->assertJsonPath('data.mode', 'full')
            ->assertJsonPath('data.snapshot.device.id', $this->device->id)
            ->assertJsonPath('data.snapshot.active_shift.id', $shiftId)
            ->assertJsonPath('data.snapshot.active_shift.outlet_device_id', $this->device->id)
            ->assertJsonPath('data.snapshot.active_shift.cash_logs.0.id', $cashLogId)
            ->assertJsonPath('data.snapshot.active_shift.cash_logs.0.note', 'Tambah modal receh')
            ->assertJsonPath('data.snapshot.active_shift.transactions.0.transaction_number', 'POS-REC-0001')
            ->assertJsonPath('data.snapshot.active_shift.transactions.0.cashier_id', $this->cashier->id);

        $cursor = (string) $fullResp->json('data.server_cursor');

        // Simulate local shift missing while cursor exists: delta pull with has_active_shift=0 recovers active_shift
        $recoverDeltaResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor).'&has_active_shift=0');

        $recoverDeltaResp->assertOk()
            ->assertJsonPath('data.mode', 'delta')
            ->assertJsonPath('data.changes.active_shift.id', $shiftId);

        // Close shift via V2 push and verify closed_by + last_closed_shift on next full pull
        $closeResp = $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'batch_id' => (string) Str::uuid(),
                'operations' => [
                    [
                        'idempotency_key' => 'op-rec-shift-close',
                        'type' => 'shift.close',
                        'entity_id' => $shiftId,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'shift_id' => $shiftId,
                            'user_id' => $this->cashier->id,
                            'closed_by' => $this->supervisor->id,
                            'closing_cash' => 320000,
                            'retained_cash' => 100000,
                            'deposited_cash' => 220000,
                        ],
                    ],
                ],
            ]);

        $closeResp->assertOk()
            ->assertJsonPath('data.summary.rejected', 0);

        $this->assertDatabaseHas('shifts', [
            'id' => $shiftId,
            'status' => 'closed',
            'closed_by' => $this->supervisor->id,
            'outlet_device_id' => $this->device->id,
        ]);

        $afterCloseFull = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');

        $afterCloseFull->assertOk()
            ->assertJsonPath('data.snapshot.active_shift', null)
            ->assertJsonPath('data.snapshot.last_closed_shift.id', $shiftId)
            ->assertJsonPath('data.snapshot.last_closed_shift.retained_cash', 100000);
    }

    public function test_delta_pull_returns_backoffice_force_closed_shift_status(): void
    {
        Sanctum::actingAs($this->device);

        $shift = Shift::create([
            'id' => (string) Str::uuid(),
            'outlet_id' => $this->outlet->id,
            'outlet_device_id' => $this->device->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-FORCE-01',
            'opening_cash' => 150000,
            'status' => 'open',
        ]);

        $initialPull = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $initialPull->assertOk();
        $cursor = (string) $initialPull->json('data.server_cursor');

        $this->travel(2)->seconds();

        app(ForceCloseShiftService::class)->forceClose(
            $shift,
            $this->supervisor,
            [
                'closing_cash' => 150000,
                'retained_cash' => 50000,
                'closing_note' => 'Tablet rusak tidak menyala',
            ]
        );

        $deltaResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor));

        $deltaResp->assertOk()
            ->assertJsonPath('data.mode', 'delta')
            ->assertJsonPath('data.changes.shifts.0.id', $shift->id)
            ->assertJsonPath('data.changes.shifts.0.status', 'closed')
            ->assertJsonPath('data.changes.shifts.0.closed_by', $this->supervisor->id);
    }
}
