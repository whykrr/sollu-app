<?php

namespace App\Jobs\Master;

use App\Enums\FeatureEnum;
use App\Exports\Master\AutoSizedArraySheet;
use App\Jobs\ImportExport\AbstractExcelImportJob;
use App\Models\Business;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Master\Product;
use App\Models\Master\ProductCategory;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\Uom;
use App\Models\User;
use App\Notifications\ExcelImportCompleted;
use App\Observers\POS\ProductItemObserver;
use App\Observers\POS\ProductObserver;
use App\Observers\POS\ProductPriceObserver;
use App\Services\App\Master\AuditLogService;
use App\Services\App\Master\BulkProductImportService;
use App\Services\App\Master\ProductTransferLockService;
use App\Services\App\Reports\DashboardService;
use App\Services\Pos\PosNudgeQueueService;
use DateInterval;
use DateTimeInterface;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader as OpenSpoutXlsxReader;
use OpenSpout\Reader\XLSX\Sheet;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

class ImportProductJob extends AbstractExcelImportJob
{
    private const BATCH_CHUNK_SIZE = 150;

    protected BulkProductImportService $bulkImportService;

    protected $businessId;

    /**
     * @var array<string, string>
     */
    protected array $categoriesCache = [];

    /**
     * @var array<string, string>
     */
    protected array $uomsCache = [];

    /**
     * @var Collection|null
     */
    protected $activeOutletsCache = null;

    /**
     * @var array<string, Product>
     */
    protected array $existingProductsCache = [];

    /**
     * @var array<string, string>
     */
    protected array $existingSkusCache = [];

    /**
     * @var array<string, string>
     */
    protected array $existingBarcodesCache = [];

    /**
     * @var array<string, bool>
     */
    protected array $fileSkus = [];

    /**
     * @var array<string, bool>
     */
    protected array $fileBarcodes = [];

    protected bool $hasVariantFeature = true;

    protected bool $hasMultiOutletFeature = true;

    protected bool $hasPerOutletInitialStockColumns = false;

    protected ?Business $businessCache = null;

    /**
     * @var array<int, string>
     */
    protected array $activeOutletIdsCache = [];

    /**
     * @var array<string, Outlet>
     */
    protected array $outletsByIdCache = [];

    /**
     * @var array<int, array{data: array<string, mixed>, rows: array<int, array<string, mixed>>}>
     */
    protected array $pendingBatch = [];

    /**
     * @var array<string, bool>
     */
    protected array $pendingBatchNames = [];

    /**
     * @var array<string, StockOpeningBalance>
     */
    protected array $sessionAdjustmentsByOutlet = [];

    protected bool $hasMutatedInventory = false;

    public function __construct($user, string $filePath, string $businessId)
    {
        parent::__construct($user, $filePath);
        $this->businessId = $businessId;
    }

    public function getModuleName(): string
    {
        return 'Produk';
    }

    public function processRow(array $row): void
    {
        // Unused directly because product imports require hierarchical grouping (Parent + Child Variants).
    }

