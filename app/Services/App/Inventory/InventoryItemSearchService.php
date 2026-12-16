<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reusable, lean inventory item search with outlet balance snapshot (zero N+1).
 */
class InventoryItemSearchService
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function searchForOutlet(
        string $businessId,
        string $outletId,
        string $search = '',
        int $limit = 25,
        bool $includeCost = true,
    ): Collection {
        $trimmed = trim($search);
        $boundedLimit = max(1, min(100, $limit));

        $query = DB::table('inventory_items')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('uoms', 'inventory_items.uom_id', '=', 'uoms.id')
            ->leftJoin('inventory_balances', function ($join) use ($businessId, $outletId): void {
                $join->on('inventory_balances.inventory_item_id', '=', 'inventory_items.id')
                    ->where('inventory_balances.business_id', '=', $businessId)
                    ->where('inventory_balances.outlet_id', '=', $outletId);
            })
            ->where('inventory_items.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->where('product_items.business_id', $businessId)
            ->where('product_items.track_inventory', true)
            ->whereNull('product_items.deleted_at');

        if ($trimmed !== '') {
            $like = '%'.$trimmed.'%';
            $query->where(function ($sub) use ($like): void {
                $sub->whereLike('inventory_items.name', $like)
                    ->orWhereLike('product_items.name', $like)
                    ->orWhereLike('product_items.sku', $like)
                    ->orWhereLike('product_items.barcode', $like);
            });
        }

        $columns = [
            'inventory_items.id',
            'inventory_items.name',
            'product_items.sku',
            'product_items.barcode',
            'product_items.item_type',
            'uoms.name as uom_name',
            'uoms.code as uom_code',
            DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock'),
        ];

        if ($includeCost) {
            $columns[] = DB::raw('COALESCE(inventory_balances.average_cost, 0) as average_cost');
            $columns[] = DB::raw('COALESCE(inventory_balances.last_cost, 0) as last_cost');
            $columns[] = DB::raw('COALESCE(inventory_balances.last_purchase_cost, 0) as last_purchase_cost');
        }

        return $query
            ->orderBy('inventory_items.name')
            ->limit($boundedLimit)
            ->get($columns)
            ->map(function (object $row) use ($includeCost): array {
                $item = [
                    'id' => (string) $row->id,
                    'name' => (string) $row->name,
                    'sku' => $row->sku !== null ? (string) $row->sku : null,
                    'barcode' => $row->barcode !== null ? (string) $row->barcode : null,
                    'item_type' => (string) ($row->item_type ?? ''),
                    'uom_name' => $row->uom_name !== null ? (string) $row->uom_name : 'Pcs',
                    'uom_code' => $row->uom_code !== null ? (string) $row->uom_code : null,
                    'current_stock' => (float) $row->current_stock,
                ];

                if ($includeCost) {
                    $item['average_cost'] = (float) $row->average_cost;
                    $item['last_cost'] = (float) $row->last_cost;
                    $item['last_purchase_cost'] = (float) $row->last_purchase_cost;
                }

                return $item;
            });
    }
}
