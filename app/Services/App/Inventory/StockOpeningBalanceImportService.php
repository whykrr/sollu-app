<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Enums\OpeningBalanceMode;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\User;
use DateInterval;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader as OpenSpoutXlsxReader;
use OpenSpout\Reader\XLSX\Sheet;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Memory-safe, streaming Excel/CSV importer for Opening Balance & Migration Correction documents.
 * Uses 1 preloaded catalog query scoped to active outlet items (O(1) lookup per row) and
 * delegates document persistence/ledger replay to StockOpeningBalanceService batch engine.
 */
class StockOpeningBalanceImportService
{
    public function __construct(
        protected StockOpeningBalanceService $openingBalanceService,
    ) {}

    /**
     * Synchronous wrapper for UploadedFile callers (validates and throws on all-failed/empty imports).
     */
    public function import(
        UploadedFile $file,
        string $outletId,
        OpeningBalanceMode $mode,
        User $user,
        bool $saveAsDraft = true,
        ?string $effectiveDate = null,
        ?string $notes = null,
    ): StockOpeningBalance {
        $result = $this->importFromPath(
            fullPath: $file->getRealPath(),
            outletId: $outletId,
            mode: $mode,
            user: $user,
            saveAsDraft: $saveAsDraft,
            effectiveDate: $effectiveDate,
            notes: $notes,
            extension: strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension())),
        );

        if ($result['failed_rows'] !== [] && $result['document'] === null) {
            $messages = array_map(
                static fn (array $row): string => (string) ($row['Pesan Error'] ?? 'Baris tidak valid.'),
                array_slice($result['failed_rows'], 0, 10)
            );

            throw ValidationException::withMessages(['file' => $messages]);
        }

        if ($result['document'] === null) {
            throw ValidationException::withMessages([
                'file' => 'Tidak ada baris berisi nilai stok target, selisih, atau HPP baru untuk diimpor.',
            ]);
        }

        return $result['document'];
    }

    /**
     * Stream-read an Excel/CSV file from disk using partial-success semantics:
     * valid rows are persisted into a single StockOpeningBalance document while invalid rows
     * are collected with error explanations for failed-row export.
     *
     * @return array{
     *     document: ?StockOpeningBalance,
     *     success_count: int,
     *     failed_rows: array<int, array<string, mixed>>
     * }
     */
    public function importFromPath(
        string $fullPath,
        string $outletId,
        OpeningBalanceMode $mode,
        User $user,
        bool $saveAsDraft = true,
        ?string $effectiveDate = null,
        ?string $notes = null,
        ?string $extension = null,
    ): array {
        $ext = strtolower($extension ?: pathinfo($fullPath, PATHINFO_EXTENSION));

        // 1 query: Preload only tracked inventory items active at the target outlet
        $catalogQuery = DB::table('inventory_items')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id');

        InventoryItemSearchService::applyActiveOutletScope(
            $catalogQuery,
            (string) $user->business_id,
            $outletId,
            true,
        );

        $catalogRows = $catalogQuery->get([
            'inventory_items.id',
            'inventory_items.name',
            'product_items.sku',
        ]);

        $bySku = [];
        $byName = [];
        foreach ($catalogRows as $cat) {
            $skuKey = mb_strtolower(trim((string) ($cat->sku ?? '')));
            if ($skuKey !== '') {
                $bySku[$skuKey] = (string) $cat->id;
            }
            $nameKey = mb_strtolower(trim((string) $cat->name));
            if ($nameKey !== '') {
                $byName[$nameKey] = (string) $cat->id;
            }
        }

        $headers = [];
        $itemsPayload = [];
        $seenItemIds = [];
        $failedRows = [];
        $hasAnyDataRow = false;

        $this->streamRows($fullPath, $ext, function (array $row, int $rowNumber) use (
            &$headers,
            &$itemsPayload,
            &$seenItemIds,
            &$failedRows,
            &$hasAnyDataRow,
            $bySku,
            $byName,
            $mode,
        ): void {
            if ($this->isEmptyRow($row)) {
                return;
            }

            if ($headers === []) {
                $headers = $this->normalizeHeaderRow($row);

                return;
            }

            $hasAnyDataRow = true;

            $sku = trim((string) ($row[0] ?? ''));
            $name = trim((string) ($row[1] ?? ''));
            $inputModeRaw = strtolower(trim((string) ($row[5] ?? 'target')));
            $qtyRaw = $row[6] ?? null;
            $newCostRaw = $row[7] ?? null;
            $itemNote = trim((string) ($row[8] ?? ''));

            // Skip rows with no adjustment target/delta and no new cost
            $hasQty = $qtyRaw !== null && trim((string) $qtyRaw) !== '';
            $hasCost = $newCostRaw !== null && trim((string) $newCostRaw) !== '';
            if (! $hasQty && ! $hasCost) {
                return;
            }

            $inventoryItemId = null;
            if ($sku !== '' && isset($bySku[mb_strtolower($sku)])) {
                $inventoryItemId = $bySku[mb_strtolower($sku)];
            } elseif ($name !== '' && isset($byName[mb_strtolower($name)])) {
                $inventoryItemId = $byName[mb_strtolower($name)];
            }

            if ($inventoryItemId === null) {
                $failedRows[] = $this->formatFailedRow(
                    $headers,
                    $row,
                    "Baris {$rowNumber}: Barang dengan SKU '{$sku}' / Nama '{$name}' tidak ditemukan, tidak aktif di outlet ini, atau tidak melacak stok."
                );

                return;
            }

            if (isset($seenItemIds[$inventoryItemId])) {
                $failedRows[] = $this->formatFailedRow(
                    $headers,
                    $row,
                    "Baris {$rowNumber}: Barang dengan SKU '{$sku}' / Nama '{$name}' duplikat di dalam berkas impor."
                );

                return;
            }

            $inputMode = in_array($inputModeRaw, ['target', 'delta', 'cost_only'], true)
                ? $inputModeRaw
                : ($mode === OpeningBalanceMode::CostRevaluation ? 'cost_only' : 'target');

            $entry = [
                'inventory_item_id' => $inventoryItemId,
                'input_mode' => $inputMode,
                'notes' => $itemNote !== '' ? $itemNote : null,
            ];

            if ($hasQty && $inputMode !== 'cost_only') {
                $qtyNum = $this->parseNumber($qtyRaw);
                if ($qtyNum === null) {
                    $failedRows[] = $this->formatFailedRow(
                        $headers,
                        $row,
                        "Baris {$rowNumber}: Nilai stok tidak valid ('{$qtyRaw}')."
                    );

                    return;
                }
                if ($inputMode === 'target') {
                    if ($qtyNum < 0) {
                        $failedRows[] = $this->formatFailedRow(
                            $headers,
                            $row,
                            "Baris {$rowNumber}: Stok target tidak boleh bernilai negatif."
                        );

                        return;
                    }
                    $entry['target_qty'] = $qtyNum;
                } else {
                    $entry['qty_delta'] = $qtyNum;
                }
            }

            if ($hasCost) {
                $costNum = $this->parseNumber($newCostRaw);
                if ($costNum === null || $costNum < 0) {
                    $failedRows[] = $this->formatFailedRow(
                        $headers,
                        $row,
                        "Baris {$rowNumber}: HPP baru tidak valid atau negatif ('{$newCostRaw}')."
                    );

                    return;
                }
                $entry['new_average_cost'] = $costNum;
            }

            $seenItemIds[$inventoryItemId] = true;
            $itemsPayload[] = $entry;
        });

        if (! $hasAnyDataRow && $headers === []) {
            throw ValidationException::withMessages([
                'file' => 'Berkas impor kosong atau tidak memiliki baris data.',
            ]);
        }

        if ($itemsPayload === []) {
            return [
                'document' => null,
                'success_count' => 0,
                'failed_rows' => $failedRows,
            ];
        }

        $doc = $this->openingBalanceService->create([
            'outlet_id' => $outletId,
            'mode' => $mode->value,
            'effective_date' => $effectiveDate ?: now()->toDateString(),
            'is_draft' => $saveAsDraft,
            'notes' => $notes ?: 'Impor Excel Saldo Awal & Koreksi Migrasi',
            'items' => $itemsPayload,
        ], $user, source: 'excel_import');

        return [
            'document' => $doc,
            'success_count' => count($itemsPayload),
            'failed_rows' => $failedRows,
        ];
    }

    /**
     * Stream rows in O(1) memory for XLSX (OpenSpout) and CSV, with PhpSpreadsheet read-only fallback for legacy XLS.
     *
     * @param  callable(array<int, mixed>, int): void  $onRow
     */
    protected function streamRows(string $fullPath, string $extension, callable $onRow): void
    {
        if ($extension === 'csv') {
            $this->streamCsvRows($fullPath, $onRow);

            return;
        }

        if ($extension === 'xlsx') {
            $this->streamXlsxRows($fullPath, $onRow);

            return;
        }

        $this->streamSpreadsheetRows($fullPath, $onRow);
    }

    protected function streamCsvRows(string $fullPath, callable $onRow): void
    {
        if (($handle = fopen($fullPath, 'r')) === false) {
            return;
        }

        $rowNumber = 0;
        while (($row = fgetcsv($handle)) !== false) {
            $rowNumber++;
            $onRow($row, $rowNumber);
        }

        fclose($handle);
        gc_collect_cycles();
    }

    protected function streamXlsxRows(string $fullPath, callable $onRow): void
    {
        $reader = new OpenSpoutXlsxReader;
        $reader->open($fullPath);

        try {
            $processedSheet = false;
            foreach ($reader->getSheetIterator() as $sheet) {
                if (! $sheet->isActive()) {
                    continue;
                }
                $this->consumeOpenSpoutSheet($sheet, $onRow);
                $processedSheet = true;
                break;
            }

            if (! $processedSheet) {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $this->consumeOpenSpoutSheet($sheet, $onRow);
                    break;
                }
            }
        } finally {
            $reader->close();
            gc_collect_cycles();
        }
    }

    protected function consumeOpenSpoutSheet(Sheet $sheet, callable $onRow): void
    {
        $rowNumber = 0;
        foreach ($sheet->getRowIterator() as $rowObj) {
            $rowNumber++;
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

            $onRow($rowArray, $rowNumber);
        }
    }

    protected function streamSpreadsheetRows(string $fullPath, callable $onRow): void
    {
        $reader = IOFactory::createReaderForFile($fullPath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($fullPath);
        $sheet = $spreadsheet->getActiveSheet();

        $rowNumber = 0;
        foreach ($sheet->getRowIterator() as $rowObj) {
            $rowNumber++;
            $cellIterator = $rowObj->getCellIterator();
            $cellIterator->setIterateOnlyExistingCells(false);

            $rowArray = [];
            foreach ($cellIterator as $cell) {
                $rowArray[] = $cell->isFormula() ? $cell->getCalculatedValue() : $cell->getValue();
            }

            $onRow($rowArray, $rowNumber);
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
        gc_collect_cycles();
    }

    /**
     * @param  array<int, mixed>  $rawHeaders
     * @return array<int, string>
     */
    protected function normalizeHeaderRow(array $rawHeaders): array
    {
        return array_map(static function (mixed $h, int $idx): string {
            $clean = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', trim((string) $h)));

            return $clean !== '' ? $clean : 'Kolom '.($idx + 1);
        }, $rawHeaders, array_keys($rawHeaders));
    }

    /**
     * @param  array<int, mixed>  $row
     */
    protected function isEmptyRow(array $row): bool
    {
        foreach ($row as $val) {
            if ($val !== null && trim((string) $val) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, mixed>  $row
     * @return array<string, mixed>
     */
    protected function formatFailedRow(array $headers, array $row, string $errorMessage): array
    {
        $formatted = [];
        $colCount = max(count($headers), 9);

        for ($i = 0; $i < $colCount; $i++) {
            $header = $headers[$i] ?? 'Kolom '.($i + 1);
            $formatted[$header] = $row[$i] ?? '';
        }

        $formatted['Pesan Error'] = $errorMessage;

        return $formatted;
    }

    private function parseNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        $normalized = str_replace([' ', ','], ['', '.'], $str);
        if (! is_numeric($normalized)) {
            return null;
        }

        return (float) $normalized;
    }
}
