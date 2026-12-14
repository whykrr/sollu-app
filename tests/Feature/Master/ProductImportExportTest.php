<?php

namespace Tests\Feature\Master;

use App\Constants\FlashDataVariable;
use App\Enums\FeatureEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PlanEnum;
use App\Events\Pos\PosCatalogNudgeEvent;
use App\Exports\Master\AutoSizedArraySheet;
use App\Jobs\Audit\RecordActivityLogJob;
use App\Jobs\Master\ExportProductJob;
use App\Jobs\Master\ImportProductJob;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Inventory\StockOpeningBalanceItem;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductPrice;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Uom;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Master\BulkProductImportService;
use App\Services\App\Master\ProductTransferLockService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductImportExportTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Business $business;

    protected Outlet $outletA;

    protected Outlet $outletB;

    protected Uom $uomPcs;

    protected Uom $uomKg;

    protected string $appDomain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->appDomain = config('domain.app', 'app.sollu.test');

        $type = BusinessType::firstOrCreate(
            ['code' => 'retail'],
            ['name' => 'Retail', 'sort_order' => 1, 'is_visible' => true, 'features' => array_column(FeatureEnum::cases(), 'value')]
        );

        $this->business = Business::create([
            'name' => 'Import Export Test Merchant',
            'owner_name' => 'Merchant Owner',
            'email' => 'impexp_'.uniqid().'@test.test',
            'phone' => '081234567890',
            'status' => 'active',
            'trial_end_at' => now()->addDays(14),
            'business_type_id' => $type->id,
            'settings' => [
                'active_features' => array_column(FeatureEnum::cases(), 'value'),
            ],
        ]);

        $proPlan = SubscriptionPlan::where('code', PlanEnum::PRO->value)->first();
        if ($proPlan) {
            Subscription::create([
                'business_id' => $this->business->id,
                'plan_id' => $proPlan->id,
                'status' => 'active',
                'billing_cycle' => 'monthly',
                'started_at' => now()->subDay(),
                'expired_at' => now()->addMonth(),
            ]);
        }
        $this->business->clearMemoizedFeatures();

        $this->outletA = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Alpha',
            'code' => 'OUT-A',
            'is_active' => true,
        ]);

        $this->outletB = Outlet::create([
            'business_id' => $this->business->id,
            'name' => 'Cabang Beta',
            'code' => 'OUT-B',
            'is_active' => true,
        ]);

        $this->uomPcs = Uom::whereRaw('LOWER(code) = ?', ['pcs'])->first()
            ?? Uom::create(['code' => 'Pcs', 'name' => 'Pieces', 'category' => 'quantity', 'status' => 'active']);
        $this->uomKg = Uom::whereRaw('LOWER(code) = ?', ['kg'])->first()
            ?? Uom::create(['code' => 'Kg', 'name' => 'Kilogram', 'category' => 'weight', 'status' => 'active']);

        $this->user = User::create([
            'business_id' => $this->business->id,
            'name' => 'Product Manager',
            'email' => 'pm_'.uniqid().'@test.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);

        $this->user->outlets()->sync([$this->outletA->id, $this->outletB->id]);

        setPermissionsTeamId($this->business->id);
        foreach ([
            PermissionEnum::PRODUCT_VIEW->value,
            PermissionEnum::PRODUCT_CREATE->value,
            PermissionEnum::PRODUCT_UPDATE->value,
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'business']);
            $this->user->givePermissionTo($perm);
        }
    }

    public function test_import_template_and_export_headers_are_identical_and_exclude_product_type(): void
    {
        $templateResponse = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/products/import-template");

        $templateResponse->assertStatus(200);
        $templatePath = $templateResponse->getFile()->getPathname();
        $templateSheets = Excel::toArray(new class {}, $templatePath);
        $templateHeaders = $templateSheets[0][0] ?? [];

        $exportJob = new ExportProductJob($this->user, $this->business->id, ['product_type' => 'basic']);
        $exportHeaders = $exportJob->getHeaders();

        $this->assertEquals($templateHeaders, $exportHeaders);
        $this->assertNotContains('Tipe Produk', $templateHeaders);
        $this->assertNotContains('Harga Dasar', $templateHeaders);
        $this->assertContains('Harga Jual', $templateHeaders);
        $this->assertNotContains('Stok Awal', $templateHeaders);
        $this->assertContains('Stok Awal: Cabang Alpha', $templateHeaders);
        $this->assertContains('Stok Awal: Cabang Beta', $templateHeaders);
        $this->assertContains('Harga Beli', $templateHeaders);
        $this->assertContains('Outlet: Cabang Alpha', $templateHeaders);
        $this->assertContains('Outlet: Cabang Beta', $templateHeaders);

        // Verify template workbook uses auto-fit column widths and bold headers
        $spreadsheet = IOFactory::load($templatePath);
        foreach ($spreadsheet->getAllSheets() as $worksheet) {
            $this->assertTrue($worksheet->getStyle('A1')->getFont()->getBold());
            $this->assertTrue($worksheet->getColumnDimension('A')->getWidth() > 0);
        }

        // Single-outlet business still uses single 'Stok Awal' column
        $this->outletB->update(['is_active' => false]);
        $singleTemplateResponse = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/products/import-template");
        $singleTemplateResponse->assertStatus(200);
        $singleSheets = Excel::toArray(new class {}, $singleTemplateResponse->getFile()->getPathname());
        $singleHeaders = $singleSheets[0][0] ?? [];
        $this->assertContains('Stok Awal', $singleHeaders);
        $this->assertNotContains('Stok Awal: Cabang Alpha', $singleHeaders);
    }

    public function test_import_supports_uom_by_name_and_symbol_case_insensitively(): void
    {
        Storage::fake('local');

        $csvContent = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'SKU-SYM-1,8990001001,Gula Aren Cair,Bahan,Gula aren,,,,,25000,pcs,Ya,5,10,12000,Ya,Ya,Ya',
            'SKU-NAM-1,8990001002,Biji Kopi House,Kopi,Biji kopi,,,,,150000,kilogram,Ya,2,5,80000,Ya,Ya,Ya',
        ]);

        $filePath = 'imports/test_uom_name_symbol.csv';
        Storage::disk('local')->put($filePath, $csvContent);

        $job = new ImportProductJob($this->user, $filePath, $this->business->id);
        $job->handle();

        $item1 = ProductItem::where('business_id', $this->business->id)->where('sku', 'SKU-SYM-1')->first();
        $item2 = ProductItem::where('business_id', $this->business->id)->where('sku', 'SKU-NAM-1')->first();

        $this->assertNotNull($item1);
        $this->assertNotNull($item2);
        $this->assertEquals($this->uomPcs->id, $item1->uom_id);
        $this->assertEquals($this->uomKg->id, $item2->uom_id);
    }

    public function test_import_outlet_activation_syncs_both_product_outlets_and_inventory_balances(): void
    {
        Storage::fake('local');

        $csvContent = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'SKU-OUT-1,8990002001,Matcha Premium,Minuman,Matcha,,,,,32000,Pcs,Ya,4,15,18000,Ya,Ya,Tidak',
            'SKU-OUT-2,8990002002,Produk Nonaktif Semua,Minuman,Draft,,,,,10000,Pcs,Ya,2,0,0,Ya,Tidak,Tidak',
        ]);

        $filePath = 'imports/test_outlet_sync.csv';
        Storage::disk('local')->put($filePath, $csvContent);

        $job = new ImportProductJob($this->user, $filePath, $this->business->id);
        $job->handle();

        $product1 = Product::where('business_id', $this->business->id)->where('code', 'SKU-OUT-1')->firstOrFail();
        $this->assertDatabaseHas('outlet_product', [
            'product_id' => $product1->id,
            'outlet_id' => $this->outletA->id,
            'is_enabled' => true,
        ]);
        $this->assertDatabaseHas('outlet_product', [
            'product_id' => $product1->id,
            'outlet_id' => $this->outletB->id,
            'is_enabled' => false,
        ]);

        $invItem1 = InventoryItem::where('product_item_id', $product1->productItems()->firstOrFail()->id)->firstOrFail();
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $invItem1->id,
            'outlet_id' => $this->outletA->id,
            'current_stock' => 15,
            'average_cost' => 18000,
        ]);
        $this->assertDatabaseMissing('inventory_balances', [
            'inventory_item_id' => $invItem1->id,
            'outlet_id' => $this->outletB->id,
        ]);

        // All outlets marked "Tidak" must keep both disabled in outlet_product
        $product2 = Product::where('business_id', $this->business->id)->where('code', 'SKU-OUT-2')->firstOrFail();
        $this->assertDatabaseHas('outlet_product', [
            'product_id' => $product2->id,
            'outlet_id' => $this->outletA->id,
            'is_enabled' => false,
        ]);
        $this->assertDatabaseHas('outlet_product', [
            'product_id' => $product2->id,
            'outlet_id' => $this->outletB->id,
            'is_enabled' => false,
        ]);
    }

    public function test_import_initial_stock_and_purchase_price_for_variants_and_ignore_on_reimport_when_stock_exists(): void
    {
        Storage::fake('local');

        $csvCreate = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'KAOS-01,,Kaos Polos Import,Pakaian,Katun,,,,,75000,Pcs,Ya,,,,,Ya,Ya,Tidak',
            'KAOS-01-M,8990003001,,,,Ukuran,M,,,75000,,,5,20,35000,,,',
            'KAOS-01-L,8990003002,,,,Ukuran,L,,,80000,,,3,10,38000,,,',
        ]);

        Storage::disk('local')->put('imports/variant_initial.csv', $csvCreate);
        (new ImportProductJob($this->user, 'imports/variant_initial.csv', $this->business->id))->handle();

        $itemM = ProductItem::where('business_id', $this->business->id)->where('sku', 'KAOS-01-M')->firstOrFail();
        $invItemM = InventoryItem::where('product_item_id', $itemM->id)->firstOrFail();
        $this->assertEquals(5.0, (float) $invItemM->minimum_stock);

        $balanceM = InventoryBalance::where('inventory_item_id', $invItemM->id)
            ->where('outlet_id', $this->outletA->id)
            ->firstOrFail();
        $this->assertEquals(20.0, (float) $balanceM->current_stock);
        $this->assertEquals(35000.0, (float) $balanceM->average_cost);
        $this->assertEquals(700000.0, (float) $balanceM->total_value);

        // Simulate an operational stock movement on KAOS-01-L as well
        $itemL = ProductItem::where('business_id', $this->business->id)->where('sku', 'KAOS-01-L')->firstOrFail();
        $invItemL = InventoryItem::where('product_item_id', $itemL->id)->firstOrFail();
        app(InventoryCostingService::class)->recordOutgoingStock(
            business: $this->business,
            outlet: $this->outletA,
            item: $invItemL,
            qty: 2,
            movementType: InventoryMovementType::Sale,
            user: $this->user
        );

        // Re-import the same product with updated selling price and DIFFERENT Stok Awal / Harga Beli
        // Both KAOS-01-M (has initial stock) and KAOS-01-L (has operational stock) MUST ignore Stok Awal & Harga Beli
        $csvReimport = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'KAOS-01,,Kaos Polos Import,Pakaian,Katun Premium,,,,,85000,Pcs,Ya,,,,,Ya,Ya,Tidak',
            'KAOS-01-M,8990003001,,,,Ukuran,M,,,85000,,,8,999,1000,,,',
            'KAOS-01-L,8990003002,,,,Ukuran,L,,,90000,,,6,888,2000,,,',
        ]);

        Storage::disk('local')->put('imports/variant_reimport.csv', $csvReimport);
        (new ImportProductJob($this->user, 'imports/variant_reimport.csv', $this->business->id))->handle();

        // Price & minimum stock updated, but stock & average cost MUST remain untouched
        $balanceM->refresh();
        $this->assertEquals(20.0, (float) $balanceM->current_stock);
        $this->assertEquals(35000.0, (float) $balanceM->average_cost);
        $this->assertEquals(8.0, (float) $invItemM->fresh()->minimum_stock);

        $balanceL = InventoryBalance::where('inventory_item_id', $invItemL->id)
            ->where('outlet_id', $this->outletA->id)
            ->firstOrFail();
        $this->assertEquals(8.0, (float) $balanceL->current_stock);
        $this->assertEquals(38000.0, (float) $balanceL->average_cost);
        $this->assertDatabaseHas('product_prices', [
            'product_item_id' => $itemM->id,
            'outlet_id' => null,
            'amount' => 85000,
        ]);
    }

    public function test_export_output_matches_import_template_and_supports_clean_reimport(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $csvContent = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'EXP-001,8990004001,Teh Tarik Export,Minuman,Teh tarik,,,,,18000,Pcs,Ya,6,12,9000,Ya,Ya,Tidak',
        ]);

        Storage::disk('local')->put('imports/for_export.csv', $csvContent);
        (new ImportProductJob($this->user, 'imports/for_export.csv', $this->business->id))->handle();

        $exportJob = new ExportProductJob($this->user, $this->business->id, ['product_type' => 'basic']);
        $exportJob->handle();

        $exportedFiles = Storage::disk('public')->files('exports');
        $this->assertNotEmpty($exportedFiles);

        $fullExportPath = Storage::disk('public')->path($exportedFiles[0]);
        $sheets = Excel::toArray(new class {}, $fullExportPath);
        $rows = $sheets[0] ?? [];

        $this->assertCount(2, $rows); // header + 1 product row
        $headers = $rows[0];
        $row = $rows[1];

        $this->assertCount(count($headers), $row);
        $mapped = array_combine($headers, $row);

        $this->assertEquals('EXP-001', $mapped['SKU']);
        $this->assertEquals('Teh Tarik Export', $mapped['Nama Produk']);
        $this->assertEquals(18000, (float) $mapped['Harga Jual']);
        $this->assertEquals('Pieces', $mapped['Satuan']);
        $this->assertEquals(6, (float) $mapped['Minimum Stok']);
        $this->assertSame('', (string) ($mapped['Stok Awal: Cabang Alpha'] ?? ''));
        $this->assertSame('', (string) ($mapped['Stok Awal: Cabang Beta'] ?? ''));
        $this->assertSame('', (string) ($mapped['Harga Beli'] ?? ''));
        $this->assertEquals('Ya', $mapped['Outlet: Cabang Alpha']);
        $this->assertEquals('Tidak', $mapped['Outlet: Cabang Beta']);
    }

    public function test_import_per_outlet_initial_stock_records_distinct_stocks_for_single_and_variant_products(): void
    {
        Storage::fake('local');

        $csvContent = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal: Cabang Alpha,Stok Awal: Cabang Beta,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'MO-SINGLE-1,8990006001,Kopi Arabika,Minuman,Single multi outlet,,,,,30000,Pcs,Ya,5,50,12,15000,Ya,Ya,Ya',
            'MO-SINGLE-2,8990006002,Kopi Robusta,Minuman,Beta disabled,,,,,25000,Pcs,Ya,3,40,99,12000,Ya,Ya,Tidak',
            'MO-VAR-01,,Jaket Hoodie,Pakaian,Hoodie,,,,,120000,Pcs,Ya,,,,,Ya,Ya,Ya',
            'MO-VAR-01-M,8990006003,,,,Ukuran,M,,,120000,,,4,25,8,70000,,,',
            'MO-VAR-01-L,8990006004,,,,Ukuran,L,,,130000,,,4,10,30,75000,,,',
        ]);

        Storage::disk('local')->put('imports/multi_outlet_stock.csv', $csvContent);
        (new ImportProductJob($this->user, 'imports/multi_outlet_stock.csv', $this->business->id))->handle();

        // Single product enabled at both outlets gets different stocks per outlet
        $single1 = ProductItem::where('business_id', $this->business->id)->where('sku', 'MO-SINGLE-1')->firstOrFail();
        $inv1 = InventoryItem::where('product_item_id', $single1->id)->firstOrFail();
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $inv1->id,
            'outlet_id' => $this->outletA->id,
            'current_stock' => 50,
            'average_cost' => 15000,
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $inv1->id,
            'outlet_id' => $this->outletB->id,
            'current_stock' => 12,
            'average_cost' => 15000,
        ]);

        // Disabled outlet ignores Stok Awal: Cabang Beta
        $single2 = ProductItem::where('business_id', $this->business->id)->where('sku', 'MO-SINGLE-2')->firstOrFail();
        $inv2 = InventoryItem::where('product_item_id', $single2->id)->firstOrFail();
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $inv2->id,
            'outlet_id' => $this->outletA->id,
            'current_stock' => 40,
        ]);
        $this->assertDatabaseMissing('inventory_balances', [
            'inventory_item_id' => $inv2->id,
            'outlet_id' => $this->outletB->id,
        ]);

        // Variant items each get distinct stocks per outlet
        $varM = ProductItem::where('business_id', $this->business->id)->where('sku', 'MO-VAR-01-M')->firstOrFail();
        $invM = InventoryItem::where('product_item_id', $varM->id)->firstOrFail();
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $invM->id,
            'outlet_id' => $this->outletA->id,
            'current_stock' => 25,
            'average_cost' => 70000,
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $invM->id,
            'outlet_id' => $this->outletB->id,
            'current_stock' => 8,
            'average_cost' => 70000,
        ]);

        $varL = ProductItem::where('business_id', $this->business->id)->where('sku', 'MO-VAR-01-L')->firstOrFail();
        $invL = InventoryItem::where('product_item_id', $varL->id)->firstOrFail();
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $invL->id,
            'outlet_id' => $this->outletA->id,
            'current_stock' => 10,
            'average_cost' => 75000,
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $invL->id,
            'outlet_id' => $this->outletB->id,
            'current_stock' => 30,
            'average_cost' => 75000,
        ]);
    }

    public function test_import_and_export_are_locked_while_transfer_job_is_running_and_unlock_on_completion(): void
    {
        Queue::fake();
        Storage::fake('local');

        $lockService = app(ProductTransferLockService::class);
        $this->assertNull($lockService->getActiveJob($this->business->id));

        // 1. Acquire lock via import endpoint
        $file = UploadedFile::fake()->create('products.csv', 10, 'text/csv');
        $importResponse = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/products/import", [
                'file' => $file,
            ]);

        $importResponse->assertSessionHas(FlashDataVariable::SUCCESS->value);
        Queue::assertPushed(ImportProductJob::class);
        $this->assertNotNull($lockService->getActiveJob($this->business->id));

        // 2. Index page passes activeTransferJob prop
        $indexResponse = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/products");
        $indexResponse->assertStatus(200);
        $indexResponse->assertInertia(fn ($page) => $page
            ->where('activeTransferJob.type', 'import')
            ->where('activeTransferJob.module', 'Produk')
        );

        // 3. Subsequent export & import requests on BOTH products and services are rejected while locked
        $blockedExport = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/products/export");
        $blockedExport->assertSessionHas(FlashDataVariable::FAILED->value);

        $blockedImport = $this->actingAs($this->user, 'business')
            ->post("http://{$this->appDomain}/master/products/import", [
                'file' => UploadedFile::fake()->create('products2.csv', 10, 'text/csv'),
            ]);
        $blockedImport->assertSessionHas(FlashDataVariable::FAILED->value);

        $blockedServiceExport = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/services/export");
        $blockedServiceExport->assertSessionHas(FlashDataVariable::FAILED->value);

        Queue::assertNotPushed(ExportProductJob::class);
        Queue::assertPushed(ImportProductJob::class, 1);

        // 4. Failed or completed job releases lock
        $job = new ImportProductJob($this->user, 'imports/missing.csv', $this->business->id);
        $job->handle();
        $this->assertNull($lockService->getActiveJob($this->business->id));

        // 5. Export can now be dispatched
        $exportResponse = $this->actingAs($this->user, 'business')
            ->get("http://{$this->appDomain}/master/products/export");
        $exportResponse->assertSessionHas(FlashDataVariable::SUCCESS->value);
        Queue::assertPushed(ExportProductJob::class, 1);

        // Failed callback also releases lock
        (new ExportProductJob($this->user, $this->business->id))->failed(new \RuntimeException('Worker timeout'));
        $this->assertNull($lockService->getActiveJob($this->business->id));
    }

    public function test_auto_sized_array_sheet_implements_auto_size_and_styles(): void
    {
        $sheet = new AutoSizedArraySheet(
            rows: [['SKU-1', 'Produk A']],
            sheetTitle: 'Test Sheet',
            headings: ['SKU', 'Nama Produk']
        );

        $this->assertInstanceOf(ShouldAutoSize::class, $sheet);
        $this->assertInstanceOf(WithStyles::class, $sheet);
    }

    public function test_import_rejects_negative_initial_stock_or_purchase_price(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $csvContent = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'BAD-001,8990005001,Produk Invalid,Minuman,,,,,,15000,Pcs,Ya,2,-5,5000,Ya,Ya,Ya',
        ]);

        Storage::disk('local')->put('imports/bad_stock.csv', $csvContent);
        (new ImportProductJob($this->user, 'imports/bad_stock.csv', $this->business->id))->handle();

        $this->assertDatabaseMissing('products', [
            'business_id' => $this->business->id,
            'code' => 'BAD-001',
        ]);
    }

    public function test_bulk_xlsx_import_2000_rows_batches_pos_nudges_and_logs_summary_audit(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Event::fake([PosCatalogNudgeEvent::class]);
        Queue::fake([RecordActivityLogJob::class]);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['SKU', 'Barcode', 'Nama Produk', 'Kategori', 'Deskripsi', 'Nama Varian 1', 'Opsi Varian 1', 'Nama Varian 2', 'Opsi Varian 2', 'Harga Jual', 'Satuan', 'Lacak Stok', 'Minimum Stok', 'Stok Awal', 'Harga Beli', 'Status Tampil'],
        ], null, 'A1');

        $rows = [];
        for ($i = 1; $i <= 2000; $i++) {
            $rows[] = [
                sprintf('BULK-%04d', $i),
                sprintf('899900%06d', $i),
                "Produk Bulk {$i}",
                'Minuman',
                '',
                '',
                '',
                '',
                '',
                15000,
                'Pcs',
                'Tidak',
                0,
                0,
                0,
                'Ya',
            ];
        }
        $sheet->fromArray($rows, null, 'A2');

        Storage::disk('local')->makeDirectory('imports');
        $fullPath = Storage::disk('local')->path('imports/bulk_2000.xlsx');
        (new Xlsx($spreadsheet))->save($fullPath);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        (new ImportProductJob($this->user, 'imports/bulk_2000.xlsx', $this->business->id))->handle();

        $this->assertSame(2000, Product::where('business_id', $this->business->id)->count());

        $activeOutletCount = Outlet::where('business_id', $this->business->id)->active()->count();
        Event::assertDispatchedTimes(PosCatalogNudgeEvent::class, $activeOutletCount);
        Queue::assertPushed(RecordActivityLogJob::class, 1);
    }

    public function test_bulk_import_200_tracked_products_uses_bounded_queries_and_consolidates_initial_stock_adjustments(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Event::fake([PosCatalogNudgeEvent::class]);
        Queue::fake([RecordActivityLogJob::class]);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['SKU', 'Barcode', 'Nama Produk', 'Kategori', 'Deskripsi', 'Nama Varian 1', 'Opsi Varian 1', 'Nama Varian 2', 'Opsi Varian 2', 'Harga Jual', 'Satuan', 'Lacak Stok', 'Minimum Stok', 'Stok Awal: Cabang Alpha', 'Stok Awal: Cabang Beta', 'Harga Beli', 'Status Tampil', 'Outlet: Cabang Alpha', 'Outlet: Cabang Beta'],
        ], null, 'A1');

        $rows = [];
        for ($i = 1; $i <= 200; $i++) {
            $rows[] = [
                sprintf('TRK-%04d', $i),
                sprintf('899910%06d', $i),
                "Produk Tracked {$i}",
                'Minuman',
                '',
                '',
                '',
                '',
                '',
                25000,
                'Pcs',
                'Ya',
                3,
                10,
                5,
                15000,
                'Ya',
                'Ya',
                'Ya',
            ];
        }
        $sheet->fromArray($rows, null, 'A2');

        Storage::disk('local')->makeDirectory('imports');
        $fullPath = Storage::disk('local')->path('imports/tracked_200.xlsx');
        (new Xlsx($spreadsheet))->save($fullPath);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        $queryCount = 0;
        DB::listen(function () use (&$queryCount) {
            $queryCount++;
        });

        (new ImportProductJob($this->user, 'imports/tracked_200.xlsx', $this->business->id))->handle();

        // Bulk SQL must stay well below 100 queries even for 200 tracked products across 2 outlets
        $this->assertLessThan(100, $queryCount, "Expected < 100 SQL queries, got {$queryCount}.");
        $this->assertSame(200, Product::where('business_id', $this->business->id)->count());
        $this->assertSame(200, InventoryItem::where('business_id', $this->business->id)->count());
        $this->assertSame(400, InventoryBalance::where('business_id', $this->business->id)->count());
        $this->assertSame(400, InventoryMovement::where('business_id', $this->business->id)->count());

        // Consolidated into exactly 1 StockOpeningBalance document per outlet (2 total, non-P&L)
        $openingDocs = StockOpeningBalance::where('business_id', $this->business->id)->get();
        $this->assertCount(2, $openingDocs);

        $obAlpha = $openingDocs->firstWhere('outlet_id', $this->outletA->id);
        $obBeta = $openingDocs->firstWhere('outlet_id', $this->outletB->id);
        $this->assertNotNull($obAlpha);
        $this->assertNotNull($obBeta);
        $this->assertSame('product_import', $obAlpha->source);
        $this->assertSame(200, StockOpeningBalanceItem::where('stock_opening_balance_id', $obAlpha->id)->count());
        $this->assertSame(200, StockOpeningBalanceItem::where('stock_opening_balance_id', $obBeta->id)->count());

        $this->assertSame(
            400,
            InventoryMovement::where('business_id', $this->business->id)
                ->where('movement_type', InventoryMovementType::OpeningStock->value)
                ->where('accounting_impact', InventoryAccountingImpact::OpeningEquity->value)
                ->where('pnl_effect_amount', 0)
                ->count()
        );
    }

    public function test_bulk_reimport_updates_existing_variant_products_and_preserves_pivot_and_stock_invariants(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $csvCreate = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal: Cabang Alpha,Stok Awal: Cabang Beta,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'V2-BASE,,Kemeja Flanel,Pakaian,Flanel,,,,,150000,Pcs,Ya,,,,,Ya,Ya,Ya',
            'V2-M-RED,8997001001,,,,Ukuran,M,Warna,Merah,150000,,,2,10,4,80000,,,',
            'V2-L-RED,8997001002,,,,Ukuran,L,Warna,Merah,160000,,,2,5,3,85000,,,',
        ]);

        Storage::disk('local')->put('imports/v2_create.csv', $csvCreate);
        (new ImportProductJob($this->user, 'imports/v2_create.csv', $this->business->id))->handle();

        $itemMRed = ProductItem::where('business_id', $this->business->id)->where('sku', 'V2-M-RED')->firstOrFail();
        $this->assertCount(2, $itemMRed->variantGroupOptions);

        // Re-import: update price & min stock of M-Merah, deactivate L-Merah, add new M-Biru with initial stock
        $csvReimport = implode("\n", [
            'SKU,Barcode,Nama Produk,Kategori,Deskripsi,Nama Varian 1,Opsi Varian 1,Nama Varian 2,Opsi Varian 2,Harga Jual,Satuan,Lacak Stok,Minimum Stok,Stok Awal: Cabang Alpha,Stok Awal: Cabang Beta,Harga Beli,Status Tampil,Outlet: Cabang Alpha,Outlet: Cabang Beta',
            'V2-BASE,,Kemeja Flanel,Pakaian,Flanel Premium,,,,,170000,Pcs,Ya,,,,,Ya,Ya,Ya',
            'V2-M-RED,8997001001,,,,Ukuran,M,Warna,Merah,175000,,,7,99,99,1000,,,',
            'V2-M-BLU,8997001003,,,,Ukuran,M,Warna,Biru,180000,,,4,12,6,90000,,,',
        ]);

        Storage::disk('local')->put('imports/v2_reimport.csv', $csvReimport);
        (new ImportProductJob($this->user, 'imports/v2_reimport.csv', $this->business->id))->handle();

        // M-Merah: price and min_stock updated, existing stock & average_cost preserved
        $itemMRed->refresh();
        $invMRed = InventoryItem::where('product_item_id', $itemMRed->id)->firstOrFail();
        $this->assertEquals(7.0, (float) $invMRed->minimum_stock);
        $this->assertEquals(175000.0, (float) ProductPrice::where('product_item_id', $itemMRed->id)->whereNull('outlet_id')->value('amount'));
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $invMRed->id,
            'outlet_id' => $this->outletA->id,
            'current_stock' => 10,
            'average_cost' => 80000,
            'minimum_stock' => 7,
        ]);

        // L-Merah: deactivated cleanly
        $itemLRed = ProductItem::where('business_id', $this->business->id)->where('sku', 'V2-L-RED')->firstOrFail();
        $this->assertFalse((bool) $itemLRed->is_active);
        $this->assertFalse((bool) InventoryItem::where('product_item_id', $itemLRed->id)->value('is_active'));

        // M-Biru: created with pivot options and initial stocks
        $itemMBiru = ProductItem::where('business_id', $this->business->id)->where('sku', 'V2-M-BLU')->firstOrFail();
        $this->assertCount(2, $itemMBiru->variantGroupOptions);
        $invMBiru = InventoryItem::where('product_item_id', $itemMBiru->id)->firstOrFail();
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $invMBiru->id,
            'outlet_id' => $this->outletA->id,
            'current_stock' => 12,
            'average_cost' => 90000,
        ]);
        $this->assertDatabaseHas('inventory_balances', [
            'inventory_item_id' => $invMBiru->id,
            'outlet_id' => $this->outletB->id,
            'current_stock' => 6,
            'average_cost' => 90000,
        ]);
    }

    public function test_bulk_import_chunk_falls_back_per_product_when_db_error_occurs_in_chunk(): void
    {
        $bulkService = app(BulkProductImportService::class);
        $sessionAdjustments = [];

        $validEntry1 = [
            'data' => [
                'business_id' => $this->business->id,
                'user' => $this->user,
                'skip_initial_stock_if_has_stock' => true,
                'code' => 'FB-OK-1',
                'barcode' => null,
                'name' => 'Fallback Valid 1',
                'product_category_id' => null,
                'description' => null,
                'product_type' => 'basic',
                'base_price' => 10000,
                'track_inventory' => false,
                'minimum_stock' => 0,
                'initial_stock' => 0,
                'purchase_price' => 0,
                'initial_stocks' => [],
                'uom_id' => null,
                'is_show' => true,
                'has_variant' => false,
                'has_modifier' => false,
                'has_recipe' => false,
                'sellable' => true,
                'purchasable' => false,
                'variants' => [],
                'variant_combinations' => [],
                'outlets' => null,
                '_skip_audit_log' => true,
            ],
            'rows' => [['SKU' => 'FB-OK-1', 'Nama Produk' => 'Fallback Valid 1']],
        ];

        // Null name triggers SQL NOT NULL constraint failure on the chunk, exercising per-product recovery
        $brokenEntry = [
            'data' => array_merge($validEntry1['data'], [
                'code' => 'FB-ERR-2',
                'name' => null,
            ]),
            'rows' => [['SKU' => 'FB-ERR-2', 'Nama Produk' => '']],
        ];

        $validEntry3 = [
            'data' => array_merge($validEntry1['data'], [
                'code' => 'FB-OK-3',
                'name' => 'Fallback Valid 3',
            ]),
            'rows' => [['SKU' => 'FB-OK-3', 'Nama Produk' => 'Fallback Valid 3']],
        ];

        $result = $bulkService->processChunk(
            batch: [$validEntry1, $brokenEntry, $validEntry3],
            business: $this->business,
            user: $this->user,
            existingProductsCache: [],
            activeOutletIds: [$this->outletA->id, $this->outletB->id],
            outletsById: [$this->outletA->id => $this->outletA, $this->outletB->id => $this->outletB],
            sessionAdjustmentsByOutlet: $sessionAdjustments,
        );

        $this->assertSame(2, $result['success_count']);
        $this->assertCount(1, $result['failed_rows']);
        $this->assertNotEmpty($result['failed_rows'][0]['Error Message']);
        $this->assertDatabaseHas('products', ['business_id' => $this->business->id, 'name' => 'Fallback Valid 1']);
        $this->assertDatabaseHas('products', ['business_id' => $this->business->id, 'name' => 'Fallback Valid 3']);
    }
}
