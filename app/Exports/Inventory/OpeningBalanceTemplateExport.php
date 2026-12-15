<?php

declare(strict_types=1);

namespace App\Exports\Inventory;

use App\Services\App\Inventory\InventoryLedgerReplayService;
use Carbon\Carbon;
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
        private readonly ?Carbon $effectiveAt = null,
        private readonly ?InventoryLedgerReplayService $replayService = null,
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
        $isBackdated = $this->effectiveAt !== null && $this->effectiveAt->lt(now()->subMinute());
        $dateLabel = $isBackdated ? $this->effectiveAt->format('d/m/Y H:i') : null;

        $rows = [[
            'SKU',
            'Nama Barang',
            'Satuan',
            $dateLabel ? "Stok per {$dateLabel}" : 'Stok Sistem Saat Ini',
            $dateLabel ? "HPP per {$dateLabel}" : 'HPP Saat Ini',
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
                'inventory_items.id',
                'product_items.sku',
                'inventory_items.name',
                'uoms.name as uom_name',
                DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock'),
                DB::raw('COALESCE(inventory_balances.average_cost, 0) as average_cost'),
            ]);

        $states = ($isBackdated && $items->isNotEmpty())
            ? ($this->replayService ?? app(InventoryLedgerReplayService::class))->getStatesAt(
                $this->businessId,
                $this->outletId,
                $items->pluck('id')->all(),
                $this->effectiveAt,
                inclusive: true,
            )
            : null;

        foreach ($items as $item) {
            $stock = (float) $item->current_stock;
            $avgCost = (float) $item->average_cost;

            if ($states !== null) {
                $state = $states[(string) $item->id] ?? null;
                $stock = $state?->stock ?? 0.0;
                $avgCost = $state !== null
                    ? ($state->averageCost > 0.0001 ? $state->averageCost : $state->lastCost)
                    : 0.0;
            }

            $rows[] = [
                (string) ($item->sku ?? ''),
                (string) $item->name,
                (string) ($item->uom_name ?? 'Pcs'),
                $stock,
                $avgCost,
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
