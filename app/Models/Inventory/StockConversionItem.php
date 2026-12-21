<?php

namespace App\Models\Inventory;

use App\Models\Traits\HasQuantityFormatter;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @mixin IdeHelperStockConversionItem
 */
class StockConversionItem extends Model
{
    use HasQuantityFormatter;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'stock_conversion_id',
        'template_id',
        'source_inventory_item_id',
        'target_inventory_item_id',
        'source_qty',
        'requested_source_qty',
        'target_qty',
        'requested_target_qty',
        'qty_received',
        'qty_difference',
        'difference_reason',
        'fulfillment_note',
        'source_unit_cost',
        'total_source_cost',
        'target_unit_cost',
        'source_stock_before',
        'source_stock_after',
        'target_stock_before',
        'target_stock_after',
        'notes',
    ];

    protected $appends = [
        'source_qty_formatted',
        'requested_source_qty_formatted',
        'target_qty_formatted',
        'requested_target_qty_formatted',
        'qty_received_formatted',
        'qty_difference_formatted',
    ];

    protected function casts(): array
    {
        return [
            'source_qty' => 'float',
            'requested_source_qty' => 'float',
            'target_qty' => 'float',
            'requested_target_qty' => 'float',
            'qty_received' => 'float',
            'qty_difference' => 'float',
            'source_unit_cost' => 'float',
            'total_source_cost' => 'float',
            'target_unit_cost' => 'float',
            'source_stock_before' => 'float',
            'source_stock_after' => 'float',
            'target_stock_before' => 'float',
            'target_stock_after' => 'float',
        ];
    }

    public function stockConversion(): BelongsTo
    {
        return $this->belongsTo(StockConversion::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(StockConversionTemplate::class, 'template_id');
    }

    public function sourceInventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'source_inventory_item_id');
    }

    public function targetInventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'target_inventory_item_id');
    }

    protected function sourceQtyFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->formatQuantity($this->source_qty));
    }

    protected function requestedSourceQtyFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->requested_source_qty !== null ? $this->formatQuantity($this->requested_source_qty) : null);
    }

    protected function targetQtyFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->formatQuantity($this->target_qty));
    }

    protected function requestedTargetQtyFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->requested_target_qty !== null ? $this->formatQuantity($this->requested_target_qty) : null);
    }

    protected function qtyReceivedFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->formatQuantity($this->qty_received));
    }

    protected function qtyDifferenceFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->formatQuantity($this->qty_difference));
    }
}
