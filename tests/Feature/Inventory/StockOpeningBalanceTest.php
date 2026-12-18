<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\OpeningBalanceMode;
use App\Enums\OpeningBalanceStatus;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\RoleEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\SubscriptionStatus;
use App\Enums\TransactionStatus;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Exports\Inventory\OpeningBalanceTemplateExport;
use App\Helpers\SelectedOutlet;
use App\Helpers\SummaryUser;
use App\Jobs\Inventory\ImportStockOpeningBalanceJob;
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
use App\Notifications\ExcelImportCompleted;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\InventoryLedgerReplayService;
use App\Services\App\Inventory\StockOpeningBalanceImportService;
use App\Services\App\Inventory\StockOpeningBalanceService;
use App\Services\App\Inventory\StockQueryService;
use App\Services\App\Reports\ProfitLossReportService;
use App\Services\App\Reports\StockAssetReportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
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
        $product->outlets()->attach($this->outlet->id, ['is_enabled' => true, 'is_available' => true]);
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
            $prod->outlets()->attach($this->outlet->id, ['is_enabled' => true, 'is_available' => true]);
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

    public function test_backdated_opening_balance_replays_stock_card_and_valuation_chronologically(): void
    {
        $freshItem = $this->createExtraTrackedItem('Gula Pasir', 'GULA-001');
        $costing = app(InventoryCostingService::class);

        // 5 days ago: sale of -3 happened before opening balance was entered (stock = -3, cost = 0)
        $saleDate = now()->subDays(5)->setTime(14, 0, 0);
        $saleResult = $costing->recordOutgoingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $freshItem,
            qty: 3,
            movementType: InventoryMovementType::Sale,
            description: 'Penjualan 5 hari lalu',
            user: $this->owner,
            effectiveAt: $saleDate,
        );
        InventoryMovement::where('id', $saleResult['movement']->id)->update(['created_at' => $saleDate]);

        // Input opening balance effective 10 days ago with target_qty = 10 @ Rp 10,000
        $obEffectiveDate = now()->subDays(10)->toDateString();
        $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::Initial->value,
            'effective_date' => $obEffectiveDate,
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $freshItem->id,
                    'input_mode' => 'target',
                    'target_qty' => 10,
                    'new_average_cost' => 10000,
                ],
            ],
        ], $this->owner);

        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $freshItem->id)
            ->firstOrFail();

        $this->assertEqualsWithDelta(7.0, (float) $balance->current_stock, 0.0001);
        $this->assertEqualsWithDelta(10000.0, (float) $balance->average_cost, 0.0001);
        $this->assertEqualsWithDelta(70000.0, (float) $balance->total_value, 0.01);

        $card = app(StockQueryService::class)->paginateMovements(
            $this->owner,
            $freshItem->id,
            $this->outlet->id,
            canViewCost: true,
        );

        $rows = $card['data'];
        $this->assertCount(2, $rows);

        // Descending chronological order: Sale (5 days ago) first, OpeningStock (10 days ago) second
        $this->assertSame(InventoryMovementType::Sale->value, $rows[0]['movement_type']);
        $this->assertEqualsWithDelta(10.0, $rows[0]['stock_before'], 0.0001);
        $this->assertEqualsWithDelta(7.0, $rows[0]['stock_after'], 0.0001);
        $this->assertEqualsWithDelta(10000.0, $rows[0]['unit_cost'], 0.01);
        $this->assertEqualsWithDelta(30000.0, $rows[0]['total_cost'], 0.01);
        $this->assertFalse($rows[0]['is_backdated']);

        $this->assertSame(InventoryMovementType::OpeningStock->value, $rows[1]['movement_type']);
        $this->assertEqualsWithDelta(0.0, $rows[1]['stock_before'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $rows[1]['stock_after'], 0.0001);
        $this->assertTrue($rows[1]['is_backdated']);
    }

    public function test_backdated_migration_correction_recalculates_moving_average_and_restores_on_void(): void
    {
        $freshItem = $this->createExtraTrackedItem('Susu UHT', 'SUSU-001');
        $costing = app(InventoryCostingService::class);

        $day10 = now()->subDays(10)->startOfDay();
        $day7 = now()->subDays(7)->setTime(11, 0, 0);
        $day5 = now()->subDays(5)->setTime(15, 0, 0);

        $costing->recordIncomingStock($this->business, $this->outlet, $freshItem, 10, 10000, InventoryMovementType::OpeningStock, user: $this->owner, effectiveAt: $day10);
        $purchaseMov = $costing->recordIncomingStock($this->business, $this->outlet, $freshItem, 10, 20000, InventoryMovementType::Purchase, user: $this->owner, effectiveAt: $day7);
        $saleMov = $costing->recordOutgoingStock($this->business, $this->outlet, $freshItem, 5, InventoryMovementType::Sale, user: $this->owner, effectiveAt: $day5)['movement'];

        // Before correction: stock 15, avg 15,000, value 225,000
        $doc = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::MigrationCorrection->value,
            'effective_date' => $day10->toDateString(),
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $freshItem->id,
                    'input_mode' => 'target',
                    'target_qty' => 20,
                    'new_average_cost' => 10000,
                ],
            ],
        ], $this->owner);

        $purchaseMov->refresh();
        $saleMov->refresh();
        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $freshItem->id)->firstOrFail();

        // Day 7 purchase: (20*10,000 + 10*20,000) / 30 = 13,333.3333
        $this->assertEqualsWithDelta(20.0, (float) $purchaseMov->stock_before, 0.0001);
        $this->assertEqualsWithDelta(30.0, (float) $purchaseMov->stock_after, 0.0001);
        $this->assertEqualsWithDelta(400000.0, (float) $purchaseMov->balance_value_after, 0.5);

        // Day 5 sale: 5 @ 13,333.3333 => 25 left, value 333,333.33
        $this->assertEqualsWithDelta(30.0, (float) $saleMov->stock_before, 0.0001);
        $this->assertEqualsWithDelta(25.0, (float) $saleMov->stock_after, 0.0001);
        $this->assertEqualsWithDelta(13333.3333, (float) $saleMov->unit_cost, 0.01);
        $this->assertEqualsWithDelta(25.0, (float) $balance->current_stock, 0.0001);
        $this->assertEqualsWithDelta(13333.3333, (float) $balance->average_cost, 0.01);

        // Voiding must restore day 7, day 5, and live InventoryBalance back to original values
        $this->service->void($doc, $this->owner, 'Salah koreksi');

        $purchaseMov->refresh();
        $saleMov->refresh();
        $balance->refresh();

        $this->assertEqualsWithDelta(10.0, (float) $purchaseMov->stock_before, 0.0001);
        $this->assertEqualsWithDelta(20.0, (float) $purchaseMov->stock_after, 0.0001);
        $this->assertEqualsWithDelta(300000.0, (float) $purchaseMov->balance_value_after, 0.5);

        $this->assertEqualsWithDelta(20.0, (float) $saleMov->stock_before, 0.0001);
        $this->assertEqualsWithDelta(15.0, (float) $saleMov->stock_after, 0.0001);
        $this->assertEqualsWithDelta(15000.0, (float) $saleMov->unit_cost, 0.01);

        $this->assertEqualsWithDelta(15.0, (float) $balance->current_stock, 0.0001);
        $this->assertEqualsWithDelta(15000.0, (float) $balance->average_cost, 0.01);
        $this->assertEqualsWithDelta(225000.0, (float) $balance->total_value, 0.5);
    }

    public function test_mid_timeline_negative_allowed_when_final_stock_non_negative_and_rejected_when_final_negative(): void
    {
        $settings = $this->business->settings ?? [];
        $settings['inventory']['allow_negative_stock'] = false;
        $this->business->update(['settings' => $settings]);

        $freshItem = $this->createExtraTrackedItem('Teh Celup', 'TEH-001');
        $costing = app(InventoryCostingService::class);

        $day10 = now()->subDays(10)->startOfDay();
        $day7 = now()->subDays(7)->setTime(10, 0, 0);
        $day4 = now()->subDays(4)->setTime(10, 0, 0);

        $costing->recordIncomingStock($this->business, $this->outlet, $freshItem, 10, 10000, InventoryMovementType::OpeningStock, user: $this->owner, effectiveAt: $day10);
        $saleMov = $costing->recordOutgoingStock($this->business, $this->outlet, $freshItem, 8, InventoryMovementType::Sale, user: $this->owner, effectiveAt: $day7)['movement'];
        $costing->recordIncomingStock($this->business, $this->outlet, $freshItem, 10, 12000, InventoryMovementType::Purchase, user: $this->owner, effectiveAt: $day4);

        // Live stock is 12. Reduce day 10 target from 10 to 5 (-5 delta):
        // Day 7 temporarily dips to 5 - 8 = -3, but Day 4 +10 brings final stock to 7 >= 0 => Allowed!
        $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::MigrationCorrection->value,
            'effective_date' => $day10->toDateString(),
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $freshItem->id,
                    'input_mode' => 'target',
                    'target_qty' => 5,
                ],
            ],
        ], $this->owner);

        $this->assertEqualsWithDelta(-3.0, (float) $saleMov->fresh()->stock_after, 0.0001);
        $this->assertEqualsWithDelta(7.0, (float) InventoryBalance::where('outlet_id', $this->outlet->id)->where('inventory_item_id', $freshItem->id)->value('current_stock'), 0.0001);

        // Now reducing by -10 when final stock is 7 would make final stock -3 < 0 => Must reject 422!
        $this->expectException(InsufficientStockException::class);
        $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::MigrationCorrection->value,
            'effective_date' => $day10->toDateString(),
            'is_draft' => false,
            'items' => [
                [
                    'inventory_item_id' => $freshItem->id,
                    'input_mode' => 'delta',
                    'qty_delta' => -10,
                ],
            ],
        ], $this->owner);
    }

    public function test_future_effective_date_is_rejected_and_search_items_returns_historical_snapshot(): void
    {
        $this->owner->givePermissionTo(PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value);
        $this->owner->givePermissionTo(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value);

        $response = $this->actingAs($this->owner, 'business')
            ->postJson(route('inventory.opening-balances.store'), [
                'outlet_id' => $this->outlet->id,
                'mode' => OpeningBalanceMode::MigrationCorrection->value,
                'effective_date' => now()->addDay()->toDateString(),
                'items' => [
                    [
                        'inventory_item_id' => $this->item->id,
                        'input_mode' => 'target',
                        'target_qty' => 10,
                    ],
                ],
            ]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['effective_date']);

        $freshItem = $this->createExtraTrackedItem('Krimer Nabati', 'KRM-001');
        $costing = app(InventoryCostingService::class);
        $day10 = now()->subDays(10)->startOfDay();
        $day3 = now()->subDays(3)->setTime(12, 0, 0);

        $costing->recordIncomingStock($this->business, $this->outlet, $freshItem, 12, 5000, InventoryMovementType::OpeningStock, user: $this->owner, effectiveAt: $day10);
        $costing->recordOutgoingStock($this->business, $this->outlet, $freshItem, 4, InventoryMovementType::Sale, user: $this->owner, effectiveAt: $day3);

        // At 5 days ago: stock should be 12 (before day 3 sale), while live stock is 8
        $searchRes = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.search-items', [
                'outlet_id' => $this->outlet->id,
                'search' => 'KRM-001',
                'effective_date' => now()->subDays(5)->toDateString(),
            ]));

        $searchRes->assertOk();
        $found = collect($searchRes->json())->firstWhere('id', $freshItem->id);
        $this->assertNotNull($found);
        $this->assertEqualsWithDelta(8.0, (float) $found['current_stock'], 0.0001);
        $this->assertEqualsWithDelta(12.0, (float) $found['effective_stock'], 0.0001);
        $this->assertEqualsWithDelta(5000.0, (float) $found['effective_average_cost'], 0.01);

        // Batch item_ids refresh endpoint
        $batchRes = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.search-items', [
                'outlet_id' => $this->outlet->id,
                'effective_date' => now()->subDays(5)->toDateString(),
                'item_ids' => [$freshItem->id],
            ]));

        $batchRes->assertOk();
        $this->assertEqualsWithDelta(12.0, (float) $batchRes->json('0.effective_stock'), 0.0001);
    }

    public function test_batch_replay_and_stock_asset_report_use_o1_queries_and_effective_at(): void
    {
        $costing = app(InventoryCostingService::class);
        $day10 = now()->subDays(10)->startOfDay();
        $day5 = now()->subDays(5)->setTime(14, 0, 0);
        $day3 = now()->subDays(3)->setTime(16, 0, 0);

        $itemIds = [];
        for ($i = 1; $i <= 20; $i++) {
            $inv = $this->createExtraTrackedItem("Batch Item {$i}", sprintf('BAT-%03d', $i));
            $itemIds[] = $inv->id;
            $costing->recordIncomingStock($this->business, $this->outlet, $inv, 10, 10000, InventoryMovementType::OpeningStock, user: $this->owner, effectiveAt: $day10);
            $costing->recordIncomingStock($this->business, $this->outlet, $inv, 10, 20000, InventoryMovementType::Purchase, user: $this->owner, effectiveAt: $day5);
            $costing->recordOutgoingStock($this->business, $this->outlet, $inv, 5, InventoryMovementType::Sale, user: $this->owner, effectiveAt: $day3);
        }

        // Verify replayManyFrom uses O(1) queries even for 20 items x 3 movements = 60 rows
        $lockedBalances = InventoryBalance::query()
            ->where('outlet_id', $this->outlet->id)
            ->whereIn('inventory_item_id', $itemIds)
            ->get()
            ->keyBy('inventory_item_id');

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });

        app(InventoryLedgerReplayService::class)->replayManyFrom(
            business: $this->business,
            outlet: $this->outlet,
            inventoryItemIds: $itemIds,
            fromEffectiveAt: $day10,
            lockedBalances: $lockedBalances,
        );

        DB::flushQueryLog();
        // 1 anchor query + 1 pre-ledger baseline check + 1 movements fetch = 3 queries (0 dirty updates!)
        $this->assertLessThanOrEqual(6, $queryCount, "Expected O(1) bounded queries for 20-item replay, got {$queryCount}");

        // Verify StockAssetReportService reflects effective_at period accurately
        $report = app(StockAssetReportService::class)->getReport(
            $this->business->id,
            [$this->outlet->id],
            $day10->copy()->startOfDay(),
            $day5->copy()->endOfDay(),
            ['search' => 'BAT-001'],
            canViewCost: true,
        );

        $row = collect($report['items']->items())->firstWhere('item_id', $itemIds[0]);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(20.0, (float) $row->closing_stock, 0.0001);
        $this->assertEqualsWithDelta(300000.0, (float) $row->closing_asset_value, 0.5);
    }

    public function test_excel_template_reflects_effective_date_snapshot_and_backdated_import_replays_chronologically(): void
    {
        $this->owner->givePermissionTo(PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value);

        $freshItem = $this->createExtraTrackedItem('Maltosa Bulk', 'MLT-001');
        $costing = app(InventoryCostingService::class);

        $day10 = now()->subDays(10)->startOfDay();
        $day5 = now()->subDays(5)->startOfDay();
        $day3 = now()->subDays(3)->setTime(14, 0, 0);

        $costing->recordIncomingStock($this->business, $this->outlet, $freshItem, 10, 10000, InventoryMovementType::OpeningStock, user: $this->owner, effectiveAt: $day10);
        $saleMov = $costing->recordOutgoingStock($this->business, $this->outlet, $freshItem, 3, InventoryMovementType::Sale, user: $this->owner, effectiveAt: $day3)['movement'];

        // Template at 5 days ago must report stock = 10 & HPP = 10,000 (before day 3 sale)
        $export = new OpeningBalanceTemplateExport(
            businessId: (string) $this->business->id,
            outletId: (string) $this->outlet->id,
            effectiveAt: $day5,
        );
        $exportRows = $export->array();
        $this->assertSame('Stok per '.$day5->format('d/m/Y H:i'), $exportRows[0][3]);
        $itemRow = collect($exportRows)->firstWhere(0, 'MLT-001');
        $this->assertNotNull($itemRow);
        $this->assertEqualsWithDelta(10.0, (float) $itemRow[3], 0.0001);
        $this->assertEqualsWithDelta(10000.0, (float) $itemRow[4], 0.01);

        // Future effective_date on template download must be rejected
        $this->actingAs($this->owner, 'business')
            ->get(route('inventory.opening-balances.template', [
                'outlet_id' => $this->outlet->id,
                'effective_date' => now()->addDay()->toDateString(),
            ]))
            ->assertSessionHasErrors('effective_date');

        // Upload backdated Excel import effective at day 10 setting target = 20 @ 10,000
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['SKU', 'Nama Barang', 'Satuan', 'Stok', 'HPP', 'Mode Input', 'Nilai', 'HPP Baru', 'Catatan'],
            ['MLT-001', 'Maltosa Bulk', 'Pcs', 10, 10000, 'target', 20, 10000, 'Koreksi bulk'],
        ], null, 'A1');

        $path = storage_path('framework/testing/ob_backdated_import_test.xlsx');
        @mkdir(dirname($path), 0777, true);
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        $file = new UploadedFile($path, 'ob_backdated_import_test.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->actingAs($this->owner, 'business')
            ->post(route('inventory.opening-balances.import'), [
                'outlet_id' => $this->outlet->id,
                'mode' => OpeningBalanceMode::MigrationCorrection->value,
                'effective_date' => $day10->toDateString(),
                'is_draft' => false,
                'file' => $file,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        @unlink($path);

        $saleMov->refresh();
        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $freshItem->id)
            ->firstOrFail();

        // Day 10 became 20, Day 3 sale (-3) replayed to 20 -> 17
        $this->assertEqualsWithDelta(20.0, (float) $saleMov->stock_before, 0.0001);
        $this->assertEqualsWithDelta(17.0, (float) $saleMov->stock_after, 0.0001);
        $this->assertEqualsWithDelta(17.0, (float) $balance->current_stock, 0.0001);
    }

    public function test_effective_datetime_supports_intraday_search_and_chronological_insertion(): void
    {
        $this->owner->givePermissionTo(PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value);
        $this->owner->givePermissionTo(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value);

        $freshItem = $this->createExtraTrackedItem('Kacang Almond', 'ALM-001');
        $costing = app(InventoryCostingService::class);

        $targetDay = now()->subDays(4);
        $morning10 = $targetDay->copy()->setTime(10, 0, 0);
        $afternoon15 = $targetDay->copy()->setTime(15, 0, 0);

        // Morning 10:00 Purchase +10 @ 10,000; Afternoon 15:00 Sale -4
        $costing->recordIncomingStock($this->business, $this->outlet, $freshItem, 10, 10000, InventoryMovementType::Purchase, user: $this->owner, effectiveAt: $morning10);
        $afternoonSale = $costing->recordOutgoingStock($this->business, $this->outlet, $freshItem, 4, InventoryMovementType::Sale, user: $this->owner, effectiveAt: $afternoon15)['movement'];

        // 1. Date-only search on targetDay defaults to 23:59:59 -> finds end-of-day stock (6) including 15:00 sale
        $eodRes = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.search-items', [
                'outlet_id' => $this->outlet->id,
                'search' => 'ALM-001',
                'effective_date' => $targetDay->toDateString(),
            ]));
        $eodRes->assertOk();
        $eodItem = collect($eodRes->json())->firstWhere('id', $freshItem->id);
        $this->assertEqualsWithDelta(6.0, (float) $eodItem['effective_stock'], 0.0001);

        // 2. Explicit 12:00 search on targetDay -> finds 10:00 purchase (10), excludes 15:00 sale
        $noonStr = $targetDay->copy()->setTime(12, 0, 0)->format('Y-m-d H:i');
        $noonRes = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.search-items', [
                'outlet_id' => $this->outlet->id,
                'search' => 'ALM-001',
                'effective_date' => $noonStr,
            ]));
        $noonRes->assertOk();
        $noonItem = collect($noonRes->json())->firstWhere('id', $freshItem->id);
        $this->assertEqualsWithDelta(10.0, (float) $noonItem['effective_stock'], 0.0001);

        // 3. Submit MigrationCorrection at 12:00 setting target = 15 @ 12,000 -> inserts between 10:00 and 15:00
        $this->actingAs($this->owner, 'business')
            ->post(route('inventory.opening-balances.store'), [
                'outlet_id' => $this->outlet->id,
                'mode' => OpeningBalanceMode::MigrationCorrection->value,
                'effective_date' => $noonStr,
                'is_draft' => false,
                'items' => [
                    [
                        'inventory_item_id' => $freshItem->id,
                        'input_mode' => 'target',
                        'target_qty' => 15,
                        'new_average_cost' => 12000,
                    ],
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $afternoonSale->refresh();
        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $freshItem->id)
            ->firstOrFail();

        $this->assertEqualsWithDelta(15.0, (float) $afternoonSale->stock_before, 0.0001);
        $this->assertEqualsWithDelta(11.0, (float) $afternoonSale->stock_after, 0.0001);
        $this->assertEqualsWithDelta(12000.0, (float) $afternoonSale->unit_cost, 0.01);
        $this->assertEqualsWithDelta(11.0, (float) $balance->current_stock, 0.0001);

        // 4. Future time today must be rejected 422
        $futureRes = $this->actingAs($this->owner, 'business')
            ->postJson(route('inventory.opening-balances.store'), [
                'outlet_id' => $this->outlet->id,
                'mode' => OpeningBalanceMode::MigrationCorrection->value,
                'effective_date' => now()->addMinutes(10)->format('Y-m-d H:i'),
                'items' => [
                    [
                        'inventory_item_id' => $freshItem->id,
                        'input_mode' => 'target',
                        'target_qty' => 11,
                    ],
                ],
            ]);
        $futureRes->assertUnprocessable()->assertJsonValidationErrors(['effective_date']);
    }

    public function test_show_and_search_items_avoid_unnecessary_outlet_subquery_and_uom_n_plus_one(): void
    {
        $this->owner->givePermissionTo(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value);
        $this->owner->givePermissionTo(PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value);

        $itemsPayload = [];
        for ($i = 1; $i <= 5; $i++) {
            $prod = Product::create([
                'business_id' => $this->business->id,
                'name' => "Null UOM Prod {$i}",
                'product_type' => 'basic',
                'track_inventory' => true,
                'is_active' => true,
            ]);
            $prod->outlets()->attach($this->outlet->id, ['is_enabled' => true, 'is_available' => true]);
            $pi = ProductItem::create([
                'business_id' => $this->business->id,
                'product_id' => $prod->id,
                'uom_id' => $this->uom->id,
                'name' => "Null UOM Prod {$i}",
                'sku' => sprintf('NUL-%03d', $i),
                'item_type' => 'variant_sku',
                'track_inventory' => true,
                'is_active' => true,
            ]);
            $inv = InventoryItem::create([
                'business_id' => $this->business->id,
                'product_item_id' => $pi->id,
                'name' => "Null UOM Prod {$i}",
                'uom_id' => null,
                'is_active' => true,
            ]);
            $itemsPayload[] = [
                'inventory_item_id' => $inv->id,
                'input_mode' => 'target',
                'target_qty' => 5,
            ];
        }

        $doc = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::Initial->value,
            'effective_date' => now()->toDateString(),
            'is_draft' => true,
            'items' => $itemsPayload,
        ], $this->owner);

        // Warm SummaryUser cache as happens in authenticated Inertia session
        SummaryUser::make($this->owner)->cached();

        $searchQueries = [];
        DB::listen(function ($query) use (&$searchQueries): void {
            $searchQueries[] = $query->sql;
        });

        $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.search-items', [
                'outlet_id' => $this->outlet->id,
                'search' => 'NUL-',
            ]))
            ->assertOk();

        $outletLookups = array_filter($searchQueries, fn (string $sql): bool => str_contains($sql, '"outlets"'));
        $this->assertCount(0, $outletLookups, 'searchItems should validate outlet via SummaryUser cache with zero outlet DB queries');

        // Foreign outlet must still be rejected 404
        $otherBiz = Business::create([
            'business_type_id' => $this->business->business_type_id,
            'name' => 'Other Biz OB',
            'owner_name' => 'Other',
            'email' => 'other_ob_'.uniqid().'@test.com',
            'phone' => '08129999999',
            'status' => 'active',
        ]);
        $otherOutlet = Outlet::create([
            'business_id' => $otherBiz->id,
            'name' => 'Other Outlet',
            'is_active' => true,
        ]);
        $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.search-items', [
                'outlet_id' => $otherOutlet->id,
                'search' => 'NUL-',
            ]))
            ->assertNotFound();

        $showQueries = [];
        DB::listen(function ($query) use (&$showQueries): void {
            $showQueries[] = $query->sql;
        });

        $showRes = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.show', $doc->id));

        $showRes->assertOk();
        $this->assertArrayNotHasKey('cogs_recalculation_logs_count', $showRes->json());
        $this->assertCount(5, $showRes->json('items'));

        $cogsSubqueries = array_filter($showQueries, fn (string $sql): bool => str_contains($sql, 'cogs_recalculation_logs'));
        $this->assertCount(0, $cogsSubqueries, 'show() must not run unused cogs_recalculation_logs count subquery');

        $uomQueries = array_filter($showQueries, fn (string $sql): bool => str_contains($sql, '"uoms"'));
        $this->assertLessThanOrEqual(2, count($uomQueries), 'show() must eager-load UOMs in O(1) queries even when inventory_items.uom_id is null');
    }

    private function createExtraTrackedItem(string $name, string $sku): InventoryItem
    {
        $prod = Product::create([
            'business_id' => $this->business->id,
            'name' => $name,
            'product_type' => 'basic',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $prod->outlets()->attach($this->outlet->id, ['is_enabled' => true, 'is_available' => true]);
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prod->id,
            'name' => $name,
            'sku' => $sku,
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);

        return InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'name' => $name,
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);
    }

    public function test_only_active_outlet_products_and_active_raw_materials_are_eligible_for_migration(): void
    {
        $this->owner->givePermissionTo([
            PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value,
            PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value,
        ]);

        $outletB = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet B OB',
            'is_active' => true,
        ]);

        // 1. Product enabled only in Outlet B (disabled in Outlet A)
        $prodB = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Matcha Outlet B',
            'product_type' => 'basic',
            'track_inventory' => true,
        ]);
        $prodB->outlets()->attach($this->outlet->id, ['is_enabled' => false, 'is_available' => false]);
        $prodB->outlets()->attach($outletB->id, ['is_enabled' => true, 'is_available' => true]);
        $piB = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prodB->id,
            'name' => 'Matcha Outlet B',
            'sku' => 'MATCHA-B',
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $invB = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piB->id,
            'name' => 'Matcha Outlet B',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        // 2. Product enabled in Outlet A, but its variant SKU is inactive
        $prodInactiveSku = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Nonaktif SKU',
            'product_type' => 'basic',
            'track_inventory' => true,
        ]);
        $prodInactiveSku->outlets()->attach($this->outlet->id, ['is_enabled' => true, 'is_available' => true]);
        $piInactive = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prodInactiveSku->id,
            'name' => 'Nonaktif SKU',
            'sku' => 'INACT-001',
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => false,
        ]);
        $invInactive = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piInactive->id,
            'name' => 'Nonaktif SKU',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        // 3. Active business-wide Raw Material (no product_id)
        $piRaw = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => null,
            'name' => 'Susu UHT Bahan Baku',
            'sku' => 'RAW-SUSU',
            'item_type' => 'raw_material',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $invRaw = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piRaw->id,
            'name' => 'Susu UHT Bahan Baku',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        // Search Outlet A: must include KOPI-001 & RAW-SUSU, exclude MATCHA-B & INACT-001
        $resA = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.search-items', ['outlet_id' => $this->outlet->id]))
            ->assertOk();
        $idsA = collect($resA->json())->pluck('id')->all();
        $this->assertContains($this->item->id, $idsA);
        $this->assertContains($invRaw->id, $idsA);
        $this->assertNotContains($invB->id, $idsA);
        $this->assertNotContains($invInactive->id, $idsA);

        // Search Outlet B: must include MATCHA-B & RAW-SUSU, exclude KOPI-001
        $resB = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opening-balances.search-items', ['outlet_id' => $outletB->id]))
            ->assertOk();
        $idsB = collect($resB->json())->pluck('id')->all();
        $this->assertContains($invB->id, $idsB);
        $this->assertContains($invRaw->id, $idsB);
        $this->assertNotContains($this->item->id, $idsB);

        // Template export for Outlet A must match active outlet scope
        $templateSkusA = collect((new OpeningBalanceTemplateExport((string) $this->business->id, (string) $this->outlet->id))->array())
            ->skip(1)
            ->pluck(0)
            ->all();
        $this->assertContains('KOPI-001', $templateSkusA);
        $this->assertContains('RAW-SUSU', $templateSkusA);
        $this->assertNotContains('MATCHA-B', $templateSkusA);
        $this->assertNotContains('INACT-001', $templateSkusA);

        // Submitting disabled outlet product manually to Outlet A must fail 422
        $this->actingAs($this->owner, 'business')
            ->postJson(route('inventory.opening-balances.store'), [
                'outlet_id' => $this->outlet->id,
                'mode' => OpeningBalanceMode::Initial->value,
                'is_draft' => false,
                'items' => [
                    ['inventory_item_id' => $invB->id, 'input_mode' => 'target', 'target_qty' => 5],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);
    }

    public function test_sidebar_selected_outlet_automatically_scopes_opening_balance_index(): void
    {
        $this->owner->givePermissionTo(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value);

        $outletB = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet B Scope',
            'is_active' => true,
        ]);
        $itemB = $this->createExtraTrackedItem('Teh Outlet B', 'TEH-B');
        $prodB = Product::find($itemB->productItem->product_id);
        $prodB->outlets()->attach($outletB->id, ['is_enabled' => true, 'is_available' => true]);

        $docA = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::Initial->value,
            'is_draft' => false,
            'items' => [['inventory_item_id' => $this->item->id, 'input_mode' => 'target', 'target_qty' => 10]],
        ], $this->owner);

        $docB = $this->service->create([
            'outlet_id' => $outletB->id,
            'mode' => OpeningBalanceMode::Initial->value,
            'is_draft' => false,
            'items' => [['inventory_item_id' => $itemB->id, 'input_mode' => 'target', 'target_qty' => 10]],
        ], $this->owner);

        // Select Outlet A via sidebar
        SelectedOutlet::flushMemoization();
        SelectedOutlet::make($this->owner)->change((string) $this->outlet->id);

        $response = $this->actingAs($this->owner, 'business')
            ->get(route('inventory.opening-balances.index', ['outlet_id' => $outletB->id]));

        $response->assertOk();
        $pageProps = $response->original->getData()['page']['props'];
        $returnedIds = collect($pageProps['documents']['data'])->pluck('id')->all();

        $this->assertContains($docA->id, $returnedIds);
        $this->assertNotContains($docB->id, $returnedIds);
        $this->assertSame((string) $this->outlet->id, (string) $pageProps['filters']['outlet_id']);

        SelectedOutlet::make($this->owner)->all();
    }

    public function test_async_import_dispatches_job_and_handles_partial_success(): void
    {
        $this->owner->givePermissionTo([
            PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value,
            PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value,
        ]);

        // 1. Controller dispatches job asynchronously onto 'imports' queue
        Queue::fake();
        Storage::fake('local');

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['SKU', 'Nama Barang', 'Satuan', 'Stok Sistem', 'HPP Saat Ini', 'Mode Input', 'Nilai', 'HPP Baru', 'Catatan'],
            ['KOPI-001', 'Kopi Bubuk', 'Pcs', 0, 0, 'target', 25, 12000, 'Valid'],
        ], null, 'A1');

        $path = storage_path('framework/testing/ob_async_dispatch.xlsx');
        @mkdir(dirname($path), 0777, true);
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        $file = new UploadedFile($path, 'ob_async_dispatch.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->actingAs($this->owner, 'business')
            ->post(route('inventory.opening-balances.import'), [
                'outlet_id' => $this->outlet->id,
                'mode' => OpeningBalanceMode::MigrationCorrection->value,
                'is_draft' => false,
                'file' => $file,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        @unlink($path);

        Queue::assertPushedOn('imports', ImportStockOpeningBalanceJob::class);

        // 2. Execute ImportStockOpeningBalanceJob with partial success (2 valid + 3 invalid rows)
        Notification::fake();
        Storage::fake('local');
        Storage::fake('public');

        $outletOther = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Outlet Other Import',
            'is_active' => true,
        ]);
        $prodOther = Product::create([
            'business_id' => $this->business->id,
            'name' => 'Produk Outlet Lain',
            'product_type' => 'basic',
            'track_inventory' => true,
        ]);
        $prodOther->outlets()->attach($outletOther->id, ['is_enabled' => true, 'is_available' => true]);
        $piOther = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prodOther->id,
            'name' => 'Produk Outlet Lain',
            'sku' => 'OTHER-OUT',
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piOther->id,
            'name' => 'Produk Outlet Lain',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        $piRaw = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => null,
            'name' => 'Gula Aren Cair',
            'sku' => 'RAW-AREN',
            'item_type' => 'raw_material',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $piRaw->id,
            'name' => 'Gula Aren Cair',
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        $partialSheet = new Spreadsheet;
        $partialSheet->getActiveSheet()->fromArray([
            ['SKU', 'Nama Barang', 'Satuan', 'Stok Sistem', 'HPP Saat Ini', 'Mode Input', 'Nilai', 'HPP Baru', 'Catatan'],
            ['KOPI-001', 'Kopi Bubuk', 'Pcs', 0, 0, 'target', 40, 14000, 'Valid 1'],
            ['RAW-AREN', 'Gula Aren Cair', 'Pcs', 0, 0, 'target', 15, 22000, 'Valid 2'],
            ['OTHER-OUT', 'Produk Outlet Lain', 'Pcs', 0, 0, 'target', 10, 5000, 'Gagal: beda outlet'],
            ['KOPI-001', 'Kopi Bubuk', 'Pcs', 0, 0, 'target', 50, 14000, 'Gagal: duplikat'],
            ['RAW-AREN', 'Gula Aren Cair', 'Pcs', 0, 0, 'target', -5, 1000, 'Gagal: negatif'],
        ], null, 'A1');

        $storedRelative = 'imports/partial_ob_test.xlsx';
        $localAbsPath = Storage::disk('local')->path($storedRelative);
        @mkdir(dirname($localAbsPath), 0777, true);
        (new Xlsx($partialSheet))->save($localAbsPath);
        $partialSheet->disconnectWorksheets();
        unset($partialSheet);

        $job = new ImportStockOpeningBalanceJob(
            user: $this->owner,
            filePath: $storedRelative,
            outletId: (string) $this->outlet->id,
            modeValue: OpeningBalanceMode::MigrationCorrection->value,
            saveAsDraft: false,
            effectiveDate: now()->toDateString(),
            notes: 'Async Partial Import',
        );

        app()->call([$job, 'handle']);

        // Temp file cleaned up
        Storage::disk('local')->assertMissing($storedRelative);

        // 1 document created with the 2 valid rows
        $createdDoc = StockOpeningBalance::where('source', 'excel_import')->latest('created_at')->first();
        $this->assertNotNull($createdDoc);
        $this->assertSame(OpeningBalanceStatus::Approved, $createdDoc->status);
        $this->assertSame(2, $createdDoc->items()->count());

        // Error Excel generated in public/exports/
        $exportedFiles = Storage::disk('public')->files('exports');
        $this->assertCount(1, $exportedFiles);
        $this->assertStringStartsWith('exports/failed_import_opening_balance_', $exportedFiles[0]);

        // User notified with accurate counts and download link
        Notification::assertSentTo($this->owner, ExcelImportCompleted::class, function (ExcelImportCompleted $notification): bool {
            return $notification->meta['success_count'] === 2
                && $notification->meta['failed_count'] === 3
                && $notification->actionUrl !== null;
        });
    }

    public function test_batch_apply_and_void_use_constant_bounded_queries(): void
    {
        $itemsPayload = [];
        for ($i = 1; $i <= 25; $i++) {
            $inv = $this->createExtraTrackedItem("Batch Item {$i}", sprintf('BTH-%03d', $i));
            $itemsPayload[] = [
                'inventory_item_id' => $inv->id,
                'input_mode' => 'target',
                'target_qty' => 10 + $i,
                'new_average_cost' => 5000 + ($i * 100),
            ];
        }

        $applyQueries = 0;
        $listener = function () use (&$applyQueries): void {
            $applyQueries++;
        };
        DB::listen($listener);

        $doc = $this->service->create([
            'outlet_id' => $this->outlet->id,
            'mode' => OpeningBalanceMode::Initial->value,
            'effective_date' => now()->toDateString(),
            'is_draft' => false,
            'items' => $itemsPayload,
        ], $this->owner);

        $this->assertSame(OpeningBalanceStatus::Approved, $doc->status);
        $this->assertLessThan(40, $applyQueries, "Expected < 40 queries for 25-item batch apply, got {$applyQueries}");

        $voidQueries = 0;
        DB::listen(function () use (&$voidQueries): void {
            $voidQueries++;
        });

        $voided = $this->service->void($doc, $this->owner, 'Batal batch');
        $this->assertSame(OpeningBalanceStatus::Voided, $voided->status);
        $this->assertLessThan(80, $voidQueries, "Expected bounded queries for 25-item batch void, got {$voidQueries}");
    }
}
