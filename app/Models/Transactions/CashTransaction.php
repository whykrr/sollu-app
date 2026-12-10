<?php

declare(strict_types=1);

namespace App\Models\Transactions;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Models\Business;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\Sales\Shift;
use App\Models\Sales\ShiftCashLog;
use App\Models\User;
use App\Trait\HasBusiness;
use App\Trait\SortableModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * @mixin IdeHelperCashTransaction
 */
class CashTransaction extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'cash_category_id',
        'payment_method_id',
        'shift_id',
        'shift_cash_log_id',
        'reference_number',
        'type',
        'source',
        'transaction_date',
        'amount',
        'counterparty_name',
        'description',
        'attachment_path',
        'status',
        'requires_approval',
        'created_by',
        'updated_by',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'voided_by',
        'voided_at',
        'void_reason',
    ];

    protected $appends = [
        'attachment_url',
    ];

    protected array $sortable = [
        'reference_number',
        'transaction_date',
        'amount',
        'type',
        'status',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => CashFlowTypeEnum::class,
            'source' => CashFlowSourceEnum::class,
            'status' => CashFlowStatusEnum::class,
            'transaction_date' => 'datetime',
            'amount' => 'float',
            'requires_approval' => 'boolean',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    protected function attachmentUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->attachment_path ? Storage::disk('public')->url($this->attachment_path) : null,
        );
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CashCategory::class, 'cash_category_id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function shiftCashLog(): BelongsTo
    {
        return $this->belongsTo(ShiftCashLog::class);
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
            ->when($filters['type'] ?? null, fn (Builder $q, $type) => $q->where('type', $type))
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['cash_category_id'] ?? null, fn (Builder $q, $catId) => $q->where('cash_category_id', $catId))
            ->when($filters['payment_method_id'] ?? null, fn (Builder $q, $pmId) => $q->where('payment_method_id', $pmId))
            ->when($filters['start_date'] ?? null, fn (Builder $q, $s) => $q->whereDate('transaction_date', '>=', $s))
            ->when($filters['end_date'] ?? null, fn (Builder $q, $e) => $q->whereDate('transaction_date', '<=', $e))
            ->when($filters['search'] ?? null, function (Builder $q, $search) {
                $search = trim((string) $search);
                $q->where(function (Builder $sub) use ($search) {
                    $sub->whereLike('reference_number', "%{$search}%")
                        ->orWhereLike('counterparty_name', "%{$search}%")
                        ->orWhereLike('description', "%{$search}%");
                });
            });
    }
}
