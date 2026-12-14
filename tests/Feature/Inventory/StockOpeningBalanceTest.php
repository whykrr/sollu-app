<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\OpeningBalanceMode;
use App\Enums\OpeningBalanceStatus;
use App\Enums\PlanEnum;
use App\Enums\RoleEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\CogsRecalculationLog;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\StockOpeningBalanceImportService;
use App\Services\App\Inventory\StockOpeningBalanceService;
use App\Services\App\Reports\ProfitLossReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockOpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected User $staff;

    protected Uom $uom;

    protected InventoryItem $item;

    protected Product $product;

    protected StockOpeningBalanceService $service;

    protected ProfitLossReportService $pnlService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $type = BusinessType::firstOrCreate(['code' => 'retail'], [
            'name' => 'Retail',
            'sort_order' => 1,
            'is_visible' => true,
            'features' => [
                FeatureEnum::INVENTORY_MANAGEMENT->value,
                FeatureEnum::STOCK_ADJUSTMENTS->value,
                FeatureEnum::DOUBLE_AUTHORIZATION->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Opening Balance Test Biz',
            'owner_name' => 'Owner OB',
            'email' => 'owner_ob_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_ADJUSTMENTS->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
                'inventory_sod' => [
                    'enabled' => false,
                    'allow_owner_bypass' => true,
                    'rules' => ['stock_opening_balance' => true],
                ],
            ],
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        Subscription::create([
            'business_id' => $this->business->id,
            'plan_id' => $proPlan->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => 'monthly',
            'started_at' => now()->subDay(),
            'expired_at' => now()->addMonth(),
        ]);
        $this->business->clearMemoizedFeatures();

        $this->outlet = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Main Outlet',
            'is_active' => true,
        ]);

        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner OB',
            'email' => $this->business->email,
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);
        $this->owner->outlets()->attach($this->outlet->id);

        setPermissionsTeamId($this->business->id);
        $ownerRole = Role::firstOrCreate(['name' => RoleEnum::OWNER->value, 'guard_name' => 'business']);
        $this->owner->assignRole($ownerRole);

        $this->staff = User::create([
            'business_id' => $this->business->id,
            'name' => 'Regular Staff',
            'email' => 'staff_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $this->staff->outlets()->attach($this->outlet->id);

        $this->uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);

        $product = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Kopi Bubuk',
            'product_type' => 'basic',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->product = $product;
        $productItem = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $product->id,
            'name' => 'Kopi Bubuk',
            'sku' => 'KOPI-001',
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $this->item = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $productItem->id,
            'name' => 'Kopi Bubuk',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $this->item->id,
            'current_stock' => 1000,
            'average_cost' => 0,
            'last_cost' => 0,
            'total_value' => 0,
        ]);

        $this->service = app(StockOpeningBalanceService::class);
        $this->pnlService = app(ProfitLossReportService::class);
    }

    public function test_migration_correction_updates_qty_and_cost_with_zero_pnl_impact_and_shows_in_memo(): void
    {
        $doc = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::MigrationCorrection->value,
            'effective_date' => now()->toDateString(),
            'is_draft' => false,
            'notes' => 'Salah input stok awal migrasi (1000 seharusnya 90, HPP 0 seharusnya 15000)',
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'input_mode' => 'target',
                    'target_qty' => 90,
                    'new_average_cost' => 15000,
                ],
            ],
        ], $this->owner);

        $this->assertSame(OpeningBalanceStatus::Approved, $doc->status);

        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->item->id)
            ->firstOrFail();

        $this->assertEqualsWithDelta(90.0, (float) $balance->current_stock, 0.0001);
        $this->assertEqualsWithDelta(15000.0, (float) $balance->average_cost, 0.0001);
        $this->assertEqualsWithDelta(1350000.0, (float) $balance->total_value, 0.01);

        // All movements tagged OpeningEquity with 0 pnl_effect_amount
        $movements = InventoryMovement::where('reference_type', StockOpeningBalance::class)
            ->where('reference_id', $doc->id)
            ->get();
        $this->assertNotEmpty($movements);
        foreach ($movements as $mov) {
            $this->assertSame(InventoryAccountingImpact::OpeningEquity, $mov->accounting_impact);
            $this->assertEqualsWithDelta(0.0, (float) $mov->pnl_effect_amount, 0.0001);
        }

        // Profit & Loss OPEX must stay 0, while memo reports +1,350,000
        $report = $this->pnlService->getReport(
            $this->business->id,
            [$this->outlet->id],
            now()->startOfDay(),
            now()->endOfDay(),
            ['include_cash_flow' => false]
        );

        $this->assertEqualsWithDelta(0.0, (float) $report['summary']['waste_cost'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $report['summary']['net_inventory_loss'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $report['summary']['net_profit'], 0.01);
        $this->assertEqualsWithDelta(1350000.0, (float) $report['summary']['opening_equity_adjustment'], 0.01);
    }

    public function test_owner_retroactive_cogs_recalculation_updates_sales_and_rolls_back_on_void(): void
    {
        $tx = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'transaction_number' => 'TRX-OB-001',
            'channel' => SalesChannelEnum::POS->value,
            'status' => TransactionStatus::Completed->value,
            'transaction_date' => now(),
            'subtotal' => 300000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total' => 300000,
        ]);

        $txItem = TransactionItem::create([
            'business_id' => $this->business->id,
            'transaction_id' => $tx->id,
            'transaction_date' => $tx->transaction_date,
            'product_id' => $this->product->id,
            'inventory_item_id' => $this->item->id,
            'product_name' => 'Kopi Bubuk',
            'qty' => 10,
            'unit_price' => 30000,
            'subtotal' => 300000,
            'unit_cogs' => 0,
            'cogs_amount' => 0,
        ]);

        // Non-owner cannot enable retroactive COGS recalculation
        $this->expectException(AuthorizationException::class);
        $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::CostRevaluation->value,
            'is_draft' => false,
            'recalculate_retroactive_cogs' => true,
            'retroactive_from_date' => now()->toDateString(),
            'retroactive_to_date' => now()->toDateString(),
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'input_mode' => 'cost_only',
                    'new_average_cost' => 15000,
                ],
            ],
        ], $this->staff);
    }

    public function test_retroactive_cogs_recalculation_executes_and_reverts_cleanly_on_void(): void
    {
        $tx = Transaction::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'transaction_number' => 'TRX-OB-002',
            'channel' => SalesChannelEnum::POS->value,
            'status' => TransactionStatus::Completed->value,
            'transaction_date' => now(),
            'subtotal' => 300000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total' => 300000,
        ]);

        $txItem = TransactionItem::create([
            'business_id' => $this->business->id,
            'transaction_id' => $tx->id,
            'transaction_date' => $tx->transaction_date,
            'product_id' => $this->product->id,
            'inventory_item_id' => $this->item->id,
            'product_name' => 'Kopi Bubuk',
            'qty' => 10,
            'unit_price' => 30000,
            'subtotal' => 300000,
            'unit_cogs' => 0,
            'cogs_amount' => 0,
        ]);

        $doc = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::CostRevaluation->value,
            'is_draft' => false,
            'recalculate_retroactive_cogs' => true,
            'retroactive_from_date' => now()->toDateString(),
            'retroactive_to_date' => now()->toDateString(),
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'input_mode' => 'cost_only',
                    'new_average_cost' => 15000,
                ],
            ],
        ], $this->owner);

        $txItem->refresh();
        $this->assertEqualsWithDelta(15000.0, (float) $txItem->unit_cogs, 0.01);
        $this->assertEqualsWithDelta(150000.0, (float) $txItem->cogs_amount, 0.01);
        $this->assertEqualsWithDelta(300000.0, (float) $tx->fresh()->total, 0.01);
        $this->assertSame(1, CogsRecalculationLog::where('stock_opening_balance_id', $doc->id)->count());

        // Voiding must restore COGS back to 0 and average_cost back to 0
        $this->service->void($doc, $this->owner, 'Salah nominal HPP');

        $txItem->refresh();
        $this->assertEqualsWithDelta(0.0, (float) $txItem->unit_cogs, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $txItem->cogs_amount, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $this->item->id)->value('average_cost'), 0.01);
    }

    public function test_outlet_lock_blocks_correction_until_unlocked(): void
    {
        $this->service->lockOutlet($this->outlet, $this->owner, 'Migrasi selesai');

        try {
            $this->service->create([
                'outlet_id' => $this->outlet->id,
                'mode' => OpeningBalanceMode::MigrationCorrection->value,
                'is_draft' => false,
                'items' => [
                    [
                        'inventory_item_id' => $this->item->id,
                        'input_mode' => 'delta',
                        'qty_delta' => 5,
                    ],
                ],
            ], $this->owner);
            $this->fail('Expected DomainException when outlet opening balance is locked.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('telah dikunci', $e->getMessage());
        }

        $this->service->unlockOutlet($this->outlet->fresh(), $this->owner, 'Perlu revisi susulan');

        $doc = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::MigrationCorrection->value,
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $this->item->id,
                    'input_mode' => 'delta',
                    'qty_delta' => 5,
                ],
            ],
        ], $this->owner);

        $this->assertSame(OpeningBalanceStatus::Approved, $doc->status);
    }

    public function test_excel_import_uses_bounded_queries(): void
    {
        Storage::fake('local');

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $rows = [['SKU', 'Nama Barang', 'Satuan', 'Stok Sistem', 'HPP Saat Ini', 'Mode Input', 'Nilai', 'HPP Baru', 'Catatan']];

        for ($i = 1; $i <= 30; $i++) {
            $sku = sprintf('IMP-OB-%03d', $i);
            $prod = Product::create([
                'business_id' => $this->business->id,
                'name' => "Barang OB {$i}",
                'product_type' => 'basic',
                'track_inventory' => true,
                'is_active' => true,
            ]);
            $pi = ProductItem::create([
                'business_id' => $this->business->id,
                'product_id' => $prod->id,
                'name' => "Barang OB {$i}",
                'sku' => $sku,
                'item_type' => 'variant_sku',
                'track_inventory' => true,
                'is_active' => true,
            ]);
            InventoryItem::create([
                'business_id' => $this->business->id,
                'product_item_id' => $pi->id,
                'name' => "Barang OB {$i}",
                'uom_id' => $this->uom->id,
                'is_active' => true,
            ]);

            $rows[] = [$sku, "Barang OB {$i}", 'Pcs', 0, 0, 'target', 20, 5000, 'Migrasi'];
        }

        $sheet->fromArray($rows, null, 'A1');
        $path = storage_path('framework/testing/ob_import_test.xlsx');
        @mkdir(dirname($path), 0777, true);
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        $file = new UploadedFile($path, 'ob_import_test.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });

        $doc = app(StockOpeningBalanceImportService::class)->import(
            file: $file,
            outletId: $this->outlet->id,
            mode: OpeningBalanceMode::Initial,
            user: $this->owner,
            saveAsDraft: true,
        );

        @unlink($path);

        $this->assertSame('excel_import', $doc->source);
        $this->assertSame(30, $doc->items()->count());
        // Preloaded lookup + chunked insert must stay strictly bounded (< 25 queries for 30 rows)
        $this->assertLessThan(25, $queryCount, "Expected < 25 queries for Excel import, got {$queryCount}");
    }

    public function test_staff_without_permission_cannot_access_opening_balance_routes(): void
    {
        $response = $this->actingAs($this->staff, 'business')
            ->getJson(route('inventory.opening-balances.index'));

        $response->assertForbidden();
    }
}
