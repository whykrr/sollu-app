<?php

namespace App\Models\Inventory;

use App\Models\Business;
use App\Models\Outlet;
use App\Models\Traits\HasQuantityFormatter;
use App\Trait\HasBusiness;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read Business $business
 * @property-read Outlet $outlet
 * @property-read InventoryItem $inventoryItem
 *
 * @mixin \Eloquent
 * @mixin IdeHelperInventoryBalance
 */
class InventoryBalance extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasQuantityFormatter;
    use HasUuids;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'inventory_item_id',
        'current_stock',
        'reserved_stock',
        'minimum_stock',
        'average_cost',
        'last_cost',
        'last_purchase_cost',
        'last_purchased_at',
        'total_value',
    ];

    protected $appends = [
        'current_stock_formatted',
        'minimum_stock_formatted',
    ];

    protected function casts(): array
    {
        return [
            'current_stock' => 'float',
            'reserved_stock' => 'float',
            'minimum_stock' => 'float',
            'average_cost' => 'float',
            'last_cost' => 'float',
            'last_purchase_cost' => 'float',
            'last_purchased_at' => 'datetime',
            'total_value' => 'float',
        ];
    }

    // ── Relationships ────────────────────────────────────────────

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function getAvailableStock(): float
    {
        return (float) $this->current_stock - max(0.0, (float) ($this->reserved_stock ?? 0.0));
    }

    protected function currentStockFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->formatQuantity($this->current_stock),
        );
    }

    protected function minimumStockFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->formatQuantity($this->minimum_stock),
        );
    }
}
