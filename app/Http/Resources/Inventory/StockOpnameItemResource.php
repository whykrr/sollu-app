<?php

declare(strict_types=1);

namespace App\Http\Resources\Inventory;

use App\Models\Inventory\StockOpnameItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lean API Resource for StockOpnameItem with centralized Blind Count & Dual-Gate HPP masking.
 *
 * @mixin StockOpnameItem
 */
class StockOpnameItemResource extends JsonResource
{
    public function __construct(
        $resource,
        protected bool $maskBlind = false,
        protected bool $canViewHpp = false,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $invItem = $this->relationLoaded('inventoryItem') ? $this->inventoryItem : null;
        $productItem = ($invItem && $invItem->relationLoaded('productItem')) ? $invItem->productItem : null;
        $uom = ($invItem && $invItem->relationLoaded('uom')) ? $invItem->uom : null;

        $systemQty = $this->maskBlind ? null : ($this->system_qty !== null ? (float) $this->system_qty : null);
        $actualQty = $this->actual_qty !== null ? (float) $this->actual_qty : null;
        $diffQty = $this->maskBlind ? null : ($this->difference_qty !== null ? (float) $this->difference_qty : null);

        $showCost = $this->canViewHpp && ! $this->maskBlind;

        return [
            'id' => (string) $this->id,
            'stock_opname_id' => (string) $this->stock_opname_id,
            'inventory_item_id' => (string) $this->inventory_item_id,
            'inventory_item' => $invItem ? [
                'id' => (string) $invItem->id,
                'name' => (string) $invItem->name,
                'sku' => $productItem?->sku ?? $invItem->getAttribute('sku'),
                'barcode' => $productItem?->barcode ?? $invItem->getAttribute('barcode'),
                'uom' => $uom ? [
                    'id' => (string) $uom->id,
                    'name' => (string) $uom->name,
                    'code' => $uom->code ?? null,
                ] : null,
            ] : null,
            'system_qty' => $systemQty,
            'system_qty_formatted' => $this->maskBlind ? null : $this->system_qty_formatted,
            'actual_qty' => $actualQty,
            'actual_qty_formatted' => $this->actual_qty_formatted,
            'difference_qty' => $diffQty,
            'difference_qty_formatted' => $this->maskBlind ? null : $this->difference_qty_formatted,
            'counted_at' => $this->counted_at?->toISOString(),
            'counted_by' => $this->counted_by ? (string) $this->counted_by : null,
            'counter' => $this->relationLoaded('counter') && $this->counter ? [
                'id' => (string) $this->counter->id,
                'name' => (string) $this->counter->name,
            ] : null,
            'live_system_qty_at_approval' => $this->maskBlind || $this->live_system_qty_at_approval === null
                ? null
                : (float) $this->live_system_qty_at_approval,
            'concurrent_movement_delta' => $this->maskBlind ? null : (float) ($this->concurrent_movement_delta ?? 0.0),
            'late_pre_count_delta' => $this->maskBlind ? null : (float) ($this->late_pre_count_delta ?? 0.0),
            'unit_cost_applied' => $showCost && $this->unit_cost_applied !== null ? (float) $this->unit_cost_applied : null,
            'estimated_unit_cost' => $showCost && $this->estimated_unit_cost !== null ? (float) $this->estimated_unit_cost : null,
            'financial_impact' => $showCost && $this->financial_impact !== null ? (float) $this->financial_impact : null,
        ];
    }
}
