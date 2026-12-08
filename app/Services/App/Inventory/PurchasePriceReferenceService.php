<?php

namespace App\Services\App\Inventory;

use Illuminate\Support\Facades\DB;

class PurchasePriceReferenceService
{
    /**
     * Resolve last purchase price references for a batch of inventory items in O(1) queries.
     * Priority:
     * 1. Supplier-specific last purchase history (preserving purchase UOM & conversion factor)
     * 2. Outlet-level last purchase cost (per base UOM)
     *
     * @param  array<int, string>  $itemIds
     * @return array<string, array{
     *     price: float,
     *     uom_id: ?string,
     *     uom_name: ?string,
     *     uom_code: ?string,
     *     conversion_factor: float,
     *     base_price: float,
     *     source: string,
     *     purchased_at: ?string
     * }>
     */
    public function getReferencesForItems(
        string $businessId,
        ?string $outletId,
        ?string $supplierId,
        array $itemIds
    ): array {
        $itemIds = array_values(array_unique(array_filter(array_map('strval', $itemIds))));
        if (empty($itemIds)) {
            return [];
        }

        $supplierRows = [];
        if ($supplierId) {
            $supplierRows = DB::table('supplier_inventory_items as sii')
                ->join('inventory_items as ii', 'sii.inventory_item_id', '=', 'ii.id')
                ->leftJoin('uoms as sup_uom', 'sii.last_purchase_uom_id', '=', 'sup_uom.id')
                ->leftJoin('uoms as base_uom', 'ii.uom_id', '=', 'base_uom.id')
                ->where('ii.business_id', $businessId)
                ->where('sii.supplier_id', $supplierId)
                ->whereIn('sii.inventory_item_id', $itemIds)
                ->whereNotNull('sii.last_purchase_price')
                ->get([
                    'sii.inventory_item_id',
                    'sii.last_purchase_price',
                    'sii.last_purchase_uom_id',
                    'sii.last_conversion_factor',
                    'sii.last_purchase_base_price',
                    'sii.last_purchased_at',
                    'ii.uom_id as item_base_uom_id',
                    'sup_uom.name as sup_uom_name',
                    'sup_uom.code as sup_uom_code',
                    'base_uom.name as base_uom_name',
                    'base_uom.code as base_uom_code',
                ])
                ->keyBy('inventory_item_id')
                ->all();
        }

        $outletRows = [];
        if ($outletId) {
            $outletRows = DB::table('inventory_balances as ib')
                ->join('inventory_items as ii', 'ib.inventory_item_id', '=', 'ii.id')
                ->leftJoin('uoms as base_uom', 'ii.uom_id', '=', 'base_uom.id')
                ->where('ib.business_id', $businessId)
                ->where('ib.outlet_id', $outletId)
                ->whereIn('ib.inventory_item_id', $itemIds)
                ->whereNotNull('ib.last_purchase_cost')
                ->get([
                    'ib.inventory_item_id',
                    'ib.last_purchase_cost',
                    'ib.last_purchased_at',
                    'ii.uom_id as item_base_uom_id',
                    'base_uom.name as base_uom_name',
                    'base_uom.code as base_uom_code',
                ])
                ->keyBy('inventory_item_id')
                ->all();
        }

        $references = [];
        foreach ($itemIds as $itemId) {
            if (isset($supplierRows[$itemId])) {
                $sup = $supplierRows[$itemId];
                $factor = (float) ($sup->last_conversion_factor ?: 1);
                $price = (float) $sup->last_purchase_price;
                $basePrice = $sup->last_purchase_base_price !== null
                    ? (float) $sup->last_purchase_base_price
                    : ($factor > 0 ? $price / $factor : $price);
                $uomId = $sup->last_purchase_uom_id ?: $sup->item_base_uom_id;
                $uomName = $sup->last_purchase_uom_id
                    ? ($sup->sup_uom_name ?? $sup->base_uom_name)
                    : $sup->base_uom_name;
                $uomCode = $sup->last_purchase_uom_id
                    ? ($sup->sup_uom_code ?? $sup->base_uom_code)
                    : $sup->base_uom_code;

                $references[$itemId] = [
                    'price' => round($price, 4),
                    'uom_id' => $uomId,
                    'uom_name' => $uomName,
                    'uom_code' => $uomCode,
                    'conversion_factor' => $factor,
                    'base_price' => round($basePrice, 4),
                    'source' => 'supplier',
                    'purchased_at' => $sup->last_purchased_at ? (string) $sup->last_purchased_at : null,
                ];

                continue;
            }

            if (isset($outletRows[$itemId])) {
                $out = $outletRows[$itemId];
                $baseCost = (float) $out->last_purchase_cost;

                $references[$itemId] = [
                    'price' => round($baseCost, 4),
                    'uom_id' => $out->item_base_uom_id,
                    'uom_name' => $out->base_uom_name,
                    'uom_code' => $out->base_uom_code,
                    'conversion_factor' => 1.0,
                    'base_price' => round($baseCost, 4),
                    'source' => 'outlet',
                    'purchased_at' => $out->last_purchased_at ? (string) $out->last_purchased_at : null,
                ];
            }
        }

        return $references;
    }
}
