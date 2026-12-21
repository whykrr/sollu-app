<?php

namespace App\Models\Inventory;

use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionLineRole;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Enums\StockConversionType;
use App\Enums\StockInitiationType;
use App\Models\Business;
use App\Models\Outlet;
use App\Models\User;
use App\Trait\HasBusiness;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @mixin IdeHelperStockConversion
 */
class StockConversion extends Model
{
    use HasBusiness;
    use HasUuids;

    protected $fillable = [
        'business_id',
        'from_outlet_id',
        'to_outlet_id',
        'conversion_number',
        'conversion_type',
        'conversion_mode',
        'initiation_type',
        'allocation_method',
        'template_id',
        'status',
        'requires_approval',
        'yield_percentage',
        'notes',
        'created_by',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'received_by',
        'received_at',
        'voided_by',
        'voided_at',
        'void_reason',
    ];

    protected $appends = [
        'is_cross_outlet',
    ];

    protected function casts(): array
    {
        return [
            'conversion_type' => StockConversionType::class,
            'conversion_mode' => StockConversionMode::class,
            'initiation_type' => StockInitiationType::class,
            'allocation_method' => StockConversionAllocationMethod::class,
            'status' => StockConversionStatus::class,
            'requires_approval' => 'boolean',
            'yield_percentage' => 'float',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'received_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    protected function isCrossOutlet(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->from_outlet_id !== $this->to_outlet_id,
        );
    }

    public function isCrossOutletConversion(): bool
    {
        return $this->from_outlet_id !== $this->to_outlet_id;
    }

    public function isPullRequest(): bool
    {
        $type = $this->initiation_type instanceof StockInitiationType
            ? $this->initiation_type
            : StockInitiationType::tryFrom((string) $this->initiation_type);

        return $type === StockInitiationType::PULL;
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function fromOutlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'from_outlet_id');
    }

    public function toOutlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'to_outlet_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockConversionItem::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockConversionLine::class)->orderBy('sort_order');
    }

    public function sourceLines(): HasMany
    {
        return $this->hasMany(StockConversionLine::class)
            ->where('role', StockConversionLineRole::SOURCE->value)
            ->orderBy('sort_order');
    }

    public function targetLines(): HasMany
    {
        return $this->hasMany(StockConversionLine::class)
            ->where('role', StockConversionLineRole::TARGET->value)
            ->orderBy('sort_order');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(StockConversionTemplate::class, 'template_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function scopeFilters(Builder $query, array $filters): Builder
    {
        $outletId = $filters['outlet_id'] ?? null;

        return $query
            ->when($filters['search'] ?? null, function (Builder $q, string $search) {
                $q->where(function (Builder $sub) use ($search) {
                    $sub->whereLike('stock_conversions.conversion_number', "%{$search}%")
                        ->orWhereLike('stock_conversions.notes', "%{$search}%");
                });
            })
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('stock_conversions.status', $status))
            ->when($filters['conversion_kind'] ?? null, fn (Builder $q, string $kind) => $q->where('stock_conversions.conversion_type', $kind))
            ->when($filters['conversion_mode'] ?? null, fn (Builder $q, string $mode) => $q->where('stock_conversions.conversion_mode', $mode))
            ->when($filters['initiation_type'] ?? null, fn (Builder $q, string $initiationType) => $q->where('stock_conversions.initiation_type', $initiationType))
            ->when(
                ($filters['conversion_type'] ?? null) === 'incoming_requests' && ! $outletId,
                fn (Builder $q) => $q->where('stock_conversions.initiation_type', StockInitiationType::PULL->value)
                    ->where('stock_conversions.status', StockConversionStatus::Requested->value)
            )
            ->when($filters['scope'] ?? null, function (Builder $q, string $scope) {
                if ($scope === 'intra') {
                    $q->whereColumn('stock_conversions.from_outlet_id', 'stock_conversions.to_outlet_id');
                } elseif ($scope === 'cross_outlet') {
                    $q->whereColumn('stock_conversions.from_outlet_id', '!=', 'stock_conversions.to_outlet_id');
                }
            })
            ->when($outletId, function (Builder $q) use ($outletId, $filters) {
                $tab = $filters['conversion_type'] ?? 'all';
                if ($tab === 'incoming_requests') {
                    $q->where('stock_conversions.from_outlet_id', $outletId)
                        ->where('stock_conversions.initiation_type', StockInitiationType::PULL->value)
                        ->where('stock_conversions.status', StockConversionStatus::Requested->value);
                } elseif ($tab === 'intra') {
                    $q->where('stock_conversions.from_outlet_id', $outletId)
                        ->where('stock_conversions.to_outlet_id', $outletId);
                } elseif ($tab === 'incoming') {
                    $q->where('stock_conversions.to_outlet_id', $outletId)
                        ->where('stock_conversions.from_outlet_id', '!=', $outletId);
                } elseif ($tab === 'outgoing') {
                    $q->where('stock_conversions.from_outlet_id', $outletId)
                        ->where('stock_conversions.to_outlet_id', '!=', $outletId);
                } else {
                    $q->where(function (Builder $sub) use ($outletId) {
                        $sub->where('stock_conversions.from_outlet_id', $outletId)
                            ->orWhere('stock_conversions.to_outlet_id', $outletId);
                    });
                }
            })
            ->when($filters['date_from'] ?? null, function (Builder $q, string $from) {
                $q->where('stock_conversions.created_at', '>=', Carbon::parse($from)->startOfDay());
            })
            ->when($filters['date_to'] ?? null, function (Builder $q, string $to) {
                $q->where('stock_conversions.created_at', '<=', Carbon::parse($to)->endOfDay());
            });
    }

    public function scopeSortable(Builder $query, string $sort = 'created_at', string $direction = 'desc'): Builder
    {
        $allowed = ['conversion_number', 'conversion_type', 'status', 'conversion_mode', 'created_at'];
        $column = in_array($sort, $allowed, true) ? $sort : 'created_at';
        $dir = strtolower($direction) === 'asc' ? 'asc' : 'desc';

        return $query->orderBy('stock_conversions.'.$column, $dir);
    }
}
