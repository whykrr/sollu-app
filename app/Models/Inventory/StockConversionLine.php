<?php

namespace App\Models\Inventory;

use App\Enums\StockConversionLineRole;
use App\Models\Traits\HasQuantityFormatter;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @mixin IdeHelperStockConversionLine
 */
class StockConversionLine extends Model
{
    use HasQuantityFormatter;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'stock_conversion_id',
        'role',
        'sort_order',
        'inventory_item_id',
        'qty',
        'qty_requested',
        'conversion_factor',
        'reference_price',
        'cost_allocation_ratio',
        'unit_cost',
        'total_cost',
        'stock_before',
        'stock_after',
        'qty_received',
        'qty_difference',
        'difference_reason',
        'fulfillment_note',
        'notes',
    ];

    protected $appends = [
        'qty_formatted',
        'qty_requested_formatted',
        'qty_received_formatted',
        'qty_difference_formatted',
    ];

    protected function casts(): array
    {
        return [
            'role' => StockConversionLineRole::class,
            'sort_order' => 'integer',
            'qty' => 'float',
            'qty_requested' => 'float',
            'conversion_factor' => 'float',
            'reference_price' => 'float',
            'cost_allocation_ratio' => 'float',
            'unit_cost' => 'float',
            'total_cost' => 'float',
            'stock_before' => 'float',
            'stock_after' => 'float',
            'qty_received' => 'float',
            'qty_difference' => 'float',
        ];
    }

    public function stockConversion(): BelongsTo
    {
        return $this->belongsTo(StockConversion::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    protected function qtyFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->formatQuantity($this->qty));
    }

    protected function qtyRequestedFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->qty_requested !== null ? $this->formatQuantity($this->qty_requested) : null);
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
