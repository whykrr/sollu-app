<?php

declare(strict_types=1);

namespace App\Models\Draft;

use App\Enums\DraftDocumentTypeEnum;
use App\Models\Business;
use App\Models\Outlet;
use App\Models\User;
use App\Trait\SortableModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $business_id
 * @property string|null $outlet_id
 * @property DraftDocumentTypeEnum $document_type
 * @property string $title
 * @property array<string, mixed>|null $summary_meta
 * @property array<string, mixed> $payload
 * @property int $schema_version
 * @property string $created_by
 * @property string $assigned_to
 * @property string|null $assigned_by
 * @property Carbon|null $assigned_at
 * @property string|null $handover_note
 * @property string|null $last_edited_by
 * @property Carbon $last_edited_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Business $business
 * @property-read Outlet|null $outlet
 * @property-read User $creator
 * @property-read User $assignee
 * @property-read User|null $assigner
 * @property-read User|null $lastEditor
 */
class DocumentDraft extends Model
{
    use HasFactory;
    use HasUuids;
    use SoftDeletes;
    use SortableModel;

    protected $table = 'document_drafts';

    protected $fillable = [
        'id',
        'business_id',
        'outlet_id',
        'document_type',
        'title',
        'summary_meta',
        'payload',
        'schema_version',
        'created_by',
        'assigned_to',
        'assigned_by',
        'assigned_at',
        'handover_note',
        'last_edited_by',
        'last_edited_at',
        'expires_at',
    ];

    /**
     * @var array<int, string>
     */
    protected array $sortable = [
        'title',
        'document_type',
        'last_edited_at',
        'expires_at',
        'created_at',
        'updated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document_type' => DraftDocumentTypeEnum::class,
            'summary_meta' => 'array',
            'payload' => 'array',
            'schema_version' => 'integer',
            'assigned_at' => 'datetime',
            'last_edited_at' => 'datetime',
            'expires_at' => 'datetime',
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function lastEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_edited_by');
    }

    public function scopeForBusiness(Builder $query, string $businessId): Builder
    {
        return $query->where($this->qualifyColumn('business_id'), $businessId);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function scopeFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when(
                $filters['search'] ?? null,
                function (Builder $q, string $search): void {
                    $term = "%{$search}%";
                    $q->where(function (Builder $sub) use ($term): void {
                        $sub->whereLike('title', $term)
                            ->orWhereLike('handover_note', $term);
                    });
                }
            )
            ->when(
                $filters['document_type'] ?? null,
                fn (Builder $q, string $type) => $q->where('document_type', $type)
            )
            ->when(
                $filters['outlet_id'] ?? null,
                fn (Builder $q, string $outletId) => $q->where('outlet_id', $outletId)
            );
    }

    public function isExpiringSoon(int $days = 7): bool
    {
        return $this->expires_at->lte(now()->addDays($days));
    }

    public function isHandedOver(): bool
    {
        return $this->created_by !== $this->assigned_to;
    }
}
