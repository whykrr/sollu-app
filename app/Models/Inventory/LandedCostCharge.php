<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Enums\LandedCostChargeType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandedCostCharge extends Model
{
    use HasFactory;
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'landed_cost_id',
        'charge_type',
        'description',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'charge_type' => LandedCostChargeType::class,
            'amount' => 'float',
        ];
    }

    public function landedCost(): BelongsTo
    {
        return $this->belongsTo(LandedCost::class);
    }
}