    public function handle(): void
    {
        DB::disableQueryLog();

        $nudgeQueue = app(PosNudgeQueueService::class);
        $nudgeQueue->beginBatch();

        try {
            if (! $this->user) {
                $this->user = User::find($this->userId);
            }

            if (! $this->user) {
                return;
            }

            $this->bulkImportService = app(BulkProductImportService::class);
            $this->pendingBatch = [];
            $this->pendingBatchNames = [];
            $this->sessionAdjustmentsByOutlet = [];
            $this->hasMutatedInventory = false;

            if (! Storage::disk('local')->exists($this->filePath)) {
                $this->notifyFatalFailure('File impor tidak ditemukan di penyimpanan.');

                return;
            }

            $fullPath = Storage::disk('local')->path($this->filePath);

            // Preload tenant SaaS features
            $this->businessCache = Business::findCached($this->businessId) ?? Business::find($this->businessId);
            if (! $this->businessCache) {
                $this->notifyFatalFailure('Data bisnis tidak ditemukan.');

                return;
            }
            $this->hasVariantFeature = $this->businessCache->hasFeature(FeatureEnum::PRODUCT_VARIANT);
            $this->hasMultiOutletFeature = $this->businessCache->hasFeature(FeatureEnum::MULTI_OUTLET);

            // In-memory preloading of lookups for O(1) loop operations without DB queries
            $this->activeOutletsCache = Outlet::where('business_id', $this->businessId)->active()->orderBy('name')->get();
            $this->activeOutletIdsCache = $this->activeOutletsCache->pluck('id')->all();
            $this->outletsByIdCache = $this->activeOutletsCache->keyBy('id')->all();

            $this->uomsCache = [];
            foreach (Uom::where('status', 'active')->select(['id', 'name', 'code'])->get() as $uom) {
                if (! empty($uom->name)) {
                    $this->uomsCache[mb_strtolower(trim($uom->name))] = $uom->id;
                }
                if (! empty($uom->code)) {
                    $this->uomsCache[mb_strtolower(trim($uom->code))] = $uom->id;
                }
            }

            $this->categoriesCache = ProductCategory::where('business_id', $this->businessId)->pluck('id', 'name')->all();

            $this->existingProductsCache = Product::where('business_id', $this->businessId)
                ->select([
                    'id',
                    'business_id',
                    'name',
                    'code',
                    'has_variant',
                    'product_type',
                    'sellable',
                    'has_modifier',
                    'has_recipe',
                    'purchasable',
                    'track_inventory',
                    'is_show',
                ])
                ->get()
                ->keyBy('name')
                ->all();

            $this->existingSkusCache = ProductItem::where('business_id', $this->businessId)
                ->whereNull('deleted_at')
                ->whereNotNull('sku')
                ->pluck('product_id', 'sku')
                ->all();

            $this->existingBarcodesCache = ProductItem::where('business_id', $this->businessId)
                ->whereNull('deleted_at')
                ->whereNotNull('barcode')
                ->pluck('product_id', 'barcode')
                ->all();

            $headers = [];
            $successCount = 0;
            $failedRows = [];
            $currentParentData = null;
            $currentParentRows = [];

            // Memory-safe streaming for CSV & XLSX (OpenSpout); PhpSpreadsheet fallback for legacy XLS
            $lowerPath = strtolower($this->filePath);
            if (str_ends_with($lowerPath, '.csv')) {
                $this->streamCsvRows($fullPath, $headers, $currentParentData, $currentParentRows, $successCount, $failedRows);
            } elseif (str_ends_with($lowerPath, '.xlsx')) {
                $this->streamXlsxRows($fullPath, $headers, $currentParentData, $currentParentRows, $successCount, $failedRows);
            } else {
                $this->streamLegacySpreadsheetRows($fullPath, $headers, $currentParentData, $currentParentRows, $successCount, $failedRows);
            }

            if (empty($headers)) {
                Storage::disk('local')->delete($this->filePath);
                $this->notifyFatalFailure('File impor kosong atau header kolom tidak ditemukan.');

                return;
            }

            // Enqueue the last parent and flush remaining buffered batch
            if ($currentParentData) {
                $this->enqueueParentForBatch($currentParentData, $currentParentRows, $successCount, $failedRows);
            }
            $this->flushPendingBatch($successCount, $failedRows);

            Storage::disk('local')->delete($this->filePath);

            $failedUrl = null;
            $failedCount = count($failedRows);

            app(AuditLogService::class)->log(
                $this->businessId,
                'product',
                $this->businessId,
                'bulk_imported',
                null,
                [
                    'file_path' => $this->filePath,
                    'success_count' => $successCount,
                    'failed_count' => $failedCount,
                ]
            );

            if ($failedCount > 0) {
                Storage::disk('public')->makeDirectory('exports');
                $failedFileName = 'failed_import_'.time().'.xlsx';
                $failedFilePath = 'exports/'.$failedFileName;

                $exportFailed = new AutoSizedArraySheet(
                    rows: $failedRows,
                    sheetTitle: 'Data Gagal Impor',
                    headings: array_keys($failedRows[0])
                );

                Excel::store($exportFailed, $failedFilePath, 'public', \Maatwebsite\Excel\Excel::XLSX);
                $failedUrl = route('exports.download', ['file' => $failedFileName]);
            }

            $expiresAt = $failedCount > 0 ? now()->addDays(1) : null;
            $this->user->notify(new ExcelImportCompleted(
                $this->getModuleName(),
                $successCount,
                $failedCount,
                $failedUrl,
                $expiresAt
            ));
        } finally {
            if ($this->hasMutatedInventory) {
                DashboardService::invalidateForBusiness((string) $this->businessId);
            }
            ProductObserver::flushCache();
            ProductItemObserver::flushCache();
            ProductPriceObserver::flushCache();
            $nudgeQueue->endBatch();
            app(ProductTransferLockService::class)->release($this->businessId);
        }
    }

    /**
     * @param  array<int, mixed>  $rawHeaders
     * @return array<int, string>
     */
    public function normalizeHeaderRow(array $rawHeaders): array
    {
        return array_map(function ($h) {
            $clean = trim((string) $h);

            return (string) preg_replace('/^\xEF\xBB\xBF/', '', $clean);
        }, $rawHeaders);
    }

