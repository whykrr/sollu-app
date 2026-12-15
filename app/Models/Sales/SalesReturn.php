<?php

declare(strict_types=1);

namespace App\Models\Sales;

use App\Enums\SalesChannelEnum;
use App\Enums\SalesReturnRefundMethod;
use App\Enums\SalesReturnStatus;
use App\Models\Business;
use App\Models\Master\Customer;
use App\Models\Master\PaymentMethod;
use App\Models\Outlet;
use App\Models\Transactions\CashTransaction;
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

class SalesReturn extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'transaction_id',
        'transaction_date',
        'customer_id',
        'return_number',
        'return_date',
        'channel',
        'status',
        'requires_approval',
        'refund_method',
        'payment_method_id',
        'post_to_cash_flow',
        'cash_transaction_id',
        'subtotal_returned',
        'discount_returned',
        'tax_returned',
        'total_refund_amount',
        'ar_credit_applied',
        'cash_refund_amount',
        'total_cogs_reversed',
        'total_scrap_loss',
        'reason',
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
        'return_number',
        'return_date',
        'channel',
        'status',
        'total_refund_amount',
        'ar_credit_applied',
        'cash_refund_amount',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'datetime',
            'return_date' => 'datetime',
            'channel' => SalesChannelEnum::class,
            'status' => SalesReturnStatus::class,
            'requires_approval' => 'boolean',
            'refund_method' => SalesReturnRefundMethod::class,
            'post_to_cash_flow' => 'boolean',
            'subtotal_returned' => 'float',
            'discount_returned' => 'float',
            'tax_returned' => 'float',
            'total_refund_amount' => 'float',
            'ar_credit_applied' => 'float',
            'cash_refund_amount' => 'float',
            'total_cogs_reversed' => 'float',
            'total_scrap_loss' => 'float',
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

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function cashTransaction(): BelongsTo
    {
        return $this->belongsTo(CashTransaction::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class);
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
                    $sub->whereLike('return_number', "%{$term}%")
                        ->orWhereLike('reason', "%{$term}%")
                        ->orWhereHas('transaction', fn (Builder $tx) => $tx->whereLike('transaction_number', "%{$term}%"))
                        ->orWhereHas('customer', fn (Builder $c) => $c->whereLike('name', "%{$term}%"));
                })
            )
            ->when($filters['outlet_id'] ?? null, fn (Builder $q, $outletId) => $q->where('outlet_id', $outletId))
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['channel'] ?? null, fn (Builder $q, $channel) => $q->where('channel', $channel))
            ->when($filters['refund_method'] ?? null, fn (Builder $q, $method) => $q->where('refund_method', $method))
            ->when($filters['date_from'] ?? null, fn (Builder $q, $date) => $q->where('return_date', '>=', Carbon::parse($date)->startOfDay()))
            ->when($filters['date_to'] ?? null, fn (Builder $q, $date) => $q->where('return_date', '<=', Carbon::parse($date)->endOfDay()));
    }
}
