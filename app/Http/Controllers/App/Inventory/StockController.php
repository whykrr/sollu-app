<?php

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Jobs\Inventory\ExportStockJob;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\ProductCategory;
use App\Models\Outlet;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class StockController extends Controller
{
    /**
     * Whitelist sortable columns mapped from frontend fields to SQL columns.
     *
     * @var array<string, string>
     */
    protected const SORTABLE_COLUMNS = [
        'item_name' => 'product_items.name',
        'product_items.name' => 'product_items.name',
        'inventory_items.name' => 'product_items.name',
        'name' => 'product_items.name',
        'current_stock' => 'inventory_balances.current_stock',
        'minimum_stock' => 'inventory_balances.minimum_stock',
        'updated_at' => 'inventory_balances.updated_at',
    ];

    /**
     * Display a listing of the resource.
     * Shows current stock position per item, per outlet.
     */
    public function index(Request $request)
    {
        $businessId = Auth::user()->business_id;
        $outletId = SelectedOutlet::resolveEffectiveOutletId($request->user(), $request->get('outlet_id') ?: $request->get('outlet'));

        $activeTrackedBase = InventoryBalance::query()
            ->where('inventory_balances.business_id', $businessId)
            ->when($outletId, fn ($q) => $q->where('inventory_balances.outlet_id', $outletId))
            ->join('inventory_items', 'inventory_balances.inventory_item_id', '=', 'inventory_items.id')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->where('inventory_items.is_active', true)
            ->where('product_items.track_inventory', true);

        // Summary Card
        $summary = [
            'total_item' => $outletId
                ? (clone $activeTrackedBase)->count()
                : InventoryItem::where('business_id', $businessId)
                    ->where('is_active', true)
                    ->whereHas('productItem', fn ($q) => $q->where('track_inventory', true))
                    ->count(),
            'total_nilai_stok' => (int) (clone $activeTrackedBase)->sum('inventory_balances.total_value'),
            'stok_menipis' => (clone $activeTrackedBase)
                ->whereRaw('inventory_balances.current_stock > 0')
                ->whereRaw('inventory_balances.current_stock <= inventory_balances.minimum_stock')
                ->count(),
            'stok_habis' => (clone $activeTrackedBase)
                ->where('inventory_balances.current_stock', '<=', 0)
                ->count(),
        ];

        [$requestedSort, $sortColumn, $direction] = $this->resolveSort($request);
        $perPage = max(1, min(100, (int) ($request->get('per_page') ?: $request->get('perpage', 20))));

        $stocks = $this->buildStockQuery($businessId, $outletId, $request)
            ->selectRaw('inventory_balances.current_stock <= inventory_balances.minimum_stock as is_low_stock')
            ->orderBy($sortColumn, $direction)
            ->paginate($perPage)
            ->withQueryString()
            ->through(function ($item) {
                $item->minimum_stock_formatted = $item->formatQuantity($item->minimum_stock);

                return $item;
            });

        $categories = ProductCategory::currentBusiness()
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        return inertia('Inventory/Stock/Index', [
            'stocks' => $stocks,
            'categories' => $categories,
            'summary' => $summary,
            'filters' => [
                ...$request->only(['search', 'outlet_id', 'item_type', 'category_id', 'stock_status', 'is_active_only', 'in_stock_only']),
                'sort' => $requestedSort,
                'direction' => $direction,
            ],
        ]);
    }

    /**
     * Detail API: Get item header, movements, and chart data
     */
    public function show(Request $request, $id)
    {
        $businessId = Auth::user()->business_id;

        $balance = InventoryBalance::where('business_id', $businessId)
            ->where('id', $id)
            ->firstOrFail();

        $item = InventoryItem::where('business_id', $businessId)
            ->with(['uom', 'product.category'])
            ->findOrFail($balance->inventory_item_id);

        // Movements for the specific outlet (latest 50)
        $movements = InventoryMovement::where('business_id', $businessId)
            ->where('inventory_item_id', $balance->inventory_item_id)
            ->where('outlet_id', $balance->outlet_id)
            ->with(['outlet', 'creator', 'reference'])
            ->orderByDesc('created_at')
            ->take(50)
            ->get();

        // Chart Data for the last 30 days
        $thirtyDaysAgo = now()->subDays(30);
        $chartMovements = InventoryMovement::where('business_id', $businessId)
            ->where('inventory_item_id', $balance->inventory_item_id)
            ->where('outlet_id', $balance->outlet_id)
            ->where('created_at', '>=', $thirtyDaysAgo)
            ->orderBy('created_at')
            ->get();

        $dailyData = $chartMovements->groupBy(function ($m) {
            return $m->created_at->format('Y-m-d');
        })->map(function ($dayMovements) {
            return $dayMovements->sum('qty_change');
        });

        $labels = [];
        $data = [];
        for ($i = 30; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $labels[] = $date;
            $data[] = $dailyData->get($date, 0);
        }

        return response()->json([
            'item' => $item,
            'current_balance' => $balance,
            'movements' => $movements,
            'chart' => [
                'labels' => $labels,
                'data' => $data,
            ],
        ]);
    }

    public function updateMinimumStock(Request $request, $id)
    {
        $balance = InventoryBalance::where('business_id', Auth::user()->business_id)
            ->findOrFail($id);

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
    public function toggleTracking(Request $request, $id)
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

        DB::transaction(function () use ($item, $newActiveState) {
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

    public function exportPdf(Request $request, $id)
    {
        $businessId = Auth::user()->business_id;

        $balance = InventoryBalance::where('business_id', $businessId)
            ->findOrFail($id);

        $item = InventoryItem::where('business_id', $businessId)
            ->with(['uom', 'product.category'])
            ->findOrFail($balance->inventory_item_id);

        $outlet = Outlet::where('business_id', $businessId)->findOrFail($balance->outlet_id);

        $thirtyDaysAgo = now()->subDays(30);
        $movements = InventoryMovement::where('business_id', $businessId)
            ->where('inventory_item_id', $balance->inventory_item_id)
            ->where('outlet_id', $balance->outlet_id)
            ->where('created_at', '>=', $thirtyDaysAgo)
            ->with(['creator', 'reference'])
            ->orderByDesc('created_at')
            ->get();

        $pdf = Pdf::loadView('pdf.inventory.stock-movements', [
            'item' => $item,
            'outlet' => $outlet,
            'movements' => $movements,
            'business' => Auth::user()->business,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('Riwayat_Mutasi_'.$item->sku.'_'.now()->format('Ymd').'.pdf');
    }

    public function exportCsv(Request $request)
    {
        $filters = $request->all();
        $filters['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId(
            $request->user(),
            $request->get('outlet_id') ?: $request->get('outlet')
        );

        ExportStockJob::dispatch(
            Auth::user(),
            Auth::user()->business_id,
            $filters
        );

        return redirect()->back()->with('success', 'Ekspor daftar barang (CSV) sedang diproses di latar belakang. Notifikasi akan masuk jika sudah selesai.');
    }

    public function exportPdfList(Request $request)
    {
        $businessId = Auth::user()->business_id;
        $outletId = SelectedOutlet::resolveEffectiveOutletId($request->user(), $request->get('outlet_id') ?: $request->get('outlet'));

        [, $sortColumn, $direction] = $this->resolveSort($request);

        $stocks = $this->buildStockQuery($businessId, $outletId, $request)
            ->orderBy($sortColumn, $direction)
            ->limit(1000)
            ->get();

        $outlet = $outletId ? Outlet::where('business_id', $businessId)->find($outletId) : null;

        $pdf = Pdf::loadView('pdf.inventory.stock-list', [
            'stocks' => $stocks,
            'business' => Auth::user()->business,
            'outlet' => $outlet,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('Laporan_Barang_Inventori_'.now()->format('Ymd_His').'.pdf');
    }

    /**
     * Build filtered inventory balance query shared by index and PDF list export.
     */
    protected function buildStockQuery(string $businessId, ?string $outletId, Request $request): Builder
    {
        $stockQuery = InventoryBalance::query()
            ->where('inventory_balances.business_id', $businessId)
            ->join('inventory_items', 'inventory_balances.inventory_item_id', '=', 'inventory_items.id')
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('uoms', 'inventory_items.uom_id', '=', 'uoms.id')
            ->leftJoin('products', 'product_items.product_id', '=', 'products.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->join('outlets', 'inventory_balances.outlet_id', '=', 'outlets.id')
            ->select([
                'inventory_balances.id',
                'inventory_balances.outlet_id',
                'inventory_balances.inventory_item_id',
                'inventory_balances.current_stock',
                'inventory_balances.minimum_stock',
                DB::raw('COALESCE(inventory_items.name, product_items.name) as item_name'),
                'product_items.item_type',
                'product_items.sku',
                'inventory_items.is_active',
                'product_items.track_inventory',
                'uoms.code as uom',
                'outlets.name as outlet_name',
                'product_categories.name as category_name',
                'inventory_balances.updated_at',
            ]);

        if ($outletId) {
            $stockQuery->where('inventory_balances.outlet_id', $outletId);
        }

        if ($search = $request->get('search')) {
            $stockQuery->where(function ($q) use ($search) {
                $q->whereLike('inventory_items.name', "%{$search}%")
                    ->orWhereLike('product_items.name', "%{$search}%")
                    ->orWhereLike('product_items.sku', "%{$search}%")
                    ->orWhereLike('product_items.barcode', "%{$search}%");
            });
        }

        if ($itemType = $request->get('item_type')) {
            $stockQuery->where('product_items.item_type', $itemType);
        }

        if ($categoryId = $request->get('category_id')) {
            $stockQuery->where('products.product_category_id', $categoryId);
        }

        if ($status = $request->get('stock_status')) {
            if ($status === 'aman') {
                $stockQuery->whereRaw('inventory_balances.current_stock > inventory_balances.minimum_stock');
            } elseif ($status === 'menipis') {
                $stockQuery->whereRaw('inventory_balances.current_stock > 0')
                    ->whereRaw('inventory_balances.current_stock <= inventory_balances.minimum_stock');
            } elseif ($status === 'habis') {
                $stockQuery->where('inventory_balances.current_stock', '<=', 0);
            }
        }

        if ($request->boolean('is_active_only')) {
            $stockQuery->where('inventory_items.is_active', true);
        }

        if ($request->boolean('in_stock_only')) {
            $stockQuery->where('inventory_balances.current_stock', '>', 0);
        }

        return $stockQuery;
    }

    /**
     * Resolve whitelisted sort column and direction from request.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function resolveSort(Request $request): array
    {
        $requestedSort = (string) $request->get('sort', 'item_name');
        $sortColumn = self::SORTABLE_COLUMNS[$requestedSort] ?? 'product_items.name';
        $normalizedSort = array_key_exists($requestedSort, self::SORTABLE_COLUMNS) ? $requestedSort : 'item_name';
        $direction = in_array(strtolower((string) $request->get('direction', 'asc')), ['asc', 'desc'], true)
            ? strtolower((string) $request->get('direction', 'asc'))
            : 'asc';

        return [$normalizedSort, $sortColumn, $direction];
    }
}
