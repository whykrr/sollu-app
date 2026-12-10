<?php

declare(strict_types=1);

namespace App\Models\Pos;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @mixin IdeHelperPosSyncLog
 */
class PosSyncLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'pos_sync_logs';

    protected $fillable = [
        'business_id',
        'outlet_id',
        'device_id',
        'batch_id',
        'direction',
        'status',
        'total_ops',
        'applied_ops',
        'failed_ops',
        'anomaly_count',
        'duration_ms',
        'error_summary',
        'app_version',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'total_ops' => 'integer',
            'applied_ops' => 'integer',
            'failed_ops' => 'integer',
            'anomaly_count' => 'integer',
            'duration_ms' => 'integer',
            'error_summary' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
