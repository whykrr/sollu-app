<?php

namespace App\Http\Resources\Inventory;

use App\Enums\StockInitiationType;
use App\Enums\StockTransferMode;
use App\Enums\StockTransferStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockTransferResource extends JsonResource
{
    public function __construct(
        mixed $resource,
        protected bool $canViewHpp = false,
        protected ?array $capabilities = null,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusValue = $this->status instanceof StockTransferStatus
            ? $this->status->value
            : (string) $this->status;

        $modeValue = $this->transfer_mode instanceof StockTransferMode
            ? $this->transfer_mode->value
            : (string) $this->transfer_mode;

        $initiationTypeValue = $this->initiation_type instanceof StockInitiationType
            ? $this->initiation_type->value
            : (string) ($this->initiation_type ?: StockInitiationType::PUSH->value);

        $totalCost = null;
        if ($this->canViewHpp && $this->relationLoaded('items')) {
            $totalCost = round((float) $this->items->sum(function ($item) {
                $qty = (float) ($item->qty ?? 0);
                $cost = (float) ($item->unit_cost ?? 0);

                return $qty * $cost;
            }), 4);
        }

        return [
            'id' => $this->id,
            'business_id' => $this->business_id,
            'from_outlet_id' => $this->from_outlet_id,
            'to_outlet_id' => $this->to_outlet_id,
            'transfer_number' => $this->transfer_number,
            'status' => $statusValue,
            'transfer_mode' => $modeValue,
            'initiation_type' => $initiationTypeValue,
            'requires_approval' => (bool) $this->requires_approval,
            'notes' => $this->notes,
            'requested_by' => $this->requested_by,
            'approved_by' => $this->approved_by,
            'shipped_by' => $this->shipped_by,
            'received_by' => $this->received_by,
            'rejected_by' => $this->rejected_by,
            'voided_by' => $this->voided_by,
            'shipped_at' => $this->shipped_at?->toISOString(),
            'received_at' => $this->received_at?->toISOString(),
            'rejected_at' => $this->rejected_at?->toISOString(),
            'rejection_reason' => $this->rejection_reason,
            'voided_at' => $this->voided_at?->toISOString(),
            'void_reason' => $this->void_reason,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'total_cost' => $totalCost,
            'from_outlet' => $this->relationLoaded('fromOutlet') && $this->fromOutlet ? [
                'id' => $this->fromOutlet->id,
                'name' => $this->fromOutlet->name,
                'is_stock_frozen' => (bool) ($this->fromOutlet->is_stock_frozen ?? false),
            ] : null,
            'to_outlet' => $this->relationLoaded('toOutlet') && $this->toOutlet ? [
                'id' => $this->toOutlet->id,
                'name' => $this->toOutlet->name,
                'is_stock_frozen' => (bool) ($this->toOutlet->is_stock_frozen ?? false),
            ] : null,
            'requester' => $this->relationLoaded('requester') && $this->requester ? [
                'id' => $this->requester->id,
                'name' => $this->requester->name,
            ] : null,
            'approver' => $this->relationLoaded('approver') && $this->approver ? [
                'id' => $this->approver->id,
                'name' => $this->approver->name,
            ] : null,
            'shipper' => $this->relationLoaded('shipper') && $this->shipper ? [
                'id' => $this->shipper->id,
                'name' => $this->shipper->name,
            ] : null,
            'receiver' => $this->relationLoaded('receiver') && $this->receiver ? [
                'id' => $this->receiver->id,
                'name' => $this->receiver->name,
            ] : null,
            'rejecter' => $this->relationLoaded('rejecter') && $this->rejecter ? [
                'id' => $this->rejecter->id,
                'name' => $this->rejecter->name,
            ] : null,
            'voided_by_user' => $this->relationLoaded('voidedBy') && $this->voidedBy ? [
                'id' => $this->voidedBy->id,
                'name' => $this->voidedBy->name,
            ] : null,
            'items' => $this->relationLoaded('items')
                ? $this->items->map(function ($item) {
                    $invItem = $item->relationLoaded('inventoryItem') ? $item->inventoryItem : null;
                    $uom = $invItem && $invItem->relationLoaded('uom') ? $invItem->uom : null;
                    $productItem = $invItem && $invItem->relationLoaded('productItem') ? $invItem->productItem : null;
                    $product = $productItem && $productItem->relationLoaded('product') ? $productItem->product : null;
                    $qty = (float) ($item->qty ?? 0);
                    $unitCost = $this->canViewHpp && $item->unit_cost !== null ? (float) $item->unit_cost : null;

                    return [
                        'id' => $item->id,
                        'inventory_item_id' => $item->inventory_item_id,
                        'qty' => $qty,
                        'qty_requested' => $item->qty_requested !== null ? (float) $item->qty_requested : null,
                        'qty_received' => (float) ($item->qty_received ?? 0),
                        'qty_difference' => (float) ($item->qty_difference ?? 0),
                        'qty_formatted' => $item->qty_formatted,
                        'qty_requested_formatted' => $item->qty_requested_formatted,
                        'qty_received_formatted' => $item->qty_received_formatted,
                        'qty_difference_formatted' => $item->qty_difference_formatted,
                        'difference_reason' => $item->difference_reason,
                        'fulfillment_note' => $item->fulfillment_note,
                        'unit_cost' => $unitCost,
                        'total_cost' => $unitCost !== null ? round($qty * $unitCost, 4) : null,
                        'current_stock' => $item->getAttribute('current_stock') !== null ? (float) $item->getAttribute('current_stock') : null,
                        'reserved_stock' => $item->getAttribute('reserved_stock') !== null ? (float) $item->getAttribute('reserved_stock') : null,
                        'available_stock' => $item->getAttribute('available_stock') !== null ? (float) $item->getAttribute('available_stock') : null,
                        'inventory_item' => $invItem ? [
                            'id' => $invItem->id,
                            'name' => $invItem->name,
                            'sku' => $productItem?->sku ?? $product?->code,
                            'barcode' => $productItem?->barcode,
                            'uom' => $uom ? [
                                'id' => $uom->id,
                                'name' => $uom->name,
                                'code' => $uom->code,
                            ] : null,
                        ] : null,
                    ];
                })->values()->all()
                : [],
            'capabilities' => $this->capabilities,
        ];
    }
}
