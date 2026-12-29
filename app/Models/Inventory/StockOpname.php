<?php

namespace App\Models\Inventory;

use App\Enums\StockOpnameMode;
use App\Enums\StockOpnameScope;
use App\Enums\StockOpnameStatus;
use App\Models\Business;
use App\Models\Master\ProductCategory;
use App\Models\Outlet;
use App\Models\User;
use App\Trait\HasBusiness;
use App\Trait\SortableModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read Business $business
 * @property-read Outlet $outlet
 * @property-read ProductCategory|null $scopeCategory
 * @property-read User|null $creator
 * @property-read User|null $submitter
 * @property-read User|null $approver
 * @property-read User|null $rejector
 * @property-read User|null $voidedBy
 * @property-read Collection|StockOpnameItem[] $items
 *
 * @mixin \Eloquent
 * @mixin IdeHelperStockOpname
 */
class StockOpname extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'opname_number',
        'status',
        'opname_mode',
        'scope_type',
        'scope_category_id',
        'is_blind_count',
        'snapshot_at',
        'auto_froze_outlet',
        'version',
        'notes',
        'total_items_count',
        'counted_items_count',
        'variance_items_count',
        'net_financial_impact',
        'created_by',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    /**
     * @var array<int, string>
     */
    protected array $sortable = [
        'opname_number',
        'status',
        'opname_mode',
        'total_items_count',
        'variance_items_count',
        'net_financial_impact',
        'created_at',
        'updated_at',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StockOpnameStatus::class,
            'opname_mode' => StockOpnameMode::class,
            'scope_type' => StockOpnameScope::class,
            'is_blind_count' => 'boolean',
            'snapshot_at' => 'datetime',
            'auto_froze_outlet' => 'boolean',
            'version' => 'integer',
            'total_items_count' => 'integer',
            'counted_items_count' => 'integer',
            'variance_items_count' => 'integer',
            'net_financial_impact' => 'float',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    // ── Helpers ──────────────────────────────────────────────────

    public function isBlindMasked(): bool
    {
        return (bool) $this->is_blind_count && $this->status === StockOpnameStatus::InProgress;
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

    public function scopeCategory(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'scope_category_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    // ── Scopes ───────────────────────────────────────────────────

    public function scopeActive(Builder $builder): Builder
    {
        return $builder->whereIn('status', StockOpnameStatus::activeValues());
    }

    public function scopeFilters(Builder $builder, array $filters): Builder
    {
        return $builder->when(
            $filters['search'] ?? false,
            fn (Builder $q, $value) => $q->whereLike('opname_number', "%{$value}%")
        )->when(
            $filters['status'] ?? false,
            fn (Builder $q, $value) => $q->where('status', $value)
        )->when(
            $filters['opname_mode'] ?? false,
            fn (Builder $q, $value) => $q->where('opname_mode', $value)
        )->when(
            $filters['outlet_id'] ?? false,
            fn (Builder $q, $value) => $q->where('outlet_id', $value)
        )->when(
            $filters['date_from'] ?? false,
            fn (Builder $q, $value) => $q->whereDate('created_at', '>=', $value)
        )->when(
            $filters['date_to'] ?? false,
            fn (Builder $q, $value) => $q->whereDate('created_at', '<=', $value)
        );
    }
}