    /**
     * @param  array<int, string>  $headers
     */
    public function detectInitialStockColumns(array $headers): void
    {
        $normalizedHeaders = array_map(fn ($h) => mb_strtolower($h), $headers);
        $this->hasPerOutletInitialStockColumns = collect($normalizedHeaders)
            ->contains(fn ($h) => str_starts_with($h, 'stok awal:'));
    }

    /**
     * @param  array<int, mixed>  $row
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>|null  $currentParentData
     * @param  array<int, array<string, mixed>>  $currentParentRows
     * @param  array<int, array<string, mixed>>  $failedRows
     */
    public function processRawImportRow(
        array $row,
        array $headers,
        ?array &$currentParentData,
        array &$currentParentRows,
        int &$successCount,
        array &$failedRows
    ): void {
        if (empty(array_filter($row, fn ($val) => $val !== null && $val !== ''))) {
            return;
        }

        $rowData = [];
        foreach ($headers as $index => $headerName) {
            $rowData[$headerName] = isset($row[$index]) ? trim((string) $row[$index]) : null;
        }

        $nama = trim($rowData['Nama Produk'] ?? $rowData['Nama Layanan'] ?? '');

        if (! empty($nama)) {
            // Buffer previous parent into chunk
            if ($currentParentData) {
                $this->enqueueParentForBatch($currentParentData, $currentParentRows, $successCount, $failedRows);
            }

            // Start new parent
            $currentParentRows = [$rowData];
            try {
                $currentParentData = $this->buildParentData($rowData);
            } catch (Exception $e) {
                $rowData['Error Message'] = $e->getMessage();
                $failedRows[] = $rowData;
                $currentParentData = null;
                $currentParentRows = [];
            }

            return;
        }

        // Child row
        if ($currentParentData) {
            $currentParentRows[] = $rowData;
            try {
                $this->buildChildData($currentParentData, $rowData);
            } catch (Exception $e) {
                foreach ($currentParentRows as $r) {
                    $r['Error Message'] = 'Error Varian: '.$e->getMessage();
                    $failedRows[] = $r;
                }
                $currentParentData = null;
                $currentParentRows = [];
            }
        } else {
            $rowData['Error Message'] = 'Baris varian ditemukan tanpa baris induk sebelumnya yang valid.';
            $failedRows[] = $rowData;
        }
    }

    public function failed(Throwable $exception): void
    {
        app(ProductTransferLockService::class)->release($this->businessId);
        parent::failed($exception);
    }

    /**
     * Stream rows from a CSV file line-by-line.
     *
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>|null  $currentParentData
     * @param  array<int, array<string, mixed>>  $currentParentRows
     * @param  array<int, array<string, mixed>>  $failedRows
     */
    protected function streamCsvRows(
        string $fullPath,
        array &$headers,
        ?array &$currentParentData,
        array &$currentParentRows,
        int &$successCount,
        array &$failedRows
    ): void {
        if (($handle = fopen($fullPath, 'r')) === false) {
            return;
        }

        $isFirstRow = true;
        while (($row = fgetcsv($handle)) !== false) {
            if ($isFirstRow) {
                $headers = $this->normalizeHeaderRow($row);
                $this->detectInitialStockColumns($headers);
                $isFirstRow = false;

                continue;
            }

            $this->processRawImportRow($row, $headers, $currentParentData, $currentParentRows, $successCount, $failedRows);
        }

        fclose($handle);
        gc_collect_cycles();
    }

