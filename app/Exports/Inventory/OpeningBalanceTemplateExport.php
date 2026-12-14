<?php

declare(strict_types=1);

namespace App\Exports\Inventory;

use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OpeningBalanceTemplateExport implements FromArray, ShouldAutoSize, WithStyles, WithTitle
{
    public function __construct(
        private readonly string $businessId,
        private readonly string $outletId,
    ) {}

    public function title(): string
    {
        return 'Saldo Awal & Koreksi';
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $rows = [[
            'SKU',
            'Nama Barang',
            'Satuan',
            'Stok Sistem Saat Ini',
            'HPP Saat Ini',
            'Mode Input (target/delta/cost_only)',
            'Nilai Stok Target / Selisih',
            'HPP Baru (Opsional)',
            'Catatan',
        ]];

        $items = DB::table('inventory_items')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('uoms', 'inventory_items.uom_id', '=', 'uoms.id')
            ->leftJoin('inventory_balances', function ($join): void {
                $join->on('inventory_balances.inventory_item_id', '=', 'inventory_items.id')
                    ->where('inventory_balances.outlet_id', '=', $this->outletId);
            })
            ->where('inventory_items.business_id', $this->businessId)
            ->where('inventory_items.is_active', true)
            ->where('product_items.track_inventory', true)
            ->orderBy('inventory_items.name')
            ->get([
                'product_items.sku',
                'inventory_items.name',
                'uoms.name as uom_name',
                DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock'),
                DB::raw('COALESCE(inventory_balances.average_cost, 0) as average_cost'),
            ]);

        foreach ($items as $item) {
            $rows[] = [
                (string) ($item->sku ?? ''),
                (string) $item->name,
                (string) ($item->uom_name ?? 'Pcs'),
                (float) $item->current_stock,
                (float) $item->average_cost,
                'target',
                '',
                '',
                '',
            ];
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
