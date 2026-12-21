<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\DTOs\Inventory\LedgerState;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\OpeningBalanceMode;
use App\Enums\OpeningBalanceStatus;
use App\Enums\PermissionEnum;
use App\Exports\Inventory\OpeningBalanceTemplateExport;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\OpeningBalance\ImportStockOpeningBalanceRequest;
use App\Http\Requests\App\Inventory\OpeningBalance\RejectStockOpeningBalanceRequest;
use App\Http\Requests\App\Inventory\OpeningBalance\StoreStockOpeningBalanceRequest;
use App\Http\Requests\App\Inventory\OpeningBalance\ToggleOpeningBalanceLockRequest;
use App\Http\Requests\App\Inventory\OpeningBalance\UpdateStockOpeningBalanceRequest;
use App\Http\Requests\App\Inventory\OpeningBalance\VoidStockOpeningBalanceRequest;
use App\Jobs\Inventory\ImportStockOpeningBalanceJob;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Outlet;
use App\Services\App\Inventory\InventoryItemSearchService;
use App\Services\App\Inventory\InventoryLedgerReplayService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockCogsRecalculationService;
use App\Services\App\Inventory\StockFreezeService;
use App\Services\App\Inventory\StockOpeningBalanceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockOpeningBalanceController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        protected StockOpeningBalanceService $service,
        protected InventorySodService $sodService,
        protected InventoryItemSearchService $itemSearchService,
        protected StockCogsRecalculationService $cogsRecalcService,
        protected InventoryLedgerReplayService $ledgerReplayService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value);

        $user = Auth::user();
        $business = $user->business;
        $businessId = $user->business_id;

        $sort = (string) $request->input('sort', 'created_at');
        $direction = (string) $request->input('direction', 'desc');

        $filterData = $request->only(['search', 'status', 'mode', 'source', 'outlet_id', 'date_from', 'date_to']);
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filterData['outlet_id'] ?? null);

        $outletsQuery = $user->is_root_user
            ? Outlet::query()->where('business_id', $businessId)->active()
            : $user->outlets()->where('outlets.business_id', $businessId)->where('outlets.is_active', true);

        $outlets = $outletsQuery
            ->orderBy('outlets.name')
            ->get([
                'outlets.id',
                'outlets.name',
                'outlets.is_stock_frozen',
                'outlets.opening_balance_locked_at',
                'outlets.opening_balance_lock_reason',
            ]);

        $accessibleOutletIds = $outlets->pluck('id')->all();

        $documents = StockOpeningBalance::query()
            ->where('business_id', $businessId)
            ->where('status', '!=', OpeningBalanceStatus::Draft->value)
            ->when(
                ! $filterData['outlet_id'] && ! $user->is_root_user,
                fn ($q) => $q->whereIn('outlet_id', $accessibleOutletIds)
            )
            ->select([
                'id',
                'business_id',
                'outlet_id',
                'document_number',
                'mode',
                'source',
                'effective_date',
                'status',
                'requires_approval',
                'recalculate_retroactive_cogs',
                'notes',
                'created_by',
                'approved_by',
                'approved_at',
                'rejected_by',
                'rejected_at',
                'rejection_reason',
                'voided_at',
                'created_at',
            ])
            ->with([
                'outlet:id,name,opening_balance_locked_at',
                'creator:id,name',
                'approver:id,name',
                'rejectedBy:id,name',
            ])
            ->withCount('items')
            ->withSum('items', 'value_delta')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate(max(1, min(100, (int) $request->input('per_page', 20))))
            ->withQueryString();

        $documents->getCollection()->each(function (StockOpeningBalance $doc) use ($user, $business): void {
            $this->appendActionCapabilities($doc, $user, $business);
        });

        $params = [
            ...$filterData,
            'sort' => $sort,
            'direction' => $direction,
        ];

        $requiresSupervision = ! $this->sodService->canBypass($business, $user)
            && $this->sodService->isSupervisionEnabledFor($business, 'stock_opening_balance');

        $canRetroactiveCogs = (bool) $user->is_root_user || $this->sodService->isOwnerCandidate($business, $user);
        $canViewCost = $user->is_root_user || $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);

        return Inertia::render('Inventory/OpeningBalance/Index', [
            'documents' => $documents,
            'outlets' => $outlets,
            'filters' => $params,
            'requiresSupervision' => $requiresSupervision,
            'canRetroactiveCogs' => $canRetroactiveCogs,
            'canViewCost' => $canViewCost,
        ]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value);

        $user = Auth::user();
        $document = StockOpeningBalance::query()
            ->where('business_id', $user->business_id)
            ->select([
                'id',
                'business_id',
                'outlet_id',
                'document_number',
                'mode',
                'source',
                'effective_date',
                'status',
                'requires_approval',
                'recalculate_retroactive_cogs',
                'retroactive_from_date',
                'retroactive_to_date',
                'retroactive_summary',
                'notes',
                'created_by',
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
            ->with([
                'outlet:id,name,opening_balance_locked_at',
                'creator:id,name',
                'approver:id,name',
                'rejectedBy:id,name',
                'voidedBy:id,name',
                'items.inventoryItem:id,name,uom_id,product_item_id,minimum_stock,is_active',
                'items.inventoryItem.uom:id,name,code',
                'items.inventoryItem.productItem:id,product_id,uom_id,item_type,track_inventory,sku,barcode',
                'items.inventoryItem.productItem.uom:id,name,code',
            ])
            ->findOrFail($id);

        $this->appendActionCapabilities($document, $user, $user->business);

        return response()->json($document);
    }

    public function searchItems(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value);

        $user = Auth::user();
        $selectedOutlet = SelectedOutlet::make($user);
        $outletId = (string) ($request->input('outlet_id') ?: $selectedOutlet->currentId() ?: '');
        if ($outletId === '') {
            return response()->json([]);
        }

        // Tenant check on requested outlet (Redis cache-first, minimal exists() fallback)
        abort_unless($selectedOutlet->outletExistsInBusiness($outletId), 404);

        $canViewCost = $user->is_root_user || $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $effectiveDateInput = $request->input('effective_date');

        $requestedItemIds = $request->input('item_ids');
        if (is_array($requestedItemIds) && $requestedItemIds !== []) {
            $boundedIds = collect($requestedItemIds)
                ->filter(fn ($id): bool => is_string($id) && $id !== '')
                ->unique()
                ->take(100)
                ->values()
                ->all();

            $effectiveAt = $this->service->resolveEffectiveAt($effectiveDateInput);
            $states = $this->ledgerReplayService->getStatesAt(
                (string) $user->business_id,
                $outletId,
                $boundedIds,
                $effectiveAt,
                inclusive: true,
            );

            $snapshots = collect($boundedIds)->map(fn (string $id): array => [
                'id' => $id,
                ...$this->formatEffectiveSnapshot($states[$id] ?? null, $canViewCost),
            ])->values();

            return response()->json($snapshots);
        }

        $items = $this->itemSearchService->searchForOutlet(
            businessId: (string) $user->business_id,
            outletId: $outletId,
            search: (string) $request->input('search', ''),
            limit: (int) $request->input('limit', 25),
            includeCost: $canViewCost,
            onlyActiveInOutlet: true,
        );

        if ($items->isEmpty()) {
            return response()->json($items);
        }

        $resolvedEffectiveAt = $effectiveDateInput ? $this->service->resolveEffectiveAt($effectiveDateInput) : null;
        $isBackdated = $resolvedEffectiveAt !== null && $resolvedEffectiveAt->lt(now()->subMinute());
        $states = $isBackdated
            ? $this->ledgerReplayService->getStatesAt(
                (string) $user->business_id,
                $outletId,
                $items->pluck('id')->all(),
                $resolvedEffectiveAt,
                inclusive: true,
            )
            : null;

        $enriched = $items->map(function (array $item) use ($states, $canViewCost): array {
            if ($states === null) {
                $item['effective_stock'] = $item['current_stock'];
                if ($canViewCost) {
                    $item['effective_average_cost'] = $item['average_cost'] ?? 0.0;
                }

                return $item;
            }

            return array_merge($item, $this->formatEffectiveSnapshot($states[$item['id']] ?? null, $canViewCost));
        });

        return response()->json($enriched);
    }

    /**
     * @return array<string, float>
     */
    protected function formatEffectiveSnapshot(?LedgerState $state, bool $canViewCost): array
    {
        $snapshot = [
            'effective_stock' => $state?->stock ?? 0.0,
        ];

        if ($canViewCost) {
            $snapshot['effective_average_cost'] = $state?->effectiveUnitCost() ?? 0.0;
        }

        return $snapshot;
    }

    public function previewAffectedSales(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value);

        $user = Auth::user();
        $validated = $request->validate([
            'outlet_id' => ['required', 'uuid'],
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['uuid'],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
        ]);

        abort_unless(SelectedOutlet::make($user)->outletExistsInBusiness($validated['outlet_id']), 404);

        $result = $this->cogsRecalcService->countAffectedSales(
            businessId: (string) $user->business_id,
            outletId: $validated['outlet_id'],
            inventoryItemIds: $validated['item_ids'],
            fromDate: Carbon::parse($validated['from_date']),
            toDate: Carbon::parse($validated['to_date']),
        );

        return response()->json($result);
    }

    public function store(StoreStockOpeningBalanceRequest $request): RedirectResponse
    {
        try {
            $data = array_merge($request->validated(), ['is_draft' => false]);
            $doc = $this->service->create($data, Auth::user());
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::OpeningBalance);
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        $message = match ($doc->status) {
            OpeningBalanceStatus::Approved => 'Dokumen saldo awal & koreksi migrasi berhasil diterapkan (Non-P&L).',
            OpeningBalanceStatus::PendingApproval => 'Dokumen saldo awal & koreksi migrasi berhasil diajukan untuk persetujuan.',
            default => 'Draf dokumen saldo awal & koreksi migrasi berhasil disimpan.',
        };

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function update(UpdateStockOpeningBalanceRequest $request, StockOpeningBalance $openingBalance): RedirectResponse
    {
        abort_if($openingBalance->business_id !== Auth::user()->business_id, 404);

        try {
            $doc = $this->service->update($openingBalance, $request->validated(), Auth::user());
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        $message = match ($doc->status) {
            OpeningBalanceStatus::Approved => 'Dokumen saldo awal berhasil diperbarui dan diterapkan (Non-P&L).',
            OpeningBalanceStatus::PendingApproval => 'Dokumen saldo awal berhasil diajukan untuk persetujuan.',
            default => 'Draf dokumen saldo awal berhasil diperbarui.',
        };

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function destroy(StockOpeningBalance $openingBalance): RedirectResponse
    {
        $user = Auth::user();
        abort_if($openingBalance->business_id !== $user->business_id, 404);

        $isRejected = $openingBalance->status === OpeningBalanceStatus::Rejected;
        if ($isRejected) {
            $this->sodService->assertCanDeleteRejectedDocument(
                $user,
                $openingBalance->created_by,
                PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE,
                PermissionEnum::INVENTORY_OPENING_BALANCE_DELETE,
                $user->business,
            );
        } else {
            Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_DELETE->value);
        }

        try {
            $this->service->delete($openingBalance, $user);

            $message = $isRejected
                ? 'Dokumen saldo awal yang ditolak berhasil dihapus.'
                : 'Draf dokumen saldo awal berhasil dihapus.';

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    private function appendActionCapabilities(StockOpeningBalance $doc, $user, $business): void
    {
        $canEdit = match ($doc->status) {
            OpeningBalanceStatus::Draft => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE->value)),
            OpeningBalanceStatus::Rejected => $this->sodService->canEditRejectedDocument(
                $user,
                $doc->created_by,
                PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE,
                PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE,
                $business,
            ),
            default => false,
        };

        $canDelete = match ($doc->status) {
            OpeningBalanceStatus::Draft => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_DELETE->value)),
            OpeningBalanceStatus::Rejected => $this->sodService->canDeleteRejectedDocument(
                $user,
                $doc->created_by,
                PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE,
                PermissionEnum::INVENTORY_OPENING_BALANCE_DELETE,
                $business,
            ),
            default => false,
        };

        $canApprove = $doc->status === OpeningBalanceStatus::PendingApproval
            && $this->sodService->canApproveDocument(
                $business,
                'stock_opening_balance',
                $doc->created_by,
                $user,
                PermissionEnum::INVENTORY_OPENING_BALANCE_VALIDATE,
            );

        $doc->setAttribute('can_edit', $canEdit);
        $doc->setAttribute('can_delete', $canDelete);
        $doc->setAttribute('can_approve', $canApprove);
        $doc->setAttribute('can_reject', $canApprove);
    }

    public function approve(StockOpeningBalance $openingBalance): RedirectResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_VALIDATE->value);
        abort_if($openingBalance->business_id !== Auth::user()->business_id, 404);

        try {
            $this->service->approve($openingBalance, Auth::user());

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Dokumen saldo awal & koreksi migrasi berhasil disetujui dan diterapkan.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function reject(RejectStockOpeningBalanceRequest $request, StockOpeningBalance $openingBalance): RedirectResponse
    {
        abort_if($openingBalance->business_id !== Auth::user()->business_id, 404);

        try {
            $this->service->reject($openingBalance, $request->validated('reason'), Auth::user());

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Dokumen saldo awal berhasil ditolak.');
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function void(VoidStockOpeningBalanceRequest $request, StockOpeningBalance $openingBalance): RedirectResponse
    {
        abort_if($openingBalance->business_id !== Auth::user()->business_id, 404);

        try {
            $this->service->void($openingBalance, Auth::user(), $request->validated('reason'));

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Dokumen saldo awal berhasil dibatalkan (void) dan nilai aset dipulihkan.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function downloadTemplate(Request $request)
    {
        Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE->value);

        $validated = $request->validate([
            'outlet_id' => ['nullable', 'uuid'],
            'effective_date' => ['nullable', 'date', 'before_or_equal:'.now()->addMinute()->toDateTimeString()],
        ]);

        $user = Auth::user();
        $selectedOutlet = SelectedOutlet::make($user);
        $outletId = (string) (($validated['outlet_id'] ?? null) ?: $selectedOutlet->currentId() ?: '');
        $outlet = $outletId !== '' ? $selectedOutlet->findAccessibleOutlet($outletId) : null;
        if (! $outlet) {
            $outlet = Outlet::query()
                ->select(['id', 'name'])
                ->where('business_id', $user->business_id)
                ->findOrFail($outletId);
        }

        $effectiveDate = $validated['effective_date'] ?? null;
        $effectiveAt = $effectiveDate ? $this->service->resolveEffectiveAt($effectiveDate) : null;
        $dateSuffix = $effectiveAt ? '_'.$effectiveAt->format('Y-m-d_Hi') : '';

        $filename = 'Template_Saldo_Awal_'.preg_replace('/[^A-Za-z0-9_-]/', '_', $outlet->name).$dateSuffix.'.xlsx';

        return Excel::download(
            new OpeningBalanceTemplateExport(
                businessId: (string) $user->business_id,
                outletId: (string) $outlet->id,
                effectiveAt: $effectiveAt,
                replayService: $this->ledgerReplayService,
            ),
            $filename
        );
    }

    public function import(ImportStockOpeningBalanceRequest $request): RedirectResponse
    {
        $user = Auth::user();
        $validated = $request->validated();
        $outlet = Outlet::query()
            ->where('business_id', $user->business_id)
            ->findOrFail($validated['outlet_id']);

        $saveAsDraft = (bool) ($validated['is_draft'] ?? true);

        try {
            $this->service->assertOutletNotLocked($outlet);

            if (! $saveAsDraft) {
                $requiresSupervision = ! $this->sodService->canBypass($user->business, $user)
                    && $this->sodService->isSupervisionEnabledFor($user->business, 'stock_opening_balance');

                if (! $requiresSupervision) {
                    app(StockFreezeService::class)->assertNotFrozen($outlet);
                }
            }
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $uploadedFile = $request->file('file');
        $ext = strtolower((string) ($uploadedFile->getClientOriginalExtension() ?: $uploadedFile->extension() ?: 'xlsx'));
        $path = $uploadedFile->storeAs('imports', (string) Str::uuid().'.'.$ext, 'local');

        try {
            ImportStockOpeningBalanceJob::dispatch(
                user: $user,
                filePath: $path,
                outletId: (string) $outlet->id,
                modeValue: OpeningBalanceMode::from($validated['mode'])->value,
                saveAsDraft: $saveAsDraft,
                effectiveDate: $validated['effective_date'] ?? null,
                notes: $validated['notes'] ?? null,
            );
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Proses impor saldo awal sedang berjalan di latar belakang. Anda akan menerima notifikasi setelah selesai.'
        );
    }

    public function lockOutlet(ToggleOpeningBalanceLockRequest $request, Outlet $outlet): RedirectResponse
    {
        abort_if($outlet->business_id !== Auth::user()->business_id, 404);

        $this->service->lockOutlet($outlet, Auth::user(), $request->validated('reason'));

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            "Saldo awal outlet '{$outlet->name}' berhasil dikunci."
        );
    }

    public function unlockOutlet(ToggleOpeningBalanceLockRequest $request, Outlet $outlet): RedirectResponse
    {
        abort_if($outlet->business_id !== Auth::user()->business_id, 404);

        $reason = (string) ($request->validated('reason') ?: 'Dibuka kembali oleh pemilik usaha');
        $this->service->unlockOutlet($outlet, Auth::user(), $reason);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            "Kunci saldo awal outlet '{$outlet->name}' berhasil dibuka kembali."
        );
    }

    public function exportPdf(string $id)
    {
        Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_VIEW->value);

        $user = Auth::user();
        $document = StockOpeningBalance::query()
            ->where('business_id', $user->business_id)
            ->with([
                'outlet:id,name,address',
                'creator:id,name',
                'approver:id,name',
                'items.inventoryItem:id,name,uom_id,product_item_id',
                'items.inventoryItem.uom:id,name,code',
                'items.inventoryItem.productItem:id,sku,uom_id',
                'items.inventoryItem.productItem.uom:id,name,code',
            ])
            ->findOrFail($id);

        $pdf = Pdf::loadView('pdf.inventory.stock-opening-balance', [
            'document' => $document,
            'business' => $user->business,
            'outlet' => $document->outlet,
            'title' => 'BERITA ACARA SALDO AWAL & KOREKSI MIGRASI',
            'subtitle' => 'Nomor: '.$document->document_number,
        ])->setPaper('a4', 'landscape');

        return $pdf->download('Saldo_Awal_'.$document->document_number.'.pdf');
    }
}
