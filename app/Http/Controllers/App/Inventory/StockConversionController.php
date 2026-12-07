<?php

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Enums\StockConversionStatus;
use App\Helpers\SelectedOutlet;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Conversion\IndexStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\ReceiveStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\RejectStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\StoreStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\UpdateStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\VoidStockConversionRequest;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversion;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockConversionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class StockConversionController extends Controller
{
    public function __construct(
        protected StockConversionService $conversionService
    ) {}

    public function index(IndexStockConversionRequest $request, InventorySodService $sodService)
    {
        $user = Auth::user();
        $business = $user->business;
        $businessId = $user->business_id;

        $sort = $request->input('sort', 'created_at');
        $direction = $request->input('direction', 'desc');

        $dateRange = DatePresetEnum::resolveRange(
            $request->input('preset'),
            $request->input('date_from'),
            $request->input('date_to')
        );

        $filterData = array_merge(
            $request->only(['search', 'status', 'conversion_mode', 'scope', 'conversion_type', 'outlet_id']),
            [
                'preset' => $dateRange['preset'],
                'date_from' => $dateRange['start_date'],
                'date_to' => $dateRange['end_date'],
            ]
        );
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filterData['outlet_id'] ?? null);

        $conversions = StockConversion::query()
            ->where('business_id', $businessId)
            ->with(['fromOutlet:id,name', 'toOutlet:id,name', 'creator:id,name', 'approver:id,name', 'receiver:id,name'])
            ->withCount('items')
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate($request->input('per_page', 20))
            ->withQueryString();

        $params = array_merge($filterData, [
            'sort' => $sort,
            'direction' => $direction,
        ]);

        $requiresSupervision = ! $sodService->canBypass($business, $user)
            && $sodService->isSupervisionEnabledFor($business, 'stock_conversion');

        $activeOutletsCount = $business?->outlets()->where('is_active', true)->count() ?? 0;
        $conversionSettings = $business?->getInventoryConversionSettings() ?? [
            'workflow_mode' => 'direct',
            'allow_cross_outlet' => false,
            'show_hpp' => true,
        ];

        return inertia('Inventory/Conversion/Index', [
            'conversions' => $conversions,
            'filters' => $params,
            'params' => $params,
            'requiresSupervision' => $requiresSupervision,
            'conversionSettings' => $conversionSettings,
            'allowCrossOutletConversion' => (bool) ($conversionSettings['allow_cross_outlet'] ?? false) && $activeOutletsCount > 1,
            'canViewHpp' => $business ? $business->canUserViewConversionHpp($user) : false,
        ]);
    }

    /**
     * Search inventory items for source/target picker with strict outlet catalog filtering.
     */
    public function searchItems(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_VIEW->value);

        $user = Auth::user();
        $businessId = $user->business_id;
        $canViewHpp = $user->business?->canUserViewConversionHpp($user) ?? false;
        $outletId = (string) $request->input('outlet_id', '');
        $role = (string) $request->input('role', 'source'); // source | target | all
        $search = trim((string) ($request->input('query') ?? $request->input('search', '')));
        $limit = max(1, min(50, (int) $request->input('limit', 15)));
        $excludeId = $request->input('exclude_id');

        $query = InventoryItem::query()
            ->where('inventory_items.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('products', 'product_items.product_id', '=', 'products.id')
            ->leftJoin('uoms', 'inventory_items.uom_id', '=', 'uoms.id')
            ->where('product_items.track_inventory', true)
            ->whereNull('product_items.deleted_at');

        if ($excludeId) {
            $query->where('inventory_items.id', '!=', $excludeId);
        }

        if ($outletId !== '' && $role === 'target') {
            $query->where(function ($q) use ($outletId) {
                $q->where('product_items.item_type', 'raw_material')
                    ->orWhereExists(function ($sub) use ($outletId) {
                        $sub->select(DB::raw(1))
                            ->from('outlet_product')
                            ->whereColumn('outlet_product.product_id', 'product_items.product_id')
                            ->where('outlet_product.outlet_id', $outletId)
                            ->where('outlet_product.is_enabled', true);
                    });
            });
        } elseif ($outletId !== '' && $role === 'source') {
            $query->where(function ($q) use ($outletId) {
                $q->where('product_items.item_type', 'raw_material')
                    ->orWhereExists(function ($sub) use ($outletId) {
                        $sub->select(DB::raw(1))
                            ->from('outlet_product')
                            ->whereColumn('outlet_product.product_id', 'product_items.product_id')
                            ->where('outlet_product.outlet_id', $outletId)
                            ->where('outlet_product.is_enabled', true);
                    })
                    ->orWhereExists(function ($sub) use ($outletId) {
                        $sub->select(DB::raw(1))
                            ->from('inventory_balances')
                            ->whereColumn('inventory_balances.inventory_item_id', 'inventory_items.id')
                            ->where('inventory_balances.outlet_id', $outletId)
                            ->where('inventory_balances.current_stock', '>', 0);
                    });
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereLike('inventory_items.name', "%{$search}%")
                    ->orWhereLike('product_items.name', "%{$search}%")
                    ->orWhereLike('product_items.sku', "%{$search}%")
                    ->orWhereLike('products.code', "%{$search}%")
                    ->orWhereLike('products.name', "%{$search}%")
                    ->orWhereLike('product_items.barcode', "%{$search}%");
            });
        }

        $items = $query
            ->select([
                'inventory_items.id',
                DB::raw('COALESCE(inventory_items.name, product_items.name) as name'),
                'product_items.sku',
                'products.code as product_code',
                'product_items.barcode',
                'product_items.item_type',
                DB::raw("COALESCE(uoms.code, 'Pcs') as uom"),
            ])
            ->orderBy('name')
            ->limit($limit)
            ->get();

        $balances = collect();
        if ($outletId !== '' && $items->isNotEmpty()) {
            $balances = InventoryBalance::query()
                ->where('business_id', $businessId)
                ->where('outlet_id', $outletId)
                ->whereIn('inventory_item_id', $items->pluck('id'))
                ->get(['inventory_item_id', 'current_stock', 'average_cost', 'last_cost'])
                ->keyBy('inventory_item_id');
        }

        $items->each(function ($item) use ($balances, $outletId, $canViewHpp) {
            $item->code = filled($item->sku) ? $item->sku : ($item->product_code ?: null);

            if ($outletId !== '') {
                $bal = $balances->get($item->id);
                $item->current_stock = (float) ($bal?->current_stock ?? 0);

                if ($canViewHpp) {
                    $avg = (float) ($bal?->average_cost ?? 0);
                    $item->average_cost = $avg > 0 ? $avg : (float) ($bal?->last_cost ?? 0);
                }
            }
        });

        return response()->json(['data' => $items]);
    }

    public function store(StoreStockConversionRequest $request): RedirectResponse
    {
        try {
            $conversion = $this->conversionService->create($request->validated(), $request->user());
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages([
                'items' => $e->getMessage(),
            ]);
        }

        $message = match ($conversion->status) {
            StockConversionStatus::Completed => 'Konversi stok berhasil diterapkan dan selesai.',
            StockConversionStatus::WaitingReceipt => 'Konversi stok berhasil diterapkan. Menunggu konfirmasi penerimaan barang.',
            StockConversionStatus::PendingApproval => 'Konversi stok berhasil diajukan dan menunggu persetujuan supervisor.',
            default => 'Konversi stok berhasil disimpan sebagai draf.',
        };

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function show(StockConversion $conversion): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_VIEW->value);
        $user = Auth::user();
        abort_if($conversion->business_id !== $user->business_id, 404);

        $canViewHpp = $user->business?->canUserViewConversionHpp($user) ?? false;

        $conversion->load([
            'fromOutlet:id,name,is_stock_frozen',
            'toOutlet:id,name,is_stock_frozen',
            'creator:id,name',
            'approver:id,name',
            'receiver:id,name',
            'voidedBy:id,name',
            'items.sourceInventoryItem.uom:id,name,code',
            'items.sourceInventoryItem.productItem.product:id,code',
            'items.targetInventoryItem.uom:id,name,code',
            'items.targetInventoryItem.productItem.product:id,code',
            'items.template:id,name,source_qty,target_qty,is_bidirectional',
        ]);

        // Hydrate live source & target stock for draft editing and option displays
        $sourceIds = $conversion->items->pluck('source_inventory_item_id')->unique();
        $targetIds = $conversion->items->pluck('target_inventory_item_id')->unique();

        $sourceBalances = InventoryBalance::query()
            ->where('business_id', $conversion->business_id)
            ->where('outlet_id', $conversion->from_outlet_id)
            ->whereIn('inventory_item_id', $sourceIds)
            ->get(['inventory_item_id', 'current_stock', 'average_cost', 'last_cost'])
            ->keyBy('inventory_item_id');

        $targetBalances = InventoryBalance::query()
            ->where('business_id', $conversion->business_id)
            ->where('outlet_id', $conversion->to_outlet_id)
            ->whereIn('inventory_item_id', $targetIds)
            ->get(['inventory_item_id', 'current_stock'])
            ->keyBy('inventory_item_id');

        $conversion->items->each(function ($item) use ($sourceBalances, $targetBalances, $canViewHpp) {
            $srcBal = $sourceBalances->get($item->source_inventory_item_id);
            $tgtBal = $targetBalances->get($item->target_inventory_item_id);

            $item->setAttribute('current_source_stock', (float) ($srcBal?->current_stock ?? 0));
            $item->setAttribute('current_target_stock', (float) ($tgtBal?->current_stock ?? 0));

            if ($canViewHpp) {
                $avg = (float) ($srcBal?->average_cost ?? 0);
                $item->setAttribute('current_source_cost', $avg > 0 ? $avg : (float) ($srcBal?->last_cost ?? 0));
            } else {
                $item->makeHidden(['source_unit_cost', 'total_source_cost', 'target_unit_cost']);
            }
        });

        return response()->json([
            'data' => $conversion,
            'can_view_hpp' => $canViewHpp,
        ]);
    }

    public function update(UpdateStockConversionRequest $request, StockConversion $conversion): RedirectResponse
    {
        abort_if($conversion->business_id !== Auth::user()->business_id, 404);

        try {
            $updated = $this->conversionService->update($conversion, $request->validated(), $request->user());
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages([
                'items' => $e->getMessage(),
            ]);
        }

        $message = match ($updated->status) {
            StockConversionStatus::Completed => 'Konversi stok berhasil diterapkan dan selesai.',
            StockConversionStatus::WaitingReceipt => 'Konversi stok berhasil diterapkan. Menunggu konfirmasi penerimaan barang.',
            StockConversionStatus::PendingApproval => 'Konversi stok berhasil diajukan dan menunggu persetujuan supervisor.',
            default => 'Draf konversi stok berhasil diperbarui.',
        };

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function destroy(StockConversion $conversion): RedirectResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_DELETE->value);
        abort_if($conversion->business_id !== Auth::user()->business_id, 404);

        try {
            $this->conversionService->delete($conversion, Auth::user());

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Draf konversi stok berhasil dihapus.');
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function approve(StockConversion $conversion, InventorySodService $sodService): RedirectResponse
    {
        abort_if($conversion->business_id !== Auth::user()->business_id, 404);

        $user = Auth::user();
        if ($sodService->isSupervisionEnabled($user->business)) {
            abort_if(! $user->can(PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value), 403, 'Kamu tidak memiliki wewenang supervisi untuk menyetujui konversi stok ini.');
        } else {
            abort_if(
                ! $user->can(PermissionEnum::INVENTORY_CONVERSION_UPDATE->value) &&
                ! $user->can(PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value),
                403
            );
        }

        try {
            $approved = $this->conversionService->approve($conversion, $user);

            $message = $approved->status === StockConversionStatus::WaitingReceipt
                ? 'Konversi stok disetujui. Stok sumber telah dipotong dan menunggu konfirmasi penerimaan.'
                : 'Konversi stok berhasil disetujui dan diselesaikan.';

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function reject(RejectStockConversionRequest $request, StockConversion $conversion): RedirectResponse
    {
        abort_if($conversion->business_id !== Auth::user()->business_id, 404);

        try {
            $this->conversionService->reject($conversion, $request->validated('notes'), $request->user());

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Pengajuan konversi stok berhasil ditolak.');
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function receive(ReceiveStockConversionRequest $request, StockConversion $conversion): RedirectResponse
    {
        abort_if($conversion->business_id !== Auth::user()->business_id, 404);

        try {
            $this->conversionService->receive($conversion, $request->validated(), $request->user());

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Penerimaan barang hasil konversi berhasil dikonfirmasi.');
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function void(VoidStockConversionRequest $request, StockConversion $conversion): RedirectResponse
    {
        abort_if($conversion->business_id !== Auth::user()->business_id, 404);

        try {
            $validated = $request->validated();
            $reason = $validated['void_reason'] ?? $validated['reason'] ?? null;
            $this->conversionService->void($conversion, $request->user(), $reason);

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, 'Konversi stok berhasil dibatalkan (void).');
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function exportPdf(StockConversion $conversion)
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_VIEW->value);
        $user = Auth::user();
        abort_if($conversion->business_id !== $user->business_id, 404);

        $canViewHpp = $user->business?->canUserViewConversionHpp($user) ?? false;

        $conversion->load([
            'fromOutlet',
            'toOutlet',
            'creator',
            'approver',
            'receiver',
            'voidedBy',
            'items.sourceInventoryItem.uom',
            'items.sourceInventoryItem.productItem.product:id,code',
            'items.targetInventoryItem.uom',
            'items.targetInventoryItem.productItem.product:id,code',
        ]);

        $pdf = Pdf::loadView('pdf.inventory.conversion-detail', [
            'data' => $conversion,
            'business' => $user->business,
            'outlet' => $conversion->fromOutlet,
            'canViewHpp' => $canViewHpp,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('Konversi_Stok_'.$conversion->conversion_number.'.pdf');
    }
}
