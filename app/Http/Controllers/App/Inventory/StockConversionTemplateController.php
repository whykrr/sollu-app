<?php

namespace App\Http\Controllers\App\Inventory;

use App\Enums\PermissionEnum;
use App\Enums\StockConversionLineRole;
use App\Enums\StockConversionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Inventory\Conversion\StoreStockConversionTemplateRequest;
use App\Http\Requests\App\Inventory\Conversion\UpdateStockConversionTemplateRequest;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockConversionTemplate;
use App\Models\Inventory\StockConversionTemplateLine;
use App\Models\Master\ProductPrice;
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
            ->filters($request->only(['search', 'query', 'is_active', 'template_type']));

        // Flat 1-level EXISTS catalog compatibility check (supports 1:1 bidirectional & multi-type lines)
        if ($fromOutletId !== '' || $toOutletId !== '') {
            $query->where(function (Builder $outer) use ($fromOutletId, $toOutletId) {
                $outer->where(function (Builder $oneToOne) use ($fromOutletId, $toOutletId) {
                    $oneToOne->where('stock_conversion_templates.template_type', StockConversionType::ONE_TO_ONE->value)
                        ->where(function (Builder $pair) use ($fromOutletId, $toOutletId) {
                            $pair->where(function (Builder $forward) use ($fromOutletId, $toOutletId) {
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
                })->orWhere(function (Builder $multi) use ($fromOutletId, $toOutletId) {
                    $multi->whereIn('stock_conversion_templates.template_type', [
                        StockConversionType::MANY_TO_ONE->value,
                        StockConversionType::ONE_TO_MANY->value,
                    ]);
                    if ($fromOutletId !== '') {
                        $multi->whereNotExists(function ($badSrc) use ($fromOutletId) {
                            $this->applyIncompatibleTemplateLineExists($badSrc, StockConversionLineRole::SOURCE->value, $fromOutletId, true);
                        });
                    }
                    if ($toOutletId !== '') {
                        $multi->whereNotExists(function ($badTgt) use ($toOutletId) {
                            $this->applyIncompatibleTemplateLineExists($badTgt, StockConversionLineRole::TARGET->value, $toOutletId, false);
                        });
                    }
                });
            });
        }

        $templates = $query
            ->with('lines')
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
            $template->load('lines');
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
            $updated->load('lines');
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

    protected function applyIncompatibleTemplateLineExists($sub, string $role, string $outletId, bool $allowPositiveBalance): void
    {
        $sub->select(DB::raw(1))
            ->from('stock_conversion_template_lines as sctl')
            ->join('inventory_items as ii', 'sctl.inventory_item_id', '=', 'ii.id')
            ->join('product_items as pi', 'ii.product_item_id', '=', 'pi.id')
            ->whereColumn('sctl.stock_conversion_template_id', 'stock_conversion_templates.id')
            ->where('sctl.role', $role)
            ->where(function ($incompatible) use ($outletId, $allowPositiveBalance) {
                $incompatible->where('ii.is_active', false)
                    ->orWhere('pi.track_inventory', false)
                    ->orWhereNotNull('pi.deleted_at')
                    ->orWhere(function ($noCatalog) use ($outletId, $allowPositiveBalance) {
                        $noCatalog->where('pi.item_type', '!=', 'raw_material')
                            ->whereNotExists(function ($op) use ($outletId) {
                                $op->select(DB::raw(1))
                                    ->from('outlet_product')
                                    ->whereColumn('outlet_product.product_id', 'pi.product_id')
                                    ->where('outlet_product.outlet_id', $outletId)
                                    ->where('outlet_product.is_enabled', true);
                            });

                        if ($allowPositiveBalance) {
                            $noCatalog->whereNotExists(function ($bal) use ($outletId) {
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
            ->flatMap(function (StockConversionTemplate $tpl) {
                $ids = [$tpl->source_inventory_item_id, $tpl->target_inventory_item_id];
                if ($tpl->relationLoaded('lines')) {
                    foreach ($tpl->lines as $line) {
                        $ids[] = $line->inventory_item_id;
                    }
                }

                return $ids;
            })
            ->filter()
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
            $tpl->setRelation('sourceInventoryItem', $tpl->source_inventory_item_id ? $itemsMap->get($tpl->source_inventory_item_id) : null);
            $tpl->setRelation('targetInventoryItem', $tpl->target_inventory_item_id ? $itemsMap->get($tpl->target_inventory_item_id) : null);

            if ($tpl->relationLoaded('lines')) {
                $tpl->lines->each(function (StockConversionTemplateLine $line) use ($itemsMap) {
                    $line->setRelation('inventoryItem', $itemsMap->get($line->inventory_item_id));
                });
            }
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

        $pricesByProduct = ($toOutletId !== '' && $productIds->isNotEmpty())
            ? ProductPrice::query()
                ->whereIn('product_id', $productIds)
                ->where(function ($q) use ($toOutletId) {
                    $q->where('outlet_id', $toOutletId)->orWhereNull('outlet_id');
                })
                ->get(['product_id', 'product_item_id', 'outlet_id', 'amount'])
                ->groupBy('product_id')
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
            $pricesByProduct,
            $isValidAt,
            $canViewHpp
        ) {
            $type = $tpl->template_type instanceof StockConversionType
                ? $tpl->template_type
                : (StockConversionType::tryFrom((string) ($tpl->template_type ?? 'one_to_one')) ?? StockConversionType::ONE_TO_ONE);

            if ($type === StockConversionType::ONE_TO_ONE) {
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

                return;
            }

            $tpl->setAttribute('suggested_reversed', false);
            if ($tpl->relationLoaded('lines')) {
                $tpl->lines->each(function (StockConversionTemplateLine $line) use ($fromOutletId, $toOutletId, $balancesByOutletItem, $pricesByProduct, $canViewHpp) {
                    $role = $line->role instanceof \BackedEnum ? $line->role->value : (string) $line->role;
                    $outletId = $role === 'source' ? $fromOutletId : $toOutletId;
                    $bal = $outletId !== '' ? $balancesByOutletItem->get($outletId.':'.$line->inventory_item_id) : null;
                    $line->setAttribute('current_stock', (float) ($bal?->current_stock ?? 0));

                    if ($role === 'target' && $toOutletId !== '') {
                        $pi = $line->inventoryItem?->productItem;
                        $productPrices = ($pi && $pi->product_id) ? $pricesByProduct->get($pi->product_id, collect()) : collect();
                        $itemPrices = $pi ? $productPrices->where('product_item_id', $pi->id) : collect();
                        $basePrices = $productPrices->whereNull('product_item_id');
                        $winning = $itemPrices->firstWhere('outlet_id', $toOutletId)
                            ?? $itemPrices->firstWhere('outlet_id', null)
                            ?? $basePrices->firstWhere('outlet_id', $toOutletId)
                            ?? $basePrices->firstWhere('outlet_id', null);
                        $line->setAttribute('selling_price', (float) ($winning?->amount ?? 0.0));
                    }

                    if ($canViewHpp) {
                        $avg = (float) ($bal?->average_cost ?? 0);
                        $line->setAttribute('average_cost', $avg > 0 ? $avg : (float) ($bal?->last_cost ?? 0));
                    }
                });
            }
        });
    }
}
