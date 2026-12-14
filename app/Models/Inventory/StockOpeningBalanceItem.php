<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Models\Traits\HasQuantityFormatter;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockOpeningBalanceItem extends Model
{
    use HasFactory;
    use HasQuantityFormatter;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'stock_opening_balance_id',
        'inventory_item_id',
        'input_mode',
        'system_qty_snapshot',
        'target_qty',
        'qty_delta',
        'old_average_cost',
        'new_average_cost',
        'effective_unit_cost',
        'value_delta',
        'stock_before',
        'stock_after',
        'notes',
    ];

    /**
     * Pure column-only formatting accessors (zero relation queries).
     *
     * @var array<int, string>
     */
    protected $appends = [
        'qty_delta_formatted',
        'stock_before_formatted',
        'stock_after_formatted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'system_qty_snapshot' => 'float',
            'target_qty' => 'float',
            'qty_delta' => 'float',
            'old_average_cost' => 'float',
            'new_average_cost' => 'float',
            'effective_unit_cost' => 'float',
            'value_delta' => 'float',
            'stock_before' => 'float',
            'stock_after' => 'float',
        ];
    }

    public function openingBalance(): BelongsTo
    {
        return $this->belongsTo(StockOpeningBalance::class, 'stock_opening_balance_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    protected function qtyDeltaFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->formatQuantity($this->qty_delta),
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
