<?php

declare(strict_types=1);

namespace App\Services\App\Transaction;

use App\Models\Inventory\InventoryBalance;
use App\Models\Master\ModifierGroup;
use App\Models\Master\ModifierOption;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductPrice;
use App\Models\Master\VariantGroup;
use App\Models\Master\VariantGroupOption;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Services\Pos\PosPriceResolver;
use App\Services\Pos\PosSettingsPayloadBuilder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DeltaSyncService
{
    public function __construct(
        private readonly PosPriceResolver $priceResolver,
        private readonly PosSettingsPayloadBuilder $settingsPayloadBuilder,
    ) {}

    /**
     * Build lightweight, query-level optimized delta master catalog payload.
     * Zero cache policy: direct index seek without Redis cache overhead.
     *
     * @param  array<string>|null  $entities  List of specific entity types to sync, or null for all entities.
     */
    public function getDelta(OutletDevice $device, string $updatedSince, ?array $entities = null): array
    {
        $since = Carbon::parse($updatedSince);
        $outlet = $device->outlet;
        $outletId = $outlet->id;
        $businessId = $outlet->business_id;

        $includeAll = empty($entities);
        $wants = static fn (string ...$keys): bool => $includeAll || ! empty(array_intersect($keys, $entities ?? []));

        $shouldFetchBalances = $wants('inventory_balance');
        $shouldFetchProducts = $wants('product');
        $shouldFetchProductItems = $wants('product_item');
        $shouldFetchPrices = $wants('product_price', 'price');
        $shouldFetchDeletes = $wants('product', 'product_item');
        $shouldFetchVariants = $wants('product', 'product_item', 'variant', 'variants', 'variant_group', 'variant_groups');
        $shouldFetchModifiers = $wants('product', 'modifier', 'modifiers', 'modifier_group', 'modifier_groups');
        $shouldFetchSettings = $wants('setting', 'outlet_setting', 'settings');

        $needsProductData = $shouldFetchProducts || $shouldFetchPrices || $shouldFetchProductItems || $shouldFetchBalances || $shouldFetchDeletes || $shouldFetchVariants || $shouldFetchModifiers;

        // 1. Ambil ID produk yang aktif di outlet ini (beserta updated_at pivot untuk mendeteksi re-enable)
        $productIds = [];
        $reEnabledProductIds = [];
        $outletProductMap = collect();
        if ($needsProductData) {
            $outletProductRows = DB::table('outlet_product')
                ->where('outlet_id', $outletId)
                ->where('is_enabled', true)
                ->select(['product_id', 'is_available', 'updated_at'])
                ->get();

            $outletProductMap = $outletProductRows->keyBy('product_id');
            $productIds = $outletProductRows->pluck('product_id')->all();
            $reEnabledProductIds = $outletProductRows
                ->filter(fn ($row) => $row->updated_at !== null && Carbon::parse($row->updated_at)->isAfter($since))
                ->pluck('product_id')
                ->all();
        }

        // 2 & 4. Produk & Harga yang diperbarui sejak updated_since
        $updatedProducts = collect();
        $updatedPrices = [];

        if (! empty($productIds) && ($shouldFetchProducts || $shouldFetchPrices || $shouldFetchVariants || $shouldFetchModifiers)) {
            $targetProductIds = [];

            if ($shouldFetchProducts) {
                $targetProductIds = Product::where('business_id', $businessId)
                    ->whereIn('id', $productIds)
                    ->where('updated_at', '>', $since)
                    ->pluck('id')
                    ->all();

                if (! empty($reEnabledProductIds)) {
                    $targetProductIds = array_values(array_unique(array_merge($targetProductIds, $reEnabledProductIds)));
                }
            }

            if ($shouldFetchPrices) {
                $priceProductIds = ProductPrice::whereIn('product_id', $productIds)
                    ->where(function ($q) use ($outletId) {
                        $q->where('outlet_id', $outletId)
                            ->orWhereNull('outlet_id');
                    })
                    ->where('updated_at', '>', $since)
                    ->pluck('product_id')
                    ->all();

                $targetProductIds = array_values(array_unique(array_merge($targetProductIds, $priceProductIds)));
            }

            if ($shouldFetchVariants) {
                $variantProductIds = VariantGroup::whereIn('product_id', $productIds)
                    ->where('updated_at', '>', $since)
                    ->pluck('product_id')
                    ->all();

                $optionProductIds = DB::table('variant_group_options as vgo')
                    ->join('variant_groups as vg', 'vg.id', '=', 'vgo.variant_group_id')
                    ->whereIn('vg.product_id', $productIds)
                    ->where('vgo.updated_at', '>', $since)
                    ->pluck('vg.product_id')
                    ->all();

                $targetProductIds = array_values(array_unique(array_merge($targetProductIds, $variantProductIds, $optionProductIds)));
            }

            if (! empty($targetProductIds)) {
                $loadedProducts = Product::with([
                    'productItems' => fn ($q) => $q->where('item_type', 'variant_sku')
                        ->where('is_active', true)
                        ->select(['id', 'product_id', 'uom_id', 'track_inventory', 'item_type', 'is_active']),
                    'productItems.uom:id,name,code',
                    'productItems.inventoryItem:id,product_item_id,is_active',
                ])
                    ->where('business_id', $businessId)
                    ->whereIn('id', $targetProductIds)
                    ->select([
                        'id',
                        'business_id',
                        'product_category_id',
                        'product_type',
                        'name',
                        'code',
                        'description',
                        'image_url',
                        'is_show',
                        'sellable',
                        'has_variant',
                        'has_modifier',
                        'has_recipe',
                        'track_inventory',
                        'created_at',
                        'updated_at',
                    ])
                    ->get()
                    ->map(function ($product) use ($outletProductMap) {
                        $firstItem = $product->productItems->first();
                        $product->setAttribute('unit', $firstItem?->uom?->name ?? ($firstItem?->uom?->code ?? 'Pcs'));
                        $outletPivot = $outletProductMap->get($product->id);
                        $product->setAttribute(
                            'is_available',
                            (bool) $product->is_show && (bool) ($outletPivot->is_available ?? true)
                        );

                        return $product;
                    });

                $resolvedPrices = $this->priceResolver->resolveForOutlet($loadedProducts, $targetProductIds, $outletId);

                $updatedProducts = $loadedProducts->makeHidden('business_id');
                if ($shouldFetchPrices || ($shouldFetchProducts && ! empty($targetProductIds))) {
                    $updatedPrices = $resolvedPrices;
                }
            }
        }

        // 3. Product items (varian, SKU, barcode) yang dibuat atau diperbarui sejak updated_since
        $targetItemProductIds = $shouldFetchProducts ? $updatedProducts->pluck('id')->all() : [];
        $updatedProductItems = (! empty($productIds) && ($shouldFetchProductItems || ! empty($targetItemProductIds)))
            ? ProductItem::with([
                'uom:id,name,code',
                'inventoryItem:id,product_item_id,uom_id,name,minimum_stock,is_active',
                'inventoryItem.uom:id,name,code',
                'inventoryItem.productItem:id,product_id,sku,barcode,track_inventory,item_type,uom_id',
                'inventoryItem.productItem.uom:id,name,code',
            ])
                ->where('business_id', $businessId)
                ->whereIn('product_id', $productIds)
                ->where('item_type', 'variant_sku')
                ->where(function ($q) use ($since, $reEnabledProductIds, $shouldFetchProductItems, $targetItemProductIds) {
                    if ($shouldFetchProductItems) {
                        $q->where('updated_at', '>', $since);
                        if (! empty($reEnabledProductIds)) {
                            $q->orWhereIn('product_id', $reEnabledProductIds);
                        }
                    } else {
                        // entities=product (e.g. Reverb nudge): pull items for newly re-enabled or updated products
                        $q->where(function ($sub) use ($since, $targetItemProductIds) {
                            $sub->whereIn('product_id', $targetItemProductIds)
                                ->where('updated_at', '>', $since);
                        });
                        if (! empty($reEnabledProductIds)) {
                            $q->orWhereIn('product_id', $reEnabledProductIds);
                        }
                    }
                })
                ->select([
                    'id',
                    'product_id',
                    'business_id',
                    'uom_id',
                    'item_type',
                    'name',
                    'variant_combination',
                    'sku',
                    'barcode',
                    'track_inventory',
                    'is_show',
                    'sellable',
                    'is_active',
                    'created_at',
                    'updated_at',
                ])
                ->get()
                ->map(function ($item) {
                    $arr = $item->makeHidden('business_id')->toArray();
                    $arr['unit'] = $item->uom?->name ?? 'Pcs';

                    return $arr;
                })
            : collect();

        $affectedProductIds = array_values(array_unique(array_merge(
            $updatedProducts->pluck('id')->all(),
            $updatedProductItems->pluck('product_id')->filter()->all(),
        )));

        // 3b. Variant groups, options, dan modifier links untuk produk yang terdampak
        $updatedVariantGroups = collect();
        $updatedVariantGroupOptions = collect();
        $updatedProductItemVariantGroupOptions = collect();

        if ($shouldFetchVariants && ! empty($affectedProductIds)) {
            $updatedVariantGroups = VariantGroup::whereIn('product_id', $affectedProductIds)
                ->select(['id', 'product_id', 'name', 'sort_order', 'created_at', 'updated_at'])
                ->get();

            $variantGroupIds = $updatedVariantGroups->pluck('id')->all();
            if (! empty($variantGroupIds)) {
                $updatedVariantGroupOptions = VariantGroupOption::whereIn('variant_group_id', $variantGroupIds)
                    ->select(['id', 'variant_group_id', 'name', 'sort_order', 'created_at', 'updated_at'])
                    ->get();
            }

            $affectedProductItemIds = ProductItem::whereIn('product_id', $affectedProductIds)
                ->where('item_type', 'variant_sku')
                ->pluck('id')
                ->all();

            if (! empty($affectedProductItemIds)) {
                $updatedProductItemVariantGroupOptions = DB::table('product_item_variant_group_options')
                    ->whereIn('product_item_id', $affectedProductItemIds)
                    ->select(['product_item_id', 'variant_group_option_id'])
                    ->get();
            }
        }

        $updatedProductModifierGroups = collect();
        $updatedModifierGroups = collect();
        $updatedModifierOptions = collect();

        if ($shouldFetchModifiers) {
            if (! empty($affectedProductIds)) {
                $updatedProductModifierGroups = DB::table('product_modifier_groups')
                    ->whereIn('product_id', $affectedProductIds)
                    ->get();
            }

            $linkedModifierGroupIds = $updatedProductModifierGroups
                ->pluck('modifier_group_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $updatedModifierGroupIdsByOption = ModifierOption::whereHas('modifierGroup', fn ($q) => $q->where('business_id', $businessId))
                ->where('updated_at', '>', $since)
                ->pluck('modifier_group_id')
                ->unique()
                ->values()
                ->all();

            $updatedModifierGroups = ModifierGroup::where('business_id', $businessId)
                ->where(function ($q) use ($since, $linkedModifierGroupIds, $updatedModifierGroupIdsByOption) {
                    $q->where('updated_at', '>', $since);
                    $extraIds = array_values(array_unique(array_merge($linkedModifierGroupIds, $updatedModifierGroupIdsByOption)));
                    if (! empty($extraIds)) {
                        $q->orWhereIn('id', $extraIds);
                    }
                })
                ->select(['id', 'business_id', 'name', 'selection_type', 'max_select', 'is_required', 'created_at', 'updated_at'])
                ->get()
                ->makeHidden('business_id');

            $modifierGroupPks = $updatedModifierGroups->pluck('id')->all();
            if (! empty($modifierGroupPks)) {
                $updatedModifierOptions = ModifierOption::whereIn('modifier_group_id', $modifierGroupPks)
                    ->select(['id', 'modifier_group_id', 'name', 'additional_price', 'is_default', 'sort_order', 'created_at', 'updated_at'])
                    ->get();
            }
        }

        // 5. Saldo stok inventori yang bermutasi sejak updated_since pada outlet ini (+ produk yang baru di-re-enable)
        $reEnabledInventoryItemIds = (! empty($reEnabledProductIds) && ($shouldFetchBalances || $shouldFetchProducts || $shouldFetchProductItems))
            ? DB::table('inventory_items as ii')
                ->join('product_items as pi', 'pi.id', '=', 'ii.product_item_id')
                ->whereIn('pi.product_id', $reEnabledProductIds)
                ->where('pi.item_type', 'variant_sku')
                ->where('pi.is_active', true)
                ->where('ii.is_active', true)
                ->whereNull('pi.deleted_at')
                ->pluck('ii.id')
                ->all()
            : [];

        $updatedInventoryBalances = ($shouldFetchBalances || ! empty($reEnabledInventoryItemIds))
            ? InventoryBalance::where('outlet_id', $outletId)
                ->where(function ($q) use ($since, $shouldFetchBalances, $reEnabledInventoryItemIds) {
                    if ($shouldFetchBalances && ! empty($reEnabledInventoryItemIds)) {
                        $q->where('updated_at', '>', $since)
                            ->orWhereIn('inventory_item_id', $reEnabledInventoryItemIds);
                    } elseif ($shouldFetchBalances) {
                        $q->where('updated_at', '>', $since);
                    } else {
                        $q->whereIn('inventory_item_id', $reEnabledInventoryItemIds);
                    }
                })
                ->get()
                ->makeHidden(['business_id', 'outlet_id'])
            : collect();

        // 6 & 7. Produk dan product items yang di-soft-delete atau dinonaktifkan sejak updated_since
        $deletedProductIds = [];
        $deletedProductItemIds = [];

        if ($shouldFetchDeletes) {
            $softDeletedProductIds = Product::withTrashed()
                ->where('business_id', $businessId)
                ->whereNotNull('deleted_at')
                ->where('deleted_at', '>', $since)
                ->pluck('id')
                ->all();

            $disabledOutletProductIds = DB::table('outlet_product')
                ->where('outlet_id', $outletId)
                ->where('is_enabled', false)
                ->whereNotNull('updated_at')
                ->where('updated_at', '>', $since)
                ->pluck('product_id')
                ->all();

            $deletedProductIds = array_values(array_unique(array_merge($softDeletedProductIds, $disabledOutletProductIds)));

            $deletedProductItemIds = array_values(array_unique(ProductItem::withTrashed()
                ->where('business_id', $businessId)
                ->whereNotNull('deleted_at')
                ->where('deleted_at', '>', $since)
                ->pluck('id')
                ->all()));
        }

        // 8. Pengaturan Outlet (pajak, service fee, pembulatan, struk, dan profil outlet)
        $updatedSettings = null;
        $updatedOutletSettings = null;
        $updatedOutlet = null;

        if ($shouldFetchSettings) {
            $isExplicitSettingRequest = ! empty($entities) && (
                in_array('setting', $entities, true) ||
                in_array('outlet_setting', $entities, true) ||
                in_array('settings', $entities, true)
            );

            $hasMutatedSettings = DB::table('outlet_settings')
                ->where('outlet_id', $outletId)
                ->where('updated_at', '>', $since)
                ->exists();

            $freshOutlet = Outlet::with('business')->find($outletId) ?? $outlet;
            $hasMutatedOutlet = $freshOutlet->updated_at !== null && $freshOutlet->updated_at->isAfter($since);
            $hasMutatedBusiness = $freshOutlet->business?->updated_at !== null && $freshOutlet->business->updated_at->isAfter($since);
            $hasMutatedSubscription = DB::table('subscriptions')
                ->where('business_id', $businessId)
                ->where('updated_at', '>', $since)
                ->exists();

            if ($isExplicitSettingRequest || $hasMutatedSettings || $hasMutatedOutlet || $hasMutatedBusiness || $hasMutatedSubscription) {
                $outletSettings = OutletSetting::where('outlet_id', $outletId)
                    ->get()
                    ->makeHidden('outlet_id');

                $updatedSettings = $this->settingsPayloadBuilder->buildStructuredSettings($freshOutlet, $outletSettings);
                $updatedOutletSettings = $outletSettings;
                $updatedOutlet = $this->settingsPayloadBuilder->buildOutletProfile($freshOutlet);
            }
        }

        return [
            'synced_at' => now()->toIso8601String(),
            'updated_products' => $updatedProducts,
            'updated_product_items' => $updatedProductItems,
            'updated_prices' => $updatedPrices,
            'updated_inventory_balances' => $updatedInventoryBalances,
            'variant_groups' => $updatedVariantGroups,
            'variant_group_options' => $updatedVariantGroupOptions,
            'product_item_variant_group_options' => $updatedProductItemVariantGroupOptions,
            'product_modifier_groups' => $updatedProductModifierGroups,
            'modifier_groups' => $updatedModifierGroups,
            'modifier_options' => $updatedModifierOptions,
            'deleted_product_ids' => $deletedProductIds,
            'deleted_product_item_ids' => $deletedProductItemIds,
            'settings' => $updatedSettings,
            'outlet_settings' => $updatedOutletSettings,
            'outlet' => $updatedOutlet,
        ];
    }
}
