<?php

namespace App\Models\Inventory;

use App\Models\Traits\HasQuantityFormatter;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read StockOpname $stockOpname
 * @property-read InventoryItem $inventoryItem
 * @property-read User|null $counter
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
        'counted_at',
        'counted_by',
        'live_system_qty_at_approval',
        'concurrent_movement_delta',
        'late_pre_count_delta',
        'unit_cost_applied',
        'estimated_unit_cost',
        'financial_impact',
        'updated_at',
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
            'counted_at' => 'datetime',
            'live_system_qty_at_approval' => 'float',
            'concurrent_movement_delta' => 'float',
            'late_pre_count_delta' => 'float',
            'unit_cost_applied' => 'float',
            'estimated_unit_cost' => 'float',
            'financial_impact' => 'float',
            'updated_at' => 'datetime',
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

    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    protected function systemQtyFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->system_qty !== null ? $this->formatQuantity($this->system_qty) : null,
        );
    }

    protected function actualQtyFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->actual_qty !== null ? $this->formatQuantity($this->actual_qty) : null,
        );
    }

    protected function differenceQtyFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->difference_qty !== null ? $this->formatQuantity($this->difference_qty) : null,
        );
    }
}
