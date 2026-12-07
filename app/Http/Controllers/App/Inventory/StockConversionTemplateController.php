<?php

namespace App\Http\Controllers\App\Inventory;

use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Conversion\StoreStockConversionTemplateRequest;
use App\Http\Requests\App\Inventory\Conversion\UpdateStockConversionTemplateRequest;
use App\Models\Business;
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
        $business = $user->relationLoaded('business')
            ? $user->business
            : ($businessId ? Business::findCached($businessId) : null);
        $canViewHpp = $business?->canUserViewConversionHpp($user) ?? false;

        $fromOutletId = trim((string) $request->input('from_outlet_id', ''));
        $toOutletId = trim((string) $request->input('to_outlet_id', '')) ?: $fromOutletId;
        $limit = max(1, min(100, (int) $request->input('limit', 15)));

        $query = StockConversionTemplate::query()
            ->where('business_id', $businessId)
            ->filters($request->only(['search', 'query', 'is_active']));

        // Flat 1-level EXISTS catalog compatibility check (supports bidirectional flip)
        if ($fromOutletId !== '' || $toOutletId !== '') {
            $query->where(function (Builder $outer) use ($fromOutletId, $toOutletId) {
                $outer->where(function (Builder $forward) use ($fromOutletId, $toOutletId) {
                    if ($fromOutletId !== '') {
                        $this->applyFlatOutletCatalogExists($forward, 'stock_conversion_templates.source_inventory_item_id', $fromOutletId, true);
                    }
                    if ($toOutletId !== '') {
                        $this->applyFlatOutletCatalogExists($forward, 'stock_conversion_templates.target_inventory_item_id', $toOutletId, false);
                    }
                })->orWhere(function (Builder $reverse) use ($fromOutletId, $toOutletId) {
                    $reverse->where('stock_conversion_templates.is_bidirectional', true);
                    if ($fromOutletId !== '') {
                        $this->applyFlatOutletCatalogExists($reverse, 'stock_conversion_templates.target_inventory_item_id', $fromOutletId, true);
                    }
                    if ($toOutletId !== '') {
                        $this->applyFlatOutletCatalogExists($reverse, 'stock_conversion_templates.source_inventory_item_id', $toOutletId, false);
                    }
                });
            });
        }

        $templates = $query
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        if ($templates->isNotEmpty()) {
            $itemsMap = $this->preloadTemplateItems($templates);
            $this->hydrateTemplateMetadata($templates, $itemsMap, $businessId, $fromOutletId, $toOutletId, $canViewHpp);
        }

        return response()->json(['data' => $templates]);
    }

    public function store(StoreStockConversionTemplateRequest $request): JsonResponse
    {
        try {
            $template = $this->templateService->create($request->validated(), $request->user());
            $this->preloadTemplateItems(collect([$template]));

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
            $this->preloadTemplateItems(collect([$updated]));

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

    protected function applyFlatOutletCatalogExists(Builder $query, string $itemColumn, string $outletId, bool $allowPositiveBalance): void
    {
        $query->whereExists(function ($sub) use ($itemColumn, $outletId, $allowPositiveBalance) {
            $sub->select(DB::raw(1))
                ->from('inventory_items as ii')
                ->join('product_items as pi', 'ii.product_item_id', '=', 'pi.id')
                ->whereColumn('ii.id', $itemColumn)
                ->where('ii.is_active', true)
                ->where('pi.track_inventory', true)
                ->whereNull('pi.deleted_at')
                ->where(function ($access) use ($outletId, $allowPositiveBalance) {
                    $access->where('pi.item_type', 'raw_material')
                        ->orWhereExists(function ($op) use ($outletId) {
                            $op->select(DB::raw(1))
                                ->from('outlet_product')
                                ->whereColumn('outlet_product.product_id', 'pi.product_id')
                                ->where('outlet_product.outlet_id', $outletId)
                                ->where('outlet_product.is_enabled', true);
                        });

                    if ($allowPositiveBalance) {
                        $access->orWhereExists(function ($bal) use ($outletId) {
                            $bal->select(DB::raw(1))
                                ->from('inventory_balances')
                                ->whereColumn('inventory_balances.inventory_item_id', 'ii.id')
                                ->where('inventory_balances.outlet_id', $outletId)
                                ->where('inventory_balances.current_stock', '>', 0);
                        });
                    }
                });
        });
    }

    /**
     * Load unique source & target inventory items once with bounded columns (zero hidden UOM N+1).
     *
     * @return Collection<string, InventoryItem>
     */
    protected function preloadTemplateItems(Collection $templates): Collection
    {
        $allItemIds = $templates
            ->flatMap(fn (StockConversionTemplate $tpl) => [$tpl->source_inventory_item_id, $tpl->target_inventory_item_id])
            ->unique()
            ->values();

        if ($allItemIds->isEmpty()) {
            return collect();
        }

        $itemsMap = InventoryItem::query()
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

        $templates->each(function (StockConversionTemplate $tpl) use ($itemsMap) {
            $tpl->setRelation('sourceInventoryItem', $itemsMap->get($tpl->source_inventory_item_id));
            $tpl->setRelation('targetInventoryItem', $itemsMap->get($tpl->target_inventory_item_id));
        });

        return $itemsMap;
    }

    protected function hydrateTemplateMetadata(
        Collection $templates,
        Collection $itemsMap,
        string $businessId,
        string $fromOutletId,
        string $toOutletId,
        bool $canViewHpp
    ): void {
        if ($fromOutletId === '' && $toOutletId === '') {
            return;
        }

        $allItemIds = $itemsMap->keys()->values();
        $outletIds = array_values(array_unique(array_filter([$fromOutletId, $toOutletId])));

        $balancesByOutletItem = $allItemIds->isNotEmpty()
            ? InventoryBalance::query()
                ->where('business_id', $businessId)
                ->whereIn('outlet_id', $outletIds)
                ->whereIn('inventory_item_id', $allItemIds)
                ->get(['outlet_id', 'inventory_item_id', 'current_stock', 'average_cost', 'last_cost'])
                ->keyBy(fn (InventoryBalance $b) => $b->outlet_id.':'.$b->inventory_item_id)
            : collect();

        $productIds = $itemsMap
            ->map(fn (InventoryItem $item) => $item->productItem?->product_id)
            ->filter()
            ->unique()
            ->values();

        $enabledByOutletProduct = $productIds->isNotEmpty()
            ? DB::table('outlet_product')
                ->whereIn('outlet_id', $outletIds)
                ->whereIn('product_id', $productIds)
                ->where('is_enabled', true)
                ->get(['outlet_id', 'product_id'])
                ->mapWithKeys(fn ($row) => [$row->outlet_id.':'.$row->product_id => true])
            : collect();

        $isValidAt = function (?InventoryItem $item, string $outletId, bool $allowBalance) use ($enabledByOutletProduct, $balancesByOutletItem): bool {
            if (! $item || ! $item->productItem) {
                return false;
            }
            if ($item->productItem->item_type === 'raw_material') {
                return true;
            }
            if ($item->productItem->product_id && $enabledByOutletProduct->has($outletId.':'.$item->productItem->product_id)) {
                return true;
            }

            $bal = $balancesByOutletItem->get($outletId.':'.$item->id);

            return $allowBalance && (float) ($bal?->current_stock ?? 0) > 0;
        };

        $templates->each(function (StockConversionTemplate $tpl) use (
            $fromOutletId,
            $toOutletId,
            $balancesByOutletItem,
            $isValidAt,
            $canViewHpp
        ) {
            $forwardValid = ($fromOutletId === '' || $isValidAt($tpl->sourceInventoryItem, $fromOutletId, true))
                && ($toOutletId === '' || $isValidAt($tpl->targetInventoryItem, $toOutletId, false));

            $suggestedReversed = false;
            if (! $forwardValid && $tpl->is_bidirectional) {
                $reverseValid = ($fromOutletId === '' || $isValidAt($tpl->targetInventoryItem, $fromOutletId, true))
                    && ($toOutletId === '' || $isValidAt($tpl->sourceInventoryItem, $toOutletId, false));
                if ($reverseValid) {
                    $suggestedReversed = true;
                }
            }

            $srcBal = $fromOutletId !== '' ? $balancesByOutletItem->get($fromOutletId.':'.$tpl->source_inventory_item_id) : null;
            $tgtAtFromBal = $fromOutletId !== '' ? $balancesByOutletItem->get($fromOutletId.':'.$tpl->target_inventory_item_id) : null;
            $tgtAtToBal = $toOutletId !== '' ? $balancesByOutletItem->get($toOutletId.':'.$tpl->target_inventory_item_id) : null;
            $srcAtToBal = $toOutletId !== '' ? $balancesByOutletItem->get($toOutletId.':'.$tpl->source_inventory_item_id) : null;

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
