<?php

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\AdjustmentStatus;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\PermissionEnum;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\IndexStockAdjustmentRequest;
use App\Http\Requests\App\Inventory\ReclassifyStockAdjustmentRequest;
use App\Http\Requests\App\Inventory\RejectStockAdjustmentRequest;
use App\Http\Requests\App\Inventory\StoreStockAdjustmentRequest;
use App\Http\Requests\App\Inventory\UpdateStockAdjustmentRequest;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\StockAdjustment;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockAdjustmentReclassificationService;
use App\Services\App\Inventory\StockAdjustmentService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockAdjustmentController extends Controller
{
    use ConsumesDocumentDraft;

    /**
     * Display a listing of the stock adjustments.
     */
    public function index(IndexStockAdjustmentRequest $request, InventorySodService $sodService)
    {
        $user = Auth::user();
        $businessId = $user->business_id;

        $sort = $request->input('sort', 'created_at');
        $direction = $request->input('direction', 'desc');

        $filterData = $request->only(['search', 'status', 'accounting_impact', 'outlet_id', 'date_from', 'date_to', 'preset']);
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($request->user(), $filterData['outlet_id'] ?? null);

        $adjustments = StockAdjustment::query()
            ->where('business_id', $businessId)
            ->where('status', '!=', AdjustmentStatus::Draft->value)
            ->with(['outlet:id,name,opening_balance_locked_at', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'reclassifiedBy:id,name'])
            ->withCount('items')
            ->withSum([
                'inventoryMovements as pnl_impact_sum' => fn ($q) => $q->where('accounting_impact', InventoryAccountingImpact::OperatingPnl->value),
            ], 'pnl_effect_amount')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate($request->input('per_page', 20))
            ->withQueryString();

        $adjustments->getCollection()->each(function (StockAdjustment $adj) use ($user, $sodService) {
            $this->appendActionCapabilities($adj, $user, $sodService);
        });

        $params = [
            ...$filterData,
            'sort' => $sort,
            'direction' => $direction,
        ];

        $requiresSupervision = ! $sodService->canBypass($user->business, $user)
            && $sodService->isSupervisionEnabledFor($user->business, 'adjustment');

        $canReclassify = (bool) $user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_LOCK->value);

        return inertia('Inventory/Adjustment/Index', [
            'adjustments' => $adjustments,
            'filters' => $params,
            'params' => $params,
            'requiresSupervision' => $requiresSupervision,
            'canReclassify' => $canReclassify,
            'allowNegativeStock' => $user->business?->isNegativeStockAllowed() ?? false,
        ]);
    }

    /**
     * Store a newly created adjustment (draft, pending approval, or completed).
     */
    public function store(StoreStockAdjustmentRequest $request, StockAdjustmentService $service)
    {
        try {
            $data = array_merge($request->validated(), ['is_draft' => false]);
            $adjustment = $service->create($data, Auth::user());
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::StockAdjustment);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages([
                'items' => $e->getMessage(),
            ]);
        }

        $message = match ($adjustment->status) {
            AdjustmentStatus::Approved => 'Penyesuaian stok berhasil disimpan dan diterapkan.',
            AdjustmentStatus::PendingApproval => 'Penyesuaian stok berhasil diajukan dan menunggu persetujuan.',
            default => 'Penyesuaian stok berhasil disimpan sebagai draf.',
        };

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    /**
     * Display a specific adjustment detail for Axios loading.
     */
    public function show($id, InventorySodService $sodService)
    {
        Gate::authorize(PermissionEnum::INVENTORY_ADJUST_VIEW->value);

        $user = Auth::user();
        $businessId = $user->business_id;

        $adjustmentDetail = StockAdjustment::with(['outlet:id,name,opening_balance_locked_at', 'creator:id,name', 'approver:id,name', 'rejector:id,name', 'voidedBy:id,name', 'reclassifiedBy:id,name', 'items.inventoryItem.uom:id,name,code'])
            ->withSum([
                'inventoryMovements as pnl_impact_sum' => fn ($q) => $q->where('accounting_impact', InventoryAccountingImpact::OperatingPnl->value),
            ], 'pnl_effect_amount')
            ->where('business_id', $businessId)
            ->findOrFail($id);

        $itemIds = $adjustmentDetail->items->pluck('inventory_item_id')->unique()->values();
        $balances = InventoryBalance::query()
            ->where('business_id', $businessId)
            ->where('outlet_id', $adjustmentDetail->outlet_id)
            ->whereIn('inventory_item_id', $itemIds)
            ->get(['inventory_item_id', 'current_stock', 'reserved_stock'])
            ->keyBy('inventory_item_id');

        $adjustmentDetail->items->each(function ($item) use ($balances) {
            $bal = $balances->get($item->inventory_item_id);
            $cur = (float) ($bal?->current_stock ?? 0);
            $res = max(0.0, (float) ($bal?->reserved_stock ?? 0));
            $item->setAttribute('current_stock', $cur);
            $item->setAttribute('reserved_stock', $res);
            $item->setAttribute('available_stock', $cur - $res);
        });

        $this->appendActionCapabilities($adjustmentDetail, $user, $sodService);

        return response()->json($adjustmentDetail);
    }

    /**
     * Update a draft or rejected stock adjustment.
     */
    public function update(UpdateStockAdjustmentRequest $request, StockAdjustment $stock_adjustment, StockAdjustmentService $service)
    {
        abort_if($stock_adjustment->business_id !== Auth::user()->business_id, 404);
        $wasRejected = $stock_adjustment->status === AdjustmentStatus::Rejected;

        try {
            $adjustment = $service->update($stock_adjustment, $request->validated(), Auth::user());
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages([
                'items' => $e->getMessage(),
            ]);
        }

        $message = match (true) {
            $wasRejected && $adjustment->status === AdjustmentStatus::Approved => 'Penyesuaian stok berhasil direvisi dan diterapkan.',
            $wasRejected && $adjustment->status === AdjustmentStatus::PendingApproval => 'Penyesuaian stok berhasil direvisi dan diajukan ulang.',
            $adjustment->status === AdjustmentStatus::Approved => 'Penyesuaian stok berhasil diperbarui dan diterapkan.',
            $adjustment->status === AdjustmentStatus::PendingApproval => 'Penyesuaian stok berhasil diajukan dan menunggu persetujuan.',
            default => 'Draf penyesuaian stok berhasil diperbarui.',
        };

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    /**
     * Delete a draft or rejected stock adjustment.
     */
    public function destroy(StockAdjustment $stock_adjustment, StockAdjustmentService $service, InventorySodService $sodService)
    {
        $user = Auth::user();
        abort_if($stock_adjustment->business_id !== $user->business_id, 404);

        $isRejected = $stock_adjustment->status === AdjustmentStatus::Rejected;
        if ($isRejected) {
            $sodService->assertCanDeleteRejectedDocument(
                $user,
                $stock_adjustment->created_by,
                PermissionEnum::INVENTORY_ADJUST_CREATE,
                PermissionEnum::INVENTORY_ADJUST_DELETE,
                $user->business,
            );
        } else {
            Gate::authorize(PermissionEnum::INVENTORY_ADJUST_DELETE->value);
        }

        try {
            $service->delete($stock_adjustment, $user);

            $message = $isRejected
                ? 'Dokumen penyesuaian stok yang ditolak berhasil dihapus.'
                : 'Draf penyesuaian stok berhasil dihapus.';

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    private function appendActionCapabilities(StockAdjustment $adjustment, $user, InventorySodService $sodService): void
    {
        $canEdit = match ($adjustment->status) {
            AdjustmentStatus::Draft => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_ADJUST_UPDATE->value)),
            AdjustmentStatus::Rejected => $sodService->canEditRejectedDocument(
                $user,
                $adjustment->created_by,
                PermissionEnum::INVENTORY_ADJUST_CREATE,
                PermissionEnum::INVENTORY_ADJUST_UPDATE,
                $user->business,
            ),
            default => false,
        };

        $canDelete = match ($adjustment->status) {
            AdjustmentStatus::Draft => (bool) ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_ADJUST_DELETE->value)),
            AdjustmentStatus::Rejected => $sodService->canDeleteRejectedDocument(
                $user,
                $adjustment->created_by,
                PermissionEnum::INVENTORY_ADJUST_CREATE,
                PermissionEnum::INVENTORY_ADJUST_DELETE,
                $user->business,
            ),
            default => false,
        };

        $canApprove = $adjustment->status === AdjustmentStatus::PendingApproval
            && $sodService->canApproveDocument(
                $user->business,
                'stock_adjustment',
                $adjustment->created_by,
                $user,
                PermissionEnum::INVENTORY_ADJUST_VALIDATE,
            );

        $adjustment->setAttribute('can_edit', $canEdit);
        $adjustment->setAttribute('can_delete', $canDelete);
        $adjustment->setAttribute('can_approve', $canApprove);
        $adjustment->setAttribute('can_reject', $canApprove);
    }

    /**
     * Approve a pending-approval adjustment.
     */
    public function approve(StockAdjustment $stock_adjustment, StockAdjustmentService $service)
    {
        Gate::authorize(PermissionEnum::INVENTORY_ADJUST_VALIDATE->value);
        abort_if($stock_adjustment->business_id !== Auth::user()->business_id, 404);

        try {
            $service->approve($stock_adjustment, Auth::user());

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Penyesuaian stok berhasil disetujui.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Reject a pending-approval adjustment.
     */
    public function reject(RejectStockAdjustmentRequest $request, StockAdjustment $stock_adjustment, StockAdjustmentService $service)
    {
        abort_if($stock_adjustment->business_id !== Auth::user()->business_id, 404);

        try {
            $service->reject($stock_adjustment, $request->input('notes'), Auth::user());

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Penyesuaian stok berhasil ditolak.');
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Void an approved adjustment.
     */
    public function void(Request $request, StockAdjustment $stock_adjustment, StockAdjustmentService $service)
    {
        Gate::authorize(PermissionEnum::INVENTORY_ADJUST_DELETE->value);
        abort_if($stock_adjustment->business_id !== Auth::user()->business_id, 404);

        // Middleware `EnsureStockNotFrozen` is applied on route

        try {
            $service->void($stock_adjustment, Auth::user(), $request->input('reason'));

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Penyesuaian stok berhasil dibatalkan.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Reclassify one or more approved adjustments to Opening Equity (Non-P&L) without changing stock qty.
     */
    public function reclassify(ReclassifyStockAdjustmentRequest $request, StockAdjustmentReclassificationService $service)
    {
        try {
            $result = $service->reclassifyAsOpeningEquity(
                adjustmentIds: $request->validated('adjustment_ids'),
                reason: $request->validated('reason'),
                actor: Auth::user(),
            );

            $formattedCleared = number_format(abs($result['total_pnl_cleared']), 0, ',', '.');

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                "{$result['reclassified_count']} dokumen berhasil direklasifikasi ke Saldo Awal / Migrasi (Non-P&L). Dampak Laba Rugi dibersihkan: Rp {$formattedCleared}."
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Undo non-P&L reclassification and restore a StockAdjustment back to Operating P&L.
     */
    public function revertReclassification(Request $request, StockAdjustment $stock_adjustment, StockAdjustmentReclassificationService $service)
    {
        Gate::authorize(PermissionEnum::INVENTORY_OPENING_BALANCE_LOCK->value);
        abort_if($stock_adjustment->business_id !== Auth::user()->business_id, 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $service->revertToOperatingPnl($stock_adjustment, $validated['reason'], Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                "Dokumen {$stock_adjustment->adjustment_number} berhasil dikembalikan ke dampak Operasional (P&L)."
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Export to PDF (Berita Acara).
     */
    public function exportPdf(string $id)
    {
        Gate::authorize(PermissionEnum::INVENTORY_ADJUST_VIEW->value);

        $businessId = Auth::user()->business_id;

        $adjustment = StockAdjustment::with([
            'outlet',
            'creator',
            'approver',
            'items.inventoryItem.uom',
        ])
            ->where('business_id', $businessId)
            ->findOrFail($id);

        $business = Auth::user()->business;

        $pdf = Pdf::loadView('pdf.stock-adjustment', [
            'adjustment' => $adjustment,
            'business' => $business,
            'outlet' => $adjustment->outlet,
            'title' => 'PENYESUAIAN STOK',
            'subtitle' => 'Nomor: '.$adjustment->adjustment_number,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('Penyesuaian_Stok_'.$adjustment->adjustment_number.'.pdf');
    }
}
