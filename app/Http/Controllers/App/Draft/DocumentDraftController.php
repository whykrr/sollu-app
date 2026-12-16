<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Draft;

use App\Enums\DraftDocumentTypeEnum;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Draft\AssignDocumentDraftRequest;
use App\Http\Requests\App\Draft\GetDocumentDraftRequest;
use App\Http\Requests\App\Draft\StoreDocumentDraftRequest;
use App\Http\Requests\App\Draft\UpdateDocumentDraftRequest;
use App\Models\Draft\DocumentDraft;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Draft\DocumentDraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DocumentDraftController extends Controller
{
    public function __construct(
        private readonly DocumentDraftService $draftService,
    ) {}

    public function index(GetDocumentDraftRequest $request): Response
    {
        $user = $request->user();
        $validated = $request->validated();
        $canManageTeam = $this->draftService->canManageAllDrafts($user);

        $tab = (string) ($validated['tab'] ?? 'mine');
        if ($tab === 'team' && ! $canManageTeam) {
            $tab = 'mine';
        }
        $validated['tab'] = $tab;

        $perPage = (int) ($validated['perpage'] ?? 15);
        $paginator = $this->draftService->paginateForUser($user, $validated, $perPage);
        $paginator->through(fn (DocumentDraft $draft) => $this->draftService->serializeDraft($draft));

        $activeOutletId = SelectedOutlet::make($user)->currentId();
        $counts = $this->draftService->countsForUser($user, $activeOutletId);
        $accessibleOutletIds = $this->draftService->accessibleOutletIds($user);

        $outlets = Outlet::query()
            ->select(['id', 'name'])
            ->where('business_id', $user->business_id)
            ->when(! $user->is_root_user && ! $canManageTeam, fn ($q) => $q->whereIn('id', $accessibleOutletIds))
            ->orderBy('name')
            ->get();

        return Inertia::render('Draft/Index', [
            'drafts' => $paginator,
            'filters' => [
                'tab' => $tab,
                'document_type' => $validated['document_type'] ?? '',
                'outlet_id' => $validated['outlet_id'] ?? '',
                'search' => $validated['search'] ?? '',
                'highlight' => $validated['highlight'] ?? '',
                'sort' => $validated['sort'] ?? 'last_edited_at',
                'direction' => $validated['direction'] ?? 'desc',
                'perpage' => $perPage,
            ],
            'counts' => $counts,
            'outlets' => $outlets,
            'documentTypes' => DraftDocumentTypeEnum::options(),
            'canManageTeam' => $canManageTeam,
        ]);
    }

    public function counts(Request $request): JsonResponse
    {
        $user = $request->user();
        $activeOutletId = SelectedOutlet::make($user)->currentId();

        return response()->json([
            'data' => $this->draftService->countsForUser($user, $activeOutletId),
        ]);
    }

    public function byModule(Request $request, string $documentType): JsonResponse
    {
        $type = DraftDocumentTypeEnum::tryFrom($documentType);
        if (! $type) {
            return response()->json(['message' => 'Tipe dokumen tidak valid.'], 404);
        }

        $user = $request->user();
        $activeOutletId = SelectedOutlet::make($user)->currentId();
        $drafts = $this->draftService->listForModule($user, $type, $activeOutletId)
            ->map(fn (DocumentDraft $draft) => $this->draftService->serializeDraft($draft))
            ->values();

        return response()->json([
            'data' => $drafts,
            'meta' => [
                'document_type' => $type->value,
                'document_type_label' => $type->label(),
                'active_outlet_id' => $activeOutletId,
            ],
        ]);
    }

    public function show(Request $request, DocumentDraft $draft): JsonResponse
    {
        $user = $request->user();
        $this->draftService->authorizeView($user, $draft);

        $draft->loadMissing(['outlet:id,name', 'creator:id,name', 'assignee:id,name', 'assigner:id,name', 'lastEditor:id,name']);
        $warnings = $this->draftService->computeStaleWarnings($draft);

        return response()->json([
            'data' => $this->draftService->serializeDraft($draft, includePayload: true, staleWarnings: $warnings),
        ]);
    }

    public function prepareResume(Request $request, DocumentDraft $draft): JsonResponse
    {
        $user = $request->user();
        $this->draftService->authorizeResume($user, $draft);

        $switchedOutlet = false;
        $currentOutletId = SelectedOutlet::make($user)->currentId();

        if ($draft->document_type->isOutletScoped() && $draft->outlet_id !== null && $currentOutletId !== $draft->outlet_id) {
            SelectedOutlet::make($user)->change($draft->outlet_id);
            $switchedOutlet = true;
        }

        $redirectUrl = route($draft->document_type->indexRoute(), ['draft' => $draft->id]);

        return response()->json([
            'data' => [
                'draft_id' => $draft->id,
                'document_type' => $draft->document_type->value,
                'outlet_id' => $draft->outlet_id,
                'switched_outlet' => $switchedOutlet,
                'redirect_url' => $redirectUrl,
            ],
        ]);
    }

    public function store(StoreDocumentDraftRequest $request): JsonResponse
    {
        $draft = $this->draftService->upsert($request->user(), $request->validated());

        return response()->json([
            'message' => 'Draf berhasil disimpan ke Pusat Draf.',
            'data' => $this->draftService->serializeDraft($draft, includePayload: true),
        ], 201);
    }

    public function update(UpdateDocumentDraftRequest $request, DocumentDraft $draft): JsonResponse
    {
        $updated = $this->draftService->upsert($request->user(), $request->validated(), $draft);

        return response()->json([
            'message' => 'Draf berhasil diperbarui.',
            'data' => $this->draftService->serializeDraft($updated, includePayload: true),
        ]);
    }

    public function assignableUsers(Request $request, DocumentDraft $draft): JsonResponse
    {
        $search = $request->query('search');
        $users = $this->draftService->assignableUsers(
            $draft,
            $request->user(),
            is_string($search) && trim($search) !== '' ? trim($search) : null,
        );

        return response()->json([
            'data' => $users,
        ]);
    }

    public function assign(AssignDocumentDraftRequest $request, DocumentDraft $draft): JsonResponse
    {
        $validated = $request->validated();
        $recipient = User::withTrashed()
            ->where('business_id', $request->user()->business_id)
            ->findOrFail($validated['assignee_id']);

        $updated = $this->draftService->assign(
            $draft,
            $request->user(),
            $recipient,
            $validated['handover_note'] ?? null,
        );

        return response()->json([
            'message' => "Draf berhasil diserahkan kepada {$recipient->name}.",
            'data' => $this->draftService->serializeDraft($updated),
        ]);
    }

    public function reclaim(Request $request, DocumentDraft $draft): JsonResponse
    {
        $updated = $this->draftService->reclaim($draft, $request->user());

        return response()->json([
            'message' => 'Draf berhasil ditarik kembali ke daftar Anda.',
            'data' => $this->draftService->serializeDraft($updated),
        ]);
    }

    public function destroy(Request $request, DocumentDraft $draft): JsonResponse
    {
        $this->draftService->delete($draft, $request->user());

        return response()->json([
            'message' => 'Draf berhasil dihapus dari Pusat Draf.',
        ]);
    }
}
