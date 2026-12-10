<?php

declare(strict_types=1);

namespace App\Models\Transactions;

use App\Enums\CashFlowTypeEnum;
use App\Models\Business;
use App\Models\User;
use App\Trait\HasBusiness;
use App\Trait\SortableModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @mixin IdeHelperCashCategory
 */
class CashCategory extends Model
{
    use HasBusiness;
    use HasFactory;
    use HasUuids;
    use SoftDeletes;
    use SortableModel;

    protected $fillable = [
        'business_id',
        'type',
        'name',
        'code',
        'description',
        'is_system',
        'is_active',
        'sort_order',
        'created_by',
    ];

    protected array $sortable = [
        'name',
        'type',
        'sort_order',
        'is_active',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => CashFlowTypeEnum::class,
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CashTransaction::class, 'cash_category_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
