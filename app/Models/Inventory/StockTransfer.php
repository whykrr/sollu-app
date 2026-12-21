<?php

namespace App\Models\Inventory;

use App\Enums\StockInitiationType;
use App\Enums\StockTransferMode;
use App\Enums\StockTransferStatus;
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
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $business_id
 * @property string $from_outlet_id
 * @property string $to_outlet_id
 * @property string $transfer_number
 * @property StockTransferStatus $status
 * @property string|null $notes
 * @property string|null $requested_by
 * @property string|null $approved_by
 * @property string|null $received_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Business $business
 * @property-read Outlet $fromOutlet
 * @property-read Outlet $toOutlet
 * @property-read User|null $requester
 * @property-read User|null $approver
 * @property-read User|null $receiver
 * @property-read Collection|StockTransferItem[] $items
 *
 * @mixin \Eloquent
 * @mixin IdeHelperStockTransfer
 */
class StockTransfer extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'from_outlet_id',
        'to_outlet_id',
        'transfer_number',
        'status',
        'transfer_mode',
        'initiation_type',
        'requires_approval',
        'notes',
        'requested_by',
        'approved_by',
        'received_by',
        'shipped_at',
        'shipped_by',
        'received_at',
        'rejected_at',
        'rejected_by',
        'rejection_reason',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    protected array $sortable = [
        'transfer_number',
        'status',
        'transfer_mode',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => StockTransferStatus::class,
            'transfer_mode' => StockTransferMode::class,
            'initiation_type' => StockInitiationType::class,
            'requires_approval' => 'boolean',
            'shipped_at' => 'datetime',
            'received_at' => 'datetime',
            'rejected_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    // ── Helpers ──────────────────────────────────────────────────

    public function isPullRequest(): bool
    {
        $type = $this->initiation_type instanceof StockInitiationType
            ? $this->initiation_type
            : StockInitiationType::tryFrom((string) $this->initiation_type);

        return $type === StockInitiationType::PULL;
    }

    // ── Relationships ────────────────────────────────────────────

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
        return $this->hasMany(StockTransferItem::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function shipper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shipped_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    // ── Scopes ───────────────────────────────────────────────────

    public function scopeFilters(Builder $builder, array $filters): Builder
    {
        return $builder->when(
            $filters['search'] ?? false,
            function (Builder $q, $value) {
                $q->where(function ($sub) use ($value) {
                    $sub->whereLike('stock_transfers.transfer_number', "%{$value}%")
                        ->orWhereHas('items.inventoryItem', function ($itemQ) use ($value) {
                            $itemQ->where(function ($iq) use ($value) {
                                $iq->whereLike('inventory_items.name', "%{$value}%")
                                    ->orWhereHas('productItem', function ($pi) use ($value) {
                                        $pi->whereLike('sku', "%{$value}%")
                                            ->orWhereLike('barcode', "%{$value}%");
                                    });
                            });
                        });
                });
            }
        )->when(
            $filters['status'] ?? false,
            fn (Builder $q, $value) => $q->where('stock_transfers.status', $value)
        )->when(
            $filters['transfer_mode'] ?? false,
            fn (Builder $q, $value) => $q->where('stock_transfers.transfer_mode', $value)
        )->when(
            $filters['initiation_type'] ?? false,
            fn (Builder $q, $value) => $q->where('stock_transfers.initiation_type', $value)
        )->when(
            $filters['from_outlet_id'] ?? false,
            fn (Builder $q, $value) => $q->where('stock_transfers.from_outlet_id', $value)
        )->when(
            $filters['to_outlet_id'] ?? false,
            fn (Builder $q, $value) => $q->where('stock_transfers.to_outlet_id', $value)
        )->when(
            ($filters['transfer_type'] ?? null) === 'incoming_requests' && empty($filters['outlet_id']),
            fn (Builder $q) => $q->where('stock_transfers.initiation_type', StockInitiationType::PULL->value)
                ->where('stock_transfers.status', StockTransferStatus::Requested->value)
        )->when(
            $filters['outlet_id'] ?? false,
            function (Builder $q, $value) use ($filters) {
                $transferType = $filters['transfer_type'] ?? null;
                if ($transferType === 'incoming_requests') {
                    $q->where('stock_transfers.from_outlet_id', $value)
                        ->where('stock_transfers.initiation_type', StockInitiationType::PULL->value)
                        ->where('stock_transfers.status', StockTransferStatus::Requested->value);
                } elseif ($transferType === 'incoming') {
                    $q->where('stock_transfers.to_outlet_id', $value);
                } elseif ($transferType === 'outgoing') {
                    $q->where('stock_transfers.from_outlet_id', $value);
                } else {
                    $q->where(function (Builder $sub) use ($value) {
                        $sub->where('stock_transfers.from_outlet_id', $value)
                            ->orWhere('stock_transfers.to_outlet_id', $value);
                    });
                }
            }
        )->when(
            $filters['date_from'] ?? false,
            fn (Builder $q, $value) => $q->where('stock_transfers.created_at', '>=', Carbon::parse($value)->startOfDay())
        )->when(
            $filters['date_to'] ?? false,
            fn (Builder $q, $value) => $q->where('stock_transfers.created_at', '<=', Carbon::parse($value)->endOfDay())
        );
    }

    public function scopeSortable(Builder $query, $sort = 'created_at', $direction = 'desc'): Builder
    {
        $allowed = ['transfer_number', 'status', 'transfer_mode', 'created_at', 'updated_at'];
        $column = in_array($sort, $allowed, true) ? $sort : 'created_at';
        $dir = strtolower((string) $direction) === 'asc' ? 'asc' : 'desc';

        return $query->orderBy('stock_transfers.'.$column, $dir);
    }
}
