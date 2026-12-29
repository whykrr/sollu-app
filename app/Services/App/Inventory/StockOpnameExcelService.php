<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Enums\StockOpnameScope;
use App\Enums\StockOpnameStatus;
use App\Models\Inventory\StockOpname;
use App\Models\User;
use DateInterval;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader as OpenSpoutXlsxReader;
use OpenSpout\Reader\XLSX\Sheet;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Memory-safe Excel/CSV importer for Stock Opname counting worksheets.
 *
 * Rules:
 * - Strict Scope Validation for category / raw_materials / all_outlet (rejects unknown SKUs).
 * - Auto-Add allowed for custom scope if SKU is an active tracked item at the session outlet.
 * - Detects duplicate SKUs within the same file.
 * - Empty physical count cells are skipped (supports partial batch counting); "0" counts as zero.
 * - Handles Excel FormulaCell calculated values, comma decimals ("12,5"), and UTF-8 BOM CSVs.
 */
class StockOpnameExcelService
{
    public function __construct(
        protected StockOpnameService $opnameService,
    ) {}

    /**
     * @return array{
     *     opname: StockOpname,
     *     updated_count: int,
     *     skipped_count: int,
     *     failed_rows: array<int, array{row: int, identifier: string, reason: string}>
     * }
     */
    public function import(StockOpname $opname, UploadedFile $file, User $actor, ?int $expectedVersion = null): array
    {
        return $this->importFromPath(
            opname: $opname,
            fullPath: (string) $file->getRealPath(),
            actor: $actor,
            extension: strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension())),
            expectedVersion: $expectedVersion,
        );
    }

    /**
     * @return array{
     *     opname: StockOpname,
     *     updated_count: int,
     *     skipped_count: int,
     *     failed_rows: array<int, array{row: int, identifier: string, reason: string}>
     * }
     */
    public function importFromPath(
        StockOpname $opname,
        string $fullPath,
        User $actor,
        ?string $extension = null,
        ?int $expectedVersion = null,
    ): array {
        if ($opname->status !== StockOpnameStatus::InProgress) {
            throw ValidationException::withMessages([
                'file' => 'Impor hasil hitung hanya dapat dilakukan pada sesi berstatus Sedang Dihitung.',
            ]);
        }

        $ext = strtolower($extension ?: pathinfo($fullPath, PATHINFO_EXTENSION));
        $rawRows = $this->readRows($fullPath, $ext);

        if (count($rawRows) < 2) {
            throw ValidationException::withMessages([
                'file' => 'File tidak berisi baris data hasil hitung.',
            ]);
        }

        // Normalize headers (strip UTF-8 BOM, lowercase)
        $headers = array_map(
            static fn ($h): string => mb_strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))),
            $rawRows[0]
        );

        $skuIdx = $this->findColumnIndex($headers, ['sku', 'kode sku', 'kode barang']);
        $barcodeIdx = $this->findColumnIndex($headers, ['barcode', 'kode barcode']);
        $nameIdx = $this->findColumnIndex($headers, ['nama barang', 'nama item', 'nama', 'name']);
        $actualIdx = $this->findColumnIndex($headers, ['stok fisik', 'jumlah fisik', 'fisik', 'actual_qty', 'actual']);

        if ($actualIdx === null) {
            throw ValidationException::withMessages([
                'file' => 'Kolom "Stok Fisik" tidak ditemukan. Gunakan template resmi Stock Opname.',
            ]);
        }

        if ($skuIdx === null && $barcodeIdx === null && $nameIdx === null) {
            throw ValidationException::withMessages([
                'file' => 'File wajib memiliki minimal kolom "SKU", "Barcode", atau "Nama Barang".',
            ]);
        }

        // 1 query: preload current session items
        $sessionItems = DB::table('stock_opname_items as soi')
            ->join('inventory_items as ii', 'soi.inventory_item_id', '=', 'ii.id')
            ->leftJoin('product_items as pi', 'ii.product_item_id', '=', 'pi.id')
            ->where('soi.stock_opname_id', $opname->id)
            ->get(['ii.id', 'ii.name', 'pi.sku', 'pi.barcode']);

        $sessionBySku = [];
        $sessionByBarcode = [];
        $sessionByName = [];
        foreach ($sessionItems as $item) {
            $this->indexCatalogItem($item, $sessionBySku, $sessionByBarcode, $sessionByName);
        }

        $scope = $opname->scope_type instanceof StockOpnameScope
            ? $opname->scope_type
            : StockOpnameScope::tryFrom((string) $opname->scope_type);
        $allowAutoAdd = $scope === StockOpnameScope::CUSTOM;

        // 1 optional query for custom scope auto-add lookup
        $outletBySku = [];
        $outletByBarcode = [];
        $outletByName = [];
        if ($allowAutoAdd) {
            $outletCatalog = InventoryItemSearchService::buildActiveOutletItemsQuery(
                businessId: (string) $actor->business_id,
                outletId: (string) $opname->outlet_id,
                onlyActiveInOutlet: true,
                includeBalanceJoin: false,
            )->get(['inventory_items.id', 'inventory_items.name', 'product_items.sku', 'product_items.barcode']);

            foreach ($outletCatalog as $item) {
                $this->indexCatalogItem($item, $outletBySku, $outletByBarcode, $outletByName);
            }
        }

        $validUpdates = [];
        $seenItemIds = [];
        $failedRows = [];
        $skippedCount = 0;

        for ($i = 1, $total = count($rawRows); $i < $total; $i++) {
            $row = $rawRows[$i];
            $excelRowNumber = $i + 1;

            $sku = $skuIdx !== null ? trim((string) ($row[$skuIdx] ?? '')) : '';
            $barcode = $barcodeIdx !== null ? trim((string) ($row[$barcodeIdx] ?? '')) : '';
            $name = $nameIdx !== null ? trim((string) ($row[$nameIdx] ?? '')) : '';
            $rawActual = $row[$actualIdx] ?? null;

            $identifier = $sku ?: ($barcode ?: ($name ?: "Baris {$excelRowNumber}"));

            // Empty row -> skip
            if ($sku === '' && $barcode === '' && $name === '' && ($rawActual === null || trim((string) $rawActual) === '')) {
                $skippedCount++;

                continue;
            }

            // Empty physical count cell -> skip (partial count allowed)
            if ($rawActual === null || (is_string($rawActual) && trim($rawActual) === '')) {
                $skippedCount++;

                continue;
            }

            $parsedQty = $this->parseNumeric($rawActual);
            if ($parsedQty === null) {
                $failedRows[] = [
                    'row' => $excelRowNumber,
                    'identifier' => $identifier,
                    'reason' => "Nilai stok fisik tidak valid: \"{$rawActual}\".",
                ];

                continue;
            }

            if ($parsedQty < 0) {
                $failedRows[] = [
                    'row' => $excelRowNumber,
                    'identifier' => $identifier,
                    'reason' => 'Stok fisik tidak boleh bernilai negatif.',
                ];

                continue;
            }

            $resolvedId = $this->resolveItemId($sku, $barcode, $name, $sessionBySku, $sessionByBarcode, $sessionByName);
            if ($resolvedId === null && $allowAutoAdd) {
                $resolvedId = $this->resolveItemId($sku, $barcode, $name, $outletBySku, $outletByBarcode, $outletByName);
            }

            if ($resolvedId === null) {
                $failedRows[] = [
                    'row' => $excelRowNumber,
                    'identifier' => $identifier,
                    'reason' => $allowAutoAdd
                        ? 'Barang tidak ditemukan atau tidak aktif di outlet ini.'
                        : 'Barang tidak termasuk dalam cakupan sesi opname ini.',
                ];

                continue;
            }

            if (isset($seenItemIds[$resolvedId])) {
                $failedRows[] = [
                    'row' => $excelRowNumber,
                    'identifier' => $identifier,
                    'reason' => 'Duplikat barang dalam file impor (muncul lebih dari satu kali).',
                ];

                continue;
            }

            $seenItemIds[$resolvedId] = true;
            $validUpdates[] = [
                'inventory_item_id' => $resolvedId,
                'actual_qty' => $parsedQty,
            ];
        }

        if ($validUpdates !== []) {
            $opname = $this->opnameService->saveItemCounts(
                opname: $opname,
                rows: $validUpdates,
                actor: $actor,
                expectedVersion: $expectedVersion,
                allowAutoAdd: $allowAutoAdd,
            );
        }

        return [
            'opname' => $opname,
            'updated_count' => count($validUpdates),
            'skipped_count' => $skippedCount,
            'failed_rows' => $failedRows,
        ];
    }

    /**
     * @param  array<string, string>  $bySku
     * @param  array<string, string>  $byBarcode
     * @param  array<string, string>  $byName
     */
    private function indexCatalogItem(object $item, array &$bySku, array &$byBarcode, array &$byName): void
    {
        $id = (string) $item->id;
        $skuKey = mb_strtolower(trim((string) ($item->sku ?? '')));
        if ($skuKey !== '') {
            $bySku[$skuKey] = $id;
        }
        $barcodeKey = mb_strtolower(trim((string) ($item->barcode ?? '')));
        if ($barcodeKey !== '') {
            $byBarcode[$barcodeKey] = $id;
        }
        $nameKey = mb_strtolower(trim((string) $item->name));
        if ($nameKey !== '') {
            $byName[$nameKey] = $id;
        }
    }

    /**
     * @param  array<string, string>  $bySku
     * @param  array<string, string>  $byBarcode
     * @param  array<string, string>  $byName
     */
    private function resolveItemId(
        string $sku,
        string $barcode,
        string $name,
        array $bySku,
        array $byBarcode,
        array $byName,
    ): ?string {
        if ($sku !== '' && isset($bySku[mb_strtolower($sku)])) {
            return $bySku[mb_strtolower($sku)];
        }
        if ($barcode !== '' && isset($byBarcode[mb_strtolower($barcode)])) {
            return $byBarcode[mb_strtolower($barcode)];
        }
        if ($name !== '' && isset($byName[mb_strtolower($name)])) {
            return $byName[mb_strtolower($name)];
        }

        return null;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, string>  $candidates
     */
    private function findColumnIndex(array $headers, array $candidates): ?int
    {
        foreach ($candidates as $candidate) {
            $idx = array_search($candidate, $headers, true);
            if ($idx !== false) {
                return (int) $idx;
            }
        }

        return null;
    }

    private function parseNumeric(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $clean = trim($value);
        if ($clean === '') {
            return null;
        }

        // Normalize decimal comma: "12,5" -> "12.5" and thousand separators "1.250,5" -> "1250.5"
        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            if (strrpos($clean, ',') > strrpos($clean, '.')) {
                $clean = str_replace('.', '', $clean);
                $clean = str_replace(',', '.', $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }
        } elseif (str_contains($clean, ',')) {
            $clean = str_replace(',', '.', $clean);
        }

        if (! is_numeric($clean)) {
            return null;
        }

        return (float) $clean;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function readRows(string $fullPath, string $ext): array
    {
        if ($ext === 'xlsx' && class_exists(OpenSpoutXlsxReader::class)) {
            return $this->readXlsxRows($fullPath);
        }

        if ($ext === 'csv') {
            $handle = fopen($fullPath, 'r');
            if ($handle === false) {
                return [];
            }
            $rows = [];
            while (($data = fgetcsv($handle)) !== false) {
                $rows[] = $data;
            }
            fclose($handle);

            return $rows;
        }

        $spreadsheet = IOFactory::load($fullPath);
        $sheet = $spreadsheet->getActiveSheet();

        return $sheet->toArray(null, true, false, false);
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function readXlsxRows(string $fullPath): array
    {
        $reader = new OpenSpoutXlsxReader;
        $reader->open($fullPath);

        try {
            $activeRows = null;
            foreach ($reader->getSheetIterator() as $sheet) {
                if (! $sheet->isActive()) {
                    continue;
                }

                $activeRows = $this->consumeOpenSpoutSheet($sheet);
                break;
            }

            if ($activeRows !== null) {
                return $activeRows;
            }

            foreach ($reader->getSheetIterator() as $sheet) {
                return $this->consumeOpenSpoutSheet($sheet);
            }

            return [];
        } finally {
            $reader->close();
        }
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function consumeOpenSpoutSheet(Sheet $sheet): array
    {
        $rows = [];
        foreach ($sheet->getRowIterator() as $row) {
            $cells = [];
            foreach ($row->cells as $colIndex => $cell) {
                $cells[$colIndex] = $this->normalizeOpenSpoutCellValue($cell);
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    private function normalizeOpenSpoutCellValue(Cell $cell): mixed
    {
        if ($cell instanceof FormulaCell) {
            $computed = $cell->getComputedValue();
            $value = ($computed === null || $computed === '') ? $cell->getValue() : $computed;
        } else {
            $value = $cell->getValue();
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof DateInterval) {
            return $value->format('%H:%I:%S');
        }

        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        if (is_array($value)) {
            return implode('', array_map(
                static fn (mixed $part): string => is_object($part) && isset($part->text)
                    ? (string) $part->text
                    : (is_scalar($part) ? (string) $part : ''),
                $value
            ));
        }

        return $value;
    }
}
