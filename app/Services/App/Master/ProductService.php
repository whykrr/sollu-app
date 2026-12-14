<?php

namespace App\Services\App\Master;

use App\Enums\FeatureEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\ProductTypeEnum;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAdjustmentItem;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Inventory\StockOpeningBalanceItem;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\StockAdjustmentService;
use App\Services\App\Inventory\StockOpeningBalanceService;
use App\Services\Core\ImageOptimizerService;
use App\Services\Pos\PosNudgeQueueService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductService
{
    public function __construct(
        protected AuditLogService $auditLogService,
        protected InventoryService $inventoryService,
        protected RecipeService $recipeService,
        protected ?ImageOptimizerService $imageOptimizerService = null,
        protected ?InventoryCostingService $costingService = null,
        protected ?StockAdjustmentService $stockAdjustmentService = null,
        protected ?StockOpeningBalanceService $stockOpeningBalanceService = null
    ) {
        $this->imageOptimizerService = $imageOptimizerService ?? app(ImageOptimizerService::class);
        $this->costingService = $costingService ?? app(InventoryCostingService::class);
        $this->stockAdjustmentService = $stockAdjustmentService ?? app(StockAdjustmentService::class);
        $this->stockOpeningBalanceService = $stockOpeningBalanceService ?? app(StockOpeningBalanceService::class);
    }

    /**
     * Create a basic, service, or bundle product.
     */
    public function createProduct(array $data): Product
    {
        return DB::transaction(function () use ($data) {
            $productType = $data['product_type'] ?? 'basic';
            if ($productType === 'service') {
                $data['track_inventory'] = false;
                $data['has_variant'] = false;
                $data['has_recipe'] = false;
            } elseif ($productType === 'bundle') {
                $data['track_inventory'] = false;
                $data['has_variant'] = false;
                $data['has_modifier'] = false;
                $data['has_recipe'] = false;
            }

            // 1. Visibility flags (independent: sellable controls Faktur Penjualan, is_show controls Kasir)
            $sellable = (bool) ($data['sellable'] ?? true);
            $isShow = (bool) ($data['is_show'] ?? true);

            // 2. Feature Gating Resolution
            $business = $data['_preloaded_business'] ?? Business::findCached($data['business_id']) ?? Business::find($data['business_id']);
            $data['_preloaded_business'] = $business;
            $hasActiveSub = $business && $business->getActiveSubscriptionWithPlan();

            $canUseVariant = ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_VARIANT);
            $hasVariant = $canUseVariant && ($data['has_variant'] ?? false);

            $canUseRecipe = ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_BOM);
            $hasRecipe = $canUseRecipe && ($data['has_recipe'] ?? false);

            $canUseModifier = ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_MODIFIER);
            $hasModifier = $canUseModifier && ($data['has_modifier'] ?? false);

            $canUseInventory = ! $hasActiveSub || $business->hasFeature(FeatureEnum::INVENTORY_MANAGEMENT);
            $trackInventory = $canUseInventory && (bool) ($data['track_inventory'] ?? false);

            $product = Product::create([
                'business_id' => $data['business_id'],
                'product_category_id' => $data['product_category_id'] ?? null,
                'product_type' => $productType,
                'has_variant' => $hasVariant,
                'has_modifier' => $hasModifier,
                'has_recipe' => $hasRecipe,
                'track_inventory' => $trackInventory,
                'code' => $data['code'] ?? null,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'image_url' => $data['image_url'] ?? null,
                'is_show' => $isShow,
                'sellable' => $sellable,
                'purchasable' => (bool) ($data['purchasable'] ?? false),
            ]);

            // 3. Outlets Sync & Resolution
            $activeOutletIds = $this->syncProductOutlets(
                $product,
                $data['outlets'] ?? null,
                true,
                $data['_preloaded_active_outlet_ids'] ?? null
            );

            // 4. Unified Item Pattern
            if (! $product->has_variant) {
                $defaultSku = ! empty($data['code']) ? $data['code'] : ($product->code ?: ('PRD-'.strtoupper(Str::random(6))));

                $defaultItem = ProductItem::create([
                    'business_id' => $product->business_id,
                    'product_id' => $product->id,
                    'uom_id' => $product->track_inventory ? ($data['uom_id'] ?? null) : null,
                    'item_type' => 'variant_sku',
                    'name' => $product->name,
                    'variant_combination' => null, // INVARIANT: null for single products
                    'sku' => $defaultSku,
                    'barcode' => $data['barcode'] ?? null,
                    'track_inventory' => $product->track_inventory,
                    'is_show' => $product->is_show,
                    'sellable' => $product->sellable,
                    'is_active' => true,
                ]);

                // Decoupled Inventory: ONLY link when track_inventory is true
                if ($product->track_inventory) {
                    $invItem = $this->inventoryService->linkInventoryItem($defaultItem, [
                        'uom_id' => $data['uom_id'] ?? null,
                        'min_stock' => $data['minimum_stock'] ?? ($data['min_stock'] ?? 0),
                    ], $activeOutletIds);

                    $data['_is_new_inventory_item'] = $invItem->wasRecentlyCreated;
                    $this->recordInitialStocksForProductItem($product, $invItem, $data, $activeOutletIds);
                }

                // Base Price linked to default ProductItem
                $product->prices()->create([
                    'outlet_id' => null,
                    'product_item_id' => $defaultItem->id,
                    'amount' => $data['base_price'],
                ]);

                // Outlet Prices linked to default ProductItem
                if (! empty($data['outlet_prices'])) {
                    foreach ($data['outlet_prices'] as $op) {
                        $product->prices()->create([
                            'outlet_id' => $op['outlet_id'],
                            'product_item_id' => $defaultItem->id,
                            'amount' => $op['amount'],
                        ]);
                    }
                }
            } else {
                // Varian: Parent Base Price
                $product->prices()->create([
                    'outlet_id' => null,
                    'product_item_id' => null,
                    'amount' => $data['base_price'],
                ]);

                $this->createVariantMatrix($product, $data, $activeOutletIds);
            }

            // Recipe / BOM
            if ($product->isBasic() && $product->has_recipe && ! empty($data['recipes'])) {
                $this->recipeService->syncRecipe($product, $data['recipes']);
            }

            // Bundle Components
            if ($product->isBundle() && ! empty($data['bundle_items'])) {
                foreach ($data['bundle_items'] as $idx => $bi) {
                    $product->bundleItems()->create([
                        'component_product_id' => $bi['component_product_id'],
                        'component_product_item_id' => $bi['component_product_item_id'] ?? null,
                        'qty' => $bi['qty'],
                        'sort_order' => $idx,
                    ]);
                }
            }

            // Modifiers
            if ($product->has_modifier && ! empty($data['modifier_groups'])) {
                $modIds = array_column($data['modifier_groups'], 'modifier_group_id');
                $product->modifierGroups()->sync($modIds);
            }

            // Multiple Images
            if (isset($data['images'])) {
                $this->processProductImages($product, $data['images']);
            }

            if (empty($data['_skip_audit_log'])) {
                $this->auditLogService->log($product->business_id, 'product', $product->id, 'created', null, $product->toArray());
            }

            return $product;
        });
    }

    /**
     * Create Variant Matrix and populate pivot table product_item_variant_group_options.
     */
    public function createVariantMatrix(Product $product, array $data, array $activeOutletIds): void
    {
        $optionMap = [];
        if (! empty($data['variants'])) {
            foreach ($data['variants'] as $idx => $vData) {
                $vg = $product->variantGroups()->create([
                    'name' => $vData['name'],
                    'sort_order' => $idx,
                ]);
                foreach ($vData['options'] as $oIdx => $oData) {
                    $opt = $vg->options()->create([
                        'name' => $oData['name'],
                        'sort_order' => $oIdx,
                    ]);
                    $optionMap[$vData['name'].':'.$oData['name']] = $opt->id;
                }
            }
        }

        if (! empty($data['variant_combinations'])) {
            foreach ($data['variant_combinations'] as $combo) {
                $optIds = [];
                foreach ($combo['options'] as $groupName => $optName) {
                    if (isset($optionMap[$groupName.':'.$optName])) {
                        $optIds[] = $optionMap[$groupName.':'.$optName];
                    }
                }

                $isTrackInventory = array_key_exists('track_inventory', $combo)
                    ? (bool) $combo['track_inventory']
                    : (bool) $product->track_inventory;

                $isSellable = array_key_exists('sellable', $combo)
                    ? (bool) $combo['sellable']
                    : (bool) $product->sellable;
                if (! $product->sellable) {
                    $isSellable = false;
                }

                $isActive = array_key_exists('is_active', $combo)
                    ? (bool) $combo['is_active']
                    : true;

                $isShow = array_key_exists('is_show', $combo)
                    ? (bool) $combo['is_show']
                    : (bool) $product->is_show;
                if (! $product->is_show) {
                    $isShow = false;
                }

                $comboString = implode(' - ', $combo['options']);
                $sku = $combo['sku'] ?? null;
                if (empty($sku)) {
                    $sku = ($product->code ?: 'PRD').'-'.strtoupper(Str::random(4));
                }

                $variantItem = ProductItem::create([
                    'business_id' => $product->business_id,
                    'product_id' => $product->id,
                    'uom_id' => $isTrackInventory ? ($data['uom_id'] ?? null) : null,
                    'item_type' => 'variant_sku',
                    'name' => $product->name.' - '.$comboString,
                    'variant_combination' => $comboString,
                    'sku' => $sku,
                    'barcode' => $combo['barcode'] ?? null,
                    'track_inventory' => $isTrackInventory,
                    'is_show' => $isShow,
                    'sellable' => $isSellable,
                    'is_active' => $isActive,
                ]);

                // Populate pivot table product_item_variant_group_options
                if (! empty($optIds)) {
                    $variantItem->variantGroupOptions()->sync($optIds);
                }

                // Decoupled Inventory: ONLY link when track_inventory AND is_active
                if ($isTrackInventory && $isActive) {
                    $this->linkVariantInventoryAndInitialStock($product, $variantItem, $data, $combo, $activeOutletIds);
                }

                // Combination Base Price
                if (isset($combo['price'])) {
                    $product->prices()->create([
                        'outlet_id' => null,
                        'product_item_id' => $variantItem->id,
                        'amount' => $combo['price'],
                    ]);
                }

                // Combination Outlet Prices
                if (! empty($combo['outlet_prices'])) {
                    foreach ($combo['outlet_prices'] as $op) {
                        $product->prices()->create([
                            'outlet_id' => $op['outlet_id'],
                            'product_item_id' => $variantItem->id,
                            'amount' => $op['amount'],
                        ]);
                    }
                }
            }
        }
    }

    /**
     * Update product details, causality, items, and inventory decoupling.
     */
    public function updateProduct(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data) {
            $skipAuditLog = ! empty($data['_skip_audit_log']);
            $before = $skipAuditLog ? [] : $product->toArray();

            $productType = $data['product_type'] ?? $product->product_type;
            if ($productType === 'service') {
                $data['track_inventory'] = false;
                $data['has_variant'] = false;
                $data['has_recipe'] = false;
            } elseif ($productType === 'bundle') {
                $data['track_inventory'] = false;
                $data['has_variant'] = false;
                $data['has_modifier'] = false;
                $data['has_recipe'] = false;
            }

            // Visibility flags (independent: sellable controls Faktur Penjualan, is_show controls Kasir)
            $sellable = array_key_exists('sellable', $data)
                ? (bool) $data['sellable']
                : (bool) $product->sellable;

            $isShow = array_key_exists('is_show', $data)
                ? (bool) $data['is_show']
                : (bool) $product->is_show;

            // Feature Gating Evaluation
            $business = $data['_preloaded_business'] ?? Business::findCached($product->business_id) ?? Business::find($product->business_id);
            $data['_preloaded_business'] = $business;
            $hasActiveSub = $business && $business->getActiveSubscriptionWithPlan();

            $canUseVariant = ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_VARIANT);
            $hasVariant = $canUseVariant && (array_key_exists('has_variant', $data) ? (bool) $data['has_variant'] : (bool) $product->has_variant);

            $canUseRecipe = ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_BOM);
            $hasRecipe = $canUseRecipe && (array_key_exists('has_recipe', $data) ? (bool) $data['has_recipe'] : (bool) $product->has_recipe);

            $canUseModifier = ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_MODIFIER);
            $hasModifier = $canUseModifier && (array_key_exists('has_modifier', $data) ? (bool) $data['has_modifier'] : (bool) $product->has_modifier);

            $canUseInventory = ! $hasActiveSub || $business->hasFeature(FeatureEnum::INVENTORY_MANAGEMENT);
            $trackInventory = $canUseInventory && (array_key_exists('track_inventory', $data) ? (bool) $data['track_inventory'] : (bool) $product->track_inventory);

            $product->update([
                'product_category_id' => $data['product_category_id'] ?? $product->product_category_id,
                'product_type' => $productType,
                'has_variant' => $hasVariant,
                'has_modifier' => $hasModifier,
                'has_recipe' => $hasRecipe,
                'track_inventory' => $trackInventory,
                'code' => array_key_exists('code', $data) ? $data['code'] : $product->code,
                'name' => $data['name'] ?? $product->name,
                'description' => $data['description'] ?? $product->description,
                'image_url' => $data['image_url'] ?? $product->image_url,
                'is_show' => $isShow,
                'sellable' => $sellable,
                'purchasable' => array_key_exists('purchasable', $data) ? (bool) $data['purchasable'] : (bool) $product->purchasable,
            ]);

            $activeOutletIds = $this->syncProductOutlets(
                $product,
                $data['outlets'] ?? null,
                false,
                $data['_preloaded_active_outlet_ids'] ?? null
            );

            // Single Product Unified Item Handling
            if ($product->isBasic() && ! $product->has_variant) {
                $existingItems = ProductItem::where('product_id', $product->id)->with('inventoryItem')->get();
                $defaultItem = $existingItems->firstWhere('variant_combination', null) ?? $existingItems->first();

                $sku = array_key_exists('code', $data) ? $data['code'] : ($defaultItem?->sku ?: $product->code);
                if (empty($sku)) {
                    $sku = 'PRD-'.strtoupper(Str::random(6));
                }
                $barcode = array_key_exists('barcode', $data) ? $data['barcode'] : $defaultItem?->barcode;

                if (! $defaultItem) {
                    $defaultItem = ProductItem::create([
                        'business_id' => $product->business_id,
                        'product_id' => $product->id,
                        'uom_id' => $product->track_inventory ? ($data['uom_id'] ?? null) : null,
                        'item_type' => 'variant_sku',
                        'name' => $product->name,
                        'variant_combination' => null,
                        'sku' => $sku,
                        'barcode' => $barcode,
                        'track_inventory' => $product->track_inventory,
                        'is_show' => $product->is_show,
                        'sellable' => $product->sellable,
                        'is_active' => true,
                    ]);
                } else {
                    $defaultItem->update([
                        'name' => $product->name,
                        'variant_combination' => null,
                        'sku' => $sku,
                        'barcode' => $barcode,
                        'track_inventory' => $product->track_inventory,
                        'uom_id' => $product->track_inventory ? ($data['uom_id'] ?? $defaultItem->uom_id) : null,
                        'is_show' => $product->is_show,
                        'sellable' => $product->sellable,
                        'is_active' => true,
                    ]);
                }

                // Clean up any extra items if converting from variant to single
                if ($existingItems->count() > 1) {
                    $existingItems->where('id', '!=', $defaultItem->id)->each(function ($item) {
                        $item->update(['is_active' => false]);
                        if ($item->inventoryItem) {
                            $item->inventoryItem->update(['is_active' => false]);
                        }
                        $item->delete();
                    });
                }
                $product->variantGroups()->delete();

                // Decoupled Inventory
                if ($product->track_inventory) {
                    $invItemData = [
                        'uom_id' => $data['uom_id'] ?? null,
                    ];
                    if (array_key_exists('minimum_stock', $data)) {
                        $invItemData['minimum_stock'] = $data['minimum_stock'];
                    } elseif (array_key_exists('min_stock', $data)) {
                        $invItemData['minimum_stock'] = $data['min_stock'];
                    }

                    $invItem = $this->inventoryService->linkInventoryItem($defaultItem, $invItemData, $activeOutletIds);

                    $data['_is_new_inventory_item'] = $invItem->wasRecentlyCreated;
                    $this->recordInitialStocksForProductItem($product, $invItem, $data, $activeOutletIds);
                } elseif ($defaultItem->inventoryItem) {
                    $defaultItem->inventoryItem->update(['is_active' => false]);
                }

                // Price Updates
                if (isset($data['base_price'])) {
                    $existingBasePrice = $product->prices()->whereNull('outlet_id')->first();
                    $newAmount = (float) $data['base_price'];
                    if (! $existingBasePrice || (float) $existingBasePrice->amount !== $newAmount || $existingBasePrice->product_item_id !== $defaultItem->id) {
                        $product->prices()->whereNull('outlet_id')->delete();
                        $product->prices()->create([
                            'outlet_id' => null,
                            'product_item_id' => $defaultItem->id,
                            'amount' => $data['base_price'],
                        ]);
                    }
                }

                if (isset($data['outlet_prices'])) {
                    $product->prices()->whereNotNull('outlet_id')->delete();
                    foreach ($data['outlet_prices'] as $op) {
                        $product->prices()->create([
                            'outlet_id' => $op['outlet_id'],
                            'product_item_id' => $defaultItem->id,
                            'amount' => $op['amount'],
                        ]);
                    }
                }
            } elseif ($product->isBasic() && $product->has_variant) {
                if (isset($data['variants'])) {
                    $this->updateVariantMatrix($product, $data, $activeOutletIds);
                }
                if (! $product->sellable) {
                    $product->productItems()->update([
                        'sellable' => false,
                    ]);
                }
                if (! $product->is_show) {
                    $product->productItems()->update([
                        'is_show' => false,
                    ]);
                }
            } elseif (! $product->isBasic()) {
                $product->variantGroups()->delete();
            }

            // Modifier Sync
            $modSyncChanges = ['attached' => [], 'detached' => [], 'updated' => []];
            if ($product->has_modifier && isset($data['modifier_groups'])) {
                $modIds = array_column($data['modifier_groups'], 'modifier_group_id');
                $modSyncChanges = $product->modifierGroups()->sync($modIds);
            } elseif (! $product->has_modifier) {
                $modSyncChanges = $product->modifierGroups()->sync([]);
            }

            if ((! empty($modSyncChanges['attached']) || ! empty($modSyncChanges['detached']) || ! empty($modSyncChanges['updated'])) && ! $product->wasChanged()) {
                $product->touch();
            }

            // Recipe Sync
            if ($product->isBasic() && $product->has_recipe && ! empty($data['recipes'])) {
                $this->recipeService->syncRecipe($product, $data['recipes']);
            } elseif (! $product->has_recipe) {
                $product->recipeVersions()->where('is_active', true)->update(['is_active' => false]);
            }

            // Bundle Sync
            if ($product->isBundle() && isset($data['bundle_items'])) {
                $product->bundleItems()->delete();
                foreach ($data['bundle_items'] as $idx => $bi) {
                    $product->bundleItems()->create([
                        'component_product_id' => $bi['component_product_id'],
                        'component_product_item_id' => $bi['component_product_item_id'] ?? null,
                        'qty' => $bi['qty'],
                        'sort_order' => $idx,
                    ]);
                }
            } elseif (! $product->isBundle()) {
                $product->bundleItems()->delete();
            }

            // Images
            if (isset($data['images'])) {
                $this->processProductImages($product, $data['images']);
            }

            if (! $skipAuditLog) {
                $this->auditLogService->log($product->business_id, 'product', $product->id, 'updated', $before, $product->toArray());
            }

            return $product;
        });
    }

    /**
     * Update Variant Matrix and sync pivot table product_item_variant_group_options.
     */
    public function updateVariantMatrix(Product $product, array $data, array $activeOutletIds): void
    {
        $optionMap = [];
        $currentGroupIds = [];
        $deletedOptionsCount = 0;

        $existingGroups = $product->variantGroups()->with('options')->get()->keyBy('name');

        foreach ($data['variants'] as $idx => $vData) {
            $vg = $existingGroups->get($vData['name']);
            if (! $vg) {
                $vg = $product->variantGroups()->create([
                    'name' => $vData['name'],
                    'sort_order' => $idx,
                ]);
                $existingOpts = collect();
            } else {
                if ((int) $vg->sort_order !== (int) $idx) {
                    $vg->update(['sort_order' => $idx]);
                }
                $existingOpts = $vg->relationLoaded('options') ? $vg->options->keyBy('name') : collect();
            }
            $currentGroupIds[] = $vg->id;

            $currentOptionIds = [];
            foreach ($vData['options'] as $oIdx => $oData) {
                $opt = $existingOpts->get($oData['name']);
                if (! $opt) {
                    $opt = $vg->options()->create([
                        'name' => $oData['name'],
                        'sort_order' => $oIdx,
                    ]);
                } elseif ((int) $opt->sort_order !== (int) $oIdx) {
                    $opt->update(['sort_order' => $oIdx]);
                }
                $currentOptionIds[] = $opt->id;
                $optionMap[$vData['name'].':'.$oData['name']] = $opt->id;
            }

            if ($existingOpts->pluck('id')->diff($currentOptionIds)->isNotEmpty()) {
                $deletedOptionsCount += $vg->options()->whereNotIn('id', $currentOptionIds)->delete();
            }
        }

        $deletedGroupsCount = 0;
        if ($existingGroups->pluck('id')->diff($currentGroupIds)->isNotEmpty()) {
            $deletedGroupsCount = $product->variantGroups()->whereNotIn('id', $currentGroupIds)->delete();
        }

        if (($deletedOptionsCount > 0 || $deletedGroupsCount > 0) && ! $product->wasChanged()) {
            $product->touch();
        }

        $processedItemIds = [];
        if (isset($data['variant_combinations'])) {
            $existingItems = ProductItem::where('product_id', $product->id)
                ->with(['inventoryItem', 'variantGroupOptions:id'])
                ->get();
            $existingBySku = $existingItems->whereNotNull('sku')->keyBy('sku');
            $existingByCombo = $existingItems->whereNotNull('variant_combination')->keyBy('variant_combination');
            $existingPrices = $product->prices()->get();

            foreach ($data['variant_combinations'] as $combo) {
                $optIds = [];
                foreach ($combo['options'] as $groupName => $optName) {
                    if (isset($optionMap[$groupName.':'.$optName])) {
                        $optIds[] = $optionMap[$groupName.':'.$optName];
                    }
                }

                $comboString = implode(' - ', $combo['options']);
                $invItem = null;

                if (! empty($combo['sku'])) {
                    $invItem = $existingBySku->get($combo['sku']);
                }
                if (! $invItem) {
                    $invItem = $existingByCombo->get($comboString);
                }

                $isTrackInventory = array_key_exists('track_inventory', $combo)
                    ? (bool) $combo['track_inventory']
                    : (bool) $product->track_inventory;

                $isSellable = array_key_exists('sellable', $combo)
                    ? (bool) $combo['sellable']
                    : (bool) $product->sellable;
                if (! $product->sellable) {
                    $isSellable = false;
                }

                $isActive = array_key_exists('is_active', $combo)
                    ? (bool) $combo['is_active']
                    : true;

                $isShow = array_key_exists('is_show', $combo)
                    ? (bool) $combo['is_show']
                    : (bool) $product->is_show;
                if (! $product->is_show) {
                    $isShow = false;
                }

                $sku = array_key_exists('sku', $combo) ? $combo['sku'] : $invItem?->sku;
                if (empty($sku)) {
                    $sku = ($product->code ?: 'PRD').'-'.strtoupper(Str::random(4));
                }

                if (! $invItem) {
                    $invItem = ProductItem::create([
                        'business_id' => $product->business_id,
                        'product_id' => $product->id,
                        'uom_id' => $isTrackInventory ? ($data['uom_id'] ?? null) : null,
                        'item_type' => 'variant_sku',
                        'name' => $product->name.' - '.$comboString,
                        'variant_combination' => $comboString,
                        'sku' => $sku,
                        'barcode' => $combo['barcode'] ?? null,
                        'track_inventory' => $isTrackInventory,
                        'is_show' => $isShow,
                        'sellable' => $isSellable,
                        'is_active' => $isActive,
                    ]);
                    if (! empty($invItem->sku)) {
                        $existingBySku->put($invItem->sku, $invItem);
                    }
                    if (! empty($invItem->variant_combination)) {
                        $existingByCombo->put($invItem->variant_combination, $invItem);
                    }
                } else {
                    $invItem->update([
                        'name' => $product->name.' - '.$comboString,
                        'variant_combination' => $comboString,
                        'sku' => $sku,
                        'barcode' => array_key_exists('barcode', $combo) ? $combo['barcode'] : $invItem->barcode,
                        'uom_id' => $isTrackInventory ? ($data['uom_id'] ?? null) : null,
                        'track_inventory' => $isTrackInventory,
                        'is_show' => $isShow,
                        'sellable' => $isSellable,
                        'is_active' => $isActive,
                    ]);
                }

                $processedItemIds[] = $invItem->id;

                // Sync pivot table product_item_variant_group_options only when changed
                if (! empty($optIds)) {
                    $currentOptIds = $invItem->relationLoaded('variantGroupOptions')
                        ? $invItem->variantGroupOptions->pluck('id')->all()
                        : [];
                    $sortedTarget = $optIds;
                    $sortedCurrent = $currentOptIds;
                    sort($sortedTarget);
                    sort($sortedCurrent);

                    if ($sortedTarget !== $sortedCurrent) {
                        $invItem->variantGroupOptions()->sync($optIds);
                    }
                }

                if ($isTrackInventory && $isActive) {
                    $this->linkVariantInventoryAndInitialStock($product, $invItem, $data, $combo, $activeOutletIds);
                } elseif ($invItem->inventoryItem) {
                    $invItem->inventoryItem->update([
                        'name' => $invItem->name,
                        'uom_id' => $isTrackInventory ? ($data['uom_id'] ?? null) : null,
                        'is_active' => false,
                    ]);
                }

                $itemPrices = $existingPrices->where('product_item_id', $invItem->id);

                if (isset($combo['price'])) {
                    $basePriceRow = $itemPrices->firstWhere('outlet_id', null);
                    if ($basePriceRow) {
                        if ((float) $basePriceRow->amount !== (float) $combo['price']) {
                            $basePriceRow->update(['amount' => $combo['price']]);
                        }
                    } else {
                        $product->prices()->create([
                            'outlet_id' => null,
                            'product_item_id' => $invItem->id,
                            'amount' => $combo['price'],
                        ]);
                    }
                }

                $hasExistingOutletPrices = $itemPrices->whereNotNull('outlet_id')->isNotEmpty();
                if ($hasExistingOutletPrices) {
                    $product->prices()->where('product_item_id', $invItem->id)->whereNotNull('outlet_id')->delete();
                }
                if (! empty($combo['outlet_prices'])) {
                    foreach ($combo['outlet_prices'] as $op) {
                        $product->prices()->create([
                            'outlet_id' => $op['outlet_id'],
                            'product_item_id' => $invItem->id,
                            'amount' => $op['amount'],
                        ]);
                    }
                }
            }
        }

        // Deactivate removed combinations
        $toDeactivate = ProductItem::where('product_id', $product->id)
            ->whereNotIn('id', $processedItemIds)
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        if (! empty($toDeactivate)) {
            ProductItem::whereIn('id', $toDeactivate)->update(['is_active' => false]);
            InventoryItem::whereIn('product_item_id', $toDeactivate)->update(['is_active' => false]);

            $nudgeOutletIds = ! empty($activeOutletIds)
                ? $activeOutletIds
                : Outlet::where('business_id', $product->business_id)->where('is_active', true)->pluck('id')->all();
            if (! empty($nudgeOutletIds)) {
                app(PosNudgeQueueService::class)->queueSignalsForOutlets($nudgeOutletIds, 'product_item');
            }
        }
    }

    /**
     * Create Service Product with Unified Item Pattern.
     */
    public function createService(array $data): Product
    {
        return DB::transaction(function () use ($data) {
            $sellable = (bool) ($data['sellable'] ?? true);
            $isShow = (bool) ($data['is_show'] ?? true);

            $product = Product::create([
                'business_id' => $data['business_id'],
                'product_category_id' => $data['product_category_id'] ?? null,
                'product_type' => ProductTypeEnum::SERVICE,
                'has_variant' => false,
                'has_modifier' => false,
                'has_recipe' => false,
                'track_inventory' => false,
                'code' => $data['code'] ?? null,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'image_url' => $data['image_url'] ?? null,
                'is_show' => $isShow,
                'sellable' => $sellable,
                'purchasable' => false,
            ]);

            $this->syncProductOutlets($product, $data['outlets'] ?? null);

            // Unified Item Pattern: Default ProductItem for Service
            $defaultSku = ! empty($data['code']) ? $data['code'] : ('SRV-'.strtoupper(Str::random(6)));
            $defaultItem = ProductItem::create([
                'business_id' => $product->business_id,
                'product_id' => $product->id,
                'uom_id' => null,
                'item_type' => 'variant_sku',
                'name' => $product->name,
                'variant_combination' => null,
                'sku' => $defaultSku,
                'barcode' => $data['barcode'] ?? null,
                'track_inventory' => false,
                'is_show' => $product->is_show,
                'sellable' => $product->sellable,
                'is_active' => true,
            ]);

            // Base Price
            $product->prices()->create([
                'outlet_id' => null,
                'product_item_id' => $defaultItem->id,
                'amount' => $data['base_price'],
            ]);

            // Outlet Prices
            if (! empty($data['outlet_prices'])) {
                foreach ($data['outlet_prices'] as $op) {
                    $product->prices()->create([
                        'outlet_id' => $op['outlet_id'],
                        'product_item_id' => $defaultItem->id,
                        'amount' => $op['amount'],
                    ]);
                }
            }

            if (isset($data['images'])) {
                $this->processProductImages($product, $data['images']);
            }

            if (empty($data['_skip_audit_log'])) {
                $this->auditLogService->log($product->business_id, 'product', $product->id, 'created', null, $product->toArray());
            }

            return $product;
        });
    }

    /**
     * Update Service Product with Unified Item Pattern.
     */
    public function updateService(Product $service, array $data): Product
    {
        return DB::transaction(function () use ($service, $data) {
            $before = $service->toArray();

            $sellable = array_key_exists('sellable', $data) ? (bool) $data['sellable'] : (bool) $service->sellable;
            $isShow = array_key_exists('is_show', $data) ? (bool) $data['is_show'] : (bool) $service->is_show;

            $service->update([
                'product_category_id' => $data['product_category_id'] ?? $service->product_category_id,
                'product_type' => ProductTypeEnum::SERVICE,
                'has_variant' => false,
                'has_modifier' => false,
                'has_recipe' => false,
                'track_inventory' => false,
                'code' => array_key_exists('code', $data) ? $data['code'] : $service->code,
                'name' => $data['name'] ?? $service->name,
                'description' => $data['description'] ?? $service->description,
                'image_url' => $data['image_url'] ?? $service->image_url,
                'is_show' => $isShow,
                'sellable' => $sellable,
                'purchasable' => false,
            ]);

            $this->syncProductOutlets($service, $data['outlets'] ?? null, true, $data['_preloaded_active_outlet_ids'] ?? null);

            // Single default item
            $defaultItem = ProductItem::where('product_id', $service->id)->first();
            $sku = array_key_exists('code', $data) ? $data['code'] : ($defaultItem?->sku ?: $service->code);
            if (empty($sku)) {
                $sku = 'SRV-'.strtoupper(Str::random(6));
            }

            if (! $defaultItem) {
                $defaultItem = ProductItem::create([
                    'business_id' => $service->business_id,
                    'product_id' => $service->id,
                    'item_type' => 'variant_sku',
                    'name' => $service->name,
                    'variant_combination' => null,
                    'sku' => $sku,
                    'barcode' => $data['barcode'] ?? null,
                    'track_inventory' => false,
                    'is_show' => $service->is_show,
                    'sellable' => $service->sellable,
                    'is_active' => true,
                ]);
            } else {
                $defaultItem->update([
                    'name' => $service->name,
                    'variant_combination' => null,
                    'sku' => $sku,
                    'barcode' => array_key_exists('barcode', $data) ? $data['barcode'] : $defaultItem->barcode,
                    'track_inventory' => false,
                    'is_show' => $service->is_show,
                    'sellable' => $service->sellable,
                    'is_active' => true,
                ]);
            }

            // Update Prices
            if (isset($data['base_price'])) {
                $productPrice = $service->prices()->whereNull('outlet_id')->first();
                if ($productPrice) {
                    $productPrice->update([
                        'product_item_id' => $defaultItem->id,
                        'amount' => $data['base_price'],
                    ]);
                } else {
                    $service->prices()->create([
                        'outlet_id' => null,
                        'product_item_id' => $defaultItem->id,
                        'amount' => $data['base_price'],
                    ]);
                }
            }

            if (isset($data['outlet_prices'])) {
                $service->prices()->whereNotNull('outlet_id')->delete();
                foreach ($data['outlet_prices'] as $op) {
                    $service->prices()->create([
                        'outlet_id' => $op['outlet_id'],
                        'product_item_id' => $defaultItem->id,
                        'amount' => $op['amount'],
                    ]);
                }
            }

            $service->variantGroups()->delete();
            $service->bundleItems()->delete();
            $service->modifierGroups()->sync([]);

            if (isset($data['images'])) {
                $this->processProductImages($service, $data['images']);
            }

            $this->auditLogService->log($service->business_id, 'product', $service->id, 'updated', $before, $service->toArray());

            return $service;
        });
    }

    /**
     * Soft delete product, cascading to child ProductItems and logging audit trail.
     */
    public function deleteProduct(Product $product): bool
    {
        return DB::transaction(function () use ($product) {
            $before = $product->toArray();

            $product->inventoryItems()->update(['inventory_items.is_active' => false]);
            $product->productItems()->delete();
            $deleted = $product->delete();

            $this->auditLogService->log($product->business_id, 'product', $product->id, 'deleted', $before, null);

            return (bool) $deleted;
        });
    }

    /**
     * Soft delete service product and its child items.
     */
    public function deleteService(Product $service): bool
    {
        return DB::transaction(function () use ($service) {
            $before = $service->toArray();

            $service->productItems()->delete();
            $deleted = $service->delete();

            $this->auditLogService->log($service->business_id, 'product', $service->id, 'deleted', $before, null);

            return (bool) $deleted;
        });
    }

    /**
     * Helper to sync product outlets and return active outlet IDs.
     *
     * @param  array<int, string>|null  $preloadedActiveOutletIds
     */
    protected function syncProductOutlets(
        Product $product,
        ?array $outletsData,
        bool $isNewProduct = false,
        ?array $preloadedActiveOutletIds = null
    ): array {
        $activeOutletIds = [];
        $businessActiveOutletIds = $preloadedActiveOutletIds ?? Outlet::where('business_id', $product->business_id)
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        if (! empty($outletsData)) {
            $syncData = [];
            foreach ($outletsData as $out) {
                $isEnabled = (bool) ($out['is_enabled'] ?? true);
                $syncData[$out['outlet_id']] = [
                    'is_enabled' => $isEnabled,
                    'is_available' => (bool) ($out['is_available'] ?? true),
                ];
                if ($isEnabled) {
                    $activeOutletIds[] = $out['outlet_id'];
                }
            }

            // Preserve existing pivot rows & active business outlets as is_enabled=false instead of hard-detaching
            // so outlet_product.updated_at stays intact for POS delta sync disable detection.
            $existingPivotOutletIds = $isNewProduct
                ? []
                : DB::table('outlet_product')->where('product_id', $product->id)->pluck('outlet_id')->all();

            $knownOutletIds = array_values(array_unique(array_merge(
                $businessActiveOutletIds,
                $existingPivotOutletIds,
            )));
            foreach ($knownOutletIds as $knownOutletId) {
                if (! array_key_exists($knownOutletId, $syncData)) {
                    $syncData[$knownOutletId] = [
                        'is_enabled' => false,
                        'is_available' => false,
                    ];
                }
            }

            $changes = $product->outlets()->sync($syncData);
            $mutatedOutletIds = array_values(array_unique(array_merge($changes['attached'], $changes['updated'])));
            if (! empty($mutatedOutletIds)) {
                app(PosNudgeQueueService::class)->queueSignalsForOutlets($mutatedOutletIds, 'product');
            }
        } else {
            if (! empty($businessActiveOutletIds)) {
                $syncData = [];
                foreach ($businessActiveOutletIds as $outletId) {
                    $syncData[$outletId] = [
                        'is_enabled' => true,
                        'is_available' => true,
                    ];
                    $activeOutletIds[] = $outletId;
                }
                $changes = $product->outlets()->syncWithoutDetaching($syncData);
                $mutatedOutletIds = array_values(array_unique(array_merge($changes['attached'], $changes['updated'])));
                if (! empty($mutatedOutletIds)) {
                    app(PosNudgeQueueService::class)->queueSignalsForOutlets($mutatedOutletIds, 'product');
                }
            }
        }

        return $activeOutletIds;
    }

    private function processProductImages(Product $product, array $images): void
    {
        $existingImageUrls = $product->images()->pluck('image_url')->filter()->all();
        $keptImageUrls = [];

        $product->images()->delete();

        $firstImageUrl = null;

        foreach ($images as $idx => $img) {
            $imageUrl = $img['image_url'] ?? null;

            // Check if there is an uploaded file
            if (isset($img['image_file']) && $img['image_file'] instanceof UploadedFile) {
                $imageUrl = $this->imageOptimizerService->optimizeAndStore(
                    $img['image_file'],
                    'products',
                    'product'
                );
            } else {
                // If it is already a stored path/URL, clean it up to store only relative path
                $storagePrefix = '/storage/';
                $parsed = parse_url($imageUrl, PHP_URL_PATH);
                if ($parsed && strpos($parsed, $storagePrefix) !== false) {
                    $imageUrl = substr($parsed, strpos($parsed, $storagePrefix) + strlen($storagePrefix));
                }
            }

            if ($imageUrl) {
                $keptImageUrls[] = $imageUrl;
            }

            $product->images()->create([
                'image_url' => $imageUrl,
                'sort_order' => $img['sort_order'] ?? $idx,
            ]);

            if ($idx === 0) {
                $firstImageUrl = $imageUrl;
            }
        }

        // Delete orphaned image files from storage that are no longer kept
        foreach ($existingImageUrls as $oldUrl) {
            if (! in_array($oldUrl, $keptImageUrls, true)) {
                $this->imageOptimizerService->delete($oldUrl);
            }
        }

        // Keep products.image_url updated with the cover image (first image)
        $product->update([
            'image_url' => $firstImageUrl,
        ]);
    }

    /**
     * Link a variant ProductItem to InventoryItem (preserving existing minimum_stock if omitted)
     * and record initial stock entries when applicable.
     */
    protected function linkVariantInventoryAndInitialStock(
        Product $product,
        ProductItem $variantItem,
        array $data,
        array $combo,
        array $activeOutletIds
    ): void {
        $invItemData = ['uom_id' => $data['uom_id'] ?? null];
        if (array_key_exists('minimum_stock', $combo)) {
            $invItemData['minimum_stock'] = $combo['minimum_stock'];
        } elseif (array_key_exists('minimum_stock', $data)) {
            $invItemData['minimum_stock'] = $data['minimum_stock'];
        } elseif (array_key_exists('min_stock', $data)) {
            $invItemData['minimum_stock'] = $data['min_stock'];
        }

        $invItem = $this->inventoryService->linkInventoryItem($variantItem, $invItemData, $activeOutletIds);

        $stockPayload = array_merge($combo, [
            'user' => $data['user'] ?? null,
            'skip_initial_stock_if_has_stock' => $data['skip_initial_stock_if_has_stock'] ?? false,
            '_is_new_inventory_item' => $invItem->wasRecentlyCreated,
            '_preloaded_business' => $data['_preloaded_business'] ?? null,
            '_preloaded_outlets_by_id' => $data['_preloaded_outlets_by_id'] ?? null,
        ]);

        $this->recordInitialStocksForProductItem($product, $invItem, $stockPayload, $activeOutletIds);
    }

    /**
     * Catat atau perbarui stok awal per outlet untuk item inventori produk.
     */
    protected function recordInitialStocksForProductItem(
        Product $product,
        InventoryItem $invItem,
        array $data,
        ?array $activeOutletIds = null
    ): void {
        $business = $data['_preloaded_business'] ?? $product->business ?? Business::findCached($product->business_id) ?? Business::find($product->business_id);
        if (! $business) {
            return;
        }

        $actor = $data['user'] ?? auth()->user();
        $skipIfHasStock = (bool) ($data['skip_initial_stock_if_has_stock'] ?? false);
        $isNewInventoryItem = (bool) ($data['_is_new_inventory_item'] ?? false);
        $preloadedOutletsById = $data['_preloaded_outlets_by_id'] ?? [];

        // 1. Jika ada alokasi per-outlet khusus (misal array initial_stocks)
        if (! empty($data['initial_stocks']) && is_array($data['initial_stocks'])) {
            $pendingEntries = [];
            $neededOutletIds = [];

            foreach ($data['initial_stocks'] as $stockEntry) {
                $outletId = $stockEntry['outlet_id'] ?? null;
                $qty = isset($stockEntry['qty'])
                    ? (float) $stockEntry['qty']
                    : (isset($stockEntry['initial_stock']) ? (float) $stockEntry['initial_stock'] : 0.0);
                $cost = isset($stockEntry['purchase_price'])
                    ? (float) $stockEntry['purchase_price']
                    : (isset($stockEntry['unit_cost']) ? (float) $stockEntry['unit_cost'] : 0.0);

                if ($outletId && $qty > 0) {
                    $pendingEntries[] = [
                        'outlet_id' => $outletId,
                        'qty' => $qty,
                        'cost' => $cost,
                    ];
                    $neededOutletIds[] = $outletId;
                }
            }

            if (empty($pendingEntries)) {
                return;
            }

            $neededOutletIds = array_values(array_unique($neededOutletIds));
            $missingOutletIds = array_values(array_diff($neededOutletIds, array_keys($preloadedOutletsById)));
            if (! empty($missingOutletIds)) {
                $fetched = Outlet::where('business_id', $product->business_id)
                    ->whereIn('id', $missingOutletIds)
                    ->get()
                    ->keyBy('id')
                    ->all();
                $preloadedOutletsById = $preloadedOutletsById + $fetched;
            }

            $validOutletIds = [];
            foreach ($neededOutletIds as $oid) {
                if (isset($preloadedOutletsById[$oid]) && $preloadedOutletsById[$oid]->business_id === $product->business_id) {
                    $validOutletIds[] = $oid;
                }
            }

            [$existingStockOutletSet, $movementsByOutlet] = $this->preloadInitialStockState(
                $invItem,
                $validOutletIds,
                $skipIfHasStock,
                $isNewInventoryItem
            );

            foreach ($pendingEntries as $entry) {
                $outlet = $preloadedOutletsById[$entry['outlet_id']] ?? null;
                if ($outlet && $outlet->business_id === $product->business_id) {
                    $this->applyInitialStockForOutlet(
                        $business,
                        $outlet,
                        $invItem,
                        $product,
                        $entry['qty'],
                        $entry['cost'],
                        $actor,
                        $skipIfHasStock,
                        $isNewInventoryItem,
                        $existingStockOutletSet,
                        $movementsByOutlet->get($outlet->id)
                    );
                }
            }

            return;
        }

        // 2. Jika ada single initial_stock (outlet default / aktif)
        $qty = (float) ($data['initial_stock'] ?? 0);
        $cost = (float) ($data['purchase_price'] ?? $data['initial_cost'] ?? 0);

        if ($qty > 0) {
            $targetOutletId = $data['outlet_id'] ?? ($activeOutletIds[0] ?? null);
            if (! $targetOutletId) {
                $targetOutletId = Outlet::where('business_id', $product->business_id)
                    ->where('is_active', true)
                    ->value('id');
            }

            if ($targetOutletId) {
                $outlet = $preloadedOutletsById[$targetOutletId] ?? Outlet::find($targetOutletId);
                if ($outlet) {
                    [$existingStockOutletSet, $movementsByOutlet] = $this->preloadInitialStockState(
                        $invItem,
                        [$outlet->id],
                        $skipIfHasStock,
                        $isNewInventoryItem
                    );

                    $this->applyInitialStockForOutlet(
                        $business,
                        $outlet,
                        $invItem,
                        $product,
                        $qty,
                        $cost,
                        $actor,
                        $skipIfHasStock,
                        $isNewInventoryItem,
                        $existingStockOutletSet,
                        $movementsByOutlet->get($outlet->id)
                    );
                }
            }
        }
    }

    /**
     * Preload balances with positive stock and inventory movements across target outlets in at most 2 batch queries.
     *
     * @param  array<int, string>  $outletIds
     * @return array{0: array<string, int>, 1: Collection}
     */
    protected function preloadInitialStockState(
        InventoryItem $invItem,
        array $outletIds,
        bool $skipIfHasStock,
        bool $isNewInventoryItem
    ): array {
        if ($isNewInventoryItem || empty($outletIds)) {
            return [[], collect()];
        }

        $existingStockOutletSet = $skipIfHasStock
            ? array_flip(
                InventoryBalance::where('inventory_item_id', $invItem->id)
                    ->whereIn('outlet_id', $outletIds)
                    ->where('current_stock', '>', 0)
                    ->pluck('outlet_id')
                    ->all()
            )
            : [];

        $movementsByOutlet = InventoryMovement::where('inventory_item_id', $invItem->id)
            ->whereIn('outlet_id', $outletIds)
            ->select(['id', 'outlet_id', 'movement_type', 'accounting_impact', 'reference_type', 'reference_id'])
            ->get()
            ->groupBy('outlet_id');

        return [$existingStockOutletSet, $movementsByOutlet];
    }

    /**
     * Terapkan stok awal pada outlet tertentu (baik create baru maupun update jika masih eligible).
     *
     * @param  array<string, int>  $existingStockOutletSet
     */
    protected function applyInitialStockForOutlet(
        Business $business,
        Outlet $outlet,
        InventoryItem $invItem,
        Product $product,
        float $qty,
        float $cost,
        ?User $actor = null,
        bool $skipIfHasStock = false,
        bool $isNewInventoryItem = false,
        array $existingStockOutletSet = [],
        ?Collection $outletMovements = null
    ): void {
        if ($isNewInventoryItem) {
            $this->stockOpeningBalanceService->recordSystemInitialStock(
                business: $business,
                outlet: $outlet,
                item: $invItem,
                qty: $qty,
                unitCost: $cost,
                user: $actor,
                notes: 'Stok awal produk',
                source: 'product_wizard',
            );

            return;
        }

        $outletMovements ??= collect();

        if ($skipIfHasStock) {
            $hasExistingBalance = isset($existingStockOutletSet[$outlet->id]);
            $hasAnyMovement = $outletMovements->isNotEmpty();

            if ($hasExistingBalance || $hasAnyMovement) {
                return;
            }
        }

        $initialValues = InventoryMovementType::initialStockValues();

        $initialMovement = $outletMovements->first(
            fn ($m) => in_array($m->movement_type, [InventoryMovementType::OpeningStock, InventoryMovementType::Adjustment], true)
        );
        $hasOtherMovements = $outletMovements->contains(
            fn ($m) => ! in_array($m->movement_type->value, $initialValues, true)
                || ($m->movement_type === InventoryMovementType::Adjustment && $m->accounting_impact === InventoryAccountingImpact::OperatingPnl)
        );

        if ($initialMovement) {
            if (! $hasOtherMovements) {
                $reference = null;
                if ($initialMovement->reference_type === StockOpeningBalance::class && $initialMovement->reference_id) {
                    $reference = StockOpeningBalance::find($initialMovement->reference_id);
                } elseif ($initialMovement->reference_type === StockAdjustment::class && $initialMovement->reference_id) {
                    $reference = StockAdjustment::find($initialMovement->reference_id);
                }

                $this->costingService->updateInitialStock(
                    business: $business,
                    outlet: $outlet,
                    item: $invItem,
                    newQty: $qty,
                    newUnitCost: $cost,
                    user: $actor,
                    reference: $reference,
                );

                if ($initialMovement->reference_type === StockOpeningBalance::class && $initialMovement->reference_id) {
                    StockOpeningBalanceItem::where('stock_opening_balance_id', $initialMovement->reference_id)
                        ->where('inventory_item_id', $invItem->id)
                        ->update([
                            'target_qty' => $qty,
                            'qty_delta' => $qty,
                            'new_average_cost' => $cost,
                            'effective_unit_cost' => $cost,
                            'value_delta' => max(0.0, $qty * $cost),
                            'stock_before' => 0,
                            'stock_after' => $qty,
                            'notes' => 'Stok awal produk',
                        ]);
                } elseif ($initialMovement->reference_type === StockAdjustment::class && $initialMovement->reference_id) {
                    StockAdjustmentItem::where('stock_adjustment_id', $initialMovement->reference_id)
                        ->where('inventory_item_id', $invItem->id)
                        ->update([
                            'qty_change' => $qty,
                            'unit_cost' => $cost,
                            'stock_before' => 0,
                            'stock_after' => $qty,
                            'description' => 'Stok awal produk',
                        ]);
                }
            }
        } elseif (! $hasOtherMovements) {
            $this->stockOpeningBalanceService->recordSystemInitialStock(
                business: $business,
                outlet: $outlet,
                item: $invItem,
                qty: $qty,
                unitCost: $cost,
                user: $actor,
                notes: 'Stok awal produk',
                source: 'product_wizard',
            );
        }
    }
}
