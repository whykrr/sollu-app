<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\GoodsReceiptStatus;
use App\Enums\LandedCostStatus;
use App\Enums\PermissionEnum;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\LandedCost\RejectLandedCostRequest;
use App\Http\Requests\App\Inventory\LandedCost\StoreLandedCostRequest;
use App\Http\Requests\App\Inventory\LandedCost\UpdateLandedCostRequest;
use App\Http\Requests\App\Inventory\LandedCost\VoidLandedCostRequest;
use App\Models\Business;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\LandedCost;
use App\Models\Outlet;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\LandedCostService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class LandedCostController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        protected LandedCostService $service,
        protected InventorySodService $sodService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize(PermissionEnum::PURCHASE_LANDED_COST_VIEW->value);

        $user = Auth::user();
        $businessId = (string) $user->business_id;
        $business = Business::findCached($businessId);

        $sort = (string) $request->input('sort', 'created_at');
        $direction = (string) $request->input('direction', 'desc');

        $filterData = $request->only(['search', 'status', 'allocation_method', 'outlet_id', 'date_from', 'date_to']);
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filterData['outlet_id'] ?? null);

        $outletsQuery = $user->is_root_user
            ? Outlet::query()->where('business_id', $businessId)->active()
            : $user->outlets()->where('outlets.business_id', $businessId)->where('outlets.is_active', true);

        $outlets = $outletsQuery
            ->orderBy('outlets.name')
            ->get(['outlets.id', 'outlets.name', 'outlets.is_stock_frozen']);

        $accessibleOutletIds = $outlets->pluck('id')->all();

        $documents = LandedCost::query()
            ->where('business_id', $businessId)
            ->where('status', '!=', LandedCostStatus::Draft->value)
            ->when(! $user->is_root_user && empty($filterData['outlet_id']), fn ($q) => $q->whereIn('outlet_id', $accessibleOutletIds))
            ->select([
                'id',
                'business_id',
                'outlet_id',
                'landed_cost_number',
                'effective_date',
                'allocation_method',
                'status',
                'requires_approval',
                'vendor_name',
                'reference_number',
                'total_charge_amount',
                'total_capitalized_amount',
                'total_expensed_variance_amount',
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
            ->withCount(['receipts', 'charges'])
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate(max(1, min(100, (int) $request->input('per_page', 20))))
            ->withQueryString();

        $documents->getCollection()->each(function (LandedCost $doc) use ($user, $business): void {
            $this->appendActionCapabilities($doc, $user, $business);
        });

        $requiresSupervision = $business !== null
            && ! $this->sodService->canBypass($business, $user)
            && $this->sodService->isSupervisionEnabledFor($business, 'landed_cost');

        $preselectedReceiptId = $request->input('receipt_id');
        $preselectedReceipt = null;
        if (is_string($preselectedReceiptId) && Str::isUuid($preselectedReceiptId)) {
            $gr = GoodsReceipt::query()
                ->where('business_id', $businessId)
                ->where('status', GoodsReceiptStatus::Completed->value)
                ->when(! $user->is_root_user, fn ($q) => $q->whereIn('outlet_id', $accessibleOutletIds))
                ->with(['purchaseOrder:id,po_number,supplier_id', 'purchaseOrder.supplier:id,name'])
                ->withSum('items', 'total_cost')
                ->find($preselectedReceiptId, ['id', 'outlet_id', 'purchase_order_id', 'receipt_number', 'delivery_order_number', 'received_at']);

            if ($gr) {
                $preselectedReceipt = [
                    'id' => $gr->id,
                    'outlet_id' => $gr->outlet_id,
                    'receipt_number' => $gr->receipt_number,
                    'label' => $gr->delivery_order_number
                        ? "{$gr->receipt_number} ({$gr->delivery_order_number})"
                        : $gr->receipt_number,
                    'description' => trim(($gr->purchaseOrder?->supplier?->name ?? 'Tanpa Supplier').' • '.($gr->purchaseOrder?->po_number ?? '-')),
                    'total_cost' => (float) ($gr->items_sum_total_cost ?? 0),
                ];
            }
        }

        return Inertia::render('Inventory/LandedCost/Index', [
            'documents' => $documents,
            'outlets' => $outlets,
            'filters' => [
                ...$filterData,
                'preset' => (string) $request->input('preset', 'this_month'),
                'sort' => $sort,
                'direction' => $direction,
            ],
            'requiresSupervision' => $requiresSupervision,
            'preselectedReceiptId' => $preselectedReceipt['id'] ?? null,
            'preselectedReceipt' => $preselectedReceipt,
        ]);
    }

    public function searchReceipts(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::PURCHASE_LANDED_COST_CREATE->value);

        $user = Auth::user();
        $requestedOutletId = (string) $request->input('outlet_id', '');

        if ($requestedOutletId !== '') {
            $this->assertOutletAccess($user, $requestedOutletId);
        }

        $outletId = $requestedOutletId !== ''
            ? $requestedOutletId
            : (string) SelectedOutlet::resolveEffectiveOutletId($user, null);
        $search = trim((string) ($request->input('q') ?: $request->input('query') ?: $request->input('search', '')));
        $limit = max(1, min(50, (int) $request->input('limit', 25)));

        if ($outletId === '') {
            return response()->json(['data' => []]);
        }

        $receipts = GoodsReceipt::query()
            ->where('business_id', $user->business_id)
            ->where('outlet_id', $outletId)
            ->where('status', GoodsReceiptStatus::Completed->value)
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->whereLike('receipt_number', "%{$search}%")
                        ->orWhereLike('delivery_order_number', "%{$search}%")
                        ->orWhereHas('purchaseOrder', fn ($po) => $po->whereLike('po_number', "%{$search}%"));
                });
            })
            ->with([
                'purchaseOrder:id,po_number,supplier_id',
                'purchaseOrder.supplier:id,name',
            ])
            ->withSum('items', 'total_cost')
            ->withSum('items', 'received_inventory_qty')
            ->orderByDesc('received_at')
            ->limit($limit)
            ->get(['id', 'purchase_order_id', 'receipt_number', 'delivery_order_number', 'received_at'])
            ->map(function (GoodsReceipt $gr): array {
                $supplierName = $gr->purchaseOrder?->supplier?->name ?? 'Tanpa Supplier';
                $poNumber = $gr->purchaseOrder?->po_number ?? '-';
                $totalCost = (float) ($gr->items_sum_total_cost ?? 0);
                $formattedTotal = 'Rp '.number_format($totalCost, 0, ',', '.');

                return [
                    'id' => $gr->id,
                    'label' => $gr->delivery_order_number
                        ? "{$gr->receipt_number} ({$gr->delivery_order_number})"
                        : $gr->receipt_number,
                    'description' => trim("{$supplierName} • PO: {$poNumber} • {$formattedTotal}"),
                    'receipt_number' => $gr->receipt_number,
                    'delivery_order_number' => $gr->delivery_order_number,
                    'po_number' => $gr->purchaseOrder?->po_number,
                    'supplier_name' => $gr->purchaseOrder?->supplier?->name,
                    'received_at' => $gr->received_at?->toDateTimeString(),
                    'total_cost' => $totalCost,
                    'total_qty' => (float) ($gr->items_sum_received_inventory_qty ?? 0),
                ];
            });

        return response()->json(['data' => $receipts]);
    }

    public function previewAllocation(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::PURCHASE_LANDED_COST_CREATE->value);

        $validated = $request->validate([
            'outlet_id' => ['required', 'uuid'],
            'goods_receipt_ids' => ['required', 'array', 'min:1'],
            'goods_receipt_ids.*' => ['required', 'uuid'],
            'allocation_method' => ['required', 'string'],
            'charges' => ['required', 'array', 'min:1'],
            'charges.*.amount' => ['required', 'numeric', 'min:0.01'],
            'manual_allocations' => ['nullable', 'array'],
        ]);

        $user = Auth::user();
        $this->assertOutletAccess($user, (string) $validated['outlet_id']);

        $preview = $this->service->previewAllocations(
            businessId: (string) $user->business_id,
            outletId: (string) $validated['outlet_id'],
            goodsReceiptIds: $validated['goods_receipt_ids'],
            charges: $validated['charges'],
            allocationMethod: (string) $validated['allocation_method'],
            manualAllocations: (array) ($validated['manual_allocations'] ?? []),
        );

        return response()->json(['data' => $preview]);
    }

    public function store(StoreLandedCostRequest $request): RedirectResponse
    {
        $fallback = route('inventory.landed-costs.index');

        try {
            $data = array_merge($request->validated(), ['is_draft' => false]);
            $doc = $this->service->create($data, Auth::user());
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::LandedCost);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Biaya tambahan pembelian {$doc->landed_cost_number} berhasil disimpan."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menyimpan biaya tambahan pembelian. Silakan coba lagi.'
            );
        }
    }

    public function show(string $landedCost): JsonResponse
    {
        Gate::authorize(PermissionEnum::PURCHASE_LANDED_COST_VIEW->value);

        $user = Auth::user();
        $model = LandedCost::query()
            ->where('business_id', $user->business_id)
            ->with([
                'outlet:id,name',
                'creator:id,name',
                'approver:id,name',
                'rejector:id,name',
                'voider:id,name',
                'receipts.goodsReceipt:id,receipt_number,delivery_order_number,received_at,purchase_order_id',
                'receipts.goodsReceipt.purchaseOrder:id,po_number',
                'charges',
                'allocations.goodsReceipt:id,receipt_number',
                'allocations.inventoryItem:id,name,uom_id',
                'allocations.inventoryItem.uom:id,name',
            ])
            ->findOrFail($landedCost);

        $this->assertOutletAccess($user, (string) $model->outlet_id);
        $this->appendActionCapabilities($model, $user, Business::findCached((string) $user->business_id));

        return response()->json(['data' => $model]);
    }

    public function update(UpdateLandedCostRequest $request, string $landedCost): RedirectResponse
    {
        $fallback = route('inventory.landed-costs.index');

        try {
            $model = LandedCost::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($landedCost);

            $updated = $this->service->update($model, $request->validated(), Auth::user());

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Biaya tambahan pembelian {$updated->landed_cost_number} berhasil diperbarui."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat memperbarui biaya tambahan pembelian. Silakan coba lagi.'
            );
        }
    }

    public function destroy(string $landedCost): RedirectResponse
    {
        $user = Auth::user();
        $fallback = route('inventory.landed-costs.index');

        try {
            $model = LandedCost::query()
                ->where('business_id', $user->business_id)
                ->findOrFail($landedCost);

            $isRejected = $model->status === LandedCostStatus::Rejected;
            if ($isRejected) {
                $this->sodService->assertCanDeleteRejectedDocument(
                    $user,
                    $model->created_by,
                    PermissionEnum::PURCHASE_LANDED_COST_CREATE,
                    PermissionEnum::PURCHASE_LANDED_COST_DELETE,
                    Business::findCached((string) $user->business_id) ?? $user->business,
                );
            } else {
                Gate::authorize(PermissionEnum::PURCHASE_LANDED_COST_DELETE->value);
            }

            $this->service->delete($model, $user);

            $message = $isRejected
                ? 'Dokumen biaya tambahan pembelian yang ditolak berhasil dihapus.'
                : 'Draf biaya tambahan pembelian berhasil dihapus.';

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
                'Terjadi kendala saat menghapus biaya tambahan pembelian. Silakan coba lagi.'
            );
        }
    }

    private function appendActionCapabilities(LandedCost $doc, $user, ?Business $business): void
    {
        $resolvedBusiness = $business ?? $user->business;

        $canEdit = match ($doc->status) {
            LandedCostStatus::Draft => (bool) ($user->is_root_user || $user->can(PermissionEnum::PURCHASE_LANDED_COST_UPDATE->value)),
            LandedCostStatus::Rejected => $this->sodService->canEditRejectedDocument(
                $user,
                $doc->created_by,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE,
                PermissionEnum::PURCHASE_LANDED_COST_UPDATE,
                $resolvedBusiness,
            ),
            default => false,
        };

        $canDelete = match ($doc->status) {
            LandedCostStatus::Draft => (bool) ($user->is_root_user || $user->can(PermissionEnum::PURCHASE_LANDED_COST_DELETE->value)),
            LandedCostStatus::Rejected => $this->sodService->canDeleteRejectedDocument(
                $user,
                $doc->created_by,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE,
                PermissionEnum::PURCHASE_LANDED_COST_DELETE,
                $resolvedBusiness,
            ),
            default => false,
        };

        $canApprove = $doc->status === LandedCostStatus::PendingApproval
            && $this->sodService->canApproveDocument(
                $resolvedBusiness,
                'landed_cost',
                $doc->created_by,
                $user,
                PermissionEnum::PURCHASE_LANDED_COST_VALIDATE,
            );

        $doc->setAttribute('can_edit', $canEdit);
        $doc->setAttribute('can_delete', $canDelete);
        $doc->setAttribute('can_approve', $canApprove);
        $doc->setAttribute('can_reject', $canApprove);
    }

    public function approve(string $landedCost): RedirectResponse
    {
        Gate::authorize(PermissionEnum::PURCHASE_LANDED_COST_VALIDATE->value);
        $fallback = route('inventory.landed-costs.index');

        try {
            $model = LandedCost::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($landedCost);

            $approved = $this->service->approve($model, Auth::user());

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Biaya tambahan pembelian {$approved->landed_cost_number} berhasil disetujui."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menyetujui biaya tambahan pembelian. Silakan coba lagi.'
            );
        }
    }

    public function reject(RejectLandedCostRequest $request, string $landedCost): RedirectResponse
    {
        $fallback = route('inventory.landed-costs.index');

        try {
            $model = LandedCost::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($landedCost);

            $rejected = $this->service->reject($model, Auth::user(), (string) $request->validated('reason'));

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Biaya tambahan pembelian {$rejected->landed_cost_number} telah ditolak."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat menolak biaya tambahan pembelian. Silakan coba lagi.'
            );
        }
    }

    public function void(VoidLandedCostRequest $request, string $landedCost): RedirectResponse
    {
        $fallback = route('inventory.landed-costs.index');

        try {
            $model = LandedCost::query()
                ->where('business_id', Auth::user()->business_id)
                ->findOrFail($landedCost);

            $voided = $this->service->void($model, Auth::user(), (string) $request->validated('reason'));

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::SUCCESS->value,
                "Biaya tambahan pembelian {$voided->landed_cost_number} berhasil dibatalkan (Void)."
            );
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\DomainException|\InvalidArgumentException $e) {
            return redirect()->back(fallback: $fallback)->with(FlashDataVariable::ERROR->value, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back(fallback: $fallback)->with(
                FlashDataVariable::ERROR->value,
                'Terjadi kendala saat membatalkan biaya tambahan pembelian. Silakan coba lagi.'
            );
        }
    }

    public function exportPdf(string $landedCost)
    {
        Gate::authorize(PermissionEnum::PURCHASE_LANDED_COST_VIEW->value);

        $user = Auth::user();
        $model = LandedCost::query()
            ->where('business_id', $user->business_id)
            ->with([
                'business:id,name,address,phone',
                'outlet:id,name,address,phone',
                'creator:id,name',
                'approver:id,name',
                'receipts.goodsReceipt:id,receipt_number,delivery_order_number',
                'charges',
                'allocations.goodsReceipt:id,receipt_number',
                'allocations.inventoryItem:id,name,uom_id',
                'allocations.inventoryItem.uom:id,name',
            ])
            ->findOrFail($landedCost);

        $this->assertOutletAccess($user, (string) $model->outlet_id);

        $pdf = Pdf::loadView('pdf.inventory.landed-cost', ['doc' => $model])
            ->setPaper('a4', 'landscape');

        return $pdf->stream("{$model->landed_cost_number}.pdf");
    }

    private function assertOutletAccess(mixed $user, string $outletId): void
    {
        if (! $user->is_root_user && ! SelectedOutlet::make($user)->findAccessibleOutlet($outletId)) {
            abort(403, 'Kamu tidak memiliki akses ke outlet ini.');
        }
    }
}
