<?php

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\PermissionEnum;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Jobs\Inventory\ExportStockJob;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Master\ProductCategory;
use App\Models\Outlet;
use App\Services\App\Inventory\MovementReferenceResolver;
use App\Services\App\Inventory\StockQueryService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class StockController extends Controller
{
    public function __construct(
        private readonly StockQueryService $stockQuery,
        private readonly MovementReferenceResolver $referenceResolver,
    ) {}

    /**
     * Display a listing of inventory items (grouped across outlets in multi-outlet mode,
     * or per-outlet when a single outlet is active/filtered).
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $businessId = $user->business_id;
        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);

        $effectiveOutletId = SelectedOutlet::resolveEffectiveOutletId(
            $user,
            $request->get('outlet_id') ?: $request->get('outlet')
        );
        $accessibleOutletIds = $this->stockQuery->resolveAccessibleOutletIds($user, $effectiveOutletId);
        $isMultiOutletMode = $this->stockQuery->isMultiOutletMode($effectiveOutletId, $accessibleOutletIds);

        $summary = $this->stockQuery->getSummary(
            $businessId,
            $accessibleOutletIds,
            $isMultiOutletMode,
            $canViewCost
        );

        [$requestedSort, , $direction] = $this->stockQuery->resolveSort($request, $canViewCost, $isMultiOutletMode);
        $perPage = max(1, min(100, (int) ($request->get('per_page') ?: $request->get('perpage', 20))));

        $stocks = $this->stockQuery->paginateStocks(
            $businessId,
            $accessibleOutletIds,
            $isMultiOutletMode,
            $request,
            $canViewCost,
            $perPage
        );

        $categories = ProductCategory::currentBusiness()
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        return inertia('Inventory/Stock/Index', [
            'stocks' => $stocks,
            'categories' => $categories,
            'summary' => $summary,
            'canViewCost' => $canViewCost,
            'isMultiOutletMode' => $isMultiOutletMode,
            'filters' => [
                ...$request->only(['search', 'outlet_id', 'item_type', 'category_id', 'stock_status', 'tracking_status']),
                'sort' => $requestedSort,
                'direction' => $direction,
            ],
        ]);
    }

    /**
     * Detail API: Get item header, accessible per-outlet balances, and first page of movements.
     */
    public function show(Request $request, string $id)
    {
        $user = $request->user();
        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $requestedOutletId = $request->get('outlet_id') ?: $request->get('outlet');
        $perPage = max(5, min(50, (int) $request->get('per_page', 15)));

        $detail = $this->stockQuery->getItemDetail(
            $user,
            $id,
            is_string($requestedOutletId) ? $requestedOutletId : null,
            $canViewCost
        );

        $movements = $detail['active_outlet_id']
            ? $this->stockQuery->paginateMovements(
                $user,
                $detail['item']['id'],
                $detail['active_outlet_id'],
                $canViewCost,
                $perPage
            )
            : [
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $perPage,
                'total' => 0,
                'from' => null,
                'to' => null,
            ];

        return response()->json([
            'item' => $detail['item'],
            'outlets' => $detail['outlets'],
            'current_balance' => $detail['current_balance'],
            'active_outlet_id' => $detail['active_outlet_id'],
            'total_stock' => $detail['total_stock'],
            'total_stock_formatted' => $detail['total_stock_formatted'],
            'total_value' => $detail['total_value'],
            'movements' => $movements,
            'can_view_cost' => $canViewCost,
        ]);
    }

    /**
     * Paginated movement history API for switching outlet tabs or pages in Detail PopUp.
     */
    public function movements(Request $request, string $id)
    {
        $user = $request->user();
        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $perPage = max(5, min(50, (int) $request->get('per_page', 15)));

        $outletId = (string) ($request->get('outlet_id') ?: SelectedOutlet::make($user)->currentId() ?: '');
        if ($outletId === '') {
            abort(422, 'Outlet harus dipilih.');
        }

        $inventoryItemId = $this->stockQuery->resolveInventoryItemId($user->business_id, $id);

        return response()->json(
            $this->stockQuery->paginateMovements(
                $user,
                $inventoryItemId,
                $outletId,
                $canViewCost,
                $perPage
            )
        );
    }

    public function updateMinimumStock(Request $request, string $id)
    {
        $user = $request->user();
        $balance = InventoryBalance::where('business_id', $user->business_id)
            ->findOrFail($id);

        $accessibleOutletIds = $this->stockQuery->resolveAccessibleOutletIds($user, null);
        if (! in_array($balance->outlet_id, $accessibleOutletIds, true)) {
            abort(403, 'Anda tidak memiliki akses ke outlet ini.');
        }

        $validated = $request->validate([
            'minimum_stock' => 'required|numeric|min:0',
        ]);

        $balance->update([
            'minimum_stock' => (float) $validated['minimum_stock'],
        ]);

        return response()->json([
            'message' => 'Minimum stok berhasil diperbarui.',
            'minimum_stock' => (float) $balance->minimum_stock,
            'minimum_stock_formatted' => $balance->minimum_stock_formatted,
        ]);
    }

    /**
     * Toggle or reactivate inventory tracking for an item.
     */
    public function toggleTracking(Request $request, string $id)
    {
        $businessId = Auth::user()->business_id;

        // $id can be an InventoryBalance ID or InventoryItem ID
        $balance = InventoryBalance::where('business_id', $businessId)->find($id);
        if ($balance) {
            $item = InventoryItem::where('business_id', $businessId)
                ->with(['productItem.product'])
                ->findOrFail($balance->inventory_item_id);
        } else {
            $item = InventoryItem::where('business_id', $businessId)
                ->with(['productItem.product'])
                ->findOrFail($id);
        }

        $newActiveState = $request->has('is_active')
            ? $request->boolean('is_active')
            : true;

        DB::transaction(function () use ($item, $newActiveState): void {
            $item->update(['is_active' => $newActiveState]);

            $productItem = $item->productItem;
            if ($productItem) {
                $productItem->update(['track_inventory' => $newActiveState]);

                $product = $productItem->product;
                if ($product && ! $product->has_variants) {
                    $product->update(['track_inventory' => $newActiveState]);
                }
            }
        });

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Status pelacakan stok berhasil diperbarui.',
                'is_active' => (bool) $item->fresh()->is_active,
            ]);
        }

        return redirect()->back()->with(
            FlashDataVariable::SUCCESS->value,
            'Status pelacakan stok berhasil diperbarui.'
        );
    }

    public function exportPdf(Request $request, string $id)
    {
        $user = $request->user();
        $businessId = $user->business_id;
        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $accessibleOutletIds = $this->stockQuery->resolveAccessibleOutletIds($user, null);

        $balanceColumns = ['id', 'business_id', 'outlet_id', 'inventory_item_id', 'current_stock', 'minimum_stock'];
        if ($canViewCost) {
            array_push($balanceColumns, 'average_cost', 'last_purchase_cost', 'last_purchased_at', 'total_value');
        }

        $balance = InventoryBalance::where('business_id', $businessId)
            ->select($balanceColumns)
            ->find($id);

        if (! $balance) {
            $requestedOutletId = $request->get('outlet_id') ?: SelectedOutlet::make($user)->currentId();
            $balanceQuery = InventoryBalance::where('business_id', $businessId)
                ->where('inventory_item_id', $id)
                ->whereIn('outlet_id', $accessibleOutletIds)
                ->select($balanceColumns);

            if ($requestedOutletId) {
                $balanceQuery->where('outlet_id', $requestedOutletId);
            }

            $balance = $balanceQuery->firstOrFail();
        } elseif (! in_array($balance->outlet_id, $accessibleOutletIds, true)) {
            abort(403, 'Anda tidak memiliki akses ke outlet ini.');
        }

        $item = InventoryItem::without(['productItem'])
            ->where('business_id', $businessId)
            ->with(['uom:id,name,code', 'productItem:id,product_id,name,sku,barcode,item_type', 'productItem.product:id,product_category_id', 'productItem.product.category:id,name'])
            ->findOrFail($balance->inventory_item_id);

        $outlet = Outlet::where('business_id', $businessId)->findOrFail($balance->outlet_id);

        $movementColumns = [
            'inventory_movements.id',
            'inventory_movements.business_id',
            'inventory_movements.outlet_id',
            'inventory_movements.inventory_item_id',
            'inventory_movements.movement_type',
            'inventory_movements.qty_change',
            'inventory_movements.stock_before',
            'inventory_movements.stock_after',
            'inventory_movements.description',
            'inventory_movements.reference_id',
            'inventory_movements.reference_type',
            'inventory_movements.created_by',
            'inventory_movements.created_at',
            'users.name as creator_name',
        ];
        if ($canViewCost) {
            array_push($movementColumns, 'inventory_movements.unit_cost', 'inventory_movements.total_cost');
        }

        $thirtyDaysAgo = now()->subDays(30);
        $movements = DB::table('inventory_movements')
            ->leftJoin('users', 'inventory_movements.created_by', '=', 'users.id')
            ->where('inventory_movements.business_id', $businessId)
            ->where('inventory_movements.inventory_item_id', $balance->inventory_item_id)
            ->where('inventory_movements.outlet_id', $balance->outlet_id)
            ->where('inventory_movements.created_at', '>=', $thirtyDaysAgo)
            ->orderByDesc('inventory_movements.created_at')
            ->orderByDesc('inventory_movements.id')
            ->get($movementColumns);

        $sourceDocuments = $this->referenceResolver->resolve($movements, $businessId);

        $pdf = Pdf::loadView('pdf.inventory.stock-movements', [
            'item' => $item,
            'balance' => $balance,
            'outlet' => $outlet,
            'movements' => $movements,
            'sourceDocuments' => $sourceDocuments,
            'business' => $user->business,
            'canViewCost' => $canViewCost,
        ])->setPaper('a4', 'portrait');

        $skuLabel = $item->productItem?->sku ?: $item->id;

        return $pdf->download('Riwayat_Mutasi_'.$skuLabel.'_'.now()->format('Ymd').'.pdf');
    }

    public function exportCsv(Request $request)
    {
        $user = $request->user();
        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $effectiveOutletId = SelectedOutlet::resolveEffectiveOutletId(
            $user,
            $request->get('outlet_id') ?: $request->get('outlet')
        );
        $accessibleOutletIds = $this->stockQuery->resolveAccessibleOutletIds($user, $effectiveOutletId);

        $filters = $request->all();
        $filters['outlet_id'] = $effectiveOutletId;
        $filters['accessible_outlet_ids'] = $accessibleOutletIds;

        ExportStockJob::dispatch(
            $user,
            $user->business_id,
            $filters,
            $canViewCost
        );

        return redirect()->back()->with('success', 'Ekspor daftar barang (CSV) sedang diproses di latar belakang. Notifikasi akan masuk jika sudah selesai.');
    }

    public function exportPdfList(Request $request)
    {
        $user = $request->user();
        $businessId = $user->business_id;
        $canViewCost = $user->can(PermissionEnum::INVENTORY_VIEW_COST->value);
        $effectiveOutletId = SelectedOutlet::resolveEffectiveOutletId(
            $user,
            $request->get('outlet_id') ?: $request->get('outlet')
        );
        $accessibleOutletIds = $this->stockQuery->resolveAccessibleOutletIds($user, $effectiveOutletId);
        $isMultiOutletMode = $this->stockQuery->isMultiOutletMode($effectiveOutletId, $accessibleOutletIds);

        $stocks = $this->stockQuery->getStocksForPdfList(
            $businessId,
            $accessibleOutletIds,
            $isMultiOutletMode,
            $request,
            $canViewCost
        );

        $outlet = $effectiveOutletId ? Outlet::where('business_id', $businessId)->find($effectiveOutletId) : null;

        $pdf = Pdf::loadView('pdf.inventory.stock-list', [
            'stocks' => $stocks,
            'business' => $user->business,
            'outlet' => $outlet,
            'canViewCost' => $canViewCost,
            'isMultiOutletMode' => $isMultiOutletMode,
        ])->setPaper('a4', $canViewCost ? 'landscape' : 'portrait');

        return $pdf->download('Laporan_Barang_Inventori_'.now()->format('Ymd_His').'.pdf');
    }
}
