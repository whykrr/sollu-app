<?php

namespace App\Models\Inventory;

use App\Models\Business;
use App\Models\Traits\HasQuantityFormatter;
use App\Models\User;
use App\Trait\HasBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockConversionTemplate extends Model
{
    use HasBusiness;
    use HasQuantityFormatter;
    use HasUuids;

    protected $fillable = [
        'business_id',
        'name',
        'source_inventory_item_id',
        'target_inventory_item_id',
        'source_qty',
        'target_qty',
        'is_bidirectional',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'source_qty' => 'float',
            'target_qty' => 'float',
            'is_bidirectional' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function sourceInventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'source_inventory_item_id');
    }

    public function targetInventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'target_inventory_item_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeFilters(Builder $query, array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? $filters['query'] ?? ''));

        $matchInventoryItem = function (Builder $itemQuery) use ($search): void {
            $itemQuery->whereLike('name', "%{$search}%")
                ->orWhereHas('productItem', function (Builder $pi) use ($search) {
                    $pi->whereLike('name', "%{$search}%")
                        ->orWhereLike('sku', "%{$search}%")
                        ->orWhereLike('barcode', "%{$search}%")
                        ->orWhereHas('product', function (Builder $prod) use ($search) {
                            $prod->whereLike('code', "%{$search}%")
                                ->orWhereLike('name', "%{$search}%");
                        });
                });
        };

        return $query
            ->when($search !== '', function (Builder $q) use ($search, $matchInventoryItem) {
                $q->where(function (Builder $sub) use ($search, $matchInventoryItem) {
                    $sub->whereLike('name', "%{$search}%")
                        ->orWhereHas('sourceInventoryItem', $matchInventoryItem)
                        ->orWhereHas('targetInventoryItem', $matchInventoryItem);
                });
            })
            ->when(isset($filters['is_active']) && $filters['is_active'] !== '', function (Builder $q) use ($filters) {
                $q->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
            });
    }
}
