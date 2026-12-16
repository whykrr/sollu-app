<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V2\POS;

use App\Enums\DraftDocumentTypeEnum;
use App\Http\Controllers\Controller;
use App\Models\Draft\DocumentDraft;
use App\Models\OutletDevice;
use App\Models\User;
use App\Services\App\Draft\DocumentDraftService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DocumentDraftController extends Controller
{
    public function __construct(
        private readonly DocumentDraftService $draftService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'tab' => ['nullable', 'string', Rule::in(['mine', 'handed_over', 'team'])],
            'document_type' => ['nullable', 'string', Rule::in(DraftDocumentTypeEnum::posValues())],
            'search' => ['nullable', 'string', 'max:120'],
            'include_payload' => ['nullable', 'boolean'],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);
        $drafts = $this->draftService->listForPos($device, $actor, $validated)->values();

        return $this->successResponse([
            'drafts' => $drafts,
            'counts' => $this->draftService->countsForPos($device, $actor),
            'can_manage_team' => $this->draftService->canManageAllDrafts($actor),
        ], 'Daftar draf berhasil diambil.');
    }

    public function counts(Request $request): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);

        return $this->successResponse(
            $this->draftService->countsForPos($device, $actor),
            'Jumlah draf berhasil diambil.'
        );
    }

    public function show(Request $request, string $id): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);
        $draft = $this->findDeviceDraft($device, $id);
        $this->draftService->authorizeView($actor, $draft);
        $draft->loadMissing(['outlet:id,name', 'creator:id,name', 'assignee:id,name', 'assigner:id,name', 'lastEditor:id,name']);

        return $this->successResponse([
            'draft' => $this->draftService->serializeDraft(
                $draft,
                includePayload: true,
                staleWarnings: $this->draftService->computeStaleWarnings($draft),
            ),
        ], 'Detail draf berhasil diambil.');
    }

    public function store(Request $request): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'id' => ['nullable', 'uuid'],
            'actor_id' => ['required', 'uuid'],
            'document_type' => ['required', 'string', Rule::in(DraftDocumentTypeEnum::posValues())],
            'title' => ['nullable', 'string', 'max:180'],
            'schema_version' => ['nullable', 'integer', 'min:1', 'max:100'],
            'summary_meta' => ['nullable', 'array'],
            'payload' => [
                'present',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $encoded = json_encode($value);
                    if ($encoded === false || strlen($encoded) > DocumentDraftService::MAX_PAYLOAD_BYTES) {
                        $fail('Ukuran data draf melebihi batas maksimal 1 MB.');
                    }
                },
            ],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);
        $formPayload = is_array($validated['payload']) ? $validated['payload'] : [];
        if ($validated['document_type'] === DraftDocumentTypeEnum::StockTransfer->value) {
            $formPayload['from_outlet_id'] ??= $device->outlet_id;
        } else {
            $formPayload['outlet_id'] ??= $device->outlet_id;
        }

        $draft = $this->draftService->upsert($actor, [
            'id' => $validated['id'] ?? null,
            'document_type' => $validated['document_type'],
            'outlet_id' => $device->outlet_id,
            'title' => $validated['title'] ?? null,
            'schema_version' => $validated['schema_version'] ?? 1,
            'summary_meta' => $validated['summary_meta'] ?? null,
            'payload' => $formPayload,
        ]);

        return $this->successResponse([
            'draft' => $this->draftService->serializeDraft($draft, includePayload: true),
        ], 'Draf berhasil disimpan ke Pusat Draf.', 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:180'],
            'schema_version' => ['nullable', 'integer', 'min:1', 'max:100'],
            'summary_meta' => ['nullable', 'array'],
            'payload' => [
                'present',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $encoded = json_encode($value);
                    if ($encoded === false || strlen($encoded) > DocumentDraftService::MAX_PAYLOAD_BYTES) {
                        $fail('Ukuran data draf melebihi batas maksimal 1 MB.');
                    }
                },
            ],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);
        $draft = $this->findDeviceDraft($device, $id);

        $updated = $this->draftService->upsert($actor, [
            'outlet_id' => $device->outlet_id,
            'title' => $validated['title'] ?? null,
            'schema_version' => $validated['schema_version'] ?? $draft->schema_version,
            'summary_meta' => $validated['summary_meta'] ?? null,
            'payload' => $validated['payload'],
        ], $draft);

        return $this->successResponse([
            'draft' => $this->draftService->serializeDraft($updated, includePayload: true),
        ], 'Draf berhasil diperbarui.');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);
        $draft = $this->findDeviceDraft($device, $id);
        $this->draftService->delete($draft, $actor);

        return $this->successResponse(['deleted' => true, 'id' => $id], 'Draf berhasil dihapus.');
    }

    public function assignableUsers(Request $request, string $id): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);
        $draft = $this->findDeviceDraft($device, $id);
        $users = $this->draftService->assignableUsers($draft, $actor, $validated['search'] ?? null);

        return $this->successResponse(['users' => $users], 'Daftar penerima draf berhasil diambil.');
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'assignee_id' => ['required', 'uuid'],
            'handover_note' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);
        $draft = $this->findDeviceDraft($device, $id);
        $recipient = User::withTrashed()
            ->where('business_id', $device->outlet->business_id)
            ->findOrFail($validated['assignee_id']);

        $updated = $this->draftService->assign(
            $draft,
            $actor,
            $recipient,
            $validated['handover_note'] ?? null,
        );

        return $this->successResponse([
            'draft' => $this->draftService->serializeDraft($updated),
        ], "Draf berhasil diserahkan kepada {$recipient->name}.");
    }

    public function reclaim(Request $request, string $id): JsonResponse
    {
        /** @var OutletDevice $device */
        $device = $request->user();
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
        ]);

        $actor = $this->resolveActor($device, (string) $validated['actor_id']);
        $draft = $this->findDeviceDraft($device, $id);
        $updated = $this->draftService->reclaim($draft, $actor);

        return $this->successResponse([
            'draft' => $this->draftService->serializeDraft($updated),
        ], 'Draf berhasil ditarik kembali.');
    }

    private function resolveActor(OutletDevice $device, string $actorId): User
    {
        return User::query()
            ->where('business_id', $device->outlet->business_id)
            ->findOrFail($actorId);
    }

    private function findDeviceDraft(OutletDevice $device, string $id): DocumentDraft
    {
        return DocumentDraft::query()
            ->where('business_id', $device->outlet->business_id)
            ->where('outlet_id', $device->outlet_id)
            ->whereIn('document_type', DraftDocumentTypeEnum::posValues())
            ->findOrFail($id);
    }
}
