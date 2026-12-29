<?php

declare(strict_types=1);

namespace App\Services\App\Draft;

use App\Enums\DraftDocumentTypeEnum;
use App\Enums\PermissionEnum;
use App\Helpers\SelectedOutlet;
use App\Helpers\SummaryUser;
use App\Models\Draft\DocumentDraft;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockOpname;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\User;
use App\Notifications\DraftAssignedNotification;
use App\Services\App\Notification\NotificationDispatcherService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class DocumentDraftService
{
    public const RETENTION_DAYS = 90;

    public const MAX_PAYLOAD_BYTES = 1_048_576; // 1 MB

    public function __construct(
        private readonly DraftSummaryBuilder $summaryBuilder,
        private readonly NotificationDispatcherService $notificationDispatcher,
    ) {}

    public function canManageAllDrafts(User $user): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        setPermissionsTeamId($user->business_id);

        return $user->can(PermissionEnum::DRAFTS_MANAGE_ALL->value);
    }

    public function canCreateDocumentType(User $user, DraftDocumentTypeEnum $type): bool
    {
        if ($user->is_root_user) {
            return true;
        }

        setPermissionsTeamId($user->business_id);

        foreach ($type->createPermissions() as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    public function accessibleOutletIds(User $user): array
    {
        $summary = SummaryUser::make($user)->cached();
        if (! empty($summary['outlets']) && is_array($summary['outlets'])) {
            return collect($summary['outlets'])
                ->filter(fn ($o) => is_array($o) && ($o['is_active'] ?? true) && ! empty($o['id']))
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->values()
                ->all();
        }

        if ($user->is_root_user) {
            return Outlet::query()
                ->where('business_id', $user->business_id)
                ->where('is_active', true)
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all();
        }

        return $user->outlets()
            ->where('outlets.business_id', $user->business_id)
            ->where('outlets.is_active', true)
            ->pluck('outlets.id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Paginated list for Web Draft Center (/drafts). Does NOT load heavy `payload` JSON column.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateForUser(User $user, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $tab = (string) ($filters['tab'] ?? 'mine');
        $allowedTabs = ['mine', 'handed_over', 'team'];
        if (! in_array($tab, $allowedTabs, true)) {
            $tab = 'mine';
        }

        if ($tab === 'team' && ! $this->canManageAllDrafts($user)) {
            throw new AccessDeniedHttpException('Anda tidak memiliki izin untuk melihat draf seluruh tim.');
        }

        $accessibleOutletIds = $this->accessibleOutletIds($user);

        $query = $this->baseListQuery($user, $tab, $accessibleOutletIds)
            ->filters($filters)
            ->with([
                'outlet:id,name',
                'creator:id,name',
                'assignee:id,name',
                'assigner:id,name',
                'lastEditor:id,name',
            ]);

        $sort = (string) ($filters['sort'] ?? 'last_edited_at');
        $direction = strtolower((string) ($filters['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $allowedSorts = ['title', 'document_type', 'last_edited_at', 'expires_at', 'created_at', 'updated_at'];
        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'last_edited_at';
        }

        return $query
            ->orderBy($sort, $direction)
            ->paginate(max(1, min(100, $perPage)))
            ->withQueryString();
    }

    /**
     * Quick list for module drawer (`ModuleDraftsDrawer`) scoped to current user & active outlet.
     *
     * @return Collection<int, DocumentDraft>
     */
    public function listForModule(User $user, DraftDocumentTypeEnum $type, ?string $activeOutletId = null): Collection
    {
        $accessibleOutletIds = $this->accessibleOutletIds($user);

        $query = DocumentDraft::query()
            ->select([
                'id',
                'business_id',
                'outlet_id',
                'document_type',
                'title',
                'summary_meta',
                'created_by',
                'assigned_to',
                'assigned_by',
                'assigned_at',
                'handover_note',
                'last_edited_by',
                'last_edited_at',
                'expires_at',
                'updated_at',
            ])
            ->forBusiness($user->business_id)
            ->where('assigned_to', $user->id)
            ->where('document_type', $type->value)
            ->with(['outlet:id,name', 'assigner:id,name', 'creator:id,name']);

        if ($type->isOutletScoped()) {
            if ($activeOutletId !== null && $activeOutletId !== '') {
                $query->where('outlet_id', $activeOutletId);
            } else {
                $query->where(function (Builder $q) use ($accessibleOutletIds): void {
                    $q->whereNull('outlet_id');
                    if (! empty($accessibleOutletIds)) {
                        $q->orWhereIn('outlet_id', $accessibleOutletIds);
                    }
                });
            }
        }

        return $query->orderByDesc('last_edited_at')->limit(50)->get();
    }

    /**
     * Lightweight O(1) indexed counts for Topbar badge, /drafts tabs, and module shortcuts.
     *
     * @return array{
     *     total_mine: int,
     *     total_handed_over: int,
     *     total_team: int|null,
     *     by_type_for_active_outlet: array<string, int>,
     *     by_type_all: array<string, int>,
     * }
     */
    public function countsForUser(User $user, ?string $activeOutletId = null): array
    {
        $accessibleOutletIds = $this->accessibleOutletIds($user);

        $rows = DocumentDraft::query()
            ->selectRaw('document_type, outlet_id, COUNT(*) as agg')
            ->forBusiness($user->business_id)
            ->where('assigned_to', $user->id)
            ->where(function (Builder $q) use ($accessibleOutletIds): void {
                $q->whereNull('outlet_id');
                if (! empty($accessibleOutletIds)) {
                    $q->orWhereIn('outlet_id', $accessibleOutletIds);
                }
            })
            ->groupBy('document_type', 'outlet_id')
            ->get();

        $totalMine = 0;
        $byTypeAll = [];
        $byTypeActive = [];

        foreach ($rows as $row) {
            $typeValue = $row->document_type instanceof DraftDocumentTypeEnum
                ? $row->document_type->value
                : (string) $row->document_type;
            $typeEnum = DraftDocumentTypeEnum::tryFrom($typeValue);
            $count = (int) $row->agg;
            $rowOutletId = $row->outlet_id ? (string) $row->outlet_id : null;

            $totalMine += $count;
            $byTypeAll[$typeValue] = ($byTypeAll[$typeValue] ?? 0) + $count;

            $isScoped = $typeEnum ? $typeEnum->isOutletScoped() : true;
            if (! $isScoped || $activeOutletId === null || $activeOutletId === '' || $rowOutletId === $activeOutletId) {
                $byTypeActive[$typeValue] = ($byTypeActive[$typeValue] ?? 0) + $count;
            }
        }

        $totalHandedOver = DocumentDraft::query()
            ->forBusiness($user->business_id)
            ->where('created_by', $user->id)
            ->whereColumn('assigned_to', '!=', 'created_by')
            ->count();

        $totalTeam = $this->canManageAllDrafts($user)
            ? DocumentDraft::query()->forBusiness($user->business_id)->count()
            : null;

        return [
            'total_mine' => $totalMine,
            'total_handed_over' => $totalHandedOver,
            'total_team' => $totalTeam,
            'by_type_for_active_outlet' => $byTypeActive,
            'by_type_all' => $byTypeAll,
        ];
    }

    /**
     * Quick Topbar badge count (single indexed COUNT query).
     */
    public function countMine(User $user): int
    {
        $accessibleOutletIds = $this->accessibleOutletIds($user);

        return DocumentDraft::query()
            ->forBusiness($user->business_id)
            ->where('assigned_to', $user->id)
            ->where(function (Builder $q) use ($accessibleOutletIds): void {
                $q->whereNull('outlet_id');
                if (! empty($accessibleOutletIds)) {
                    $q->orWhereIn('outlet_id', $accessibleOutletIds);
                }
            })
            ->count();
    }

    /**
     * Save or update a draft with ZERO domain form validation.
     *
     * @param  array<string, mixed>  $data
     */
    public function upsert(User $user, array $data, ?DocumentDraft $existing = null): DocumentDraft
    {
        $docTypeValue = $existing
            ? $existing->document_type->value
            : (string) ($data['document_type'] ?? '');
        $docType = DraftDocumentTypeEnum::tryFrom($docTypeValue);

        if (! $docType) {
            throw ValidationException::withMessages([
                'document_type' => ['Tipe dokumen draf tidak dikenali.'],
            ]);
        }

        if (! $this->canCreateDocumentType($user, $docType)) {
            throw new AccessDeniedHttpException('Anda tidak memiliki izin membuat dokumen tipe ini.');
        }

        if ($existing !== null) {
            if ($existing->business_id !== $user->business_id) {
                abort(404);
            }
            if ($existing->assigned_to !== $user->id) {
                throw new AccessDeniedHttpException('Hanya pemegang aktif draf yang dapat mengubah draf ini.');
            }
        }

        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        $encoded = json_encode($payload);
        if ($encoded === false || strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
            throw ValidationException::withMessages([
                'payload' => ['Ukuran data draf melebihi batas maksimal 1 MB.'],
            ]);
        }

        $outletId = $this->resolveSafeOutletId($user, $docType, $data['outlet_id'] ?? $payload['outlet_id'] ?? $payload['from_outlet_id'] ?? null);
        $clientMeta = is_array($data['summary_meta'] ?? null) ? $data['summary_meta'] : null;
        $customTitle = isset($data['title']) && is_string($data['title']) ? $data['title'] : null;

        $built = $this->summaryBuilder->build($docType, $payload, $clientMeta, $customTitle);
        $now = now();

        if ($existing !== null) {
            $existing->update([
                'outlet_id' => $outletId,
                'title' => $built['title'],
                'summary_meta' => $built['summary_meta'],
                'payload' => $payload,
                'schema_version' => (int) ($data['schema_version'] ?? $existing->schema_version ?? 1),
                'last_edited_by' => $user->id,
                'last_edited_at' => $now,
                'expires_at' => $now->copy()->addDays(self::RETENTION_DAYS),
            ]);

            return $existing->fresh(['outlet:id,name', 'creator:id,name', 'assignee:id,name', 'assigner:id,name']);
        }

        $clientId = isset($data['id']) && is_string($data['id']) && Str::isUuid($data['id'])
            ? $data['id']
            : (string) Str::uuid();

        $draft = DocumentDraft::create([
            'id' => $clientId,
            'business_id' => $user->business_id,
            'outlet_id' => $outletId,
            'document_type' => $docType->value,
            'title' => $built['title'],
            'summary_meta' => $built['summary_meta'],
            'payload' => $payload,
            'schema_version' => (int) ($data['schema_version'] ?? 1),
            'created_by' => $user->id,
            'assigned_to' => $user->id,
            'last_edited_by' => $user->id,
            'last_edited_at' => $now,
            'expires_at' => $now->copy()->addDays(self::RETENTION_DAYS),
        ]);

        return $draft->fresh(['outlet:id,name', 'creator:id,name', 'assignee:id,name', 'assigner:id,name']);
    }

    /**
     * Authorize viewing a single draft (holder, original creator, or team manager).
     */
    public function authorizeView(User $user, DocumentDraft $draft): void
    {
        if ($draft->business_id !== $user->business_id) {
            abort(404);
        }

        $allowed = $draft->assigned_to === $user->id
            || $draft->created_by === $user->id
            || $this->canManageAllDrafts($user);

        if (! $allowed) {
            throw new AccessDeniedHttpException('Anda tidak memiliki akses ke draf ini.');
        }
    }

    /**
     * Authorize editing/resuming a single draft (active holder only).
     */
    public function authorizeResume(User $user, DocumentDraft $draft): void
    {
        if ($draft->business_id !== $user->business_id) {
            abort(404);
        }

        if ($draft->assigned_to !== $user->id) {
            throw new AccessDeniedHttpException('Draf ini sedang dipegang oleh pengguna lain.');
        }

        if ($draft->outlet_id !== null && ! SelectedOutlet::make($user)->findAccessibleOutlet($draft->outlet_id)) {
            throw new AccessDeniedHttpException('Anda tidak lagi memiliki akses ke outlet draf ini.');
        }
    }

    /**
     * Non-blocking stale reference diagnostics for defensive form hydration.
     *
     * @return array<int, string>
     */
    public function computeStaleWarnings(DocumentDraft $draft): array
    {
        $warnings = [];
        $payload = is_array($draft->payload) ? $draft->payload : [];

        if ($draft->outlet_id !== null) {
            $outletActive = Outlet::query()
                ->where('business_id', $draft->business_id)
                ->where('id', $draft->outlet_id)
                ->where('is_active', true)
                ->exists();

            if (! $outletActive) {
                $warnings[] = 'Outlet sebelumnya sudah tidak aktif atau terhapus. Silakan pilih ulang outlet sebelum menerbitkan.';
            }
        }

        if ($draft->document_type === DraftDocumentTypeEnum::PurchaseReturn) {
            $poId = $payload['purchase_order_id'] ?? ($draft->summary_meta['purchase_order_id'] ?? null);
            if (is_string($poId) && Str::isUuid($poId)) {
                $poExists = PurchaseOrder::query()
                    ->where('business_id', $draft->business_id)
                    ->where('id', $poId)
                    ->exists();
                if (! $poExists) {
                    $warnings[] = 'Dokumen Purchase Order referensi sudah tidak ditemukan. Silakan buat retur baru dari daftar pembelian.';
                }
            }

            $receiptId = $payload['goods_receipt_id'] ?? ($draft->summary_meta['goods_receipt_id'] ?? null);
            if (is_string($receiptId) && Str::isUuid($receiptId)) {
                $receiptExists = GoodsReceipt::query()
                    ->where('business_id', $draft->business_id)
                    ->where('id', $receiptId)
                    ->exists();
                if (! $receiptExists) {
                    $warnings[] = 'Surat Jalan referensi sudah tidak ditemukan. Silakan periksa kembali referensi penerimaan.';
                }
            }
        }

        if ($draft->document_type === DraftDocumentTypeEnum::StockOpname) {
            if ($draft->outlet_id !== null) {
                $activeOpname = StockOpname::query()
                    ->where('business_id', $draft->business_id)
                    ->where('outlet_id', $draft->outlet_id)
                    ->whereIn('status', ['in_progress', 'pending_approval'])
                    ->first(['opname_number']);

                if ($activeOpname) {
                    $warnings[] = "Outlet ini sedang memiliki sesi opname aktif ({$activeOpname->opname_number}). Selesaikan atau batalkan sesi tersebut terlebih dahulu sebelum memposting draf ini.";
                }
            }

            $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
            $itemIds = collect($rawItems)
                ->pluck('inventory_item_id')
                ->filter(fn ($id): bool => is_string($id) && Str::isUuid($id))
                ->unique()
                ->values()
                ->all();

            if ($itemIds !== []) {
                $activeCount = InventoryItem::query()
                    ->where('inventory_items.business_id', $draft->business_id)
                    ->whereIn('inventory_items.id', $itemIds)
                    ->joinProductItem()
                    ->activeTrackedJoined()
                    ->count();

                $inactiveCount = count($itemIds) - $activeCount;
                if ($inactiveCount > 0) {
                    $warnings[] = "{$inactiveCount} barang dalam draf ini sudah tidak aktif atau tidak lagi dilacak stoknya. Periksa kembali sebelum memposting.";
                }
            }
        }

        if ($draft->document_type->hasBinaryFields() && ! empty($draft->summary_meta['has_stripped_files'])) {
            $warnings[] = 'Berkas foto/lampiran tidak ikut disimpan dalam draf. Silakan unggah ulang sebelum menerbitkan.';
        }

        return $warnings;
    }

    /**
     * Find users eligible to receive handover for a given draft.
     *
     * @return Collection<int, array{id: string, name: string, email: string|null}>
     */
    public function assignableUsers(DocumentDraft $draft, User $actor, ?string $search = null): Collection
    {
        $canAssign = $draft->assigned_to === $actor->id || $this->canManageAllDrafts($actor);
        if (! $canAssign) {
            throw new AccessDeniedHttpException('Anda tidak berhak menyerahkan draf ini.');
        }

        $query = User::query()
            ->select(['id', 'name', 'email', 'business_id', 'is_root_user'])
            ->where('business_id', $draft->business_id)
            ->where('id', '!=', $draft->assigned_to)
            ->when($search, function (Builder $q, string $term): void {
                $q->where(function (Builder $sub) use ($term): void {
                    $sub->whereLike('name', "%{$term}%")
                        ->orWhereLike('email', "%{$term}%");
                });
            })
            ->with(['outlets:id'])
            ->orderBy('name')
            ->limit(100);

        $users = $query->get();

        setPermissionsTeamId($draft->business_id);

        return $users
            ->filter(function (User $candidate) use ($draft): bool {
                if (! $this->canCreateDocumentType($candidate, $draft->document_type)) {
                    return false;
                }

                if ($draft->outlet_id !== null && ! $candidate->is_root_user) {
                    return $candidate->outlets->contains('id', $draft->outlet_id);
                }

                return true;
            })
            ->values()
            ->map(fn (User $u) => [
                'id' => (string) $u->id,
                'name' => (string) $u->name,
                'email' => $u->email,
            ]);
    }

    /**
     * Single-Holder Handover to another eligible user in the same business.
     */
    public function assign(DocumentDraft $draft, User $actor, User $recipient, ?string $note = null): DocumentDraft
    {
        if ($draft->business_id !== $actor->business_id) {
            abort(404);
        }

        $canAssign = $draft->assigned_to === $actor->id || $this->canManageAllDrafts($actor);
        if (! $canAssign) {
            throw new AccessDeniedHttpException('Anda tidak berhak menyerahkan draf ini.');
        }

        if ($recipient->business_id !== $draft->business_id || $recipient->trashed()) {
            throw ValidationException::withMessages([
                'assignee_id' => ['Pengguna tujuan tidak ditemukan atau tidak aktif di bisnis ini.'],
            ]);
        }

        if ($recipient->id === $draft->assigned_to) {
            throw ValidationException::withMessages([
                'assignee_id' => ['Draf ini sudah dipegang oleh pengguna tersebut.'],
            ]);
        }

        if (! $this->canCreateDocumentType($recipient, $draft->document_type)) {
            throw ValidationException::withMessages([
                'assignee_id' => ['Pengguna tujuan tidak memiliki izin membuat dokumen '.$draft->document_type->label().'.'],
            ]);
        }

        if ($draft->outlet_id !== null && ! $recipient->is_root_user) {
            $hasOutlet = $recipient->outlets()->where('outlets.id', $draft->outlet_id)->exists();
            if (! $hasOutlet) {
                throw ValidationException::withMessages([
                    'assignee_id' => ['Pengguna tujuan tidak memiliki akses ke outlet draf ini.'],
                ]);
            }
        }

        $cleanNote = $note !== null ? trim($note) : null;
        if ($cleanNote === '') {
            $cleanNote = null;
        }

        $now = now();
        $draft->update([
            'assigned_to' => $recipient->id,
            'assigned_by' => $actor->id,
            'assigned_at' => $now,
            'handover_note' => $cleanNote,
            'expires_at' => $now->copy()->addDays(self::RETENTION_DAYS),
        ]);

        if ($recipient->id !== $actor->id) {
            $this->notificationDispatcher->sendToUser(
                $recipient,
                new DraftAssignedNotification(
                    draftId: $draft->id,
                    documentType: $draft->document_type->value,
                    documentTypeLabel: $draft->document_type->label(),
                    draftTitle: $draft->title,
                    assignerName: $actor->name,
                    handoverNote: $cleanNote,
                    outletId: $draft->outlet_id,
                    businessId: $draft->business_id,
                )
            );
        }

        return $draft->fresh(['outlet:id,name', 'creator:id,name', 'assignee:id,name', 'assigner:id,name']);
    }

    /**
     * Reclaim a handed-over draft back to original creator (or team manager).
     */
    public function reclaim(DocumentDraft $draft, User $actor): DocumentDraft
    {
        if ($draft->business_id !== $actor->business_id) {
            abort(404);
        }

        $canReclaim = $draft->created_by === $actor->id || $this->canManageAllDrafts($actor);
        if (! $canReclaim) {
            throw new AccessDeniedHttpException('Hanya pembuat draf atau pengelola draf tim yang dapat menarik kembali draf ini.');
        }

        $draft->update([
            'assigned_to' => $actor->id,
            'assigned_by' => null,
            'assigned_at' => null,
            'handover_note' => null,
            'expires_at' => now()->addDays(self::RETENTION_DAYS),
        ]);

        return $draft->fresh(['outlet:id,name', 'creator:id,name', 'assignee:id,name', 'assigner:id,name']);
    }

    public function delete(DocumentDraft $draft, User $actor): void
    {
        if ($draft->business_id !== $actor->business_id) {
            abort(404);
        }

        $canDelete = $draft->assigned_to === $actor->id
            || $draft->created_by === $actor->id
            || $this->canManageAllDrafts($actor);

        if (! $canDelete) {
            throw new AccessDeniedHttpException('Anda tidak berhak menghapus draf ini.');
        }

        $draft->forceDelete();
    }

    /**
     * Atomically consume (delete) a draft upon successful official document creation.
     * Safe to invoke inside DB::transaction(). No-op if draftId is missing or already consumed.
     */
    public function consumeOnPublish(?string $draftId, ?User $user, DraftDocumentTypeEnum $expectedType): void
    {
        if (! is_string($draftId) || ! Str::isUuid($draftId) || $user === null) {
            return;
        }

        $draft = DocumentDraft::query()
            ->where('id', $draftId)
            ->where('business_id', $user->business_id)
            ->where('document_type', $expectedType->value)
            ->where('assigned_to', $user->id)
            ->lockForUpdate()
            ->first();

        $draft?->forceDelete();
    }

    /**
     * Idempotent upsert from POS Sync Engine V2 (`document_draft.upsert`).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function upsertFromPos(OutletDevice $device, string $entityId, array $payload): array
    {
        $actorId = $payload['actor_id'] ?? null;
        if (! is_string($actorId) || ! Str::isUuid($actorId)) {
            throw ValidationException::withMessages([
                'actor_id' => ['Actor ID karyawan POS wajib diisi.'],
            ]);
        }

        $businessId = (string) $device->outlet->business_id;
        $actor = User::query()
            ->where('business_id', $businessId)
            ->where('id', $actorId)
            ->first();

        if (! $actor) {
            throw ValidationException::withMessages([
                'actor_id' => ['Karyawan POS tidak ditemukan.'],
            ]);
        }

        $docTypeValue = (string) ($payload['document_type'] ?? '');
        $docType = DraftDocumentTypeEnum::tryFrom($docTypeValue);
        if (! $docType || ! $docType->supportsPos()) {
            throw ValidationException::withMessages([
                'document_type' => ['Tipe dokumen draf POS tidak didukung.'],
            ]);
        }

        $formPayload = is_array($payload['payload'] ?? null) ? $payload['payload'] : [];
        if (! isset($formPayload['outlet_id']) && ! isset($formPayload['from_outlet_id'])) {
            if ($docType === DraftDocumentTypeEnum::StockTransfer) {
                $formPayload['from_outlet_id'] = $device->outlet_id;
            } else {
                $formPayload['outlet_id'] = $device->outlet_id;
            }
        }

        $existing = Str::isUuid($entityId)
            ? DocumentDraft::withTrashed()
                ->where('business_id', $businessId)
                ->where('id', $entityId)
                ->first()
            : null;

        if ($existing && $existing->trashed()) {
            $existing->restore();
        }

        $saved = $this->upsert($actor, [
            'id' => $entityId,
            'document_type' => $docType->value,
            'outlet_id' => $device->outlet_id,
            'title' => $payload['title'] ?? null,
            'summary_meta' => is_array($payload['summary_meta'] ?? null) ? $payload['summary_meta'] : null,
            'payload' => $formPayload,
            'schema_version' => (int) ($payload['schema_version'] ?? 1),
        ], $existing);

        return [
            'draft' => $this->serializeDraft($saved, includePayload: true),
        ];
    }

    /**
     * Idempotent delete from POS Sync Engine V2 (`document_draft.delete`).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function deleteFromPos(OutletDevice $device, string $entityId, array $payload): array
    {
        if (! Str::isUuid($entityId)) {
            return ['deleted' => false];
        }

        $businessId = (string) $device->outlet->business_id;
        $draft = DocumentDraft::withTrashed()
            ->where('business_id', $businessId)
            ->where('id', $entityId)
            ->first();

        if (! $draft) {
            return ['deleted' => false, 'id' => $entityId];
        }

        $actorId = $payload['actor_id'] ?? null;
        if (is_string($actorId) && Str::isUuid($actorId)) {
            $actor = User::query()
                ->where('business_id', $businessId)
                ->where('id', $actorId)
                ->first();

            if ($actor) {
                $this->delete($draft, $actor);

                return ['deleted' => true, 'id' => $entityId];
            }
        }

        $draft->forceDelete();

        return ['deleted' => true, 'id' => $entityId];
    }

    /**
     * POS-scoped list (`mine`, `handed_over`, `team`) restricted to POS document types and device outlet.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listForPos(OutletDevice $device, User $actor, array $filters): Collection
    {
        $tab = (string) ($filters['tab'] ?? 'mine');
        if (! in_array($tab, ['mine', 'handed_over', 'team'], true)) {
            $tab = 'mine';
        }

        if ($tab === 'team' && ! $this->canManageAllDrafts($actor)) {
            throw new AccessDeniedHttpException('Anda tidak memiliki izin untuk melihat draf seluruh tim.');
        }

        $includePayload = filter_var($filters['include_payload'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $columns = [
            'id',
            'business_id',
            'outlet_id',
            'document_type',
            'title',
            'summary_meta',
            'schema_version',
            'created_by',
            'assigned_to',
            'assigned_by',
            'assigned_at',
            'handover_note',
            'last_edited_by',
            'last_edited_at',
            'expires_at',
            'created_at',
            'updated_at',
        ];
        if ($includePayload) {
            $columns[] = 'payload';
        }

        $query = DocumentDraft::query()
            ->select($columns)
            ->forBusiness($device->outlet->business_id)
            ->where('outlet_id', $device->outlet_id)
            ->whereIn('document_type', DraftDocumentTypeEnum::posValues())
            ->with(['outlet:id,name', 'creator:id,name', 'assignee:id,name', 'assigner:id,name', 'lastEditor:id,name']);

        if ($tab === 'mine') {
            $query->where('assigned_to', $actor->id);
        } elseif ($tab === 'handed_over') {
            $query->where('created_by', $actor->id)
                ->whereColumn('assigned_to', '!=', 'created_by');
        }

        if (! empty($filters['document_type'])) {
            $query->where('document_type', (string) $filters['document_type']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.(string) $filters['search'].'%';
            $query->where(function (Builder $sub) use ($term): void {
                $sub->whereLike('title', $term)
                    ->orWhereLike('handover_note', $term);
            });
        }

        return $query
            ->orderByDesc('last_edited_at')
            ->limit(200)
            ->get()
            ->map(fn (DocumentDraft $draft) => $this->serializeDraft($draft, includePayload: $includePayload));
    }

    /**
     * @return array{total_mine: int, by_type: array<string, int>}
     */
    public function countsForPos(OutletDevice $device, User $actor): array
    {
        $rows = DocumentDraft::query()
            ->selectRaw('document_type, COUNT(*) as agg')
            ->forBusiness($device->outlet->business_id)
            ->where('outlet_id', $device->outlet_id)
            ->where('assigned_to', $actor->id)
            ->whereIn('document_type', DraftDocumentTypeEnum::posValues())
            ->groupBy('document_type')
            ->get();

        $byType = [];
        foreach (DraftDocumentTypeEnum::posValues() as $val) {
            $byType[$val] = 0;
        }
        $total = 0;
        foreach ($rows as $row) {
            $key = $row->document_type instanceof DraftDocumentTypeEnum
                ? $row->document_type->value
                : (string) $row->document_type;
            $count = (int) $row->agg;
            $byType[$key] = $count;
            $total += $count;
        }

        return [
            'total_mine' => $total,
            'by_type' => $byType,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeDraft(DocumentDraft $draft, bool $includePayload = false, ?array $staleWarnings = null): array
    {
        $typeEnum = $draft->document_type;
        $data = [
            'id' => $draft->id,
            'business_id' => $draft->business_id,
            'outlet_id' => $draft->outlet_id,
            'outlet_name' => $draft->relationLoaded('outlet') ? $draft->outlet?->name : null,
            'document_type' => $typeEnum->value,
            'document_type_label' => $typeEnum->label(),
            'document_type_color' => $typeEnum->color(),
            'index_route' => $typeEnum->indexRoute(),
            'is_outlet_scoped' => $typeEnum->isOutletScoped(),
            'has_binary_fields' => $typeEnum->hasBinaryFields(),
            'title' => $draft->title,
            'summary_meta' => $draft->summary_meta ?? [],
            'schema_version' => $draft->schema_version,
            'created_by' => $draft->created_by,
            'created_by_name' => $draft->relationLoaded('creator') ? $draft->creator?->name : null,
            'assigned_to' => $draft->assigned_to,
            'assigned_to_name' => $draft->relationLoaded('assignee') ? $draft->assignee?->name : null,
            'assigned_by' => $draft->assigned_by,
            'assigned_by_name' => $draft->relationLoaded('assigner') ? $draft->assigner?->name : null,
            'assigned_at' => $draft->assigned_at?->toISOString(),
            'handover_note' => $draft->handover_note,
            'is_handed_over' => $draft->isHandedOver(),
            'last_edited_by' => $draft->last_edited_by,
            'last_edited_by_name' => $draft->relationLoaded('lastEditor') ? $draft->lastEditor?->name : null,
            'last_edited_at' => $draft->last_edited_at?->toISOString(),
            'expires_at' => $draft->expires_at?->toISOString(),
            'is_expiring_soon' => $draft->isExpiringSoon(),
            'created_at' => $draft->created_at?->toISOString(),
            'updated_at' => $draft->updated_at?->toISOString(),
        ];

        if ($includePayload) {
            $data['payload'] = $draft->payload ?? [];
        }

        if ($staleWarnings !== null) {
            $data['stale_warnings'] = $staleWarnings;
        }

        return $data;
    }

    /**
     * @param  array<int, string>  $accessibleOutletIds
     */
    private function baseListQuery(User $user, string $tab, array $accessibleOutletIds): Builder
    {
        $query = DocumentDraft::query()
            ->select([
                'id',
                'business_id',
                'outlet_id',
                'document_type',
                'title',
                'summary_meta',
                'schema_version',
                'created_by',
                'assigned_to',
                'assigned_by',
                'assigned_at',
                'handover_note',
                'last_edited_by',
                'last_edited_at',
                'expires_at',
                'created_at',
                'updated_at',
            ])
            ->forBusiness($user->business_id);

        if ($tab === 'mine') {
            $query->where('assigned_to', $user->id)
                ->where(function (Builder $q) use ($accessibleOutletIds): void {
                    $q->whereNull('outlet_id');
                    if (! empty($accessibleOutletIds)) {
                        $q->orWhereIn('outlet_id', $accessibleOutletIds);
                    }
                });
        } elseif ($tab === 'handed_over') {
            $query->where('created_by', $user->id)
                ->whereColumn('assigned_to', '!=', 'created_by');
        }

        return $query;
    }

    private function resolveSafeOutletId(User $user, DraftDocumentTypeEnum $docType, mixed $requestedOutletId): ?string
    {
        if (! $docType->isOutletScoped()) {
            return null;
        }

        if (is_string($requestedOutletId) && Str::isUuid($requestedOutletId)) {
            $exists = Outlet::query()
                ->where('business_id', $user->business_id)
                ->where('id', $requestedOutletId)
                ->exists();

            return $exists ? $requestedOutletId : null;
        }

        return SelectedOutlet::make($user)->currentId();
    }
}
