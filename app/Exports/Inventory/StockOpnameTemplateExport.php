<?php

declare(strict_types=1);

namespace App\Exports\Inventory;

use App\Models\Inventory\StockOpname;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StockOpnameTemplateExport implements FromArray, ShouldAutoSize, WithStyles, WithTitle
{
    public function __construct(
        private readonly StockOpname $opname,
        private readonly bool $maskBlind = false,
    ) {}

    public function title(): string
    {
        return 'Lembar Hitung';
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $headers = $this->maskBlind
            ? ['SKU', 'Barcode', 'Nama Barang', 'Satuan', 'Stok Fisik']
            : ['SKU', 'Barcode', 'Nama Barang', 'Satuan', 'Stok Sistem', 'Stok Fisik'];

        $rows = [$headers];

        $items = DB::table('stock_opname_items as soi')
            ->join('inventory_items as ii', 'soi.inventory_item_id', '=', 'ii.id')
            ->leftJoin('product_items as pi', 'ii.product_item_id', '=', 'pi.id')
            ->leftJoin('uoms as u', 'ii.uom_id', '=', 'u.id')
            ->where('soi.stock_opname_id', $this->opname->id)
            ->orderBy('ii.name')
            ->get([
                'pi.sku',
                'pi.barcode',
                'ii.name',
                'u.name as uom_name',
                'soi.system_qty',
                'soi.actual_qty',
            ]);

        foreach ($items as $item) {
            $actual = $item->actual_qty !== null ? (float) $item->actual_qty : '';
            if ($this->maskBlind) {
                $rows[] = [
                    (string) ($item->sku ?? ''),
                    (string) ($item->barcode ?? ''),
                    (string) $item->name,
                    (string) ($item->uom_name ?? 'Pcs'),
                    $actual,
                ];
            } else {
                $rows[] = [
                    (string) ($item->sku ?? ''),
                    (string) ($item->barcode ?? ''),
                    (string) $item->name,
                    (string) ($item->uom_name ?? 'Pcs'),
                    (float) $item->system_qty,
                    $actual,
                ];
            }
        }

        return $rows;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
