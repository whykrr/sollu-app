<?php

declare(strict_types=1);

namespace App\Models\Inventory;

use App\Trait\HasBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Active stock reservation locked by pending/requested inter-outlet or conversion documents.
 * Rows exist strictly while a document holds a reservation and are deleted on release/consumption.
 */
class StockReservation extends Model
{
    use HasBusiness;
    use HasUuids;

    protected $fillable = [
        'business_id',
        'outlet_id',
        'inventory_item_id',
        'reservable_type',
        'reservable_id',
        'qty',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'float',
        ];
    }
}
