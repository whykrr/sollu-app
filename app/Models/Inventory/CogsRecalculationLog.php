<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Models\Business;
use App\Models\Outlet;
use App\Models\User;
use App\Trait\HasBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CogsRecalculationLog extends Model
{
    use HasBusiness;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'stock_opening_balance_id',
        'transaction_id',
        'transaction_item_id',
        'transaction_date',
        'inventory_item_id',
        'old_unit_cogs',
        'new_unit_cogs',
        'old_cogs_amount',
        'new_cogs_amount',
        'executed_by',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transaction_date' => 'datetime',
            'old_unit_cogs' => 'float',
            'new_unit_cogs' => 'float',
            'old_cogs_amount' => 'float',
            'new_cogs_amount' => 'float',
            'created_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function openingBalance(): BelongsTo
    {
        return $this->belongsTo(StockOpeningBalance::class, 'stock_opening_balance_id');
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }
}
