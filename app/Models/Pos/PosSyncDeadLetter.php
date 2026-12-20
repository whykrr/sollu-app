<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Models\Business;
use App\Models\Outlet;
use App\Models\OutletDevice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosSyncDeadLetter extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_REPLAYED = 'replayed';

    public const STATUS_DISMISSED = 'dismissed';

    protected $table = 'pos_sync_dead_letters';

    protected $fillable = [
        'business_id',
        'outlet_id',
        'device_id',
        'batch_id',
        'trace_id',
        'idempotency_key',
        'operation_type',
        'entity_id',
        'occurred_at',
        'payload',
        'error_code',
        'error_message',
        'exception_class',
        'stack_trace',
        'app_version',
        'status',
        'attempts',
        'last_seen_at',
        'resolved_at',
        'resolution_note',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'occurred_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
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

    public function device(): BelongsTo
    {
        return $this->belongsTo(OutletDevice::class, 'device_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }
}
