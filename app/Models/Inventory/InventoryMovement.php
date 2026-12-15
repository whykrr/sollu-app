<?php

namespace App\Models\Inventory;

use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\Outlet;
use App\Models\Traits\HasQuantityFormatter;
use App\Models\User;
use App\Trait\HasBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property-read Business $business
 * @property-read Outlet $outlet
 * @property-read InventoryItem $inventoryItem
 * @property-read User|null $creator
 *
 * @mixin \Eloquent
 * @mixin IdeHelperInventoryMovement
 */
class InventoryMovement extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasQuantityFormatter;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'inventory_item_id',
        'movement_type',
        'accounting_impact',
        'qty_change',
        'stock_before',
        'stock_after',
        'cost',
        'unit_cost',
        'total_cost',
        'pnl_effect_amount',
        'balance_value_after',
        'description',
        'reference_id',
        'reference_type',
        'created_by',
        'created_at',
        'effective_at',
    ];

    protected $appends = [
        'qty_change_formatted',
        'stock_before_formatted',
        'stock_after_formatted',
    ];

    protected function casts(): array
    {
        return [
            'movement_type' => InventoryMovementType::class,
            'accounting_impact' => InventoryAccountingImpact::class,
            'qty_change' => 'float',
            'stock_before' => 'float',
            'stock_after' => 'float',
            'cost' => 'float',
            'unit_cost' => 'float',
            'total_cost' => 'float',
            'pnl_effect_amount' => 'float',
            'balance_value_after' => 'float',
            'created_at' => 'datetime',
            'effective_at' => 'datetime',
        ];
    }

    /**
     * Guarantee every movement row carries consistent accounting impact & signed P&L amount
     * even when created outside InventoryCostingService.
     */
    protected static function booted(): void
    {
        static::creating(function (InventoryMovement $movement): void {
            $type = $movement->movement_type instanceof InventoryMovementType
                ? $movement->movement_type
                : InventoryMovementType::tryFrom((string) $movement->movement_type);

            if ($movement->accounting_impact === null) {
                $movement->accounting_impact = $type?->defaultAccountingImpact() ?? InventoryAccountingImpact::Neutral;
            }

            if ($movement->pnl_effect_amount === null) {
                $impact = $movement->accounting_impact instanceof InventoryAccountingImpact
                    ? $movement->accounting_impact
                    : InventoryAccountingImpact::tryFrom((string) $movement->accounting_impact);

                if ($impact === InventoryAccountingImpact::OperatingPnl && $type !== null) {
                    $movement->pnl_effect_amount = $type->pnlMultiplier() * (float) ($movement->total_cost ?? 0.0);
                } else {
                    $movement->pnl_effect_amount = 0.0;
                }
            }
            if ($movement->created_at === null) {
                $movement->created_at = now();
            }

            if ($movement->effective_at === null) {
                $movement->effective_at = $movement->created_at;
            }
        });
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // ── Scopes ───────────────────────────────────────────────────

    public function scopeOperatingPnl(Builder $builder): Builder
    {
        return $builder->where('accounting_impact', InventoryAccountingImpact::OperatingPnl->value);
    }

    public function scopeOpeningEquity(Builder $builder): Builder
    {
        return $builder->where('accounting_impact', InventoryAccountingImpact::OpeningEquity->value);
    }

    public function scopeOrderChronological(Builder $builder, string $direction = 'desc'): Builder
    {
        $dir = strtolower($direction) === 'asc' ? 'asc' : 'desc';

        return $builder
            ->orderBy('inventory_movements.effective_at', $dir)
            ->orderBy('inventory_movements.created_at', $dir)
            ->orderBy('inventory_movements.id', $dir);
    }

    public function scopeFilters(Builder $builder, array $filters): Builder
    {
        return $builder->when(
            $filters['movement_type'] ?? false,
            fn (Builder $q, $value) => $q->where('movement_type', $value)
        )->when(
            $filters['accounting_impact'] ?? false,
            fn (Builder $q, $value) => $q->where('accounting_impact', $value)
        )->when(
            $filters['inventory_item_id'] ?? false,
            fn (Builder $q, $value) => $q->where('inventory_item_id', $value)
        )->when(
            $filters['date_from'] ?? false,
            fn (Builder $q, $value) => $q->where('effective_at', '>=', $value)
        )->when(
            $filters['date_to'] ?? false,
            fn (Builder $q, $value) => $q->where('effective_at', '<=', $value)
        );
    }

    // ── Polymorphic reference accessor ───────────────────────────

    /**
     * Get the referenced model (PO, Transfer, Opname, etc.).
     */
    public function reference(): MorphTo
    {
        return $this->morphTo('reference', 'reference_type', 'reference_id');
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
            get: fn () => $this->formatQuantity($this->stock_before),
        );
    }

    protected function stockAfterFormatted(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->formatQuantity($this->stock_after),
        );
    }
}
