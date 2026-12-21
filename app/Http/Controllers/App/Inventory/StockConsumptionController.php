<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\StockConsumptionStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Consumption\RejectStockConsumptionRequest;
use App\Http\Requests\App\Inventory\Consumption\StoreStockConsumptionRequest;
use App\Http\Requests\App\Inventory\Consumption\UpdateStockConsumptionRequest;
use App\Http\Requests\App\Inventory\Consumption\VoidStockConsumptionRequest;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\StockConsumption;
use App\Models\Outlet;
use App\Services\App\Inventory\InventoryItemSearchService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockConsumptionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockConsumptionController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        protected StockConsumptionService $service,
        protected InventorySodService $sodService,
        protected InventoryItemSearchService $itemSearchService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value);

        $user = Auth::user();
        $businessId = (string) $user->business_id;
        $business = Business::findCached($businessId);

        $sort = (string) $request->input('sort', 'created_at');
        $direction = (string) $request->input('direction', 'desc');

        $filterData = $request->only(['search', 'status', 'category', 'outlet_id', 'date_from', 'date_to']);
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filterData['outlet_id'] ?? null);

        $outletsQuery = $user->is_root_user
            ? Outlet::query()->where('business_id', $businessId)->active()
            : $user->outlets()->where('outlets.business_id', $businessId)->where('outlets.is_active', true);

        $outlets = $outletsQuery
            ->orderBy('outlets.name')
            ->get(['outlets.id', 'outlets.name', 'outlets.is_stock_frozen']);

        $accessibleOutletIds = $outlets->pluck('id')->all();

        $consumptions = StockConsumption::query()
            ->where('business_id', $businessId)
            ->where('status', '!=', StockConsumptionStatus::Draft->value)
            ->when(! $user->is_root_user && empty($filterData['outlet_id']), fn ($q) => $q->whereIn('outlet_id', $accessibleOutletIds))
            ->select([
                'id',
                'business_id',
                'outlet_id',
                'consumption_number',
                'consumption_date',
                'category',
                'recipient_name',
                'department_name',
                'status',
                'requires_approval',
                'total_cost',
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
                'outlet:id,name',
                'creator:id,name',
                'approver:id,name',
                'rejector:id,name',
            ])
            ->withCount('items')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate(max(1, min(100, (int) $request->input('per_page', 20))))
            ->withQueryString();

        $consumptions->getCollection()->each(function (StockConsumption $item) use ($user, $business): void {
            $this->appendActionCapabilities($item, $user, $business);
        });

        $requiresSupervision = $business !== null
            && ! $this->sodService->canBypass($business, $user)
            && $this->sodService->isSupervisionEnabledFor($business, 'stock_consumption');

        return Inertia::render('Inventory/Consumption/Index', [
            'consumptions' => $consumptions,
            'outlets' => $outlets,
            'filters' => [
                ...$filterData,
                'preset' => (string) $request->input('preset', 'this_month'),
                'sort' => $sort,
                'direction' => $direction,
            ],
            'requiresSupervision' => $requiresSupervision,
            'canViewCost' => $user->is_root_user || $user->can(PermissionEnum::INVENTORY_VIEW_COST->value),
            'allowNegativeStock' => $business?->isNegativeStockAllowed() ?? false,
        ]);
    }

    public function searchItems(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value);

        $user = Auth::user();
        $requestedOutletId = (string) $request->input('outlet_id', '');

        if ($requestedOutletId !== '') {
            $this->assertOutletAccess($user, $requestedOutletId);
        }

        $outletId = $requestedOutletId !== ''
            ? $requestedOutletId
            : (string) SelectedOutlet::resolveEffectiveOutletId($user, null);

        if ($outletId === '') {
            return response()->json(['data' => []]);
        }

        $search = (string) ($request->input('q') ?: $request->input('query') ?: $request->input('search', ''));
        $limit = max(1, min(100, (int) $request->input('limit', 25)));
        $includeCost = (bool) $user->is_root_user || $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);

        $items = $this->itemSearchService->searchForOutlet(
            businessId: (string) $user->business_id,
            outletId: $outletId,
            search: $search,
            limit: $limit,
            includeCost: $includeCost,
        );

        return response()->json(['data' => $items]);
    }

    public function store(StoreStockConsumptionRequest $request): RedirectResponse
    {
        $fallback = route('inventory.consumptions.index');

        try {
            $data = array_merge($request->validated(), ['is_draft' => false]);
            $doc = $this->service->create($data, Auth::user());
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::StockConsumption);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Pemakaian internal {$doc->consumption_number} berhasil disimpan."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menyimpan pemakaian internal. Silakan coba lagi.'
            );
        }
    }

    public function show(string $consumption): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value);

        $user = Auth::user();
        $model = StockConsumption::query()
            ->where('business_id', $user->business_id)
            ->with([
                'outlet:id,name',
                'creator:id,name',
                'approver:id,name',
                'rejector:id,name',
                'voider:id,name',
                'items.inventoryItem:id,name,product_item_id,uom_id',
                'items.inventoryItem.uom:id,name,code',
                'items.inventoryItem.productItem:id,sku',
            ])
            ->findOrFail($consumption);

        $this->assertOutletAccess($user, (string) $model->outlet_id);

        $itemIds = $model->items->pluck('inventory_item_id')->filter()->unique()->values()->all();
        $balances = $itemIds !== []
            ? InventoryBalance::query()
                ->where('business_id', $user->business_id)
                ->where('outlet_id', $model->outlet_id)
                ->whereIn('inventory_item_id', $itemIds)
                ->get(['inventory_item_id', 'current_stock', 'reserved_stock'])
                ->keyBy('inventory_item_id')
            : collect();

        $model->items->each(function ($row) use ($balances): void {
            $bal = $balances->get($row->inventory_item_id);
            $cur = (float) ($bal?->current_stock ?? 0.0);
            $res = max(0.0, (float) ($bal?->reserved_stock ?? 0.0));
            $row->setAttribute('current_stock', $cur);
            $row->setAttribute('reserved_stock', $res);
            $row->setAttribute('available_stock', $cur - $res);
        });

        $this->appendActionCapabilities($model, $user, Business::findCached((string) $user->business_id));

        return response()->json(['data' => $model]);
    }

    public function update(UpdateStockConsumptionRequest $request, string $consumption): RedirectResponse
    {
        $fallback = route('inventory.consumptions.index');

        try {
            $model = StockConsumption::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($consumption);

            $updated = $this->service->update($model, $request->validated(), Auth::user());

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Pemakaian internal {$updated->consumption_number} berhasil diperbarui."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat memperbarui pemakaian internal. Silakan coba lagi.'
            );
        }
    }

    public function destroy(string $consumption): RedirectResponse
    {
        $user = Auth::user();
        $fallback = route('inventory.consumptions.index');

        try {
            $model = StockConsumption::query()
                ->where('business_id', $user->business_id)
                ->findOrFail($consumption);

            $isRejected = $model->status === StockConsumptionStatus::Rejected;
            if ($isRejected) {
                $this->sodService->assertCanDeleteRejectedDocument(
                    $user,
                    $model->created_by,
                    PermissionEnum::INVENTORY_CONSUMPTION_CREATE,
                    PermissionEnum::INVENTORY_CONSUMPTION_DELETE,
                    Business::findCached((string) $user->business_id) ?? $user->business,
                );
            } else {
                Gate::authorize(PermissionEnum::INVENTORY_CONSUMPTION_DELETE->value);
            }

            $this->service->delete($model, $user);

            $message = $isRejected
                ? 'Dokumen pemakaian internal yang ditolak berhasil dihapus.'
                : 'Draf pemakaian internal berhasil dihapus.';

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                $message
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menghapus pemakaian internal. Silakan coba lagi.'
            );
        }
    }

    private function appendActionCapabilities(StockConsumption $item, $user, ?Business $business): void
    {
        $resolvedBusiness = $business ?? $user->business;

        $canEdit = match ($item->status) {
            StockConsumptionStatus::Draft => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_CONSUMPTION_UPDATE->value)),
            StockConsumptionStatus::Rejected => $this->sodService->canEditRejectedDocument(
                $user,
                $item->created_by,
                PermissionEnum::INVENTORY_CONSUMPTION_CREATE,
                PermissionEnum::INVENTORY_CONSUMPTION_UPDATE,
                $resolvedBusiness,
            ),
            default => false,
        };

        $canDelete = match ($item->status) {
            StockConsumptionStatus::Draft => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_CONSUMPTION_DELETE->value)),
            StockConsumptionStatus::Rejected => $this->sodService->canDeleteRejectedDocument(
                $user,
                $item->created_by,
                PermissionEnum::INVENTORY_CONSUMPTION_CREATE,
                PermissionEnum::INVENTORY_CONSUMPTION_DELETE,
                $resolvedBusiness,
            ),
            default => false,
        };

        $canApprove = $item->status === StockConsumptionStatus::PendingApproval
            && $this->sodService->canApproveDocument(
                $resolvedBusiness,
                'stock_consumption',
                $item->created_by,
                $user,
                PermissionEnum::INVENTORY_CONSUMPTION_VALIDATE,
            );

        $item->setAttribute('can_edit', $canEdit);
        $item->setAttribute('can_delete', $canDelete);
        $item->setAttribute('can_approve', $canApprove);
        $item->setAttribute('can_reject', $canApprove);
    }

    public function approve(string $consumption): RedirectResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONSUMPTION_VALIDATE->value);
        $fallback = route('inventory.consumptions.index');

        try {
            $model = StockConsumption::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($consumption);

            $approved = $this->service->approve($model, Auth::user());

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Pemakaian internal {$approved->consumption_number} berhasil disetujui."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menyetujui pemakaian internal. Silakan coba lagi.'
            );
        }
    }

    public function reject(RejectStockConsumptionRequest $request, string $consumption): RedirectResponse
    {
        $fallback = route('inventory.consumptions.index');

        try {
            $model = StockConsumption::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($consumption);

            $rejected = $this->service->reject($model, Auth::user(), (string) $request->validated('reason'));

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Pemakaian internal {$rejected->consumption_number} telah ditolak."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menolak pemakaian internal. Silakan coba lagi.'
            );
        }
    }

    public function void(VoidStockConsumptionRequest $request, string $consumption): RedirectResponse
    {
        $fallback = route('inventory.consumptions.index');

        try {
            $model = StockConsumption::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($consumption);

            $voided = $this->service->void($model, Auth::user(), (string) $request->validated('reason'));

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Pemakaian internal {$voided->consumption_number} berhasil dibatalkan (Void)."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat membatalkan pemakaian internal. Silakan coba lagi.'
            );
        }
    }

    public function exportPdf(string $consumption)
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONSUMPTION_VIEW->value);

        $user = Auth::user();
        $model = StockConsumption::query()
            ->where('business_id', $user->business_id)
            ->with([
                'business:id,name,address,phone',
                'outlet:id,name,address,phone',
                'creator:id,name',
                'approver:id,name',
                'items.inventoryItem:id,name,uom_id',
                'items.inventoryItem.uom:id,name',
            ])
            ->findOrFail($consumption);

        $this->assertOutletAccess($user, (string) $model->outlet_id);

        $pdf = Pdf::loadView('pdf.inventory.stock-consumption', ['doc' => $model])
            ->setPaper('a4', 'portrait');

        return $pdf->stream("{$model->consumption_number}.pdf");
    }

    private function assertOutletAccess(mixed $user, string $outletId): void
    {
        if (! $user->is_root_user && ! SelectedOutlet::make($user)->findAccessibleOutlet($outletId)) {
            abort(403, 'Kamu tidak memiliki akses ke outlet ini.');
        }
    }
}
