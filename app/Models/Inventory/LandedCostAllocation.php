<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandedCostAllocation extends Model
{
    use HasFactory;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'landed_cost_id',
        'goods_receipt_id',
        'goods_receipt_item_id',
        'inventory_item_id',
        'received_inventory_qty',
        'original_item_total_cost',
        'allocated_amount',
        'unit_landed_cost',
        'qty_on_hand_snapshot',
        'qty_capitalized',
        'qty_expensed',
        'capitalized_amount',
        'expensed_variance_amount',
        'old_average_cost',
        'new_average_cost',
    ];

    protected function casts(): array
    {
        return [
            'received_inventory_qty' => 'float',
            'original_item_total_cost' => 'float',
            'allocated_amount' => 'float',
            'unit_landed_cost' => 'float',
            'qty_on_hand_snapshot' => 'float',
            'qty_capitalized' => 'float',
            'qty_expensed' => 'float',
            'capitalized_amount' => 'float',
            'expensed_variance_amount' => 'float',
            'old_average_cost' => 'float',
            'new_average_cost' => 'float',
        ];
    }

    public function landedCost(): BelongsTo
    {
        return $this->belongsTo(LandedCost::class);
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }
}
