<?php

namespace App\Services\App\Master;

use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Services\Pos\PosNudgeQueueService;
use Illuminate\Support\Str;

class InventoryService
{
    /**
     * Link or create an InventoryItem for a ProductItem and initialize balances.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string>|null  $activeOutletIds
     */
    public function linkInventoryItem(ProductItem $productItem, array $data = [], ?array $activeOutletIds = null): InventoryItem
    {
        $existing = InventoryItem::where('business_id', $productItem->business_id)
            ->where('product_item_id', $productItem->id)
            ->first();

        $minStock = array_key_exists('minimum_stock', $data)
            ? $data['minimum_stock']
            : (array_key_exists('min_stock', $data) ? $data['min_stock'] : ($existing?->minimum_stock ?? 0));

        $attributes = [
            'name' => $productItem->name,
            'uom_id' => $productItem->uom_id ?? ($data['uom_id'] ?? null),
            'minimum_stock' => $minStock !== null ? (float) $minStock : 0,
            'is_active' => $productItem->is_active ?? true,
        ];

        $isNewInventoryItem = $existing === null;

        if ($existing) {
            $existing->update($attributes);
            $item = $existing;
        } else {
            $item = InventoryItem::create(array_merge([
                'business_id' => $productItem->business_id,
                'product_item_id' => $productItem->id,
            ], $attributes));
        }

        $item->setRelation('productItem', $productItem);

        if ($productItem->track_inventory) {
            $this->syncInventoryBalances($item, $activeOutletIds, $isNewInventoryItem);
        }

        return $item;
    }

    /**
     * Sync inventory balances for specified active outlets or active product outlets.
     * Note: Non-active outlets are NOT deleted to preserve historical ledger & valuation data.
     *
     * @param  array<string>|null  $targetOutletIds
     */
    public function syncInventoryBalances(InventoryItem $item, ?array $targetOutletIds = null, bool $isNewInventoryItem = false): void
    {
        if (! $item->track_inventory) {
            return;
        }

        if ($targetOutletIds !== null) {
            $outletIds = array_values(array_unique(array_filter($targetOutletIds)));
        } elseif ($item->product_id) {
            // Load outlets enabled for this product
            $outletIds = $item->productItem?->product()
                ->first()
                ?->outlets()
                ->wherePivot('is_enabled', true)
                ->pluck('outlets.id')
                ->all() ?? [];
        } else {
            // Fallback for standalone / raw material items: all active business outlets
            $outletIds = Outlet::query()
                ->where('business_id', $item->business_id)
                ->where('is_active', true)
                ->pluck('id')
                ->all();
        }

        if (empty($outletIds)) {
            return;
        }

        $existingByOutlet = $isNewInventoryItem
            ? collect()
            : InventoryBalance::where('inventory_item_id', $item->id)
                ->whereIn('outlet_id', $outletIds)
                ->get(['id', 'outlet_id', 'minimum_stock'])
                ->keyBy('outlet_id');

        $minStock = $item->minimum_stock !== null ? (float) $item->minimum_stock : 0.0;
        $now = now();
        $toInsert = [];
        $insertedOutletIds = [];
        $toUpdateIds = [];
        $updatedOutletIds = [];

        foreach ($outletIds as $outletId) {
            $existing = $existingByOutlet->get($outletId);
            if (! $existing) {
                $toInsert[] = [
                    'id' => (string) Str::uuid(),
                    'business_id' => $item->business_id,
                    'outlet_id' => $outletId,
                    'inventory_item_id' => $item->id,
                    'current_stock' => 0,
                    'minimum_stock' => $minStock,
                    'average_cost' => 0,
                    'last_cost' => 0,
                    'total_value' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $insertedOutletIds[] = $outletId;
            } elseif ($item->minimum_stock !== null && (float) $existing->minimum_stock !== $minStock) {
                $toUpdateIds[] = $existing->id;
                $updatedOutletIds[] = $outletId;
            }
        }

        if (! empty($toInsert)) {
            InventoryBalance::insert($toInsert);
        }

        if (! empty($toUpdateIds)) {
            InventoryBalance::whereIn('id', $toUpdateIds)->update([
                'minimum_stock' => $minStock,
                'updated_at' => $now,
            ]);
        }

        $mutatedOutletIds = array_values(array_unique(array_merge($insertedOutletIds, $updatedOutletIds)));
        if (! empty($mutatedOutletIds)) {
            app(PosNudgeQueueService::class)->queueSignalsForOutlets($mutatedOutletIds, 'inventory_balance');
        }
    }
}
