<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reusable, lean inventory item search with outlet balance snapshot (zero N+1).
 */
class InventoryItemSearchService
{
    /**
     * Apply canonical filter for tracked inventory items active in a specific outlet:
     * active inventory_item + active tracked non-deleted product_item, and either
     * a business-wide raw material or linked to a non-deleted product enabled in $outletId.
     */
    public static function applyActiveOutletScope(
        Builder $query,
        string $businessId,
        string $outletId,
        bool $onlyActiveInOutlet = true,
    ): Builder {
        $query->where('inventory_items.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->where('product_items.business_id', $businessId)
            ->where('product_items.is_active', true)
            ->where('product_items.track_inventory', true)
            ->whereNull('product_items.deleted_at');

        if ($onlyActiveInOutlet) {
            $query->where(function (Builder $sub) use ($outletId): void {
                $sub->where('product_items.item_type', 'raw_material')
                    ->orWhereExists(function (Builder $exists) use ($outletId): void {
                        $exists->select(DB::raw(1))
                            ->from('products')
                            ->join('outlet_product', 'outlet_product.product_id', '=', 'products.id')
                            ->whereColumn('products.id', 'product_items.product_id')
                            ->whereNull('products.deleted_at')
                            ->where('outlet_product.outlet_id', $outletId)
                            ->where('outlet_product.is_enabled', true);
                    });
            });
        }

        return $query;
    }

    /**
     * Build a DRY base query for active tracked inventory items scoped to an outlet,
     * with optional category or raw-material filter (used by search, bulk opname scope, and Excel export/import).
     */
    public static function buildActiveOutletItemsQuery(
        string $businessId,
        string $outletId,
        ?string $categoryId = null,
        bool $onlyRawMaterials = false,
        bool $onlyActiveInOutlet = true,
        bool $includeBalanceJoin = true,
    ): Builder {
        $query = DB::table('inventory_items')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('uoms', 'inventory_items.uom_id', '=', 'uoms.id');

        if ($includeBalanceJoin) {
            $query->leftJoin('inventory_balances', function ($join) use ($businessId, $outletId): void {
                $join->on('inventory_balances.inventory_item_id', '=', 'inventory_items.id')
                    ->where('inventory_balances.business_id', '=', $businessId)
                    ->where('inventory_balances.outlet_id', '=', $outletId);
            });
        }

        self::applyActiveOutletScope($query, $businessId, $outletId, $onlyActiveInOutlet);

        if ($onlyRawMaterials) {
            $query->where('product_items.item_type', 'raw_material');
        } elseif ($categoryId !== null && $categoryId !== '') {
            $query->join('products as scope_products', 'scope_products.id', '=', 'product_items.product_id')
                ->whereNull('scope_products.deleted_at')
                ->where('scope_products.product_category_id', $categoryId);
        }

        return $query;
    }

    /**
     * @param  array<int, string>  $excludeItemIds
     * @return Collection<int, array<string, mixed>>
     */
    public function searchForOutlet(
        string $businessId,
        string $outletId,
        string $search = '',
        int $limit = 25,
        bool $includeCost = true,
        bool $onlyActiveInOutlet = false,
        ?string $categoryId = null,
        bool $onlyRawMaterials = false,
        bool $hideStock = false,
        array $excludeItemIds = [],
    ): Collection {
        $trimmed = trim($search);
        $boundedLimit = max(1, min(200, $limit));

        $query = self::buildActiveOutletItemsQuery(
            businessId: $businessId,
            outletId: $outletId,
            categoryId: $categoryId,
            onlyRawMaterials: $onlyRawMaterials,
            onlyActiveInOutlet: $onlyActiveInOutlet,
            includeBalanceJoin: ! $hideStock || $includeCost,
        );

        if ($excludeItemIds !== []) {
            $query->whereNotIn('inventory_items.id', $excludeItemIds);
        }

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
        ];

        if (! $hideStock) {
            $columns[] = DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock');
            $columns[] = DB::raw('COALESCE(inventory_balances.reserved_stock, 0) as reserved_stock');
        }

        if ($includeCost && ! $hideStock) {
            $columns[] = DB::raw('COALESCE(inventory_balances.average_cost, 0) as average_cost');
            $columns[] = DB::raw('COALESCE(inventory_balances.last_cost, 0) as last_cost');
            $columns[] = DB::raw('COALESCE(inventory_balances.last_purchase_cost, 0) as last_purchase_cost');
        }

        return $query
            ->orderBy('inventory_items.name')
            ->limit($boundedLimit)
            ->get($columns)
            ->map(function (object $row) use ($includeCost, $hideStock): array {
                $item = [
                    'id' => (string) $row->id,
                    'name' => (string) $row->name,
                    'sku' => $row->sku !== null ? (string) $row->sku : null,
                    'barcode' => $row->barcode !== null ? (string) $row->barcode : null,
                    'item_type' => (string) ($row->item_type ?? ''),
                    'uom_name' => $row->uom_name !== null ? (string) $row->uom_name : 'Pcs',
                    'uom_code' => $row->uom_code !== null ? (string) $row->uom_code : null,
                ];

                if (! $hideStock) {
                    $cur = (float) $row->current_stock;
                    $res = max(0.0, (float) $row->reserved_stock);
                    $item['current_stock'] = $cur;
                    $item['reserved_stock'] = $res;
                    $item['available_stock'] = $cur - $res;
                }

                if ($includeCost && ! $hideStock) {
                    $item['average_cost'] = (float) $row->average_cost;
                    $item['last_cost'] = (float) $row->last_cost;
                    $item['last_purchase_cost'] = (float) $row->last_purchase_cost;
                }

                return $item;
            });
    }
}
