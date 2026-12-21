<?php

namespace App\Http\Controllers\App\Inventory;

use App\Constants\AuthorizationMessage;
use App\Constants\FlashDataVariable;
use App\Constants\ResourceMessage;
use App\Enums\DatePresetEnum;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\PurchaseOrderStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Purchase\DirectPurchaseRequest;
use App\Http\Requests\App\Inventory\Purchase\GetPurchaseOrderRequest;
use App\Http\Requests\App\Inventory\Purchase\ReceivePurchaseOrderRequest;
use App\Http\Requests\App\Inventory\Purchase\RejectPurchaseOrderRequest;
use App\Http\Requests\App\Inventory\Purchase\StorePurchaseOrderRequest;
use App\Http\Requests\App\Inventory\Purchase\StorePurchaseReturnRequest;
use App\Http\Requests\App\Inventory\Purchase\UpdatePurchaseOrderRequest;
use App\Jobs\Inventory\ExportPurchaseOrderJob;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseReturn;
use App\Models\Inventory\Supplier;
use App\Models\Outlet;
use App\Models\Uom;
use App\Services\App\Inventory\GoodsReceiptService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\PurchaseOrderService;
use App\Services\App\Inventory\PurchasePriceReferenceService;
use App\Services\App\Inventory\PurchaseReturnService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockPurchasesController extends Controller
{
    use ConsumesDocumentDraft;

    /**
     * Display a listing of the purchase orders.
     */
    public function index(GetPurchaseOrderRequest $request, InventorySodService $sodService)
    {
        $filters = $request->validated();
        $filters['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($request->user(), $request->validated('outlet_id') ?: $request->validated('outlet'));

        $dateRange = DatePresetEnum::resolveRange(
            $request->validated('preset', DatePresetEnum::THIS_MONTH->value),
            $request->validated('start_date'),
            $request->validated('end_date')
        );
        $filters['start_date'] = $dateRange['start_date'];
        $filters['end_date'] = $dateRange['end_date'];
        $filters['preset'] = $dateRange['preset'];

        $purchases = PurchaseOrder::currentBusiness()
            ->where('status', '!=', PurchaseOrderStatus::Draft->value)
            ->with(['supplier:id,name', 'outlet:id,name'])
            ->filters($filters)
            ->sortable($request->validated('sort', 'created_at'), $request->validated('direction', 'desc'))
            ->paginate($request->validated('perpage', 20))
            ->withQueryString();

        $suppliers = Supplier::currentBusiness()->active()->select('id', 'name')->get();
        $outlets = Outlet::currentBusiness()->where('is_active', true)->select('id', 'name')->get();
        $uoms = Uom::select('id', 'name', 'code')->orderBy('name')->get();
        $business = $request->user()?->business;
        $user = $request->user();
        $purchases->getCollection()->each(function (PurchaseOrder $po) use ($user, $business, $sodService): void {
            $this->appendActionCapabilities($po, $user, $business, $sodService);
        });

        return inertia('Inventory/Purchase/Index', [
            'purchases' => $purchases,
            'suppliers' => $suppliers,
            'outlets' => $outlets,
            'uoms' => $uoms,
            'params' => $filters,
            'supervisionEnabled' => $sodService->isRuleEnabled($business, 'purchase_order_approval'),
            'receiveSodEnabled' => $sodService->isRuleEnabled($business, 'purchase_order_receive'),
            'canViewCost' => $request->user()?->can(PermissionEnum::INVENTORY_VIEW_COST->value) ?? false,
        ]);
    }

    /**
     * Display the specified purchase order detail (On-Demand Loading for PopUp Drawer).
     */
    public function show(Request $request, string $id, PurchasePriceReferenceService $priceReferenceService, InventorySodService $sodService)
    {
        $user = $request->user();
        abort_if(! $user?->can(PermissionEnum::PURCHASE_VIEW->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);

        $purchase = PurchaseOrder::currentBusiness()
            ->with([
                'supplier',
                'outlet',
                'creator:id,name',
                'approver:id,name',
                'rejectedBy:id,name',
                'voidedBy:id,name',
                'items.inventoryItem:id,product_item_id,name,uom_id',
                'items.inventoryItem.productItem:id,sku,barcode',
                'items.inventoryItem.uom:id,name,code',
                'items.uom:id,name,code',
                'goodsReceipts.items.uom:id,name,code',
                'goodsReceipts.items.inventoryItem:id,product_item_id,name,uom_id',
                'goodsReceipts.items.inventoryItem.productItem:id,sku,barcode',
                'goodsReceipts.items.inventoryItem.uom:id,name,code',
                'goodsReceipts.items.purchaseOrderItem',
                'goodsReceipts.items.purchaseReturnItems.purchaseReturn:id,status',
                'goodsReceipts.receiver:id,name',
                'goodsReceipts.voidedBy:id,name',
                'purchaseReturns.items.uom:id,name,code',
                'purchaseReturns.items.inventoryItem:id,product_item_id,name',
                'purchaseReturns.items.inventoryItem.productItem:id,sku',
                'purchaseReturns.creator:id,name',
                'purchaseReturns.voidedBy:id,name',
            ])
            ->findOrFail($id);

        if ($canViewCost && $purchase->items->isNotEmpty()) {
            $refs = $priceReferenceService->getReferencesForItems(
                $user->business_id,
                $purchase->outlet_id,
                $purchase->supplier_id,
                $purchase->items->pluck('inventory_item_id')->all()
            );

            $purchase->items->each(function ($poItem) use ($refs) {
                $poItem->setAttribute('last_purchase_ref', $refs[$poItem->inventory_item_id] ?? null);
            });
        }

        $purchase->setAttribute('can_view_cost', $canViewCost);
        $this->appendActionCapabilities($purchase, $user, $user->business, $sodService);

        return response()->json($purchase);
    }

    /**
     * Search inventory items for purchase order with outlet and supplier awareness.
     */
    public function searchItems(Request $request, PurchasePriceReferenceService $priceReferenceService): JsonResponse
    {
        $user = $request->user();
        $businessId = $user->business_id;
        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $search = $request->get('query') ?: $request->get('search');
        $supplierId = $request->get('supplier_id') ?: null;
        $outletId = $request->get('outlet_id') ?: null;
        $limit = max(1, min(100, (int) $request->input('limit', 50)));

        $query = InventoryItem::query()
            ->where('inventory_items.business_id', $businessId)
            ->joinProductItem()
            ->activeTrackedJoined()
            ->with([
                'uom:id,name,code',
                'productItem:id,product_id,sku,barcode,item_type,track_inventory,uom_id',
                'productItem.uom:id,name,code',
            ]);

        if ($outletId) {
            $query->leftJoin('inventory_balances', function ($join) use ($businessId, $outletId) {
                $join->on('inventory_balances.inventory_item_id', '=', 'inventory_items.id')
                    ->where('inventory_balances.business_id', '=', $businessId)
                    ->where('inventory_balances.outlet_id', '=', $outletId);
            })->addSelect([
                DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock_value'),
            ]);
        }

        $items = $query
            ->when($search, function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->whereLike('inventory_items.name', "%{$search}%")
                        ->orWhereLike('product_items.sku', "%{$search}%")
                        ->orWhereLike('product_items.barcode', "%{$search}%");
                });
            })
            ->when($supplierId, function ($q, $supplierId) {
                $q->withExists(['suppliers as is_supplied' => function ($sub) use ($supplierId) {
                    $sub->where('suppliers.id', $supplierId);
                }]);
            })
            ->limit($limit)
            ->get();

        $refs = $canViewCost && $items->isNotEmpty()
            ? $priceReferenceService->getReferencesForItems(
                $businessId,
                $outletId,
                $supplierId,
                $items->pluck('id')->all()
            )
            : [];

        $items = $items->map(function ($item) use ($outletId, $canViewCost, $refs) {
            $item->current_stock = $outletId ? (float) ($item->current_stock_value ?? 0) : 0;
            unset($item->current_stock_value);

            if ($canViewCost) {
                $item->setAttribute('last_purchase_ref', $refs[$item->id] ?? null);
            }

            return $item;
        });

        return response()->json($items);
    }

    /**
     * Batch fetch last purchase price references when supplier changes in Purchase Form.
     */
    public function lastPrices(Request $request, PurchasePriceReferenceService $priceReferenceService): JsonResponse
    {
        $user = $request->user();
        abort_if(
            ! (
                $user?->can(PermissionEnum::PURCHASE_VIEW->value) ||
                $user?->can(PermissionEnum::PURCHASE_CREATE->value) ||
                $user?->can(PermissionEnum::PURCHASE_CREATE_DIRECT->value) ||
                $user?->can(PermissionEnum::PURCHASE_UPDATE->value)
            ),
            403,
            AuthorizationMessage::CANT_ACCESS_PAGE
        );

        $validated = $request->validate([
            'outlet_id' => ['required', 'uuid'],
            'supplier_id' => ['nullable', 'uuid'],
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => ['required', 'uuid'],
        ]);

        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        if (! $canViewCost) {
            return response()->json([
                'can_view_cost' => false,
                'prices' => [],
            ]);
        }

        $prices = $priceReferenceService->getReferencesForItems(
            $user->business_id,
            $validated['outlet_id'],
            $validated['supplier_id'] ?? null,
            $validated['item_ids']
        );

        return response()->json([
            'can_view_cost' => true,
            'prices' => $prices,
        ]);
    }

    /**
     * Store a newly created purchase order (Draft, Pending Approval, or Ordered).
     */
    public function store(StorePurchaseOrderRequest $request, PurchaseOrderService $service)
    {
        $validated = $request->validated();
        $po = $service->createPO($validated, Auth::user(), 'submit');
        $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::PurchaseOrder);

        $message = match ($po->status) {
            PurchaseOrderStatus::PendingApproval => 'Purchase Order berhasil diajukan dan menunggu persetujuan supervisor.',
            PurchaseOrderStatus::Ordered => 'Purchase Order berhasil dibuat dan diproses menjadi pesanan aktif.',
            default => ResourceMessage::CREATE_SUCCESS,
        };

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            $message
        );
    }

    /**
     * Store a direct purchase (Instant Goods Receipt & Inventory In).
     */
    public function directStore(DirectPurchaseRequest $request, PurchaseOrderService $service)
    {
        $service->directPurchase($request->validated(), Auth::user());
        $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::PurchaseOrder);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Pembelian langsung berhasil disimpan dan stok telah masuk.'
        );
    }

    /**
     * Update the specified purchase order (Draft or Rejected revision).
     */
    public function update(UpdatePurchaseOrderRequest $request, string $id, PurchaseOrderService $service)
    {
        $po = PurchaseOrder::currentBusiness()->findOrFail($id);
        $validated = $request->validated();
        $submitAction = $validated['submit_action'] ?? null;
        $updated = $service->updatePO($po, $validated, Auth::user(), $submitAction);

        $message = match ($updated->status) {
            PurchaseOrderStatus::PendingApproval => 'Perubahan Purchase Order berhasil diajukan untuk persetujuan supervisor.',
            PurchaseOrderStatus::Ordered => 'Perubahan Purchase Order berhasil disimpan dan diproses menjadi pesanan aktif.',
            default => ResourceMessage::UPDATE_SUCCESS,
        };

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            $message
        );
    }

    /**
     * Submit a draft or rejected purchase order for approval (or directly order in flexible mode).
     */
    public function submit(string $id, PurchaseOrderService $service, InventorySodService $sodService)
    {
        $user = Auth::user();
        $po = PurchaseOrder::currentBusiness()->findOrFail($id);

        if ($po->status === PurchaseOrderStatus::Rejected) {
            $sodService->assertCanEditRejectedDocument(
                $user,
                $po->created_by,
                PermissionEnum::PURCHASE_CREATE,
                PermissionEnum::PURCHASE_UPDATE,
                $user->business,
            );
        } else {
            abort_if(
                ! ($user?->can(PermissionEnum::PURCHASE_UPDATE->value) || $user?->can(PermissionEnum::PURCHASE_CREATE->value)),
                403,
                AuthorizationMessage::CANT_ACCESS_PAGE
            );
        }

        $updated = $service->submitForApproval($po, $user);

        $message = $updated->status === PurchaseOrderStatus::PendingApproval
            ? 'Purchase Order berhasil diajukan untuk persetujuan supervisor.'
            : 'Purchase Order berhasil diproses menjadi pesanan aktif.';

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            $message
        );
    }

    /**
     * Approve a pending purchase order (2-Step Verification & SoD).
     */
    public function approve(string $id, PurchaseOrderService $service)
    {
        abort_if(! Auth::user()?->can(PermissionEnum::PURCHASE_VALIDATE->value), 403, 'Kamu tidak memiliki wewenang supervisi untuk menyetujui Purchase Order ini.');

        $po = PurchaseOrder::currentBusiness()->findOrFail($id);

        try {
            $service->approve($po, Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Purchase Order berhasil disetujui dan berstatus Dipesan.'
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Reject a pending purchase order with a reason (2-Step Verification & SoD).
     */
    public function reject(RejectPurchaseOrderRequest $request, string $id, PurchaseOrderService $service)
    {
        $po = PurchaseOrder::currentBusiness()->findOrFail($id);

        try {
            $service->reject($po, Auth::user(), $request->validated('reason'));

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Pengajuan Purchase Order telah ditolak.'
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Mark the purchase order as ordered.
     */
    public function order(string $id, PurchaseOrderService $service, InventorySodService $sodService)
    {
        $business = Auth::user()?->business;

        if ($sodService->isSupervisionEnabled($business)) {
            abort_if(! Auth::user()?->can(PermissionEnum::PURCHASE_VALIDATE->value), 403, 'Kamu tidak memiliki wewenang supervisi untuk memvalidasi Purchase Order ini.');
        } else {
            abort_if(! Auth::user()?->can(PermissionEnum::PURCHASE_UPDATE->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);
        }

        $po = PurchaseOrder::currentBusiness()->findOrFail($id);

        try {
            $service->markAsOrdered($po, Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Purchase Order berhasil diproses menjadi pesanan.'
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Cancel an ordered or pending purchase order.
     */
    public function cancel(string $id, PurchaseOrderService $service)
    {
        abort_if(! Auth::user()?->can(PermissionEnum::PURCHASE_DELETE->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

        $po = PurchaseOrder::currentBusiness()->findOrFail($id);
        $service->cancel($po, Auth::user());

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Purchase Order berhasil dibatalkan.'
        );
    }

    /**
     * Remove the specified draft or rejected purchase order.
     */
    public function destroy(string $id, InventorySodService $sodService)
    {
        $user = Auth::user();
        $po = PurchaseOrder::currentBusiness()->findOrFail($id);

        if ($po->status === PurchaseOrderStatus::Rejected) {
            $sodService->assertCanDeleteRejectedDocument(
                $user,
                $po->created_by,
                PermissionEnum::PURCHASE_CREATE,
                PermissionEnum::PURCHASE_DELETE,
                $user->business,
            );
        } elseif ($po->status === PurchaseOrderStatus::Draft) {
            abort_if(! $user?->can(PermissionEnum::PURCHASE_DELETE->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);
        } else {
            abort_if(! $user?->can(PermissionEnum::PURCHASE_DELETE->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

            return redirect()->back()->with(
                FlashDataVariable::FAILED->value,
                'Hanya pesanan berstatus draf atau ditolak yang dapat dihapus.'
            );
        }

        $po->delete();

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            ResourceMessage::DELETE_SUCCESS
        );
    }

    private function appendActionCapabilities(PurchaseOrder $po, $user, $business, InventorySodService $sodService): void
    {
        $canEdit = match ($po->status) {
            PurchaseOrderStatus::Draft => (bool) ($user?->is_root_user || $user?->can(PermissionEnum::PURCHASE_UPDATE->value)),
            PurchaseOrderStatus::Rejected => $user !== null && $sodService->canEditRejectedDocument(
                $user,
                $po->created_by,
                PermissionEnum::PURCHASE_CREATE,
                PermissionEnum::PURCHASE_UPDATE,
                $business,
            ),
            default => false,
        };

        $canDelete = match ($po->status) {
            PurchaseOrderStatus::Draft => (bool) ($user?->is_root_user || $user?->can(PermissionEnum::PURCHASE_DELETE->value)),
            PurchaseOrderStatus::Rejected => $user !== null && $sodService->canDeleteRejectedDocument(
                $user,
                $po->created_by,
                PermissionEnum::PURCHASE_CREATE,
                PermissionEnum::PURCHASE_DELETE,
                $business,
            ),
            default => false,
        };

        $canApprove = $user !== null
            && $po->status === PurchaseOrderStatus::PendingApproval
            && $sodService->canApproveDocument(
                $business,
                'purchase_order_approval',
                $po->created_by,
                $user,
                PermissionEnum::PURCHASE_VALIDATE,
            );

        $canReceive = $user !== null
            && in_array($po->status, [PurchaseOrderStatus::Ordered, PurchaseOrderStatus::PartialReceived], true)
            && $sodService->canReceiveDocument(
                $business,
                'purchase_order_receive',
                [$po->created_by],
                $user,
                PermissionEnum::PURCHASE_UPDATE,
            );

        $po->setAttribute('can_edit', $canEdit);
        $po->setAttribute('can_delete', $canDelete);
        $po->setAttribute('can_approve', $canApprove);
        $po->setAttribute('can_reject', $canApprove);
        $po->setAttribute('can_receive', $canReceive);
    }

    /**
     * Receive items for the purchase order (Full or Partial delivery).
     */
    public function receive(ReceivePurchaseOrderRequest $request, string $id, GoodsReceiptService $service)
    {
        $po = PurchaseOrder::currentBusiness()->findOrFail($id);

        try {
            $service->createReceipt($po, $request->validated(), Auth::user());

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Penerimaan barang berhasil dicatat.'
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Void an entire purchase order and reverse all its stock receipts.
     */
    public function void(Request $request, string $id, PurchaseOrderService $service)
    {
        abort_if(! Auth::user()?->can(PermissionEnum::PURCHASE_DELETE->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

        $po = PurchaseOrder::currentBusiness()->findOrFail($id);

        try {
            $service->void($po, Auth::user(), $request->input('reason'));

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Pembelian berhasil dibatalkan (void) dan seluruh stok telah disesuaikan.'
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Void a specific goods receipt document and reverse its stock.
     */
    public function voidReceipt(Request $request, string $receiptId, GoodsReceiptService $service)
    {
        abort_if(! Auth::user()?->can(PermissionEnum::PURCHASE_DELETE->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

        $receipt = GoodsReceipt::currentBusiness()->findOrFail($receiptId);

        try {
            $service->voidReceipt($receipt, Auth::user(), $request->input('reason'));

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Penerimaan barang berhasil dibatalkan dan stok telah disesuaikan.'
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Store a purchase return to supplier and deduct inventory.
     */
    public function returnStore(StorePurchaseReturnRequest $request, PurchaseReturnService $service)
    {
        $service->createReturn($request->validated(), Auth::user());
        $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::PurchaseReturn);

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Retur pembelian berhasil dicatat dan stok telah dikurangi.'
        );
    }

    /**
     * Void a specific purchase return and restore inventory.
     */
    public function voidReturn(Request $request, string $returnId, PurchaseReturnService $service)
    {
        abort_if(! Auth::user()?->can(PermissionEnum::PURCHASE_DELETE->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

        $return = PurchaseReturn::currentBusiness()->findOrFail($returnId);

        try {
            $service->voidReturn($return, Auth::user(), $request->input('reason'));

            return redirect()->back()->with(
                FlashDataVariable::SUCCESS->value,
                'Retur pembelian berhasil dibatalkan dan stok telah dikembalikan.'
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    /**
     * Download PDF format for the purchase order.
     */
    public function pdf(Request $request, string $id)
    {
        abort_if(! $request->user()?->can(PermissionEnum::PURCHASE_VIEW->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

        $po = PurchaseOrder::currentBusiness()
            ->with(['supplier', 'outlet', 'items.inventoryItem.uom', 'items.uom'])
            ->findOrFail($id);

        $business = $request->user()->business;

        $pdf = Pdf::loadView('pdf.purchase-order', [
            'po' => $po,
            'business' => $business,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('PO-'.$po->po_number.'.pdf');
    }

    /**
     * Download PDF format for the goods receipt slip.
     */
    public function receiptPdf(Request $request, string $receiptId)
    {
        abort_if(! $request->user()?->can(PermissionEnum::PURCHASE_VIEW->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

        $receipt = GoodsReceipt::currentBusiness()
            ->with(['purchaseOrder.supplier', 'outlet', 'receiver', 'items.inventoryItem.uom', 'items.uom'])
            ->findOrFail($receiptId);

        $business = $request->user()->business;

        $pdf = Pdf::loadView('pdf.goods-receipt', [
            'receipt' => $receipt,
            'business' => $business,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('GR-'.$receipt->receipt_number.'.pdf');
    }

    /**
     * Download PDF format for the purchase return slip.
     */
    public function returnPdf(Request $request, string $returnId)
    {
        abort_if(! $request->user()?->can(PermissionEnum::PURCHASE_VIEW->value), 403, AuthorizationMessage::CANT_ACCESS_PAGE);

        $return = PurchaseReturn::currentBusiness()
            ->with(['supplier', 'outlet', 'creator', 'items.inventoryItem.uom', 'items.uom'])
            ->findOrFail($returnId);

        $business = $request->user()->business;

        $pdf = Pdf::loadView('pdf.purchase-return', [
            'return' => $return,
            'business' => $business,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('PR-'.$return->return_number.'.pdf');
    }

    /**
     * Trigger asynchronous CSV export for purchase orders.
     */
    public function exportCsv(GetPurchaseOrderRequest $request)
    {
        ExportPurchaseOrderJob::dispatch(
            Auth::user(),
            Auth::user()->business_id,
            $request->validated()
        );

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Ekspor pembelian (CSV) sedang diproses di latar belakang. Notifikasi akan masuk jika sudah selesai.'
        );
    }
}
