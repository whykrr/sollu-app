<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Inventory;

use App\Enums\DraftDocumentTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\StockOpnameMode;
use App\Enums\StockOpnameStatus;
use App\Exports\Inventory\StockOpnameTemplateExport;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\StockOpname\AddOpnameItemsRequest;
use App\Http\Requests\App\Inventory\StockOpname\ImportOpnameExcelRequest;
use App\Http\Requests\App\Inventory\StockOpname\InitiateOpnameSessionRequest;
use App\Http\Requests\App\Inventory\StockOpname\SaveOpnameItemsRequest;
use App\Http\Requests\App\Inventory\StockOpname\StoreStockOpnameRequest;
use App\Http\Requests\App\Inventory\StockOpname\UpdateStockOpnameRequest;
use App\Http\Resources\Inventory\StockOpnameItemResource;
use App\Http\Resources\Inventory\StockOpnameResource;
use App\Models\Inventory\StockOpname;
use App\Models\Inventory\StockOpnameItem;
use App\Models\Master\ProductCategory;
use App\Models\User;
use App\Services\App\Inventory\InventoryItemSearchService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockOpnameExcelService;
use App\Services\App\Inventory\StockOpnameService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockOpnameController extends Controller
{
    use ConsumesDocumentDraft;

    private const INLINE_SHOW_ITEMS_LIMIT = 200;

    public function index(Request $request, InventorySodService $sodService)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = $request->user();
        $business = $user->business;
        $sort = $request->query('sort', 'created_at');
        $direction = $request->query('direction', 'desc');

        $filterKeys = ['search', 'status', 'opname_mode', 'outlet_id', 'date_from', 'date_to'];
        $filters = $request->only($filterKeys);
        $filters['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filters['outlet_id'] ?? null);

        $canViewHpp = $business?->canUserViewOpnameHpp($user) ?? false;

        $query = StockOpname::query()
            ->currentBusiness()
            ->select([
                'id',
                'business_id',
                'outlet_id',
                'opname_number',
                'status',
                'opname_mode',
                'scope_type',
                'scope_category_id',
                'is_blind_count',
                'auto_froze_outlet',
                'version',
                'notes',
                'total_items_count',
                'counted_items_count',
                'variance_items_count',
                'net_financial_impact',
                'created_by',
                'submitted_by',
                'submitted_at',
                'approved_by',
                'approved_at',
                'rejected_by',
                'rejected_at',
                'rejection_reason',
                'voided_by',
                'voided_at',
                'void_reason',
                'created_at',
                'updated_at',
            ])
            ->with(['outlet:id,name,is_stock_frozen', 'creator:id,name', 'approver:id,name', 'rejector:id,name'])
            ->filters($filters)
            ->sortable($sort, $direction);

        if (! $user->is_root_user) {
            $accessibleOutletIds = $this->accessibleOutletIds($user);
            if ($accessibleOutletIds !== []) {
                $query->whereIn('outlet_id', $accessibleOutletIds);
            }
        }

        $opnames = $query
            ->paginate((int) $request->query('per_page', 20))
            ->withQueryString();

        $opnames->getCollection()->transform(function (StockOpname $opname) use ($user, $sodService, $canViewHpp, $request): array {
            $this->appendActionCapabilities($opname, $user, $sodService);

            return (new StockOpnameResource($opname, $canViewHpp, includeItems: false))->resolve($request);
        });

        // Active sessions banner map (at most 1 per outlet)
        $activeQuery = StockOpname::query()
            ->currentBusiness()
            ->active()
            ->select(['id', 'outlet_id', 'opname_number', 'status', 'opname_mode', 'total_items_count', 'counted_items_count', 'is_blind_count', 'auto_froze_outlet'])
            ->with('outlet:id,name');

        if (! empty($filters['outlet_id'])) {
            $activeQuery->where('outlet_id', $filters['outlet_id']);
        } elseif (! $user->is_root_user) {
            $accessibleOutletIds = $this->accessibleOutletIds($user);
            if ($accessibleOutletIds !== []) {
                $activeQuery->whereIn('outlet_id', $accessibleOutletIds);
            }
        }

        $activeSessions = $activeQuery->get()->map(fn (StockOpname $s): array => [
            'id' => (string) $s->id,
            'outlet_id' => (string) $s->outlet_id,
            'outlet_name' => (string) ($s->outlet?->name ?? '-'),
            'opname_number' => (string) $s->opname_number,
            'status' => $s->status->value,
            'opname_mode' => ($s->opname_mode ?? StockOpnameMode::MANAGED)->value,
            'total_items_count' => (int) $s->total_items_count,
            'counted_items_count' => (int) $s->counted_items_count,
            'is_blind_count' => (bool) $s->is_blind_count,
            'auto_froze_outlet' => (bool) $s->auto_froze_outlet,
        ])->values()->all();

        $opnameSettings = $business?->getInventoryOpnameSettings() ?? [
            'mode' => StockOpnameMode::QUICK->value,
            'default_blind_count' => false,
            'default_auto_freeze' => false,
            'show_hpp' => true,
        ];

        $requiresSupervision = $sodService->isSupervisionEnabledFor($business, 'stock_opname')
            && ! $sodService->canBypass($business, $user);

        return inertia('Inventory/StockOpname/Index', [
            'opnames' => $opnames,
            'filters' => [
                ...$filters,
                'sort' => $sort,
                'direction' => $direction,
            ],
            'opnameSettings' => $opnameSettings,
            'requiresSupervision' => $requiresSupervision,
            'canViewHpp' => $canViewHpp,
            'activeSessions' => $activeSessions,
            'showForm' => $request->query('action') === 'create',
        ]);
    }

    /**
     * Fast lean search endpoint backed by InventoryItemSearchService (zero Eloquent N+1).
     */
    public function searchItems(Request $request, InventoryItemSearchService $searchService): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = Auth::user();
        $requestedOutletId = (string) $request->query('outlet_id', '');
        $outletId = $requestedOutletId !== ''
            ? $requestedOutletId
            : (string) SelectedOutlet::resolveEffectiveOutletId($user, null);

        if ($outletId === '') {
            return response()->json(['data' => []]);
        }

        $this->assertOutletAccess($user, $outletId);

        $hideStock = filter_var($request->query('hide_stock', false), FILTER_VALIDATE_BOOLEAN);
        $canViewHpp = $user->business?->canUserViewOpnameHpp($user) ?? false;
        $categoryId = $request->query('category_id');
        $onlyRawMaterials = filter_var($request->query('only_raw_materials', false), FILTER_VALIDATE_BOOLEAN);

        $items = $searchService->searchForOutlet(
            businessId: (string) $user->business_id,
            outletId: $outletId,
            search: (string) ($request->query('search') ?: $request->query('query') ?: $request->query('q', '')),
            limit: (int) $request->query('limit', 25),
            includeCost: $canViewHpp && ! $hideStock,
            onlyActiveInOutlet: true,
            categoryId: is_string($categoryId) && $categoryId !== '' ? $categoryId : null,
            onlyRawMaterials: $onlyRawMaterials,
            hideStock: $hideStock,
        );

        return response()->json(['data' => $items]);
    }

    /**
     * Lightweight active product categories for Managed Opname Scope selector.
     */
    public function categories(): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $categories = ProductCategory::query()
            ->where('business_id', Auth::user()->business_id)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json(['data' => $categories]);
    }

    /**
     * Fetch a single stock opname detail via Axios (lean Resource + server-enforced Blind & HPP masking).
     */
    public function show(Request $request, string $id, InventorySodService $sodService): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = Auth::user();
        $opname = StockOpname::query()
            ->currentBusiness()
            ->with([
                'outlet:id,name,is_stock_frozen',
                'scopeCategory:id,name',
                'creator:id,name',
                'submitter:id,name',
                'approver:id,name',
                'rejector:id,name',
                'voidedBy:id,name',
            ])
            ->findOrFail($id);

        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $includeItems = $request->query('include_items', '1') !== '0';
        if ($includeItems && $opname->total_items_count <= self::INLINE_SHOW_ITEMS_LIMIT) {
            $opname->load([
                'items' => fn ($q) => $q->with([
                    'inventoryItem:id,name,product_item_id,uom_id',
                    'inventoryItem.productItem:id,sku,barcode',
                    'inventoryItem.uom:id,name,code',
                    'counter:id,name',
                ])->limit(self::INLINE_SHOW_ITEMS_LIMIT),
            ]);
        } else {
            $includeItems = false;
        }

        $this->appendActionCapabilities($opname, $user, $sodService);
        $canViewHpp = $user->business?->canUserViewOpnameHpp($user) ?? false;

        return response()->json(
            (new StockOpnameResource($opname, $canViewHpp, $includeItems))->resolve($request)
        );
    }

    /**
     * Server-paginated worksheet / detail item listing with search & status filters.
     */
    public function items(Request $request, string $id): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $maskBlind = $opname->isBlindMasked();
        $canViewHpp = $user->business?->canUserViewOpnameHpp($user) ?? false;
        $search = trim((string) $request->query('search', ''));
        $filter = (string) $request->query('filter', 'all');
        $perPage = max(10, min(100, (int) $request->query('per_page', 50)));

        $query = StockOpnameItem::query()
            ->select('stock_opname_items.*')
            ->join('inventory_items', 'stock_opname_items.inventory_item_id', '=', 'inventory_items.id')
            ->leftJoin('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->where('stock_opname_items.stock_opname_id', $opname->id)
            ->with([
                'inventoryItem:id,name,product_item_id,uom_id',
                'inventoryItem.productItem:id,sku,barcode',
                'inventoryItem.uom:id,name,code',
                'counter:id,name',
            ]);

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($sub) use ($like): void {
                $sub->whereLike('inventory_items.name', $like)
                    ->orWhereLike('product_items.sku', $like)
                    ->orWhereLike('product_items.barcode', $like);
            });
        }

        if ($filter === 'uncounted') {
            $query->whereNull('stock_opname_items.actual_qty');
        } elseif ($filter === 'counted') {
            $query->whereNotNull('stock_opname_items.actual_qty');
        } elseif ($filter === 'variance' && ! $maskBlind) {
            $query->whereNotNull('stock_opname_items.difference_qty')
                ->whereRaw('ABS(stock_opname_items.difference_qty) > 0.0001');
        } elseif ($filter === 'drifted' && ! $maskBlind) {
            $query->where(function ($q): void {
                $q->whereRaw('ABS(COALESCE(stock_opname_items.concurrent_movement_delta, 0)) > 0.0001')
                    ->orWhereRaw('ABS(COALESCE(stock_opname_items.late_pre_count_delta, 0)) > 0.0001');
            });
        }

        $paginated = $query->orderBy('inventory_items.name')->paginate($perPage);

        return response()->json([
            'data' => $paginated->getCollection()
                ->map(fn (StockOpnameItem $item) => (new StockOpnameItemResource($item, $maskBlind, $canViewHpp))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'from' => $paginated->firstItem(),
                'to' => $paginated->lastItem(),
            ],
            'opname' => [
                'version' => (int) ($opname->version ?? 1),
                'total_items_count' => (int) ($opname->total_items_count ?? 0),
                'counted_items_count' => (int) ($opname->counted_items_count ?? 0),
                'variance_items_count' => $maskBlind ? null : (int) ($opname->variance_items_count ?? 0),
                'is_blind_masked' => $maskBlind,
            ],
        ]);
    }

    /**
     * Quick Opname (1-Step Micro) OR legacy InProgress creation.
     */
    public function store(StoreStockOpnameRequest $request, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_CREATE->value);

        $user = Auth::user();
        $validated = $request->validated();
        $this->assertOutletAccess($user, (string) $validated['outlet_id']);

        $mode = $validated['opname_mode'] ?? null;

        if ($mode === StockOpnameMode::QUICK->value) {
            $opname = $service->createQuickOpname($validated, $user);
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::StockOpname);

            $message = $opname->status === StockOpnameStatus::Approved
                ? "Stock opname {$opname->opname_number} berhasil diposting dan saldo persediaan telah disesuaikan."
                : "Stock opname {$opname->opname_number} berhasil diajukan untuk persetujuan supervisor.";

            return redirect()->back()->with('success', $message);
        }

        $service->createOpname($validated, $user);

        return redirect()->back()->with('success', 'Sesi stock opname berhasil dimulai. Silakan catat hasil penghitungan fisik.');
    }

    /**
     * Initiate a Managed Stock Opname session (returns JSON so UI immediately opens Worksheet).
     */
    public function initiateSession(InitiateOpnameSessionRequest $request, StockOpnameService $service, InventorySodService $sodService): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_CREATE->value);

        $user = Auth::user();
        $validated = $request->validated();
        $this->assertOutletAccess($user, (string) $validated['outlet_id']);

        $opname = $service->initiateSession($validated, $user);
        $opname->load(['outlet:id,name,is_stock_frozen', 'scopeCategory:id,name', 'creator:id,name']);
        $this->appendActionCapabilities($opname, $user, $sodService);
        $canViewHpp = $user->business?->canUserViewOpnameHpp($user) ?? false;

        return response()->json([
            'message' => "Sesi stock opname {$opname->opname_number} berhasil dibuat.",
            'data' => (new StockOpnameResource($opname, $canViewHpp, includeItems: false))->resolve($request),
        ], 201);
    }

    /**
     * Delta-save item physical counts for a Managed session.
     */
    public function saveItems(SaveOpnameItemsRequest $request, string $id, StockOpnameService $service): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_UPDATE->value);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $validated = $request->validated();
        $updated = $service->saveItemCounts(
            opname: $opname,
            rows: $validated['items'] ?? [],
            actor: $user,
            expectedVersion: isset($validated['expected_version']) ? (int) $validated['expected_version'] : null,
            notes: $validated['notes'] ?? null,
        );

        return response()->json([
            'message' => 'Progres penghitungan fisik berhasil disimpan.',
            'data' => [
                'id' => (string) $updated->id,
                'version' => (int) $updated->version,
                'total_items_count' => (int) $updated->total_items_count,
                'counted_items_count' => (int) $updated->counted_items_count,
                'variance_items_count' => $updated->isBlindMasked() ? null : (int) $updated->variance_items_count,
            ],
        ]);
    }

    /**
     * Add items to an InProgress session.
     */
    public function addItems(AddOpnameItemsRequest $request, string $id, StockOpnameService $service): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_UPDATE->value);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $validated = $request->validated();
        $result = $service->addSessionItems(
            opname: $opname,
            itemIds: $validated['inventory_item_ids'],
            actor: $user,
            expectedVersion: isset($validated['expected_version']) ? (int) $validated['expected_version'] : null,
        );

        return response()->json([
            'message' => $result['added_count'] > 0
                ? "{$result['added_count']} barang berhasil ditambahkan ke sesi opname."
                : 'Semua barang yang dipilih sudah ada dalam sesi opname.',
            'data' => [
                'added_count' => $result['added_count'],
                'version' => (int) $result['opname']->version,
                'total_items_count' => (int) $result['opname']->total_items_count,
                'counted_items_count' => (int) $result['opname']->counted_items_count,
            ],
        ]);
    }

    /**
     * Remove an item from an InProgress session.
     */
    public function removeItem(Request $request, string $id, string $inventoryItemId, StockOpnameService $service): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_UPDATE->value);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $expectedVersion = $request->has('expected_version') ? (int) $request->input('expected_version') : null;
        $updated = $service->removeSessionItem($opname, $inventoryItemId, $user, $expectedVersion);

        return response()->json([
            'message' => 'Barang berhasil dihapus dari sesi opname.',
            'data' => [
                'version' => (int) $updated->version,
                'total_items_count' => (int) $updated->total_items_count,
                'counted_items_count' => (int) $updated->counted_items_count,
            ],
        ]);
    }

    /**
     * Read-only Live Reconciliation Preview before finalizing or approving.
     */
    public function reconciliationPreview(string $id, StockOpnameService $service): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        return response()->json([
            'data' => $service->previewReconciliation($opname, $user),
        ]);
    }

    /**
     * Finalize a Managed Opname session (moves to PendingApproval if SoD, or posts to Approved).
     */
    public function finalize(Request $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_UPDATE->value);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $validated = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $service->finalizeSession(
            opname: $opname,
            actor: $user,
            expectedVersion: isset($validated['expected_version']) ? (int) $validated['expected_version'] : null,
            notes: $validated['notes'] ?? null,
        );

        $message = $updated->status === StockOpnameStatus::Approved
            ? "Stock opname {$updated->opname_number} berhasil diselesaikan dan saldo persediaan telah disesuaikan."
            : "Stock opname {$updated->opname_number} berhasil diajukan untuk persetujuan supervisor.";

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'data' => [
                    'id' => (string) $updated->id,
                    'status' => $updated->status->value,
                    'version' => (int) $updated->version,
                ],
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Download Excel counting template (strictly excludes system_qty when Blind Count is active).
     */
    public function exportTemplate(string $id)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $filename = 'Template_Opname_'.$opname->opname_number.'.xlsx';

        return Excel::download(
            new StockOpnameTemplateExport($opname, $opname->isBlindMasked()),
            $filename
        );
    }

    /**
     * Import physical counts from Excel/CSV into an InProgress session.
     */
    public function importExcel(ImportOpnameExcelRequest $request, string $id, StockOpnameExcelService $excelService): JsonResponse
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_UPDATE->value);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $expectedVersion = $request->has('expected_version') && $request->input('expected_version') !== null
            ? (int) $request->input('expected_version')
            : null;

        $result = $excelService->import($opname, $request->file('file'), $user, $expectedVersion);

        return response()->json([
            'message' => "Impor selesai: {$result['updated_count']} barang diperbarui, {$result['skipped_count']} dilewati"
                .(count($result['failed_rows']) > 0 ? ', '.count($result['failed_rows']).' gagal.' : '.'),
            'data' => [
                'updated_count' => $result['updated_count'],
                'skipped_count' => $result['skipped_count'],
                'failed_rows' => $result['failed_rows'],
                'version' => (int) $result['opname']->version,
                'total_items_count' => (int) $result['opname']->total_items_count,
                'counted_items_count' => (int) $result['opname']->counted_items_count,
            ],
        ]);
    }

    /**
     * Legacy-compatible update endpoint.
     */
    public function update(UpdateStockOpnameRequest $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_UPDATE->value);
        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $validated = $request->validated();
        $isFinal = (bool) ($validated['is_final'] ?? false);

        $updated = $service->updateOpname($opname, $validated, $user, $isFinal);

        $message = match ($updated->status) {
            StockOpnameStatus::Approved => 'Stock opname berhasil diselesaikan dan saldo persediaan telah disesuaikan.',
            StockOpnameStatus::PendingApproval => 'Hasil penghitungan fisik berhasil disimpan dan diajukan untuk persetujuan.',
            default => 'Progres penghitungan fisik stock opname berhasil disimpan.',
        };

        return redirect()->back()->with('success', $message);
    }

    public function reopen(string $id, StockOpnameService $service, InventorySodService $sodService)
    {
        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $sodService->assertCanEditRejectedDocument(
            $user,
            $opname->created_by,
            PermissionEnum::INVENTORY_OPNAME_CREATE,
            PermissionEnum::INVENTORY_OPNAME_UPDATE,
            $user->business,
        );

        try {
            $service->reopenRejectedOpname($opname, $user);

            return redirect()->back()->with('success', 'Dokumen stock opname dibuka kembali untuk revisi dan penghitungan ulang.');
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function destroy(string $id, StockOpnameService $service, InventorySodService $sodService)
    {
        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $isRejected = $opname->status === StockOpnameStatus::Rejected;
        if ($isRejected) {
            $sodService->assertCanDeleteRejectedDocument(
                $user,
                $opname->created_by,
                PermissionEnum::INVENTORY_OPNAME_CREATE,
                PermissionEnum::INVENTORY_OPNAME_DELETE,
                $user->business,
            );
        } else {
            $this->authorize(PermissionEnum::INVENTORY_OPNAME_DELETE->value);
        }

        try {
            $service->deleteOpname($opname, $user);

            $message = $isRejected
                ? 'Dokumen stock opname yang ditolak berhasil dihapus.'
                : 'Sesi stock opname berhasil dibatalkan.';

            return redirect()->back()->with('success', $message);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function approve(UpdateStockOpnameRequest $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VALIDATE->value);
        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        try {
            $service->completeOpname($opname, $request->validated(), $user);

            return redirect()->back()->with('success', 'Stock opname berhasil disetujui dan saldo persediaan telah disesuaikan.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function reject(Request $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VALIDATE->value);
        $request->validate(['notes' => 'required|string|max:1000']);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        try {
            $service->rejectOpname($opname, $request->only('notes'), $user);

            return redirect()->back()->with('success', 'Dokumen stock opname telah ditolak.');
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function void(Request $request, string $id, StockOpnameService $service)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_DELETE->value);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = Auth::user();
        $opname = StockOpname::query()->currentBusiness()->findOrFail($id);
        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        try {
            $service->voidOpname($opname, $user, $validated['reason'] ?? null);

            return redirect()->back()->with('success', 'Dokumen stock opname berhasil dibatalkan (void) dan saldo dikembalikan.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with('failed', $e->getMessage());
        }
    }

    public function exportPdf(string $id)
    {
        $this->authorize(PermissionEnum::INVENTORY_OPNAME_VIEW->value);

        $user = Auth::user();
        $opname = StockOpname::query()
            ->with([
                'outlet:id,name',
                'scopeCategory:id,name',
                'creator:id,name',
                'approver:id,name',
                'rejector:id,name',
                'voidedBy:id,name',
                'items.inventoryItem:id,name,product_item_id,uom_id',
                'items.inventoryItem.productItem:id,sku',
                'items.inventoryItem.uom:id,name,code',
            ])
            ->currentBusiness()
            ->findOrFail($id);

        $this->assertOutletAccess($user, (string) $opname->outlet_id);

        $business = $user->business;
        $isBlindMasked = $opname->isBlindMasked();
        $canViewHpp = ($business?->canUserViewOpnameHpp($user) ?? false) && ! $isBlindMasked;

        $pdf = Pdf::loadView('pdf.inventory.stock-opname', [
            'data' => $opname,
            'business' => $business,
            'outlet' => $opname->outlet,
            'isBlindMasked' => $isBlindMasked,
            'canViewHpp' => $canViewHpp,
        ])->setPaper('a4', 'landscape');

        return $pdf->download('Stock_Opname_'.$opname->opname_number.'.pdf');
    }

    // ── Helpers ──────────────────────────────────────────────────────

    /**
     * @return array<int, string>
     */
    private function accessibleOutletIds(User $user): array
    {
        return collect(SelectedOutlet::make($user)->getAccessibleOutletsList())
            ->pluck('id')
            ->filter()
            ->map(static fn ($id): string => (string) $id)
            ->values()
            ->all();
    }

    private function assertOutletAccess(User $user, string $outletId): void
    {
        if ($user->is_root_user) {
            return;
        }

        if (! SelectedOutlet::make($user)->findAccessibleOutlet($outletId)) {
            abort(403, 'Anda tidak memiliki akses ke outlet ini.');
        }
    }

    private function appendActionCapabilities(StockOpname $opname, User $user, InventorySodService $sodService): void
    {
        $canEdit = match ($opname->status) {
            StockOpnameStatus::InProgress => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPNAME_UPDATE->value)),
            StockOpnameStatus::Rejected => $sodService->canEditRejectedDocument(
                $user,
                $opname->created_by,
                PermissionEnum::INVENTORY_OPNAME_CREATE,
                PermissionEnum::INVENTORY_OPNAME_UPDATE,
                $user->business,
            ),
            default => false,
        };

        $canDelete = match ($opname->status) {
            StockOpnameStatus::InProgress => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPNAME_DELETE->value)),
            StockOpnameStatus::Rejected => $sodService->canDeleteRejectedDocument(
                $user,
                $opname->created_by,
                PermissionEnum::INVENTORY_OPNAME_CREATE,
                PermissionEnum::INVENTORY_OPNAME_DELETE,
                $user->business,
            ),
            default => false,
        };

        $canApprove = $opname->status === StockOpnameStatus::PendingApproval
            && $sodService->canApproveDocument(
                $user->business,
                'stock_opname',
                $opname->created_by,
                $user,
                PermissionEnum::INVENTORY_OPNAME_VALIDATE,
            );

        $canVoid = $opname->status === StockOpnameStatus::Approved
            && (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPNAME_DELETE->value));

        $opname->setAttribute('can_edit', $canEdit);
        $opname->setAttribute('can_delete', $canDelete);
        $opname->setAttribute('can_approve', $canApprove);
        $opname->setAttribute('can_reject', $canApprove);
        $opname->setAttribute('can_void', $canVoid);
    }
}
