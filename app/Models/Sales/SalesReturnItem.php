<?php

declare(strict_types=1);

namespace App\Models\Sales;

use App\Enums\SalesReturnDisposition;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReturnItem extends Model
{
    use HasFactory;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'sales_return_id',
        'transaction_item_id',
        'product_id',
        'product_item_id',
        'inventory_item_id',
        'product_name',
        'qty_sold_snapshot',
        'qty_returned',
        'unit_price',
        'discount_amount',
        'tax_amount',
        'subtotal_refund',
        'unit_cogs_snapshot',
        'cogs_reversed',
        'disposition',
        'scrap_loss_amount',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'disposition' => SalesReturnDisposition::class,
            'qty_sold_snapshot' => 'float',
            'qty_returned' => 'float',
            'unit_price' => 'float',
            'discount_amount' => 'float',
            'tax_amount' => 'float',
            'subtotal_refund' => 'float',
            'unit_cogs_snapshot' => 'float',
            'cogs_reversed' => 'float',
            'scrap_loss_amount' => 'float',
        ];
    }

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    public function transactionItem(): BelongsTo
    {
        return $this->belongsTo(TransactionItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productItem(): BelongsTo
    {
        return $this->belongsTo(ProductItem::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }
}
