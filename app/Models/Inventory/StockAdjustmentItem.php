<?php

namespace App\Models\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\InventoryMovementType;
use App\Models\Traits\HasQuantityFormatter;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $stock_adjustment_id
 * @property string $inventory_item_id
 * @property AdjustmentReason|null $reason
 * @property InventoryMovementType $movement_type
 * @property string $qty_change
 * @property string|null $unit_cost
 * @property string|null $stock_before
 * @property string|null $stock_after
 * @property string|null $description
 * @property-read StockAdjustment $adjustment
 * @property-read InventoryItem $inventoryItem
 *
 * @mixin IdeHelperStockAdjustmentItem
 */
class StockAdjustmentItem extends Model
{
    use HasFactory;
    use HasQuantityFormatter;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'stock_adjustment_id',
        'inventory_item_id',
        'reason',
        'movement_type',
        'qty_change',
        'unit_cost',
        'stock_before',
        'stock_after',
        'description',
    ];

    protected $appends = [
        'qty_change_formatted',
        'stock_before_formatted',
        'stock_after_formatted',
    ];

    protected function casts(): array
    {
        return [
            'reason' => AdjustmentReason::class,
            'movement_type' => InventoryMovementType::class,
            'qty_change' => 'float',
            'unit_cost' => 'float',
            'stock_before' => 'float',
            'stock_after' => 'float',
        ];
    }

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustment_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    protected function qtyChangeFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->formatQuantity($this->qty_change),
        );
    }

    protected function stockBeforeFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->stock_before !== null ? $this->formatQuantity($this->stock_before) : null,
        );
    }

    protected function stockAfterFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->stock_after !== null ? $this->formatQuantity($this->stock_after) : null,
        );
    }
}
