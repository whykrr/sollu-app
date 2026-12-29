<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\FeatureEnum;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Enums\StockOpnameMode;
use App\Enums\StockOpnameScope;
use App\Enums\StockOpnameStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockOpname;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\StockOpnameExcelService;
use App\Services\App\Inventory\StockOpnameService;
use App\Services\App\Reports\ProfitLossReportService;
use Database\Seeders\DatabaseSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use ZipArchive;

class StockOpnameHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Outlet $outlet;

    protected User $owner;

    protected Uom $uom;

    protected InventoryItem $item;

    protected StockOpnameService $opnameService;

    protected InventoryCostingService $costingService;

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
                FeatureEnum::STOCK_OPNAME->value,
                FeatureEnum::DOUBLE_AUTHORIZATION->value,
            ],
        ]);

        $this->business = Business::create([
            'name' => 'Opname Hardening Biz',
            'owner_name' => 'Owner OP',
            'email' => 'op_'.uniqid().'@test.com',
            'phone' => '08123456789',
            'status' => 'active',
            'trial_end_at' => now()->addDays(30),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => [
                    FeatureEnum::INVENTORY_MANAGEMENT->value,
                    FeatureEnum::STOCK_OPNAME->value,
                    FeatureEnum::DOUBLE_AUTHORIZATION->value,
                ],
                'inventory_sod' => ['enabled' => false],
                'inventory_opname' => [
                    'mode' => 'managed',
                    'default_blind_count' => false,
                    'default_auto_freeze' => false,
                    'show_hpp' => true,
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

        $this->outlet = Outlet::create(['business_id' => $this->business->id, 'name' => 'Outlet OP', 'is_active' => true]);
        $this->owner = User::create([
            'business_id' => $this->business->id,
            'name' => 'Owner OP',
            'email' => $this->business->email,
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_root_user' => true,
        ]);
        $this->owner->outlets()->attach($this->outlet->id);

        $this->uom = Uom::first() ?? Uom::create(['name' => 'Pcs', 'code' => 'PCS']);
        $this->item = $this->createTrackedProductItem('Gula Pasir', 'GULA-001', 20, 10000);

        $this->opnameService = app(StockOpnameService::class);
        $this->costingService = app(InventoryCostingService::class);
        $this->pnlService = app(ProfitLossReportService::class);
    }

    private function createTrackedProductItem(
        string $name,
        string $sku,
        float $stock,
        float $avgCost = 10000,
        float $reservedStock = 0,
        bool $attachOutlet = true,
        ?string $barcode = null,
    ): InventoryItem {
        $prod = Product::create([
            'business_id' => $this->business->id,
            'name' => $name,
            'product_type' => 'basic',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        if ($attachOutlet) {
            DB::table('outlet_product')->insert([
                'outlet_id' => $this->outlet->id,
                'product_id' => $prod->id,
                'is_enabled' => true,
            ]);
        }
        $pi = ProductItem::create([
            'business_id' => $this->business->id,
            'product_id' => $prod->id,
            'name' => $name,
            'sku' => $sku,
            'barcode' => $barcode,
            'item_type' => 'variant_sku',
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $inv = InventoryItem::create([
            'business_id' => $this->business->id,
            'product_item_id' => $pi->id,
            'name' => $name,
            'uom_id' => $this->uom->id,
            'is_active' => true,
        ]);

        InventoryBalance::create([
            'business_id' => $this->business->id,
            'outlet_id' => $this->outlet->id,
            'inventory_item_id' => $inv->id,
            'current_stock' => $stock,
            'reserved_stock' => $reservedStock,
            'average_cost' => $avgCost,
            'last_cost' => $avgCost,
            'total_value' => max(0, $stock * $avgCost),
        ]);

        return $inv;
    }

    public function test_live_reconciliation_prevents_double_deduction_when_sale_occurs_mid_opname(): void
    {
        // 1. Start opname while system_qty = 20 (client tries spoofing system_qty = 999 -> server ignores!)
        $opname = $this->opnameService->createOpname([
            'outlet_id' => $this->outlet->id,
            'is_blind_count' => true,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'system_qty' => 999, 'actual_qty' => 18],
            ],
        ], $this->owner);

        $this->assertEqualsWithDelta(20.0, (float) $opname->items()->first()->system_qty, 0.0001);

        sleep(1);

        // 2. While opname is in progress, a sale deducts 3 units (20 -> 17)
        $this->costingService->recordOutgoingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->item,
            qty: 3,
            movementType: InventoryMovementType::Sale,
            user: $this->owner,
        );

        // 3. Approve opname (counted 18 at snapshot time vs 20 => true deficit is -2, NOT +1!)
        $this->opnameService->completeOpname($opname->fresh(), [], $this->owner);

        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->item->id)
            ->firstOrFail();

        $this->assertEqualsWithDelta(15.0, (float) $balance->current_stock, 0.0001);

        $opnameItem = $opname->items()->first();
        $this->assertEqualsWithDelta(-3.0, (float) $opnameItem->concurrent_movement_delta, 0.0001);
        $this->assertEqualsWithDelta(17.0, (float) $opnameItem->live_system_qty_at_approval, 0.0001);
        $this->assertEqualsWithDelta(-2.0, (float) $opnameItem->difference_qty, 0.0001);

        // 4. Void opname restores stock back to 17 and P&L opname deficit nets to 0
        $this->opnameService->voidOpname($opname->fresh(), $this->owner, 'Hitung ulang');

        $this->assertSame(StockOpnameStatus::Voided, $opname->fresh()->status);
        $this->assertEqualsWithDelta(17.0, (float) $balance->fresh()->current_stock, 0.0001);

        $pnl = $this->pnlService->getReport(
            $this->business->id,
            [$this->outlet->id],
            now()->startOfDay(),
            now()->endOfDay(),
            ['include_cash_flow' => false]
        )['summary'];
        $this->assertEqualsWithDelta(0.0, (float) $pnl['opname_deficit_cost'], 0.01);
    }

    public function test_live_opname_classifies_late_arriving_pos_offline_sale_without_double_deduction(): void
    {
        $session = $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::CUSTOM->value,
            'items' => [['inventory_item_id' => $this->item->id, 'actual_qty' => null]],
        ], $this->owner);

        // Offline POS sold -5 at t = -10min (not synced yet), so physical shelf has 15 (server still says 20)
        $countTime = now()->subSeconds(5);
        $this->opnameService->saveItemCounts($session, [
            ['inventory_item_id' => $this->item->id, 'actual_qty' => 14], // 1 truly missing after -5 offline sale
        ], $this->owner);
        // Pin counted_at to countTime
        $session->items()->update(['counted_at' => $countTime]);

        // Late-arriving POS offline sync (occurred BEFORE countTime, synced AFTER countTime)
        $this->costingService->recordOutgoingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->item,
            qty: 5,
            movementType: InventoryMovementType::Sale,
            user: $this->owner,
            effectiveAt: $countTime->copy()->subMinutes(5),
        );

        // Live sale AFTER countTime (-2)
        $this->costingService->recordOutgoingStock(
            business: $this->business,
            outlet: $this->outlet,
            item: $this->item,
            qty: 2,
            movementType: InventoryMovementType::Sale,
            user: $this->owner,
            effectiveAt: now()->addSecond(),
        );

        // Current live server balance: 20 - 5 - 2 = 13
        $preview = $this->opnameService->previewReconciliation($session->fresh(), $this->owner);
        $this->assertSame(1, $preview['late_sync_count']);
        $this->assertSame(1, $preview['drifted_count']);
        $this->assertEqualsWithDelta(-5.0, $preview['drifted_items'][0]['late_pre_count_delta'], 0.0001);
        $this->assertEqualsWithDelta(-2.0, $preview['drifted_items'][0]['concurrent_movement_delta'], 0.0001);
        $this->assertEqualsWithDelta(-1.0, $preview['drifted_items'][0]['effective_diff'], 0.0001);
        $this->assertEqualsWithDelta(12.0, $preview['drifted_items'][0]['projected_final_stock'], 0.0001);

        $this->opnameService->finalizeSession($session->fresh(), $this->owner);

        $balance = InventoryBalance::where('outlet_id', $this->outlet->id)
            ->where('inventory_item_id', $this->item->id)
            ->firstOrFail();

        // Final balance must be 13 - 1 = 12 (NO double deduction!)
        $this->assertEqualsWithDelta(12.0, (float) $balance->current_stock, 0.0001);
    }

    public function test_deficit_ignores_reserved_stock_but_surfaces_warning_in_preview(): void
    {
        $reservedItem = $this->createTrackedProductItem('Kopi Arabika', 'KOPI-RES', 10, 20000, reservedStock: 6);

        $session = $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::CUSTOM->value,
            'items' => [['inventory_item_id' => $reservedItem->id, 'actual_qty' => 5]], // -5 deficit -> projected 5 < reserved 6
        ], $this->owner);

        $preview = $this->opnameService->previewReconciliation($session->fresh(), $this->owner);
        $this->assertSame(1, $preview['reservation_warning_count']);
        $this->assertEqualsWithDelta(5.0, $preview['reservation_warnings'][0]['projected_final_stock'], 0.0001);
        $this->assertEqualsWithDelta(6.0, $preview['reservation_warnings'][0]['reserved_stock'], 0.0001);

        // Must NOT throw 422 because physical stock 10 >= deficit 5
        $finalized = $this->opnameService->finalizeSession($session->fresh(), $this->owner);
        $this->assertSame(StockOpnameStatus::Approved, $finalized->status);
    }

    public function test_auto_freeze_lifecycle_unfreezes_on_reject_refreezes_on_reopen_and_respects_manual_freeze(): void
    {
        $this->business->update([
            'settings' => [
                ...($this->business->settings ?? []),
                'inventory_sod' => ['enabled' => true, 'allow_owner_bypass' => false, 'rules' => ['stock_opname' => true]],
            ],
        ]);
        $supervisor = User::create([
            'business_id' => $this->business->id,
            'name' => 'Sup OP',
            'email' => 'sup_'.uniqid().'@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $supervisor->outlets()->attach($this->outlet->id);
        setPermissionsTeamId($this->business->id);
        $supervisor->givePermissionTo([
            PermissionEnum::INVENTORY_OPNAME_VIEW->value,
            PermissionEnum::INVENTORY_OPNAME_CREATE->value,
            PermissionEnum::INVENTORY_OPNAME_UPDATE->value,
        ]);

        $session = $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::CUSTOM->value,
            'auto_freeze_outlet' => true,
            'items' => [['inventory_item_id' => $this->item->id, 'actual_qty' => 20]],
        ], $supervisor);

        $this->assertTrue($session->auto_froze_outlet);
        $this->assertTrue((bool) $this->outlet->fresh()->is_stock_frozen);

        // Submit -> still frozen
        $submitted = $this->opnameService->finalizeSession($session->fresh(), $supervisor);
        $this->assertSame(StockOpnameStatus::PendingApproval, $submitted->status);
        $this->assertTrue((bool) $this->outlet->fresh()->is_stock_frozen);

        // Reject -> auto-unfreezes immediately so store isn't stuck frozen
        $rejected = $this->opnameService->rejectOpname($submitted, ['notes' => 'Hitung ulang'], $this->owner);
        $this->assertSame(StockOpnameStatus::Rejected, $rejected->status);
        $this->assertFalse((bool) $this->outlet->fresh()->is_stock_frozen);

        // Reopen -> re-freezes automatically
        $reopened = $this->opnameService->reopenRejectedOpname($rejected, $supervisor);
        $this->assertSame(StockOpnameStatus::InProgress, $reopened->status);
        $this->assertTrue((bool) $this->outlet->fresh()->is_stock_frozen);

        // Delete -> releases auto-freeze
        $this->opnameService->deleteOpname($reopened, $supervisor);
        $this->assertFalse((bool) $this->outlet->fresh()->is_stock_frozen);

        // Manual freeze must NOT be claimed or unfrozen by session
        $this->outlet->update(['is_stock_frozen' => true]);
        $manualSession = $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::CUSTOM->value,
            'auto_freeze_outlet' => true,
            'items' => [['inventory_item_id' => $this->item->id, 'actual_qty' => 20]],
        ], $this->owner);
        $this->assertFalse($manualSession->auto_froze_outlet);
        $this->opnameService->deleteOpname($manualSession, $this->owner);
        $this->assertTrue((bool) $this->outlet->fresh()->is_stock_frozen);
    }

    public function test_void_is_blocked_when_newer_approved_opname_exists_for_same_sku(): void
    {
        $op1 = $this->opnameService->createQuickOpname([
            'outlet_id' => $this->outlet->id,
            'items' => [['inventory_item_id' => $this->item->id, 'actual_qty' => 18]],
        ], $this->owner);

        sleep(1);

        $op2 = $this->opnameService->createQuickOpname([
            'outlet_id' => $this->outlet->id,
            'items' => [['inventory_item_id' => $this->item->id, 'actual_qty' => 15]],
        ], $this->owner);

        try {
            $this->opnameService->voidOpname($op1->fresh(), $this->owner, 'Salah');
            $this->fail('Expected ValidationException when voiding older opname.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($op2->opname_number, json_encode($e->errors()));
        }
    }

    public function test_strict_one_active_session_per_outlet(): void
    {
        $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::CUSTOM->value,
        ], $this->owner);

        $this->expectException(ValidationException::class);

        $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::CUSTOM->value,
        ], $this->owner);
    }

    public function test_blind_count_masks_system_qty_in_show_and_search_endpoints(): void
    {
        $opname = $this->opnameService->createOpname([
            'outlet_id' => $this->outlet->id,
            'is_blind_count' => true,
            'items' => [
                ['inventory_item_id' => $this->item->id, 'actual_qty' => 20],
            ],
        ], $this->owner);

        $res = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opnames.show', $opname->id));

        $res->assertOk();
        $this->assertNull($res->json('items.0.system_qty'));
        $this->assertNull($res->json('items.0.difference_qty'));

        $searchRes = $this->actingAs($this->owner, 'business')
            ->getJson(route('inventory.opnames.search-items', [
                'outlet_id' => $this->outlet->id,
                'hide_stock' => 1,
            ]));

        $searchRes->assertOk();
        $this->assertArrayNotHasKey('current_stock', $searchRes->json('data.0'));
        $this->assertArrayNotHasKey('available_stock', $searchRes->json('data.0'));
    }

    public function test_negative_starting_stock_and_zero_cost_surplus_warning(): void
    {
        $negItem = $this->createTrackedProductItem('Stok Minus', 'MIN-01', -5, 0);

        $session = $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::CUSTOM->value,
            'items' => [['inventory_item_id' => $negItem->id, 'actual_qty' => 0]],
        ], $this->owner);

        $preview = $this->opnameService->previewReconciliation($session->fresh(), $this->owner);
        $this->assertEqualsWithDelta(5.0, $preview['total_surplus'], 0.0001);
        $this->assertSame(1, $preview['zero_cost_surplus_count']);

        $this->opnameService->finalizeSession($session->fresh(), $this->owner);
        $this->assertEqualsWithDelta(
            0.0,
            (float) InventoryBalance::where('inventory_item_id', $negItem->id)->value('current_stock'),
            0.0001
        );
    }

    public function test_excel_import_handles_strict_scope_auto_add_duplicates_empty_and_comma_decimal(): void
    {
        $otherItem = $this->createTrackedProductItem('Teh Hijau', 'TEH-01', 10, 5000);

        // 1. All-outlet/category strict scope rejects unknown SKU
        $strictSession = $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::ALL_OUTLET->value,
        ], $this->owner);

        $csvStrict = tmpfile();
        fwrite($csvStrict, "\xEF\xBB\xBFSKU,Nama Barang,Stok Fisik\n");
        fwrite($csvStrict, "GULA-001,Gula Pasir,\"12,5\"\n");
        fwrite($csvStrict, "GULA-001,Gula Pasir,15\n"); // duplicate
        fwrite($csvStrict, "TEH-01,Teh Hijau,\n"); // empty skipped
        fwrite($csvStrict, "UNKNOWN-999,Tidak Ada,5\n"); // strict reject
        $strictPath = stream_get_meta_data($csvStrict)['uri'];

        $excelService = app(StockOpnameExcelService::class);
        $result = $excelService->importFromPath($strictSession, $strictPath, $this->owner, 'csv');
        fclose($csvStrict);

        $this->assertSame(1, $result['updated_count']);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertCount(2, $result['failed_rows']);
        $this->assertEqualsWithDelta(
            12.5,
            (float) $strictSession->items()->where('inventory_item_id', $this->item->id)->value('actual_qty'),
            0.0001
        );

        // Close strict session before opening custom session
        $this->opnameService->deleteOpname($strictSession, $this->owner);

        // 2. Custom scope auto-adds active outlet SKU from Excel
        $customSession = $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::CUSTOM->value,
        ], $this->owner);

        $csvCustom = tmpfile();
        fwrite($csvCustom, "SKU,Nama Barang,Stok Fisik\n");
        fwrite($csvCustom, "TEH-01,Teh Hijau,8\n");
        $customPath = stream_get_meta_data($csvCustom)['uri'];

        $customResult = $excelService->importFromPath($customSession, $customPath, $this->owner, 'csv');
        fclose($csvCustom);

        $this->assertSame(1, $customResult['updated_count']);
        $this->assertCount(0, $customResult['failed_rows']);
        $this->assertSame(1, $customSession->fresh()->total_items_count);
    }

    public function test_xlsx_import_reads_openspout_v5_cells_formulas_and_active_sheet(): void
    {
        $tehItem = $this->createTrackedProductItem('Teh Hijau', 'TEH-01', 10, 5000);
        $this->createTrackedProductItem('Kopi Bubuk', 'KOPI-01', 5, 8000);
        $this->createTrackedProductItem('Item Boolean', 'BOOL-01', 5, 2000);
        $this->createTrackedProductItem('Item Tanggal', 'DATE-01', 5, 2000);
        $formulaItem = $this->createTrackedProductItem('Item Formula', 'FORM-01', 5, 2000);

        $session = $this->opnameService->initiateSession([
            'outlet_id' => $this->outlet->id,
            'scope_type' => StockOpnameScope::ALL_OUTLET->value,
        ], $this->owner);

        // 1. Multi-sheet workbook saved to a temp path without .xlsx extension (like PHP /tmp/phpXXXX)
        $spreadsheet = new Spreadsheet;
        $instructionsSheet = $spreadsheet->getActiveSheet();
        $instructionsSheet->setTitle('Instruksi');
        $instructionsSheet->fromArray([
            ['Catatan'],
            ['Jangan gunakan sheet ini sebagai data hitung'],
        ]);

        $countSheet = $spreadsheet->createSheet();
        $countSheet->setTitle('Lembar Hitung');
        $countSheet->fromArray([
            ['SKU', 'Nama Barang', 'Stok Fisik'],
            ['GULA-001', 'Gula Pasir', 12.5],
            ['TEH-01', 'Teh Hijau', 0],
            ['KOPI-01', 'Kopi Bubuk', ''],
            ['GULA-001', 'Gula Pasir', 15],
            ['BOOL-01', 'Item Boolean', true],
            ['DATE-01', 'Item Tanggal', ExcelDate::PHPToExcel(new DateTimeImmutable('2026-12-29'))],
            ['FORM-01', 'Item Formula', '=10+2'],
        ], null, 'A1', true);
        $countSheet->getStyle('C7')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_YYYYMMDD);
        $spreadsheet->setActiveSheetIndex(1);

        $tmpFile = tmpfile();
        $tmpPath = stream_get_meta_data($tmpFile)['uri'];
        $writer = new Xlsx($spreadsheet);
        $writer->setPreCalculateFormulas(false);
        $writer->save($tmpPath);
        $spreadsheet->disconnectWorksheets();

        // PhpSpreadsheet writes a placeholder <v>0</v> when preCalculateFormulas=false;
        // remove it so OpenSpout reads a truly uncomputed FormulaCell (computedValue = '').
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpPath) === true);
        $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $zip->addFromString(
            'xl/worksheets/sheet2.xml',
            (string) preg_replace('/(<f>10\+2<\/f>)<v>[^<]*<\/v>/', '$1', $sheetXml)
        );
        $zip->close();

        $excelService = app(StockOpnameExcelService::class);
        $result = $excelService->importFromPath($session, $tmpPath, $this->owner, 'xlsx');
        fclose($tmpFile);

        $this->assertSame(2, $result['updated_count']);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertCount(4, $result['failed_rows']);

        $failedByIdentifier = collect($result['failed_rows'])->keyBy('identifier');
        $this->assertStringContainsString('Duplikat', $failedByIdentifier['GULA-001']['reason']);
        $this->assertStringContainsString('TRUE', $failedByIdentifier['BOOL-01']['reason']);
        $this->assertStringContainsString('2026-12-29', $failedByIdentifier['DATE-01']['reason']);
        $this->assertStringContainsString('=10+2', $failedByIdentifier['FORM-01']['reason']);

        $this->assertEqualsWithDelta(
            12.5,
            (float) $session->items()->where('inventory_item_id', $this->item->id)->value('actual_qty'),
            0.0001
        );
        $this->assertEqualsWithDelta(
            0.0,
            (float) $session->items()->where('inventory_item_id', $tehItem->id)->value('actual_qty'),
            0.0001
        );

        // 2. Formula cell with cached computed value is imported accurately
        $formulaSpreadsheet = new Spreadsheet;
        $formulaSheet = $formulaSpreadsheet->getActiveSheet();
        $formulaSheet->fromArray([
            ['SKU', 'Nama Barang', 'Stok Fisik'],
            ['FORM-01', 'Item Formula', '=10+2'],
        ]);

        $tmpFormulaFile = tmpfile();
        $tmpFormulaPath = stream_get_meta_data($tmpFormulaFile)['uri'];
        $formulaWriter = new Xlsx($formulaSpreadsheet);
        $formulaWriter->setPreCalculateFormulas(true);
        $formulaWriter->save($tmpFormulaPath);
        $formulaSpreadsheet->disconnectWorksheets();

        $formulaResult = $excelService->importFromPath($session->fresh(), $tmpFormulaPath, $this->owner, 'xlsx');
        fclose($tmpFormulaFile);

        $this->assertSame(1, $formulaResult['updated_count']);
        $this->assertSame(0, $formulaResult['skipped_count']);
        $this->assertCount(0, $formulaResult['failed_rows']);
        $this->assertEqualsWithDelta(
            12.0,
            (float) $session->items()->where('inventory_item_id', $formulaItem->id)->value('actual_qty'),
            0.0001
        );
    }

    public function test_bulk_create_and_save_query_count_stays_bounded_o1(): void
    {
        $items = [];
        for ($i = 1; $i <= 30; $i++) {
            $items[] = $this->createTrackedProductItem("Item {$i}", "BULK-{$i}", 10, 1000);
        }

        // Measure 5 items
        DB::enableQueryLog();
        $op5 = $this->opnameService->createQuickOpname([
            'outlet_id' => $this->outlet->id,
            'items' => array_map(fn ($it) => ['inventory_item_id' => $it->id, 'actual_qty' => 10], array_slice($items, 0, 5)),
        ], $this->owner);
        $queries5 = count(DB::getQueryLog());
        DB::flushQueryLog();
        $this->opnameService->voidOpname($op5, $this->owner, 'reset');

        // Measure 30 items (all matched -> zero costing queries!)
        DB::flushQueryLog();
        $this->opnameService->createQuickOpname([
            'outlet_id' => $this->outlet->id,
            'items' => array_map(fn ($it) => ['inventory_item_id' => $it->id, 'actual_qty' => 10], $items),
        ], $this->owner);
        $queries30 = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Bulk insert/upsert ensures query count is nearly identical for 5 vs 30 matched items
        $this->assertLessThanOrEqual($queries5 + 5, $queries30);
        $this->assertSame(StockOpnameMode::QUICK, StockOpname::latest('created_at')->first()->opname_mode);
    }
}
