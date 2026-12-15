<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Enums\LandedCostAllocationMethod;
use App\Enums\LandedCostStatus;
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
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LandedCost extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'landed_cost_number',
        'effective_date',
        'allocation_method',
        'status',
        'requires_approval',
        'vendor_name',
        'reference_number',
        'total_charge_amount',
        'total_capitalized_amount',
        'total_expensed_variance_amount',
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
        'landed_cost_number',
        'effective_date',
        'allocation_method',
        'status',
        'total_charge_amount',
        'total_capitalized_amount',
        'total_expensed_variance_amount',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'datetime',
            'allocation_method' => LandedCostAllocationMethod::class,
            'status' => LandedCostStatus::class,
            'requires_approval' => 'boolean',
            'total_charge_amount' => 'float',
            'total_capitalized_amount' => 'float',
            'total_expensed_variance_amount' => 'float',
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

    public function receipts(): HasMany
    {
        return $this->hasMany(LandedCostReceipt::class);
    }

    public function goodsReceipts(): BelongsToMany
    {
        return $this->belongsToMany(GoodsReceipt::class, 'landed_cost_receipts', 'landed_cost_id', 'goods_receipt_id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(LandedCostCharge::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(LandedCostAllocation::class);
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
                    $sub->whereLike('landed_cost_number', "%{$term}%")
                        ->orWhereLike('vendor_name', "%{$term}%")
                        ->orWhereLike('reference_number', "%{$term}%");
                })
            )
            ->when($filters['outlet_id'] ?? null, fn (Builder $q, $outletId) => $q->where('outlet_id', $outletId))
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['allocation_method'] ?? null, fn (Builder $q, $method) => $q->where('allocation_method', $method))
            ->when($filters['date_from'] ?? null, fn (Builder $q, $date) => $q->where('effective_date', '>=', Carbon::parse($date)->startOfDay()))
            ->when($filters['date_to'] ?? null, fn (Builder $q, $date) => $q->where('effective_date', '<=', Carbon::parse($date)->endOfDay()));
    }
}