    /**
     * Stream rows from an XLSX file in O(1) memory using OpenSpout.
     *
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>|null  $currentParentData
     * @param  array<int, array<string, mixed>>  $currentParentRows
     * @param  array<int, array<string, mixed>>  $failedRows
     */
    protected function streamXlsxRows(
        string $fullPath,
        array &$headers,
        ?array &$currentParentData,
        array &$currentParentRows,
        int &$successCount,
        array &$failedRows
    ): void {
        $reader = new OpenSpoutXlsxReader;
        $reader->open($fullPath);

        try {
            $processedSheet = false;
            foreach ($reader->getSheetIterator() as $sheet) {
                if (! $sheet->isActive()) {
                    continue;
                }

                $this->consumeOpenSpoutSheet($sheet, $headers, $currentParentData, $currentParentRows, $successCount, $failedRows);
                $processedSheet = true;
                break;
            }

            // Fallback to first sheet if no sheet was flagged active
            if (! $processedSheet) {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $this->consumeOpenSpoutSheet($sheet, $headers, $currentParentData, $currentParentRows, $successCount, $failedRows);
                    break;
                }
            }
        } finally {
            $reader->close();
            gc_collect_cycles();
        }
    }

    /**
     * Consume rows from an OpenSpout sheet into the chunked import pipeline.
     *
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>|null  $currentParentData
     * @param  array<int, array<string, mixed>>  $currentParentRows
     * @param  array<int, array<string, mixed>>  $failedRows
     */
    protected function consumeOpenSpoutSheet(
        Sheet $sheet,
        array &$headers,
        ?array &$currentParentData,
        array &$currentParentRows,
        int &$successCount,
        array &$failedRows
    ): void {
        foreach ($sheet->getRowIterator() as $rowObj) {
            $rowArray = [];
            foreach ($rowObj->cells as $cell) {
                $value = $cell instanceof FormulaCell
                    ? ($cell->getComputedValue() ?? $cell->getValue())
                    : $cell->getValue();

                if ($value instanceof DateTimeInterface) {
                    $value = $value->format('Y-m-d H:i:s');
                } elseif ($value instanceof DateInterval) {
                    $value = $value->format('%H:%I:%S');
                } elseif (is_bool($value)) {
                    $value = $value ? '1' : '0';
                }

                $rowArray[] = $value;
            }

            if (empty($headers)) {
                if (empty(array_filter($rowArray, fn ($val) => $val !== null && $val !== ''))) {
                    continue;
                }

                $headers = $this->normalizeHeaderRow($rowArray);
                $this->detectInitialStockColumns($headers);

                continue;
            }

            $this->processRawImportRow($rowArray, $headers, $currentParentData, $currentParentRows, $successCount, $failedRows);
        }
    }

    /**
     * Fallback reader for legacy .xls workbooks using PhpSpreadsheet.
     *
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>|null  $currentParentData
     * @param  array<int, array<string, mixed>>  $currentParentRows
     * @param  array<int, array<string, mixed>>  $failedRows
     */
    protected function streamLegacySpreadsheetRows(
        string $fullPath,
        array &$headers,
        ?array &$currentParentData,
        array &$currentParentRows,
        int &$successCount,
        array &$failedRows
    ): void {
        $reader = IOFactory::createReaderForFile($fullPath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($fullPath);
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($sheet->getRowIterator() as $rowObj) {
            $cellIterator = $rowObj->getCellIterator();
            $cellIterator->setIterateOnlyExistingCells(false);

            $rowArray = [];
            foreach ($cellIterator as $cell) {
                $rowArray[] = $cell->isFormula() ? $cell->getCalculatedValue() : $cell->getValue();
            }

            if (empty($headers)) {
                if (empty(array_filter($rowArray, fn ($val) => $val !== null && $val !== ''))) {
                    continue;
                }

                $headers = $this->normalizeHeaderRow($rowArray);
                $this->detectInitialStockColumns($headers);

                continue;
            }

            $this->processRawImportRow($rowArray, $headers, $currentParentData, $currentParentRows, $successCount, $failedRows);
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet, $reader);
        gc_collect_cycles();
    }

    /**
     * Buffer a parsed parent product and flush when the chunk threshold is reached.
     *
     * @param  array<string, mixed>  $parentData
     * @param  array<int, array<string, mixed>>  $parentRows
     * @param  array<int, array<string, mixed>>  $failedRows
     */
    protected function enqueueParentForBatch(
        array $parentData,
        array $parentRows,
        int &$successCount,
        array &$failedRows
    ): void {
        $name = (string) ($parentData['name'] ?? '');
        if ($name !== '' && isset($this->pendingBatchNames[$name])) {
            $this->flushPendingBatch($successCount, $failedRows);
        }

        $this->pendingBatch[] = [
            'data' => $parentData,
            'rows' => $parentRows,
        ];
        if ($name !== '') {
            $this->pendingBatchNames[$name] = true;
        }

        if (count($this->pendingBatch) >= self::BATCH_CHUNK_SIZE) {
            $this->flushPendingBatch($successCount, $failedRows);
        }
    }

    /**
     * Flush the buffered batch through the bulk SQL import engine.
     *
     * @param  array<int, array<string, mixed>>  $failedRows
     */
    protected function flushPendingBatch(int &$successCount, array &$failedRows): void
    {
        if (empty($this->pendingBatch) || ! $this->businessCache) {
            return;
        }

        $result = $this->bulkImportService->processChunk(
            batch: $this->pendingBatch,
            business: $this->businessCache,
            user: $this->user,
            existingProductsCache: $this->existingProductsCache,
            activeOutletIds: $this->activeOutletIdsCache,
            outletsById: $this->outletsByIdCache,
            sessionAdjustmentsByOutlet: $this->sessionAdjustmentsByOutlet,
        );

        $successCount += $result['success_count'];
        if (! empty($result['failed_rows'])) {
            $failedRows = array_merge($failedRows, $result['failed_rows']);
        }

        foreach ($result['mutated_products'] as $mutated) {
            $product = $mutated['product'];
            $this->existingProductsCache[$product->name] = $product;
            $this->recordProcessedCodes($product, $mutated['data']);
        }

        if ($result['mutated_inventory']) {
            $this->hasMutatedInventory = true;
        }

        $this->pendingBatch = [];
        $this->pendingBatchNames = [];
        gc_collect_cycles();
    }

    protected function recordProcessedCodes(Product $product, array $data): void
    {
        if (! empty($data['code'])) {
            $this->existingSkusCache[$data['code']] = $product->id;
        }
        if (! empty($data['barcode'])) {
            $this->existingBarcodesCache[$data['barcode']] = $product->id;
        }
        if (! empty($data['variant_combinations'])) {
            foreach ($data['variant_combinations'] as $combo) {
                if (! empty($combo['sku'])) {
                    $this->existingSkusCache[$combo['sku']] = $product->id;
                }
                if (! empty($combo['barcode'])) {
                    $this->existingBarcodesCache[$combo['barcode']] = $product->id;
                }
            }
        }
    }

    protected function buildParentData(array $row): array
    {
        $normalizedRow = $this->normalizeRow($row);

        $kode = trim((string) ($this->getRowField($normalizedRow, ['sku', 'kode layanan', 'kode layanan / sku']) ?? ''));
        $barcode = trim((string) ($this->getRowField($normalizedRow, ['barcode']) ?? ''));
        $nama = trim((string) ($this->getRowField($normalizedRow, ['nama produk', 'nama layanan']) ?? ''));
        $kategori = trim((string) ($this->getRowField($normalizedRow, ['kategori']) ?? ''));
        $deskripsi = trim((string) ($this->getRowField($normalizedRow, ['deskripsi']) ?? ''));
        $tipeInput = mb_strtolower(trim((string) ($this->getRowField($normalizedRow, ['tipe produk']) ?? '')));
        $hasServiceHeaders = $this->hasAnyRowKey($normalizedRow, ['nama layanan', 'tarif layanan', 'tarif dasar']);
        $tipe = $tipeInput ?: ($hasServiceHeaders ? 'service' : 'basic');
        $v1Name = trim((string) ($this->getRowField($normalizedRow, ['nama varian 1']) ?? ''));
        $v1Opt = trim((string) ($this->getRowField($normalizedRow, ['opsi varian 1']) ?? ''));
        $harga = (float) ($this->getRowField($normalizedRow, ['harga jual', 'tarif layanan', 'harga dasar', 'tarif dasar']) ?? 0);
        $satuan = trim((string) ($this->getRowField($normalizedRow, ['satuan']) ?? ''));
        $lacakStok = ($tipe === 'service' || $this->hasAnyRowKey($normalizedRow, ['nama layanan']))
            ? false
            : (mb_strtolower(trim((string) ($this->getRowField($normalizedRow, ['lacak stok']) ?? 'ya'))) === 'ya');
        $minStok = (float) ($this->getRowField($normalizedRow, ['minimum stok']) ?? 0);
        $hargaBeli = $this->parseNonNegativeFloat($this->getRowField($normalizedRow, ['harga beli']), 'Harga Beli');
        $statusTampil = mb_strtolower(trim((string) ($this->getRowField($normalizedRow, ['status tampil']) ?? 'ya'))) === 'ya';

        // Check SKU & Barcode cross-field collisions and uniqueness
        $existingProduct = $this->existingProductsCache[$nama] ?? null;

        if (! empty($kode)) {
            if (isset($this->existingSkusCache[$kode]) && $this->existingSkusCache[$kode] !== $existingProduct?->id) {
                throw new Exception("Kode SKU '{$kode}' sudah digunakan oleh produk lain.");
            }
            if (isset($this->existingBarcodesCache[$kode]) && $this->existingBarcodesCache[$kode] !== $existingProduct?->id) {
                throw new Exception("Kode SKU '{$kode}' tidak boleh sama dengan Barcode produk lain.");
            }
            if (isset($this->fileSkus[$kode])) {
                throw new Exception("Kode SKU '{$kode}' duplikat di dalam file impor.");
            }
            $this->fileSkus[$kode] = true;
        }

        if (! empty($barcode)) {
            if (isset($this->existingBarcodesCache[$barcode]) && $this->existingBarcodesCache[$barcode] !== $existingProduct?->id) {
                throw new Exception("Barcode '{$barcode}' sudah digunakan oleh produk lain.");
            }
            if (isset($this->existingSkusCache[$barcode]) && $this->existingSkusCache[$barcode] !== $existingProduct?->id) {
                throw new Exception("Barcode '{$barcode}' tidak boleh sama dengan Kode SKU produk lain.");
            }
            if (! empty($kode) && $kode === $barcode) {
                throw new Exception("Barcode '{$barcode}' tidak boleh sama dengan Kode SKU pada baris yang sama.");
            }
            if (isset($this->fileBarcodes[$barcode])) {
                throw new Exception("Barcode '{$barcode}' duplikat di dalam file impor.");
            }
            $this->fileBarcodes[$barcode] = true;
        }

        // SaaS Feature Gating: Variant check
        $hasVariantInRow = ! empty($v1Name) && ! empty($v1Opt);
        if ($hasVariantInRow && ! $this->hasVariantFeature) {
            throw new Exception('Fitur varian produk tidak tersedia pada paket langganan Anda. Silakan upgrade paket untuk mengimpor produk dengan varian.');
        }

        // Category lookup (in-memory)
        $categoryId = null;
        if (! empty($kategori)) {
            if (! isset($this->categoriesCache[$kategori])) {
                $cat = ProductCategory::create([
                    'business_id' => $this->businessId,
                    'name' => $kategori,
                ]);
                $this->categoriesCache[$kategori] = $cat->id;
            }
            $categoryId = $this->categoriesCache[$kategori];
        }

        // UOM lookup (in-memory, supports both name and symbol/code case-insensitively)
        $uomId = null;
        if (! empty($satuan) && $lacakStok) {
            $satuanKey = mb_strtolower($satuan);
            if (isset($this->uomsCache[$satuanKey])) {
                $uomId = $this->uomsCache[$satuanKey];
            } else {
                throw new Exception("Satuan '{$satuan}' tidak ditemukan pada sistem.");
            }
        }

        // Process Outlets explicitly so both Ya and Tidak are synced to outlet_product & inventory balances
        $outletsPayload = null;
        $hasOutletColumns = false;
        $targetOutletIds = [];

        if ($this->hasMultiOutletFeature && $this->activeOutletsCache && $this->activeOutletsCache->count() > 1) {
            $collectedOutlets = [];
            foreach ($this->activeOutletsCache as $outlet) {
                $colKey = 'outlet: '.mb_strtolower(trim($outlet->name));
                if (array_key_exists($colKey, $normalizedRow)) {
                    $hasOutletColumns = true;
                    $val = mb_strtolower(trim((string) ($normalizedRow[$colKey] ?? '')));
                    $isEnabled = in_array($val, ['ya', 'yes', '1', 'true'], true);
                    $collectedOutlets[] = [
                        'outlet_id' => $outlet->id,
                        'is_enabled' => $isEnabled,
                        'is_available' => $isEnabled,
                    ];
                    if ($isEnabled) {
                        $targetOutletIds[] = $outlet->id;
                    }
                }
            }

            if ($hasOutletColumns) {
                $outletsPayload = $collectedOutlets;
            }
        }

        if (! $hasOutletColumns) {
            $targetOutletIds = $this->activeOutletIdsCache;
        }

        $initialStocks = [];
        $legacyStokAwal = 0.0;
        if (! $hasVariantInRow) {
            [$initialStocks, $legacyStokAwal] = $this->resolveInitialStocksForRow(
                $normalizedRow,
                $targetOutletIds,
                $hargaBeli,
                $lacakStok
            );
        }

        $data = [
            'business_id' => $this->businessId,
            'user' => $this->user,
            'skip_initial_stock_if_has_stock' => true,
            'code' => $kode,
            'barcode' => $barcode,
            'name' => $nama,
            'product_category_id' => $categoryId,
            'description' => $deskripsi,
            'product_type' => $tipe,
            'base_price' => $harga,
            'track_inventory' => $lacakStok,
            'minimum_stock' => $minStok,
            'initial_stock' => $legacyStokAwal,
            'purchase_price' => ! $hasVariantInRow ? $hargaBeli : 0.0,
            'initial_stocks' => $initialStocks,
            'uom_id' => $uomId,
            'is_show' => $statusTampil,
            'has_variant' => false,
            'has_modifier' => $existingProduct ? (bool) $existingProduct->has_modifier : false,
            'has_recipe' => $existingProduct ? (bool) $existingProduct->has_recipe : false,
            'sellable' => $existingProduct ? (bool) $existingProduct->sellable : true,
            'purchasable' => $existingProduct ? (bool) $existingProduct->purchasable : false,
            'variants' => [],
            'variant_combinations' => [],
            'outlets' => $outletsPayload,
            '_target_outlet_ids' => $targetOutletIds,
            '_preloaded_business' => $this->businessCache,
            '_preloaded_active_outlet_ids' => $this->activeOutletIdsCache,
            '_preloaded_outlets_by_id' => $this->outletsByIdCache,
            '_skip_audit_log' => true,
        ];

        // If parent has variant info, process it
        if ($hasVariantInRow) {
            $this->buildChildData($data, $row);
        }

        return $data;
    }

    protected function buildChildData(array &$data, array $row): void
    {
        if (! $this->hasVariantFeature) {
            throw new Exception('Fitur varian produk tidak tersedia pada paket langganan Anda. Silakan upgrade paket untuk mengimpor produk dengan varian.');
        }

        $normalizedRow = $this->normalizeRow($row);

        $kode = trim((string) ($this->getRowField($normalizedRow, ['sku']) ?? ''));
        $barcode = trim((string) ($this->getRowField($normalizedRow, ['barcode']) ?? ''));
        $v1Name = trim((string) ($this->getRowField($normalizedRow, ['nama varian 1']) ?? ''));
        $v1Opt = trim((string) ($this->getRowField($normalizedRow, ['opsi varian 1']) ?? ''));
        $v2Name = trim((string) ($this->getRowField($normalizedRow, ['nama varian 2']) ?? ''));
        $v2Opt = trim((string) ($this->getRowField($normalizedRow, ['opsi varian 2']) ?? ''));

        $hargaStr = trim((string) ($this->getRowField($normalizedRow, ['harga jual', 'harga dasar']) ?? ''));
        $harga = $hargaStr !== '' ? (float) $hargaStr : $data['base_price'];

        $minStokStr = trim((string) ($this->getRowField($normalizedRow, ['minimum stok']) ?? ''));
        $minStok = $minStokStr !== '' ? (float) $minStokStr : ($data['minimum_stock'] ?? 0);

        $hargaBeli = $this->parseNonNegativeFloat($this->getRowField($normalizedRow, ['harga beli']), 'Harga Beli');

        if (empty($v1Name) || empty($v1Opt)) {
            throw new Exception('Varian 1 (Nama & Opsi) harus diisi untuk baris anak.');
        }

        $existingProduct = $this->existingProductsCache[$data['name']] ?? null;

        if (! empty($kode)) {
            if (isset($this->existingSkusCache[$kode]) && $this->existingSkusCache[$kode] !== $existingProduct?->id) {
                throw new Exception("Kode SKU '{$kode}' sudah digunakan oleh produk lain.");
            }
            if (isset($this->existingBarcodesCache[$kode]) && $this->existingBarcodesCache[$kode] !== $existingProduct?->id) {
                throw new Exception("Kode SKU '{$kode}' tidak boleh sama dengan Barcode produk lain.");
            }
            if (isset($this->fileSkus[$kode])) {
                throw new Exception("Kode SKU '{$kode}' duplikat di antara varian pada file impor.");
            }
            $this->fileSkus[$kode] = true;
        }

        if (! empty($barcode)) {
            if (isset($this->existingBarcodesCache[$barcode]) && $this->existingBarcodesCache[$barcode] !== $existingProduct?->id) {
                throw new Exception("Barcode '{$barcode}' sudah digunakan oleh produk lain.");
            }
            if (isset($this->existingSkusCache[$barcode]) && $this->existingSkusCache[$barcode] !== $existingProduct?->id) {
                throw new Exception("Barcode '{$barcode}' tidak boleh sama dengan Kode SKU produk lain.");
            }
            if (! empty($kode) && $kode === $barcode) {
                throw new Exception("Barcode '{$barcode}' tidak boleh sama dengan Kode SKU varian pada baris yang sama.");
            }
            if (isset($this->fileBarcodes[$barcode])) {
                throw new Exception("Barcode '{$barcode}' duplikat di antara varian pada file impor.");
            }
            $this->fileBarcodes[$barcode] = true;
        }

        $data['has_variant'] = true;

        $options = [];
        $options[$v1Name] = $v1Opt;

        // Variant group 1
        $vg1Index = collect($data['variants'])->search(fn ($g) => $g['name'] === $v1Name);
        if ($vg1Index === false) {
            $data['variants'][] = ['name' => $v1Name, 'options' => [['name' => $v1Opt]]];
        } else {
            $opt1Index = collect($data['variants'][$vg1Index]['options'])->search(fn ($o) => $o['name'] === $v1Opt);
            if ($opt1Index === false) {
                $data['variants'][$vg1Index]['options'][] = ['name' => $v1Opt];
            }
        }

        // Variant group 2
        if (! empty($v2Name) && ! empty($v2Opt)) {
            $options[$v2Name] = $v2Opt;
            $vg2Index = collect($data['variants'])->search(fn ($g) => $g['name'] === $v2Name);
            if ($vg2Index === false) {
                $data['variants'][] = ['name' => $v2Name, 'options' => [['name' => $v2Opt]]];
            } else {
                $opt2Index = collect($data['variants'][$vg2Index]['options'])->search(fn ($o) => $o['name'] === $v2Opt);
                if ($opt2Index === false) {
                    $data['variants'][$vg2Index]['options'][] = ['name' => $v2Opt];
                }
            }
        }

        [$comboInitialStocks, $legacyStokAwal] = $this->resolveInitialStocksForRow(
            $normalizedRow,
            $data['_target_outlet_ids'] ?? [],
            $hargaBeli,
            (bool) ($data['track_inventory'] ?? false)
        );

        $data['variant_combinations'][] = [
            'options' => $options,
            'sku' => $kode,
            'barcode' => $barcode,
            'price' => $harga,
            'minimum_stock' => $minStok,
            'initial_stock' => $legacyStokAwal,
            'purchase_price' => $hargaBeli,
            'initial_stocks' => $comboInitialStocks,
        ];
    }

    /**
     * Normalize row keys to lowercase trimmed strings for resilient header matching.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function normalizeRow(array $row): array
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $normalized[mb_strtolower(trim((string) $key))] = $value;
        }

        return $normalized;
    }

    /**
     * Retrieve the first non-null value matching any candidate lowercase header keys.
     *
     * @param  array<string, mixed>  $normalizedRow
     * @param  array<int, string>  $keys
     */
    protected function getRowField(array $normalizedRow, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $normalizedRow) && $normalizedRow[$key] !== null && $normalizedRow[$key] !== '') {
                return $normalizedRow[$key];
            }
        }

        return null;
    }

    /**
     * Check whether any candidate lowercase header key exists in the normalized row.
     *
     * @param  array<string, mixed>  $normalizedRow
     * @param  array<int, string>  $keys
     */
    protected function hasAnyRowKey(array $normalizedRow, array $keys): bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $normalizedRow)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve per-outlet initial stock entries (or legacy single-column fallback) for a row.
     *
     * @param  array<string, mixed>  $normalizedRow
     * @param  array<int, string>  $targetOutletIds
     * @return array{0: array<int, array<string, mixed>>, 1: float}
     */
    protected function resolveInitialStocksForRow(
        array $normalizedRow,
        array $targetOutletIds,
        float $hargaBeli,
        bool $trackInventory
    ): array {
        if ($this->hasPerOutletInitialStockColumns && $this->activeOutletsCache) {
            $initialStocks = [];
            $targetLookup = array_flip($targetOutletIds);

            foreach ($this->activeOutletsCache as $outlet) {
                $colKey = 'stok awal: '.mb_strtolower(trim($outlet->name));
                if (! array_key_exists($colKey, $normalizedRow)) {
                    continue;
                }

                $qty = $this->parseNonNegativeFloat($normalizedRow[$colKey], 'Stok Awal: '.$outlet->name);
                if ($trackInventory && $qty > 0 && isset($targetLookup[$outlet->id])) {
                    $initialStocks[] = [
                        'outlet_id' => $outlet->id,
                        'qty' => $qty,
                        'initial_stock' => $qty,
                        'purchase_price' => $hargaBeli,
                        'unit_cost' => $hargaBeli,
                    ];
                }
            }

            return [$initialStocks, 0.0];
        }

        $stokAwal = $this->parseNonNegativeFloat($this->getRowField($normalizedRow, ['stok awal']), 'Stok Awal');
        $initialStocks = [];
        if ($trackInventory && $stokAwal > 0) {
            foreach ($targetOutletIds as $outletId) {
                $initialStocks[] = [
                    'outlet_id' => $outletId,
                    'qty' => $stokAwal,
                    'initial_stock' => $stokAwal,
                    'purchase_price' => $hargaBeli,
                    'unit_cost' => $hargaBeli,
                ];
            }
        }

        return [$initialStocks, $stokAwal];
    }

    /**
     * Parse an optional numeric value ensuring it is non-negative.
     */
    protected function parseNonNegativeFloat(mixed $raw, string $fieldLabel): float
    {
        if ($raw === null || trim((string) $raw) === '') {
            return 0.0;
        }

        $str = trim((string) $raw);
        if (! is_numeric($str) || (float) $str < 0) {
            throw new Exception("{$fieldLabel} harus berupa angka 0 atau lebih.");
        }

        return (float) $str;
    }
}
