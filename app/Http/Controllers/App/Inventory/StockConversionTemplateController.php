<?php

namespace App\Http\Controllers\App\Inventory;

use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Conversion\StoreStockConversionTemplateRequest;
use App\Http\Requests\App\Inventory\Conversion\UpdateStockConversionTemplateRequest;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversionTemplate;
use App\Services\App\Inventory\StockConversionTemplateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class StockConversionTemplateController extends Controller
{
    public function __construct(
        protected StockConversionTemplateService $templateService
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_VIEW->value);

        $user = Auth::user();
        $businessId = $user->business_id;
        $canViewHpp = $user->business?->canUserViewConversionHpp($user) ?? false;

        $fromOutletId = trim((string) $request->input('from_outlet_id', ''));
        $toOutletId = trim((string) $request->input('to_outlet_id', '')) ?: $fromOutletId;
        $limit = max(1, min(100, (int) $request->input('limit', 15)));

        $query = StockConversionTemplate::query()
            ->where('business_id', $businessId)
            ->with([
                'sourceInventoryItem.uom:id,name,code',
                'sourceInventoryItem.productItem.product:id,code',
                'targetInventoryItem.uom:id,name,code',
                'targetInventoryItem.productItem.product:id,code',
            ])
            ->filters($request->only(['search', 'query', 'is_active']));

        // Filter templates compatible with selected source & destination outlet catalogs
        if ($fromOutletId !== '' || $toOutletId !== '') {
            $query->where(function (Builder $outer) use ($fromOutletId, $toOutletId) {
                $outer->where(function (Builder $forward) use ($fromOutletId, $toOutletId) {
                    if ($fromOutletId !== '') {
                        $forward->whereHas('sourceInventoryItem', fn (Builder $iq) => $this->applyOutletCatalogFilter($iq, $fromOutletId, true));
                    }
                    if ($toOutletId !== '') {
                        $forward->whereHas('targetInventoryItem', fn (Builder $iq) => $this->applyOutletCatalogFilter($iq, $toOutletId, false));
                    }
                })->orWhere(function (Builder $reverse) use ($fromOutletId, $toOutletId) {
                    $reverse->where('is_bidirectional', true);
                    if ($fromOutletId !== '') {
                        $reverse->whereHas('targetInventoryItem', fn (Builder $iq) => $this->applyOutletCatalogFilter($iq, $fromOutletId, true));
                    }
                    if ($toOutletId !== '') {
                        $reverse->whereHas('sourceInventoryItem', fn (Builder $iq) => $this->applyOutletCatalogFilter($iq, $toOutletId, false));
                    }
                });
            });
        }

        $templates = $query
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        if ($templates->isNotEmpty() && ($fromOutletId !== '' || $toOutletId !== '')) {
            $this->hydrateTemplateMetadata($templates, $businessId, $fromOutletId, $toOutletId, $canViewHpp);
        }

        return response()->json(['data' => $templates]);
    }

    public function store(StoreStockConversionTemplateRequest $request): JsonResponse
    {
        try {
            $template = $this->templateService->create($request->validated(), $request->user());
            $template->load([
                'sourceInventoryItem.uom:id,name,code',
                'sourceInventoryItem.productItem.product:id,code',
                'targetInventoryItem.uom:id,name,code',
                'targetInventoryItem.productItem.product:id,code',
            ]);

            return response()->json([
                'message' => 'Template rasio konversi berhasil ditambahkan.',
                'data' => $template,
            ], 201);
        } catch (\InvalidArgumentException|\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(UpdateStockConversionTemplateRequest $request, StockConversionTemplate $template): JsonResponse
    {
        abort_if($template->business_id !== Auth::user()->business_id, 404);

        try {
            $updated = $this->templateService->update($template, $request->validated());
            $updated->load([
                'sourceInventoryItem.uom:id,name,code',
                'sourceInventoryItem.productItem.product:id,code',
                'targetInventoryItem.uom:id,name,code',
                'targetInventoryItem.productItem.product:id,code',
            ]);

            return response()->json([
                'message' => 'Template rasio konversi berhasil diperbarui.',
                'data' => $updated,
            ]);
        } catch (\InvalidArgumentException|\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(StockConversionTemplate $template): JsonResponse
    {
        Gate::authorize(PermissionEnum::INVENTORY_CONVERSION_DELETE->value);
        abort_if($template->business_id !== Auth::user()->business_id, 404);

        $this->templateService->delete($template);

        return response()->json(['message' => 'Template rasio konversi berhasil dihapus.']);
    }

    protected function applyOutletCatalogFilter(Builder $itemQuery, string $outletId, bool $allowPositiveBalance): void
    {
        $itemQuery->where('is_active', true)
            ->whereHas('productItem', function (Builder $pi) {
                $pi->where('track_inventory', true)
                    ->whereNull('deleted_at');
            })
            ->where(function (Builder $access) use ($outletId, $allowPositiveBalance) {
                $access->whereHas('productItem', function (Builder $pi) use ($outletId) {
                    $pi->where('item_type', 'raw_material')
                        ->orWhereExists(function ($sub) use ($outletId) {
                            $sub->select(DB::raw(1))
                                ->from('outlet_product')
                                ->whereColumn('outlet_product.product_id', 'product_items.product_id')
                                ->where('outlet_product.outlet_id', $outletId)
                                ->where('outlet_product.is_enabled', true);
                        });
                });

                if ($allowPositiveBalance) {
                    $access->orWhereHas('balances', fn (Builder $bal) => $bal->where('outlet_id', $outletId)->where('current_stock', '>', 0));
                }
            });
    }

    protected function hydrateTemplateMetadata(
        Collection $templates,
        string $businessId,
        string $fromOutletId,
        string $toOutletId,
        bool $canViewHpp
    ): void {
        $allItemIds = $templates
            ->flatMap(fn (StockConversionTemplate $tpl) => [$tpl->source_inventory_item_id, $tpl->target_inventory_item_id])
            ->unique()
            ->values();

        $fromBalances = $fromOutletId !== ''
            ? InventoryBalance::query()
                ->where('business_id', $businessId)
                ->where('outlet_id', $fromOutletId)
                ->whereIn('inventory_item_id', $allItemIds)
                ->get(['inventory_item_id', 'current_stock', 'average_cost', 'last_cost'])
                ->keyBy('inventory_item_id')
            : collect();

        $toBalances = $toOutletId !== ''
            ? ($toOutletId === $fromOutletId
                ? $fromBalances
                : InventoryBalance::query()
                    ->where('business_id', $businessId)
                    ->where('outlet_id', $toOutletId)
                    ->whereIn('inventory_item_id', $allItemIds)
                    ->get(['inventory_item_id', 'current_stock'])
                    ->keyBy('inventory_item_id'))
            : collect();

        $enabledProductsTo = $toOutletId !== ''
            ? DB::table('outlet_product')
                ->where('outlet_id', $toOutletId)
                ->where('is_enabled', true)
                ->pluck('product_id')
                ->flip()
            : collect();

        $enabledProductsFrom = $fromOutletId !== ''
            ? DB::table('outlet_product')
                ->where('outlet_id', $fromOutletId)
                ->where('is_enabled', true)
                ->pluck('product_id')
                ->flip()
            : collect();

        $isValidAt = function (?InventoryItem $item, Collection $enabledProducts, Collection $balances, bool $allowBalance): bool {
            if (! $item || ! $item->productItem) {
                return false;
            }
            if ($item->productItem->item_type === 'raw_material') {
                return true;
            }
            if ($item->productItem->product_id && $enabledProducts->has($item->productItem->product_id)) {
                return true;
            }

            return $allowBalance && (float) ($balances->get($item->id)?->current_stock ?? 0) > 0;
        };

        $templates->each(function (StockConversionTemplate $tpl) use (
            $fromOutletId,
            $toOutletId,
            $fromBalances,
            $toBalances,
            $enabledProductsFrom,
            $enabledProductsTo,
            $isValidAt,
            $canViewHpp
        ) {
            $forwardValid = ($fromOutletId === '' || $isValidAt($tpl->sourceInventoryItem, $enabledProductsFrom, $fromBalances, true))
                && ($toOutletId === '' || $isValidAt($tpl->targetInventoryItem, $enabledProductsTo, $toBalances, false));

            $suggestedReversed = false;
            if (! $forwardValid && $tpl->is_bidirectional) {
                $reverseValid = ($fromOutletId === '' || $isValidAt($tpl->targetInventoryItem, $enabledProductsFrom, $fromBalances, true))
                    && ($toOutletId === '' || $isValidAt($tpl->sourceInventoryItem, $enabledProductsTo, $toBalances, false));
                if ($reverseValid) {
                    $suggestedReversed = true;
                }
            }

            $srcBal = $fromBalances->get($tpl->source_inventory_item_id);
            $tgtAtFromBal = $fromBalances->get($tpl->target_inventory_item_id);
            $tgtAtToBal = $toBalances->get($tpl->target_inventory_item_id);
            $srcAtToBal = $toBalances->get($tpl->source_inventory_item_id);

            $tpl->setAttribute('suggested_reversed', $suggestedReversed);
            $tpl->setAttribute('source_current_stock', (float) ($srcBal?->current_stock ?? 0));
            $tpl->setAttribute('target_current_stock', (float) ($tgtAtToBal?->current_stock ?? 0));
            $tpl->setAttribute('target_at_from_stock', (float) ($tgtAtFromBal?->current_stock ?? 0));
            $tpl->setAttribute('source_at_to_stock', (float) ($srcAtToBal?->current_stock ?? 0));

            if ($canViewHpp) {
                $srcAvg = (float) ($srcBal?->average_cost ?? 0);
                $tpl->setAttribute('source_average_cost', $srcAvg > 0 ? $srcAvg : (float) ($srcBal?->last_cost ?? 0));

                $tgtAvg = (float) ($tgtAtFromBal?->average_cost ?? 0);
                $tpl->setAttribute('target_average_cost', $tgtAvg > 0 ? $tgtAvg : (float) ($tgtAtFromBal?->last_cost ?? 0));
            }
        });
    }
}
