<?php

namespace App\Http\Controllers\App\Inventory;

use App\Constants\FlashDataVariable;
use App\Enums\DatePresetEnum;
use App\Enums\DraftDocumentTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\StockConversionStatus;
use App\Enums\StockInitiationType;
use App\Helpers\SelectedOutlet;
use App\Helpers\SummaryUser;
use App\Http\Controllers\App\Concerns\ConsumesDocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Conversion\ApproveStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\IndexStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\ReceiveStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\RejectStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\StoreStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\UpdateStockConversionRequest;
use App\Http\Requests\App\Inventory\Conversion\VoidStockConversionRequest;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockConversionLine;
use App\Models\Master\ProductPrice;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockConversionService;
use App\Services\App\Inventory\StockConversionTemplateService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class StockConversionController extends Controller
{
    use ConsumesDocumentDraft;

    public function __construct(
        protected StockConversionService $conversionService,
        protected StockConversionTemplateService $templateService
    ) {}

    public function index(IndexStockConversionRequest $request, InventorySodService $sodService)
    {
        $user = Auth::user();
        $business = $this->resolveBusiness($user);
        $businessId = $user->business_id;

        $sort = $request->input('sort', 'created_at');
        $direction = $request->input('direction', 'desc');

        $dateRange = DatePresetEnum::resolveRange(
            $request->input('preset'),
            $request->input('date_from'),
            $request->input('date_to')
        );

        $filterData = array_merge(
            $request->only(['search', 'status', 'conversion_kind', 'conversion_mode', 'initiation_type', 'scope', 'conversion_type', 'outlet_id']),
            [
                'preset' => $dateRange['preset'],
                'date_from' => $dateRange['start_date'],
                'date_to' => $dateRange['end_date'],
            ]
        );
        $filterData['outlet_id'] = SelectedOutlet::resolveEffectiveOutletId($user, $filterData['outlet_id'] ?? null);

        $conversions = StockConversion::query()
            ->where('stock_conversions.business_id', $businessId)
            ->where('stock_conversions.status', '!=', StockConversionStatus::Draft->value)
            ->leftJoin('outlets as from_outlets', 'stock_conversions.from_outlet_id', '=', 'from_outlets.id')
            ->leftJoin('outlets as to_outlets', 'stock_conversions.to_outlet_id', '=', 'to_outlets.id')
            ->leftJoin('users as creators', 'stock_conversions.created_by', '=', 'creators.id')
            ->select([
                'stock_conversions.id',
                'stock_conversions.business_id',
                'stock_conversions.from_outlet_id',
                'stock_conversions.to_outlet_id',
                'stock_conversions.conversion_number',
                'stock_conversions.conversion_type',
                'stock_conversions.conversion_mode',
                'stock_conversions.initiation_type',
                'stock_conversions.allocation_method',
                'stock_conversions.status',
                'stock_conversions.requires_approval',
                'stock_conversions.yield_percentage',
                'stock_conversions.created_by',
                'stock_conversions.rejected_by',
                'stock_conversions.rejected_at',
                'stock_conversions.rejection_reason',
                'stock_conversions.created_at',
                'from_outlets.name as _from_outlet_name',
                'to_outlets.name as _to_outlet_name',
                'creators.name as _creator_name',
            ])
            ->withCount(['items', 'lines'])
            ->filters($filterData)
            ->sortable($sort, $direction)
            ->paginate($request->input('per_page', 20))
            ->withQueryString();

        $conversions->getCollection()->each(function (StockConversion $row) use ($user) {
            $row->setRelation(
                'fromOutlet',
                $row->from_outlet_id ? (new Outlet)->forceFill(['id' => $row->from_outlet_id, 'name' => $row->_from_outlet_name]) : null
            );
            $row->setRelation(
                'toOutlet',
                $row->to_outlet_id ? (new Outlet)->forceFill(['id' => $row->to_outlet_id, 'name' => $row->_to_outlet_name]) : null
            );
            $row->setRelation(
                'creator',
                $row->created_by ? (new User)->forceFill(['id' => $row->created_by, 'name' => $row->_creator_name])->makeHidden(['has_pin', 'has_web_access', 'photo_url']) : null
            );
            $caps = $this->conversionService->resolveActionCapabilities($row, $user);
            $row->setAttribute('can_edit', $caps['can_edit']);
            $row->setAttribute('can_delete', $caps['can_delete']);
            $row->setAttribute('can_approve', $caps['can_approve']);
            $row->setAttribute('can_reject', $caps['can_reject']);
            $row->setAttribute('can_receive', $caps['can_receive']);
            $row->makeHidden(['_from_outlet_name', '_to_outlet_name', '_creator_name']);
        });

        $params = array_merge($filterData, [
            'sort' => $sort,
            'direction' => $direction,
        ]);

        $requiresSupervision = ! $sodService->canBypass($business, $user)
            && $sodService->isSupervisionEnabledFor($business, 'stock_conversion');

        $conversionSettings = $business?->getInventoryConversionSettings() ?? [
            'workflow_mode' => 'direct',
            'allow_cross_outlet' => false,
            'show_hpp' => true,
            'allow_stock_request' => false,
            'allow_partial_fulfillment' => false,
        ];

        $allowCrossOutletConversion = false;
        $businessOutlets = [];
        if (! empty($conversionSettings['allow_cross_outlet'])) {
            $summary = SummaryUser::make($user)->cached();
            $activeOutletsCount = (int) ($summary['business']['active_outlets_count'] ?? ($business?->activeOutletsCount() ?? 0));
            $allowCrossOutletConversion = $activeOutletsCount > 1;

            if ($allowCrossOutletConversion) {
                $businessOutlets = Outlet::query()
                    ->where('business_id', $businessId)
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name', 'is_stock_frozen'])
                    ->values()
                    ->all();
            }
        }

        $incomingRequestsCount = $allowCrossOutletConversion
            ? StockConversion::query()
                ->where('business_id', $businessId)
                ->where('initiation_type', StockInitiationType::PULL->value)
                ->where('status', StockConversionStatus::Requested->value)
                ->when($filterData['outlet_id'] ?? null, fn ($q, $oid) => $q->where('from_outlet_id', $oid))
                ->count()
            : 0;

        return inertia('Inventory/Conversion/Index', [
            'conversions' => $conversions,
            'filters' => $params,
            'params' => $params,
            'requiresSupervision' => $requiresSupervision,
            'conversionSettings' => $conversionSettings,
            'allowCrossOutletConversion' => $allowCrossOutletConversion,
            'incomingRequestsCount' => $incomingRequestsCount,
            'businessOutlets' => $businessOutlets,
            'canViewHpp' => $business ? $business->canUserViewConversionHpp($user) : false,
            'allowNegativeStock' => $business?->isNegativeStockAllowed() ?? false,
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
        $business = $this->resolveBusiness($user);
        $canViewHpp = $business?->canUserViewConversionHpp($user) ?? false;
        $outletId = trim((string) $request->input('outlet_id', ''));
        $role = (string) $request->input('role', 'source'); // source | target | all
        $search = trim((string) ($request->input('query') ?? $request->input('search', '')));
        $limit = max(1, min(50, (int) $request->input('limit', 15)));
        $excludeId = $request->input('exclude_id');

        if ($outletId !== '') {
            $outletExists = SelectedOutlet::make($user)->outletExistsInBusiness($outletId, activeOnly: true);

            abort_if(! $outletExists, 403, 'Outlet tidak ditemukan atau tidak aktif.');

            if (! $this->conversionService->userHasOutletAccess($user, $business, $outletId)) {
                $initiationType = strtolower(trim((string) $request->input('initiation_type', 'push')));
                $allowPullSource = $role === 'source'
                    && $initiationType === StockInitiationType::PULL->value
                    && ($business?->isConversionStockRequestEnabled() ?? false);

                if ($role !== 'target' && ! $allowPullSource) {
                    abort(403, 'Anda tidak memiliki akses ke outlet asal yang dipilih.');
                }

                abort_if(
                    ! $business?->isCrossOutletConversionEnabled(),
                    403,
                    'Konversi stok lintas outlet belum diaktifkan.'
                );
            }
        }

        $query = DB::table('inventory_items')
            ->where('inventory_items.business_id', $businessId)
            ->where('inventory_items.is_active', true)
            ->join('product_items', 'inventory_items.product_item_id', '=', 'product_items.id')
            ->leftJoin('products', 'product_items.product_id', '=', 'products.id')
            ->leftJoin('uoms as ii_uoms', 'inventory_items.uom_id', '=', 'ii_uoms.id')
            ->leftJoin('uoms as pi_uoms', 'product_items.uom_id', '=', 'pi_uoms.id')
            ->where('product_items.track_inventory', true)
            ->whereNull('product_items.deleted_at');

        if ($outletId !== '') {
            $query->leftJoin('inventory_balances', function ($join) use ($businessId, $outletId) {
                $join->on('inventory_balances.inventory_item_id', '=', 'inventory_items.id')
                    ->where('inventory_balances.business_id', '=', $businessId)
                    ->where('inventory_balances.outlet_id', '=', $outletId);
            });
        }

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
                    ->orWhere('inventory_balances.current_stock', '>', 0);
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

        $selectColumns = [
            'inventory_items.id',
            'inventory_items.product_item_id',
            'product_items.product_id',
            DB::raw('COALESCE(inventory_items.name, product_items.name) as name'),
            'product_items.sku',
            'products.code as product_code',
            'product_items.barcode',
            'product_items.item_type',
            DB::raw("COALESCE(ii_uoms.code, pi_uoms.code, 'Pcs') as uom"),
        ];

        if ($outletId !== '') {
            $selectColumns[] = DB::raw('COALESCE(inventory_balances.current_stock, 0) as current_stock');
            $selectColumns[] = DB::raw('COALESCE(inventory_balances.reserved_stock, 0) as reserved_stock');
            if ($canViewHpp) {
                $selectColumns[] = 'inventory_balances.average_cost';
                $selectColumns[] = 'inventory_balances.last_cost';
            }
        }

        $items = $query
            ->select($selectColumns)
            ->orderBy('name')
            ->limit($limit)
            ->get();

        $pricesByProduct = collect();
        if ($outletId !== '' && $items->isNotEmpty()) {
            $productIds = $items->pluck('product_id')->filter()->unique()->values();
            if ($productIds->isNotEmpty()) {
                $pricesByProduct = ProductPrice::query()
                    ->whereIn('product_id', $productIds)
                    ->where(function ($q) use ($outletId) {
                        $q->where('outlet_id', $outletId)->orWhereNull('outlet_id');
                    })
                    ->get(['product_id', 'product_item_id', 'outlet_id', 'amount'])
                    ->groupBy('product_id');
            }
        }

        $items->transform(function ($item) use ($outletId, $canViewHpp, $pricesByProduct) {
            $item->code = filled($item->sku) ? $item->sku : ($item->product_code ?: null);

            if ($outletId !== '') {
                $item->current_stock = (float) ($item->current_stock ?? 0);
                $item->reserved_stock = max(0.0, (float) ($item->reserved_stock ?? 0));
                $item->available_stock = $item->current_stock - $item->reserved_stock;

                $productPrices = $item->product_id ? $pricesByProduct->get($item->product_id, collect()) : collect();
                $itemPrices = $productPrices->where('product_item_id', $item->product_item_id);
                $basePrices = $productPrices->whereNull('product_item_id');
                $winningPrice = $itemPrices->firstWhere('outlet_id', $outletId)
                    ?? $itemPrices->firstWhere('outlet_id', null)
                    ?? $basePrices->firstWhere('outlet_id', $outletId)
                    ?? $basePrices->firstWhere('outlet_id', null);
                $item->selling_price = (float) ($winningPrice?->amount ?? 0.0);

                if ($canViewHpp) {
                    $avg = (float) ($item->average_cost ?? 0);
                    $item->average_cost = $avg > 0 ? $avg : (float) ($item->last_cost ?? 0);
                    unset($item->last_cost);
                }
            }

            unset($item->product_item_id, $item->product_id);

            return $item;
        });

        return response()->json(['data' => $items]);
    }

    /**
     * Batch-resolve 1:1 conversion factors for One-to-Many target items from existing 1:1 templates.
     */
    public function resolveFactors(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_VIEW->value);

        $validated = $request->validate([
            'source_inventory_item_id' => ['required', 'uuid'],
            'target_inventory_item_ids' => ['required', 'array', 'min:1'],
            'target_inventory_item_ids.*' => ['required', 'uuid'],
        ]);

        $factors = $this->templateService->resolveConversionFactorsForSource(
            businessId: Auth::user()->business_id,
            sourceId: $validated['source_inventory_item_id'],
            targetIds: $validated['target_inventory_item_ids'],
        );

        return response()->json(['data' => $factors]);
    }

    public function store(StoreStockConversionRequest $request): RedirectResponse
    {
        try {
            $data = array_merge($request->validated(), ['is_draft' => false]);
            $conversion = $this->conversionService->create($data, $request->user());
            $this->consumeDraftIfPresent($request, DraftDocumentTypeEnum::StockConversion);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages([
                'items' => $e->getMessage(),
            ]);
        }

        $message = match ($conversion->status) {
            StockConversionStatus::Requested => 'Permintaan konversi stok berhasil dikirim ke outlet penyedia.',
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
        abort_if(! $this->conversionService->canUserView($conversion, $user), 403, 'Anda tidak memiliki akses ke dokumen konversi stok ini.');

        $business = $this->resolveBusiness($user);
        $canViewHpp = $business?->canUserViewConversionHpp($user) ?? false;

        $this->loadConversionGraph($conversion, withTemplates: true);

        // Hydrate live source & target stock in a single batched InventoryBalance query
        $allItemIds = $conversion->items
            ->flatMap(fn ($item) => [$item->source_inventory_item_id, $item->target_inventory_item_id])
            ->merge($conversion->lines->pluck('inventory_item_id'))
            ->unique()
            ->values();

        $outletIds = array_values(array_unique([$conversion->from_outlet_id, $conversion->to_outlet_id]));

        $balancesByOutletItem = $allItemIds->isNotEmpty()
            ? InventoryBalance::query()
                ->where('business_id', $conversion->business_id)
                ->whereIn('outlet_id', $outletIds)
                ->whereIn('inventory_item_id', $allItemIds)
                ->get(['outlet_id', 'inventory_item_id', 'current_stock', 'reserved_stock', 'average_cost', 'last_cost'])
                ->keyBy(fn (InventoryBalance $b) => $b->outlet_id.':'.$b->inventory_item_id)
            : collect();

        $conversion->items->each(function ($item) use ($balancesByOutletItem, $conversion, $canViewHpp) {
            $srcBal = $balancesByOutletItem->get($conversion->from_outlet_id.':'.$item->source_inventory_item_id);
            $tgtBal = $balancesByOutletItem->get($conversion->to_outlet_id.':'.$item->target_inventory_item_id);

            $srcCur = (float) ($srcBal?->current_stock ?? 0);
            $srcRes = max(0.0, (float) ($srcBal?->reserved_stock ?? 0));
            $tgtCur = (float) ($tgtBal?->current_stock ?? 0);
            $tgtRes = max(0.0, (float) ($tgtBal?->reserved_stock ?? 0));

            $item->setAttribute('current_source_stock', $srcCur);
            $item->setAttribute('source_reserved_stock', $srcRes);
            $item->setAttribute('available_source_stock', $srcCur - $srcRes);
            $item->setAttribute('current_target_stock', $tgtCur);
            $item->setAttribute('target_reserved_stock', $tgtRes);
            $item->setAttribute('available_target_stock', $tgtCur - $tgtRes);

            if ($canViewHpp) {
                $avg = (float) ($srcBal?->average_cost ?? 0);
                $item->setAttribute('current_source_cost', $avg > 0 ? $avg : (float) ($srcBal?->last_cost ?? 0));
            } else {
                $item->makeHidden(['source_unit_cost', 'total_source_cost', 'target_unit_cost']);
            }
        });

        $conversion->lines->each(function (StockConversionLine $line) use ($balancesByOutletItem, $conversion, $canViewHpp) {
            $roleValue = $line->role instanceof \BackedEnum ? $line->role->value : (string) $line->role;
            $outletId = $roleValue === 'source' ? $conversion->from_outlet_id : $conversion->to_outlet_id;
            $bal = $balancesByOutletItem->get($outletId.':'.$line->inventory_item_id);

            $cur = (float) ($bal?->current_stock ?? 0);
            $res = max(0.0, (float) ($bal?->reserved_stock ?? 0));
            $line->setAttribute('current_stock', $cur);
            $line->setAttribute('reserved_stock', $res);
            $line->setAttribute('available_stock', $cur - $res);

            if ($canViewHpp) {
                $avg = (float) ($bal?->average_cost ?? 0);
                $line->setAttribute('current_cost', $avg > 0 ? $avg : (float) ($bal?->last_cost ?? 0));
            } else {
                $line->makeHidden(['unit_cost', 'total_cost']);
            }
        });

        return response()->json([
            'data' => $conversion,
            'can_view_hpp' => $canViewHpp,
            'capabilities' => $this->conversionService->resolveActionCapabilities($conversion, $user),
        ]);
    }

    public function update(UpdateStockConversionRequest $request, StockConversion $conversion): RedirectResponse
    {
        abort_if($conversion->business_id !== Auth::user()->business_id, 404);
        $wasRejected = $conversion->status === StockConversionStatus::Rejected;

        try {
            $updated = $this->conversionService->update($conversion, $request->validated(), $request->user());
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw ValidationException::withMessages([
                'items' => $e->getMessage(),
            ]);
        }

        $message = match (true) {
            $wasRejected && $updated->status === StockConversionStatus::Requested => 'Permintaan konversi stok berhasil direvisi dan diajukan ulang ke outlet penyedia.',
            $wasRejected && $updated->status === StockConversionStatus::Completed => 'Konversi stok berhasil direvisi dan diterapkan.',
            $wasRejected && $updated->status === StockConversionStatus::WaitingReceipt => 'Konversi stok berhasil direvisi. Menunggu konfirmasi penerimaan barang.',
            $wasRejected && $updated->status === StockConversionStatus::PendingApproval => 'Konversi stok berhasil direvisi dan diajukan ulang.',
            $updated->status === StockConversionStatus::Requested => 'Permintaan konversi stok berhasil diperbarui dan dikirim.',
            $updated->status === StockConversionStatus::Completed => 'Konversi stok berhasil diterapkan dan selesai.',
            $updated->status === StockConversionStatus::WaitingReceipt => 'Konversi stok berhasil diterapkan. Menunggu konfirmasi penerimaan barang.',
            $updated->status === StockConversionStatus::PendingApproval => 'Konversi stok berhasil diajukan dan menunggu persetujuan supervisor.',
            default => 'Draf konversi stok berhasil diperbarui.',
        };

        return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
    }

    public function destroy(StockConversion $conversion, InventorySodService $sodService): RedirectResponse
    {
        $user = Auth::user();
        abort_if($conversion->business_id !== $user->business_id, 404);

        $isRejected = $conversion->status === StockConversionStatus::Rejected;
        if ($isRejected) {
            $sodService->assertCanDeleteRejectedDocument(
                $user,
                $conversion->created_by,
                PermissionEnum::INVENTORY_CONVERSION_CREATE,
                PermissionEnum::INVENTORY_CONVERSION_DELETE,
                $this->resolveBusiness($user),
            );
        } else {
            Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_DELETE->value);
        }

        try {
            $this->conversionService->delete($conversion, $user);

            $message = $isRejected
                ? 'Dokumen konversi stok yang ditolak berhasil dihapus.'
                : 'Draf konversi stok berhasil dihapus.';

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function approve(ApproveStockConversionRequest $request, StockConversion $conversion): RedirectResponse
    {
        abort_if($conversion->business_id !== Auth::user()->business_id, 404);

        try {
            $approved = $this->conversionService->approve(
                $conversion,
                $request->user(),
                $request->validated()
            );

            $message = $approved->status === StockConversionStatus::WaitingReceipt
                ? 'Konversi stok disetujui. Stok sumber telah dipotong dan menunggu konfirmasi penerimaan.'
                : 'Konversi stok berhasil disetujui dan diselesaikan.';

            return redirect()->back()->with(FlashDataVariable::SUCCESS->value, $message);
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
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
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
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
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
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
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return redirect()->back()->with(FlashDataVariable::FAILED->value, $e->getMessage());
        }
    }

    public function exportPdf(StockConversion $conversion)
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_VIEW->value);
        $user = Auth::user();
        abort_if($conversion->business_id !== $user->business_id, 404);
        abort_if(! $this->conversionService->canUserView($conversion, $user), 403, 'Anda tidak memiliki akses untuk mengunduh dokumen konversi stok ini.');

        $business = $this->resolveBusiness($user);
        $canViewHpp = $business?->canUserViewConversionHpp($user) ?? false;

        $this->loadConversionGraph($conversion, withTemplates: false);

        $pdf = Pdf::loadView('pdf.inventory.conversion-detail', [
            'data' => $conversion,
            'business' => $business,
            'outlet' => $conversion->fromOutlet,
            'canViewHpp' => $canViewHpp,
        ])->setPaper('a4', 'portrait');

        return $pdf->download('Konversi_Stok_'.$conversion->conversion_number.'.pdf');
    }

    protected function resolveBusiness(User $user): ?Business
    {
        return $user->relationLoaded('business')
            ? $user->business
            : ($user->business_id ? Business::findCached($user->business_id) : null);
    }

    /**
     * Load outlets, users, items, and inventory items via deduplicated batch queries.
     */
    protected function loadConversionGraph(StockConversion $conversion, bool $withTemplates = false): void
    {
        $outletIds = array_values(array_unique(array_filter([$conversion->from_outlet_id, $conversion->to_outlet_id])));
        $outlets = Outlet::query()
            ->whereIn('id', $outletIds)
            ->get(['id', 'name', 'is_stock_frozen'])
            ->keyBy('id');

        $conversion->setRelation('fromOutlet', $outlets->get($conversion->from_outlet_id));
        $conversion->setRelation('toOutlet', $outlets->get($conversion->to_outlet_id));

        $userIds = array_values(array_unique(array_filter([
            $conversion->created_by,
            $conversion->approved_by,
            $conversion->rejected_by,
            $conversion->received_by,
            $conversion->voided_by,
        ])));

        $users = $userIds !== []
            ? User::query()
                ->whereIn('id', $userIds)
                ->get(['id', 'name'])
                ->each(fn (User $u) => $u->makeHidden(['has_pin', 'has_web_access', 'photo_url']))
                ->keyBy('id')
            : collect();

        $conversion->setRelation('creator', $conversion->created_by ? $users->get($conversion->created_by) : null);
        $conversion->setRelation('approver', $conversion->approved_by ? $users->get($conversion->approved_by) : null);
        $conversion->setRelation('rejector', $conversion->rejected_by ? $users->get($conversion->rejected_by) : null);
        $conversion->setRelation('receiver', $conversion->received_by ? $users->get($conversion->received_by) : null);
        $conversion->setRelation('voidedBy', $conversion->voided_by ? $users->get($conversion->voided_by) : null);

        $relations = $withTemplates
            ? ['items.template:id,name,source_inventory_item_id,target_inventory_item_id,source_qty,target_qty,is_bidirectional', 'lines', 'template:id,name,template_type,allocation_method']
            : ['items', 'lines', 'template:id,name,template_type,allocation_method'];
        $conversion->load($relations);

        $allItemIds = $conversion->items
            ->flatMap(fn ($item) => [$item->source_inventory_item_id, $item->target_inventory_item_id])
            ->merge($conversion->lines->pluck('inventory_item_id'))
            ->unique()
            ->values();

        if ($allItemIds->isEmpty()) {
            return;
        }

        $inventoryItems = InventoryItem::query()
            ->select(['id', 'business_id', 'product_item_id', 'uom_id', 'name'])
            ->whereIn('id', $allItemIds)
            ->with([
                'uom:id,name,code',
                'productItem:id,product_id,uom_id,sku,barcode,item_type',
                'productItem.uom:id,code',
                'productItem.product:id,code',
            ])
            ->get()
            ->keyBy('id');

        $conversion->items->each(function ($item) use ($inventoryItems) {
            $item->setRelation('sourceInventoryItem', $inventoryItems->get($item->source_inventory_item_id));
            $item->setRelation('targetInventoryItem', $inventoryItems->get($item->target_inventory_item_id));
        });

        $conversion->lines->each(function (StockConversionLine $line) use ($inventoryItems) {
            $line->setRelation('inventoryItem', $inventoryItems->get($line->inventory_item_id));
        });
    }
}
