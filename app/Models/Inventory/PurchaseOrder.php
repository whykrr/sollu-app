<?php

namespace App\Models\Inventory;

use App\Enums\PurchaseOrderStatus;
use App\Models\Business;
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
 * @property-read Supplier $supplier
 * @property-read User|null $creator
 * @property-read User|null $approver
 * @property-read Collection|PurchaseOrderItem[] $items
 *
 * @mixin \Eloquent
 * @mixin IdeHelperPurchaseOrder
 */
class PurchaseOrder extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'supplier_id',
        'po_number',
        'status',
        'requires_approval',
        'is_direct_purchase',
        'order_date',
        'expected_date',
        'reference_number',
        'notes',
        'total_amount',
        'created_by',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    protected array $sortable = [
        'po_number',
        'reference_number',
        'order_date',
        'total_amount',
        'status',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => PurchaseOrderStatus::class,
            'requires_approval' => 'boolean',
            'is_direct_purchase' => 'boolean',
            'order_date' => 'date',
            'expected_date' => 'date',
            'total_amount' => 'float',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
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

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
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

    // ── Scopes ───────────────────────────────────────────────────

    public function scopeFilters(Builder $builder, array $filters): Builder
    {
        return $builder->when(
            $filters['search'] ?? false,
            fn (Builder $q, $value) => $q->where(function (Builder $sub) use ($value) {
                $sub->whereLike('po_number', "%{$value}%")
                    ->orWhereLike('reference_number', "%{$value}%");
            })
        )->when(
            $filters['status'] ?? false,
            fn (Builder $q, $value) => $q->where('status', $value)
        )->when(
            $filters['supplier_id'] ?? false,
            fn (Builder $q, $value) => $q->where('supplier_id', $value)
        )->when(
            $filters['outlet_id'] ?? false,
            fn (Builder $q, $value) => $q->where('outlet_id', $value)
        )->when(
            $filters['start_date'] ?? false,
            fn (Builder $q, $value) => $q->whereDate('order_date', '>=', $value)
        )->when(
            $filters['end_date'] ?? false,
            fn (Builder $q, $value) => $q->whereDate('order_date', '<=', $value)
        );
    }
}
