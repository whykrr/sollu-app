<?php

namespace App\Models\Inventory;

use App\Enums\StockConversionLineRole;
use App\Models\Traits\HasQuantityFormatter;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @mixin IdeHelperStockConversionTemplateLine
 */
class StockConversionTemplateLine extends Model
{
    use HasQuantityFormatter;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'stock_conversion_template_id',
        'role',
        'sort_order',
        'inventory_item_id',
        'qty',
        'conversion_factor',
    ];

    protected $appends = [
        'qty_formatted',
    ];

    protected function casts(): array
    {
        return [
            'role' => StockConversionLineRole::class,
            'sort_order' => 'integer',
            'qty' => 'float',
            'conversion_factor' => 'float',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(StockConversionTemplate::class, 'stock_conversion_template_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    protected function qtyFormatted(): Attribute
    {
        return Attribute::make(get: fn () => $this->formatQuantity($this->qty));
    }
}
