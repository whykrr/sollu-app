<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockConsumptionItem extends Model
{
    use HasFactory;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'stock_consumption_id',
        'inventory_item_id',
        'qty',
        'unit_cost',
        'total_cost',
        'stock_before',
        'stock_after',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'float',
            'unit_cost' => 'float',
            'total_cost' => 'float',
            'stock_before' => 'float',
            'stock_after' => 'float',
        ];
    }

    public function stockConsumption(): BelongsTo
    {
        return $this->belongsTo(StockConsumption::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }
}
