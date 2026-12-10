<?php

declare(strict_types=1);

namespace App\Models\Pos;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @mixin IdeHelperPosSyncIdempotencyKey
 */
class PosSyncIdempotencyKey extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'pos_sync_idempotency_keys';

    protected $fillable = [
        'outlet_id',
        'device_id',
        'idempotency_key',
        'operation_type',
        'entity_id',
        'status',
        'response_snapshot',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'response_snapshot' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
