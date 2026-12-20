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
use App\Events\Pos\PosCatalogNudgeEvent;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Customer;
use App\Models\Master\ModifierGroup;
use App\Models\Master\ModifierOption;
use App\Models\Master\PaymentMethod;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductPrice;
use App\Models\Master\VariantGroup;
use App\Models\Master\VariantGroupOption;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\Pos\PosSyncIdempotencyKey;
use App\Models\Pos\PosSyncLog;
use App\Models\Promotion\Promotion;
use App\Models\Sales\Shift;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Master\ProductService;
use App\Services\App\Sales\ForceCloseShiftService;
use App\Services\Pos\PosDeviceAuthCacheService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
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
            ->assertJsonPath('data.results.1.error_code', 'DEPENDENCY_MISSING')
            ->assertJsonPath('data.results.1.retryable', true);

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

    public function test_product_update_uses_deterministic_price_ids_and_excludes_inactive_inventory_items(): void
    {
        Sanctum::actingAs($this->device);

        $productService = app(ProductService::class);
        $product = $productService->createProduct([
            'business_id' => $this->business->id,
            'name' => 'Milk Tea',
            'code' => 'PRD001',
            'barcode' => '899123456001',
            'product_type' => 'basic',
            'base_price' => 25000,
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $this->outlet->id, 'is_enabled' => true, 'is_available' => true],
            ],
        ]);

        // Add non-variant_sku (raw_material) item on an enabled product that must NEVER be pulled into POS product_items
        $rawProduct = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Bahan Baku Teh',
            'code' => 'RM-BASE-01',
            'product_type' => ProductTypeEnum::BASIC->value,
            'is_show' => false,
            'sellable' => false,
        ]);
        $rawProduct->outlets()->attach($this->outlet->id, ['is_enabled' => true, 'is_available' => true]);
        ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $rawProduct->id,
            'item_type' => 'raw_material',
            'name' => 'Bubuk Teh Mentah',
            'sku' => 'RM-TEH-01',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        // Initial full pull
        $fullResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');

        $fullResp->assertOk();
        $fullPrices = collect($fullResp->json('data.snapshot.product_prices'))
            ->where('product_id', $product->id)
            ->values();
        $this->assertTrue($fullPrices->contains('id', 'price-base-'.$product->id));
        $cursor = (string) $fullResp->json('data.server_cursor');

        $this->travel(2)->seconds();

        // Update product: change price & turn OFF track_inventory (so inventory_item.is_active becomes false)
        $productService->updateProduct($product->fresh(), [
            'name' => 'Milk Tea',
            'code' => 'PRD001',
            'barcode' => '899123456001',
            'base_price' => 27000,
            'track_inventory' => false,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $this->outlet->id, 'is_enabled' => true, 'is_available' => true],
            ],
        ]);

        $deltaResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor));

        $deltaResp->assertOk()->assertJsonPath('data.mode', 'delta');

        // 1. Deterministic price ID + no price-item-... for inactive inventory_item
        $deltaPrices = collect($deltaResp->json('data.changes.prices'))
            ->where('product_id', $product->id)
            ->values();
        $this->assertCount(1, $deltaPrices);
        $this->assertSame('price-base-'.$product->id, $deltaPrices[0]['id']);
        $this->assertEquals(27000.0, (float) $deltaPrices[0]['amount']);

        // 2. Delta product_items only includes variant_sku and carries full inventory_item attributes
        $deltaItems = collect($deltaResp->json('data.changes.product_items'))
            ->where('product_id', $product->id)
            ->values();
        $this->assertCount(1, $deltaItems);
        $this->assertSame('variant_sku', $deltaItems[0]['item_type']);
        $this->assertFalse((bool) $deltaItems[0]['track_inventory']);
        $this->assertSame('Milk Tea', $deltaItems[0]['inventory_item']['name']);
        $this->assertFalse((bool) $deltaItems[0]['inventory_item']['is_active']);
        $this->assertFalse(
            collect($deltaResp->json('data.changes.product_items'))->contains('sku', 'RM-TEH-01'),
            'Non-variant_sku items must be excluded from POS delta sync'
        );

        // 3. Subsequent full pull excludes inactive inventory_items (Option A)
        $fullAfterResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');

        $fullAfterResp->assertOk();
        $fullInvIds = collect($fullAfterResp->json('data.snapshot.inventory_items'))
            ->where('product_id', $product->id)
            ->all();
        $this->assertEmpty($fullInvIds);
    }

    public function test_delta_pull_detects_outlet_product_disable_reenable_and_variant_modifier_updates(): void
    {
        Sanctum::actingAs($this->device);

        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Boba Series',
            'code' => 'BOBA-01',
            'product_type' => ProductTypeEnum::BASIC->value,
            'has_variant' => true,
            'has_modifier' => true,
            'is_show' => true,
            'sellable' => true,
        ]);
        $product->outlets()->attach($this->outlet->id, ['is_enabled' => true, 'is_available' => true]);

        $vg = VariantGroup::create(['product_id' => $product->id, 'name' => 'Ukuran', 'sort_order' => 0]);
        $optReg = VariantGroupOption::create(['variant_group_id' => $vg->id, 'name' => 'Regular', 'sort_order' => 0]);
        $itemReg = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'item_type' => 'variant_sku',
            'name' => 'Boba Series - Regular',
            'variant_combination' => 'Regular',
            'sku' => 'BOBA-REG',
            'is_active' => true,
            'is_show' => true,
            'sellable' => true,
        ]);
        $itemReg->variantGroupOptions()->sync([$optReg->id]);

        $mg = ModifierGroup::create([
            'business_id' => $this->business->id,
            'name' => 'Topping',
            'selection_type' => 'multi',
            'max_select' => 2,
            'is_required' => false,
        ]);
        $mo = ModifierOption::create([
            'modifier_group_id' => $mg->id,
            'name' => 'Cheese Foam',
            'additional_price' => 5000,
        ]);
        $product->modifierGroups()->sync([$mg->id]);
        ProductPrice::create([
            'product_id' => $product->id,
            'product_item_id' => $itemReg->id,
            'amount' => 22000,
        ]);

        // Initial pull
        $initialResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $initialResp->assertOk();
        $cursor1 = (string) $initialResp->json('data.server_cursor');

        // 1. Disable product on this outlet via pivot sync (without changing products.updated_at)
        $this->travel(2)->seconds();
        $product->outlets()->sync([$this->outlet->id => ['is_enabled' => false, 'is_available' => false]]);

        $disableDelta = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor1));
        $disableDelta->assertOk()
            ->assertJsonPath('data.mode', 'delta');
        $this->assertContains($product->id, $disableDelta->json('data.deletions.product_ids'));
        $cursor2 = (string) $disableDelta->json('data.server_cursor');

        // 2. Re-enable product on outlet & add new variant option + modifier price update
        $this->travel(2)->seconds();
        $product->outlets()->sync([$this->outlet->id => ['is_enabled' => true, 'is_available' => true]]);
        $optLarge = VariantGroupOption::create(['variant_group_id' => $vg->id, 'name' => 'Large', 'sort_order' => 1]);
        $mo->update(['additional_price' => 6000]);

        $reenableDelta = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor2));

        $reenableDelta->assertOk()->assertJsonPath('data.mode', 'delta');
        $changes = $reenableDelta->json('data.changes');
        $this->assertTrue(collect($changes['products'])->contains('id', $product->id));
        $this->assertTrue(collect($changes['product_items'])->contains('id', $itemReg->id));
        $this->assertTrue(collect($changes['variant_groups'])->contains('id', $vg->id));
        $this->assertTrue(collect($changes['variant_group_options'])->contains('id', $optLarge->id));
        $this->assertTrue(collect($changes['product_item_variant_group_options'])->contains('variant_group_option_id', $optReg->id));
        $this->assertTrue(collect($changes['product_modifier_groups'])->contains('modifier_group_id', $mg->id));
        $this->assertTrue(collect($changes['modifier_groups'])->contains('id', $mg->id));
        $this->assertEquals(6000.0, (float) collect($changes['modifier_options'])->firstWhere('id', $mo->id)['additional_price']);
    }

    public function test_delta_pull_with_product_price_entity_omits_variant_and_modifier_keys(): void
    {
        Sanctum::actingAs($this->device);

        $fullResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $fullResp->assertOk();
        $cursor = (string) $fullResp->json('data.server_cursor');

        $this->travel(2)->seconds();
        ProductPrice::where('product_id', $this->product->id)->update(['amount' => 29000]);

        $priceDelta = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor).'&entities=product_price');

        $priceDelta->assertOk()
            ->assertJsonPath('data.mode', 'delta');
        $changes = $priceDelta->json('data.changes');
        $this->assertArrayHasKey('prices', $changes);
        $this->assertArrayNotHasKey('variant_groups', $changes);
        $this->assertArrayNotHasKey('variant_group_options', $changes);
        $this->assertArrayNotHasKey('product_item_variant_group_options', $changes);
        $this->assertArrayNotHasKey('product_modifier_groups', $changes);
        $this->assertArrayNotHasKey('modifier_groups', $changes);
        $this->assertArrayNotHasKey('modifier_options', $changes);
    }

    public function test_reenabled_product_delta_via_product_entity_includes_items_prices_and_stock_balance(): void
    {
        Sanctum::actingAs($this->device);

        $productService = app(ProductService::class);
        $trackedProduct = $productService->createProduct([
            'business_id' => $this->business->id,
            'user' => $this->supervisor,
            'name' => 'Matcha Latte',
            'code' => 'MTC-01',
            'product_type' => 'basic',
            'base_price' => 28000,
            'track_inventory' => true,
            'initial_stock' => 15,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $this->outlet->id, 'is_enabled' => true, 'is_available' => true],
            ],
        ]);
        $trackedItem = $trackedProduct->productItems()->firstOrFail();
        $trackedInv = $trackedItem->inventoryItem()->firstOrFail();

        $fullResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $fullResp->assertOk();
        $cursor1 = (string) $fullResp->json('data.server_cursor');

        // Disable outlet via partial outlets payload (must set is_enabled=false, not hard-detach)
        $this->travel(2)->seconds();
        $otherOutlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Kedua',
            'address' => 'Jl. Cabang 2',
            'phone' => '0812999888',
            'is_active' => true,
        ]);
        $productService->updateProduct($trackedProduct->fresh(), [
            'name' => 'Matcha Latte',
            'code' => 'MTC-01',
            'base_price' => 28000,
            'track_inventory' => true,
            'is_show' => true,
            'sellable' => true,
            'outlets' => [
                ['outlet_id' => $otherOutlet->id, 'is_enabled' => true, 'is_available' => true],
            ],
        ]);

        $this->assertDatabaseHas('outlet_product', [
            'outlet_id' => $this->outlet->id,
            'product_id' => $trackedProduct->id,
            'is_enabled' => false,
        ]);

        $disableResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor1).'&entities=product');
        $disableResp->assertOk();
        $this->assertContains($trackedProduct->id, $disableResp->json('data.deletions.product_ids'));
        $cursor2 = (string) $disableResp->json('data.server_cursor');

        // Re-enable without mutating inventory_balances.updated_at, then pull with entities=product
        $this->travel(2)->seconds();
        $trackedProduct->outlets()->syncWithoutDetaching([
            $this->outlet->id => ['is_enabled' => true, 'is_available' => true],
        ]);

        $reenableResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor2).'&entities=product');
        $reenableResp->assertOk();

        $changes = $reenableResp->json('data.changes');
        $this->assertTrue(collect($changes['products'])->contains('id', $trackedProduct->id));
        $this->assertTrue(collect($changes['product_items'])->contains('id', $trackedItem->id));
        $this->assertTrue(collect($changes['prices'])->contains('product_id', $trackedProduct->id));
        $balanceRow = collect($changes['inventory_balances'])->firstWhere('inventory_item_id', $trackedInv->id);
        $this->assertNotNull($balanceRow);
        $this->assertEquals(15.0, (float) $balanceRow['current_stock']);
    }

    public function test_pull_exposes_pos_discount_mode_setting_in_full_and_delta_sync(): void
    {
        Sanctum::actingAs($this->device, ['pos-client']);

        // Default full pull returns 'both'
        $fullResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $fullResp->assertOk();
        $this->assertEquals('both', $fullResp->json('data.snapshot.settings.pos_discount_mode'));
        $cursor = (string) $fullResp->json('data.server_cursor');

        // Update setting to 'fixed' and pull delta
        $this->travel(2)->seconds();
        OutletSetting::updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'category' => 'pos', 'key' => 'pos_discount_mode'],
            ['value' => 'fixed']
        );

        $deltaResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor).'&entities=setting');
        $deltaResp->assertOk();
        $this->assertEquals('fixed', $deltaResp->json('data.settings.settings.pos_discount_mode'));
    }

    public function test_delta_pull_returns_settings_when_subscription_mutated(): void
    {
        Sanctum::actingAs($this->device, ['pos-client']);

        $fullResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?full=1');
        $fullResp->assertOk();
        $cursor = (string) $fullResp->json('data.server_cursor');

        // Update subscription without touching businesses.updated_at or outlet_settings.updated_at
        $this->travel(2)->seconds();
        $subscription = Subscription::where('business_id', $this->business->id)->firstOrFail();
        $subscription->update(['expired_at' => now()->addMonths(2)]);

        // Normal delta pull (without explicit entities=setting) must still return settings
        $deltaResp = $this->withHeaders($this->posHeaders())
            ->getJson('http://api.sollu.test/v2/pos/sync/pull?cursor='.urlencode($cursor));
        $deltaResp->assertOk();
        $this->assertNotNull($deltaResp->json('data.settings.settings'));
        $this->assertIsArray($deltaResp->json('data.settings.settings.active_features'));
    }

    public function test_payment_method_mutation_dispatches_pos_nudge(): void
    {
        Event::fake([PosCatalogNudgeEvent::class]);

        PaymentMethod::create([
            'business_id' => $this->business->id,
            'name' => 'QRIS Baru',
            'type' => 'qris',
            'is_system' => false,
            'is_active' => true,
            'sort_order' => 10,
        ]);

        Event::assertDispatched(
            PosCatalogNudgeEvent::class,
            fn ($event) => $event->outletId === $this->outlet->id
                && in_array('payment_method', (array) $event->entityType, true)
        );
    }

    public function test_push_updates_and_deletes_shift_cash_log(): void
    {
        Sanctum::actingAs($this->device);

        $shiftId = (string) Str::uuid();
        $cashLogId = (string) Str::uuid();

        // 1. Open shift & create cash log
        $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'open-'.$shiftId,
                        'type' => 'shift.open',
                        'entity_id' => $shiftId,
                        'occurred_at' => now()->subMinutes(10)->toIso8601String(),
                        'payload' => [
                            'id' => $shiftId,
                            'user_id' => $this->cashier->id,
                            'opening_cash' => 100000,
                        ],
                    ],
                    [
                        'idempotency_key' => 'cashlog-create-'.$cashLogId,
                        'type' => 'shift.cash_log',
                        'entity_id' => $cashLogId,
                        'occurred_at' => now()->subMinutes(5)->toIso8601String(),
                        'payload' => [
                            'id' => $cashLogId,
                            'shift_id' => $shiftId,
                            'type' => 'cash_in',
                            'amount' => 50000,
                            'note' => 'Modal awal tambahan',
                        ],
                    ],
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('shift_cash_logs', [
            'id' => $cashLogId,
            'type' => 'cash_in',
            'amount' => 50000,
            'description' => 'Modal awal tambahan',
        ]);

        // 2. Update cash log
        $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'cashlog-upd-'.$cashLogId,
                        'type' => 'shift.cash_log.update',
                        'entity_id' => $cashLogId,
                        'occurred_at' => now()->subMinutes(2)->toIso8601String(),
                        'payload' => [
                            'id' => $cashLogId,
                            'shift_id' => $shiftId,
                            'type' => 'cash_out',
                            'amount' => 25000,
                            'note' => 'Koreksi beli galon',
                        ],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'applied');

        $this->assertDatabaseHas('shift_cash_logs', [
            'id' => $cashLogId,
            'type' => 'cash_out',
            'amount' => 25000,
            'description' => 'Koreksi beli galon',
        ]);

        // 3. Delete cash log
        $this->withHeaders($this->posHeaders())
            ->postJson('http://api.sollu.test/v2/pos/sync/push', [
                'operations' => [
                    [
                        'idempotency_key' => 'cashlog-del-'.$cashLogId,
                        'type' => 'shift.cash_log.delete',
                        'entity_id' => $cashLogId,
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'id' => $cashLogId,
                            'shift_id' => $shiftId,
                        ],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'applied');

        $this->assertDatabaseMissing('shift_cash_logs', [
            'id' => $cashLogId,
        ]);
    }
}
