<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Enums\StockConsumptionCategory;
use App\Enums\StockConsumptionStatus;
use App\Models\Business;
use App\Models\Outlet;
use App\Models\User;
use App\Trait\HasBusiness;
use App\Trait\SortableModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockConsumption extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'consumption_number',
        'consumption_date',
        'category',
        'recipient_name',
        'department_name',
        'status',
        'requires_approval',
        'total_cost',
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

    protected array $sortable = [
        'consumption_number',
        'consumption_date',
        'category',
        'status',
        'total_cost',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'consumption_date' => 'datetime',
            'category' => StockConsumptionCategory::class,
            'status' => StockConsumptionStatus::class,
            'requires_approval' => 'boolean',
            'total_cost' => 'float',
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

    public function items(): HasMany
    {
        return $this->hasMany(StockConsumptionItem::class);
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

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function scopeFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when(
                $filters['search'] ?? null,
                fn (Builder $q, $search) => $q->where(function (Builder $sub) use ($search): void {
                    $term = trim((string) $search);
                    $sub->whereLike('consumption_number', "%{$term}%")
                        ->orWhereLike('recipient_name', "%{$term}%")
                        ->orWhereLike('department_name', "%{$term}%")
                        ->orWhereLike('notes', "%{$term}%");
                })
            )
            ->when($filters['outlet_id'] ?? null, fn (Builder $q, $outletId) => $q->where('outlet_id', $outletId))
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['category'] ?? null, fn (Builder $q, $category) => $q->where('category', $category))
            ->when($filters['date_from'] ?? null, fn (Builder $q, $date) => $q->where('consumption_date', '>=', Carbon::parse($date)->startOfDay()))
            ->when($filters['date_to'] ?? null, fn (Builder $q, $date) => $q->where('consumption_date', '<=', Carbon::parse($date)->endOfDay()));
    }
}
