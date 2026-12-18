<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Enums\OpeningBalanceMode;
use App\Enums\OpeningBalanceStatus;
use App\Models\Business;
use App\Models\Outlet;
use App\Models\User;
use App\Trait\HasBusiness;
use App\Trait\SortableModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;

class StockOpeningBalance extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'document_number',
        'mode',
        'source',
        'effective_date',
        'status',
        'requires_approval',
        'recalculate_retroactive_cogs',
        'retroactive_from_date',
        'retroactive_to_date',
        'retroactive_summary',
        'notes',
        'created_by',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'voided_by',
        'voided_at',
        'void_reason',
    ];

    /**
     * @var array<int, string>
     */
    protected array $sortable = [
        'document_number',
        'mode',
        'effective_date',
        'status',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mode' => OpeningBalanceMode::class,
            'status' => OpeningBalanceStatus::class,
            'effective_date' => 'datetime',
            'requires_approval' => 'boolean',
            'recalculate_retroactive_cogs' => 'boolean',
            'retroactive_from_date' => 'date',
            'retroactive_to_date' => 'date',
            'retroactive_summary' => 'array',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'voided_at' => 'datetime',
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockOpeningBalanceItem::class);
    }

    public function inventoryMovements(): MorphMany
    {
        return $this->morphMany(InventoryMovement::class, 'reference');
    }

    public function cogsRecalculationLogs(): HasMany
    {
        return $this->hasMany(CogsRecalculationLog::class);
    }

    public function scopeFilters(Builder $builder, array $filters): Builder
    {
        return $builder->when(
            $filters['search'] ?? false,
            function (Builder $q, string $value): void {
                $like = '%'.$value.'%';
                $q->where(function (Builder $sub) use ($like): void {
                    $sub->whereLike('document_number', $like)
                        ->orWhereLike('notes', $like)
                        ->orWhereExists(function ($exists) use ($like): void {
                            $exists->select(DB::raw(1))
                                ->from('stock_opening_balance_items as sobi')
                                ->join('inventory_items as ii', 'sobi.inventory_item_id', '=', 'ii.id')
                                ->leftJoin('product_items as pi', 'ii.product_item_id', '=', 'pi.id')
                                ->whereColumn('sobi.stock_opening_balance_id', 'stock_opening_balances.id')
                                ->where(function ($iq) use ($like): void {
                                    $iq->whereLike('ii.name', $like)
                                        ->orWhereLike('pi.sku', $like)
                                        ->orWhereLike('pi.barcode', $like);
                                });
                        });
                });
            }
        )->when(
            $filters['status'] ?? false,
            fn (Builder $q, string $value) => $q->where('status', $value)
        )->when(
            $filters['mode'] ?? false,
            fn (Builder $q, string $value) => $q->where('mode', $value)
        )->when(
            $filters['source'] ?? false,
            fn (Builder $q, string $value) => $q->where('source', $value)
        )->when(
            $filters['outlet_id'] ?? false,
            fn (Builder $q, string $value) => $q->where('outlet_id', $value)
        )->when(
            $filters['date_from'] ?? false,
            fn (Builder $q, string $value) => $q->whereDate('effective_date', '>=', $value)
        )->when(
            $filters['date_to'] ?? false,
            fn (Builder $q, string $value) => $q->whereDate('effective_date', '<=', $value)
        );
    }
}
