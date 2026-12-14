<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Enums\OpeningBalanceMode;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Memory-preloaded Excel/CSV importer for Opening Balance & Migration Correction documents.
 * Uses only 2 lookup queries regardless of spreadsheet row count (O(1) lookup per row).
 */
class StockOpeningBalanceImportService
{
    public function __construct(
        protected StockOpeningBalanceService $openingBalanceService,
    ) {}

    public function import(
        UploadedFile $file,
        string $outletId,
        OpeningBalanceMode $mode,
        User $user,
        bool $saveAsDraft = true,
        ?string $effectiveDate = null,
        ?string $notes = null,
    ): StockOpeningBalance {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, false, false);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if (count($rows) < 2) {
            throw ValidationException::withMessages([
                'file' => 'Berkas impor kosong atau tidak memiliki baris data.',
            ]);
        }

        // Query 1: Preload all tracked inventory items mapped by normalized SKU & name
        $catalogRows = DB::table('inventory_items')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->where('inventory_items.business_id', $user->business_id)
            ->where('inventory_items.is_active', true)
            ->where('product_items.track_inventory', true)
            ->get([
                'inventory_items.id',
                'inventory_items.name',
                'product_items.sku',
            ]);

        $bySku = [];
        $byName = [];
        foreach ($catalogRows as $cat) {
            $skuKey = strtolower(trim((string) ($cat->sku ?? '')));
            if ($skuKey !== '') {
                $bySku[$skuKey] = (string) $cat->id;
            }
            $nameKey = strtolower(trim((string) $cat->name));
            if ($nameKey !== '') {
                $byName[$nameKey] = (string) $cat->id;
            }
        }

        $itemsPayload = [];
        $errors = [];

        // Skip header row (index 0)
        for ($i = 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $rowNumber = $i + 1;

            $sku = trim((string) ($row[0] ?? ''));
            $name = trim((string) ($row[1] ?? ''));
            $inputModeRaw = strtolower(trim((string) ($row[5] ?? 'target')));
            $qtyRaw = $row[6] ?? null;
            $newCostRaw = $row[7] ?? null;
            $itemNote = trim((string) ($row[8] ?? ''));

            // Skip completely empty adjustment entries
            $hasQty = $qtyRaw !== null && trim((string) $qtyRaw) !== '';
            $hasCost = $newCostRaw !== null && trim((string) $newCostRaw) !== '';
            if (! $hasQty && ! $hasCost) {
                continue;
            }

            $inventoryItemId = null;
            if ($sku !== '' && isset($bySku[strtolower($sku)])) {
                $inventoryItemId = $bySku[strtolower($sku)];
            } elseif ($name !== '' && isset($byName[strtolower($name)])) {
                $inventoryItemId = $byName[strtolower($name)];
            }

            if ($inventoryItemId === null) {
                $errors[] = "Baris {$rowNumber}: Barang dengan SKU '{$sku}' / Nama '{$name}' tidak ditemukan atau tidak melacak stok.";

                continue;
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
                    $errors[] = "Baris {$rowNumber}: Nilai stok tidak valid ('{$qtyRaw}').";

                    continue;
                }
                if ($inputMode === 'target') {
                    if ($qtyNum < 0) {
                        $errors[] = "Baris {$rowNumber}: Stok target tidak boleh bernilai negatif.";

                        continue;
                    }
                    $entry['target_qty'] = $qtyNum;
                } else {
                    $entry['qty_delta'] = $qtyNum;
                }
            }

            if ($hasCost) {
                $costNum = $this->parseNumber($newCostRaw);
                if ($costNum === null || $costNum < 0) {
                    $errors[] = "Baris {$rowNumber}: HPP baru tidak valid atau negatif ('{$newCostRaw}').";

                    continue;
                }
                $entry['new_average_cost'] = $costNum;
            }

            $itemsPayload[] = $entry;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages([
                'file' => array_slice($errors, 0, 10),
            ]);
        }

        if ($itemsPayload === []) {
            throw ValidationException::withMessages([
                'file' => 'Tidak ada baris berisi nilai stok target, selisih, atau HPP baru untuk diimpor.',
            ]);
        }

        return $this->openingBalanceService->create([
            'outlet_id' => $outletId,
            'mode' => $mode->value,
            'effective_date' => $effectiveDate ?: now()->toDateString(),
            'is_draft' => $saveAsDraft,
            'notes' => $notes ?: 'Impor Excel Saldo Awal & Koreksi Migrasi',
            'items' => $itemsPayload,
        ], $user, source: 'excel_import');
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
