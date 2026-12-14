<?php

namespace App\Models\Inventory;

use App\Models\Traits\HasQuantityFormatter;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read StockOpname $stockOpname
 * @property-read InventoryItem $inventoryItem
 *
 * @mixin \Eloquent
 * @mixin IdeHelperStockOpnameItem
 */
class StockOpnameItem extends Model
{
    use HasFactory;
    use HasQuantityFormatter;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'stock_opname_id',
        'inventory_item_id',
        'system_qty',
        'actual_qty',
        'difference_qty',
        'live_system_qty_at_approval',
        'concurrent_movement_delta',
        'unit_cost_applied',
    ];

    protected $appends = [
        'system_qty_formatted',
        'actual_qty_formatted',
        'difference_qty_formatted',
    ];

    protected function casts(): array
    {
        return [
            'system_qty' => 'float',
            'actual_qty' => 'float',
            'difference_qty' => 'float',
            'live_system_qty_at_approval' => 'float',
            'concurrent_movement_delta' => 'float',
            'unit_cost_applied' => 'float',
        ];
    }

    // ── Relationships ────────────────────────────────────────────

    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    protected function systemQtyFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->formatQuantity($this->system_qty),
        );
    }

    protected function actualQtyFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->formatQuantity($this->actual_qty),
        );
    }

    protected function differenceQtyFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->formatQuantity($this->difference_qty),
        );
    }
}
