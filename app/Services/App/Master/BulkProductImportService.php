<?php

declare(strict_types=1);

namespace App\Services\App\Master;

use App\Enums\FeatureEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\Inventory\StockOpeningBalance;
use App\Models\Master\Product;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Inventory\StockOpeningBalanceService;
use App\Services\Pos\PosNudgeQueueService;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class BulkProductImportService
{
    private const INSERT_CHUNK_SIZE = 200;

    public function __construct(
        protected ProductService $productService,
        protected StockOpeningBalanceService $stockOpeningBalanceService,
        protected PosNudgeQueueService $nudgeQueue,
    ) {}

    /**
     * Process a batch of parsed parent product payloads using bulk SQL operations inside one DB transaction.
     * Falls back to isolated per-product processing only if an unexpected DB exception occurs on the chunk.
     *
     * @param  array<int, array{data: array<string, mixed>, rows: array<int, array<string, mixed>>}>  $batch
     * @param  array<string, Product>  $existingProductsCache
     * @param  array<string, Outlet>  $outletsById
     * @param  array<int, string>  $activeOutletIds
     * @param  array<string, StockOpeningBalance>  $sessionAdjustmentsByOutlet
     * @return array{
     *     success_count: int,
     *     failed_rows: array<int, array<string, mixed>>,
     *     mutated_products: array<int, array{product: Product, data: array<string, mixed>}>,
     *     mutated_inventory: bool
     * }
     */
    public function processChunk(
        array $batch,
        Business $business,
        ?User $user,
        array $existingProductsCache,
        array $activeOutletIds,
        array $outletsById,
        array &$sessionAdjustmentsByOutlet,
    ): array {
        if (empty($batch)) {
            return [
                'success_count' => 0,
                'failed_rows' => [],
                'mutated_products' => [],
                'mutated_inventory' => false,
            ];
        }

        $features = $this->resolveBusinessFeatures($business);

        $createQueue = [];
        $updateQueue = [];
        $deferredDuplicates = [];
        $failedRows = [];
        $seenNamesInChunk = [];

        foreach ($batch as $entry) {
            $data = $entry['data'];
            $rows = $entry['rows'];
            $name = (string) $data['name'];

            // Guard against duplicate product names in the same chunk: defer duplicates until after main batch transaction
            if (isset($seenNamesInChunk[$name])) {
                $deferredDuplicates[] = $entry;

                continue;
            }
            $seenNamesInChunk[$name] = true;

            $existing = $existingProductsCache[$name] ?? null;

            if ($existing && $existing->has_variant && ! ($data['has_variant'] ?? false)) {
                foreach ($rows as $row) {
                    $row['Error Message'] = 'Penonaktifan varian tidak dapat dilakukan melalui Impor. Silakan lakukan aksi ini secara manual melalui form produk di aplikasi.';
                    $failedRows[] = $row;
                }

                continue;
            }

            $normalizedData = $this->normalizeProductAttributes($data, $features, $existing);

            if ($existing) {
                $updateQueue[] = [
                    'product' => $existing,
                    'data' => $normalizedData,
                    'rows' => $rows,
                ];
            } else {
                $createQueue[] = [
                    'data' => $normalizedData,
                    'rows' => $rows,
                ];
            }
        }

        if (empty($createQueue) && empty($updateQueue)) {
            return [
                'success_count' => 0,
                'failed_rows' => $failedRows,
                'mutated_products' => [],
                'mutated_inventory' => false,
            ];
        }

        try {
            $result = DB::transaction(function () use (
                $createQueue,
                $updateQueue,
                $business,
                $user,
                $activeOutletIds,
                $outletsById,
                &$sessionAdjustmentsByOutlet
            ) {
                $now = now();
                $mutatedProducts = [];
                $successCount = 0;
                $pendingInitialStocks = [];
                $nudgeOutlets = [
                    'product' => [],
                    'product_item' => [],
                    'product_price' => [],
                    'inventory_balance' => [],
                ];
                $mutatedInventory = false;

                if (! empty($createQueue)) {
                    $createResult = $this->bulkCreateProducts(
                        $createQueue,
                        $business,
                        $activeOutletIds,
                        $now,
                        $pendingInitialStocks,
                        $nudgeOutlets
                    );
                    $successCount += $createResult['success_count'];
                    $mutatedProducts = array_merge($mutatedProducts, $createResult['mutated_products']);
                    if ($createResult['mutated_inventory']) {
                        $mutatedInventory = true;
                    }
                }

                if (! empty($updateQueue)) {
                    $updateResult = $this->bulkUpdateProducts(
                        $updateQueue,
                        $business,
                        $activeOutletIds,
                        $now,
                        $pendingInitialStocks,
                        $nudgeOutlets
                    );
                    $successCount += $updateResult['success_count'];
                    $mutatedProducts = array_merge($mutatedProducts, $updateResult['mutated_products']);
                    if ($updateResult['mutated_inventory']) {
                        $mutatedInventory = true;
                    }
                }

                if (! empty($pendingInitialStocks)) {
                    $this->applyBulkInitialStocks(
                        $pendingInitialStocks,
                        $business,
                        $user,
                        $outletsById,
                        $sessionAdjustmentsByOutlet,
                        $now,
                        $nudgeOutlets
                    );
                    $mutatedInventory = true;
                }

                foreach ($nudgeOutlets as $entityType => $outletSet) {
                    if (! empty($outletSet)) {
                        $this->nudgeQueue->queueSignalsForOutlets(array_keys($outletSet), $entityType);
                    }
                }

                return [
                    'success_count' => $successCount,
                    'mutated_products' => $mutatedProducts,
                    'mutated_inventory' => $mutatedInventory,
                ];
            });

            $finalSuccessCount = $result['success_count'];
            $finalMutatedProducts = $result['mutated_products'];
            $finalMutatedInventory = $result['mutated_inventory'];

            foreach ($finalMutatedProducts as $mutated) {
                $existingProductsCache[$mutated['product']->name] = $mutated['product'];
            }

            foreach ($deferredDuplicates as $dupEntry) {
                $dupResult = $this->processSingleFallback($dupEntry, $existingProductsCache);
                $finalSuccessCount += $dupResult['success_count'];
                $failedRows = array_merge($failedRows, $dupResult['failed_rows']);
                if ($dupResult['mutated_product']) {
                    $finalMutatedProducts[] = $dupResult['mutated_product'];
                    $existingProductsCache[$dupResult['mutated_product']['product']->name] = $dupResult['mutated_product']['product'];
                    $finalMutatedInventory = $finalMutatedInventory || (bool) ($dupEntry['data']['track_inventory'] ?? false);
                }
            }

            return [
                'success_count' => $finalSuccessCount,
                'failed_rows' => $failedRows,
                'mutated_products' => $finalMutatedProducts,
                'mutated_inventory' => $finalMutatedInventory,
            ];
        } catch (Throwable) {
            // Unexpected DB error in chunk (e.g. concurrent unique key race): isolate per product so valid items survive.
            $successCount = 0;
            $mutatedProducts = [];
            $mutatedInventory = false;

            $allEntries = array_merge(
                array_map(fn ($item) => ['data' => $item['data'], 'rows' => $item['rows'], 'existing' => null], $createQueue),
                array_map(fn ($item) => ['data' => $item['data'], 'rows' => $item['rows'], 'existing' => $item['product']], $updateQueue),
                array_map(fn ($item) => ['data' => $item['data'], 'rows' => $item['rows'], 'existing' => null], $deferredDuplicates)
            );

            foreach ($allEntries as $entry) {
                $singleResult = $this->processSingleFallback(
                    ['data' => $entry['data'], 'rows' => $entry['rows']],
                    $existingProductsCache,
                    $entry['existing']
                );
                $successCount += $singleResult['success_count'];
                $failedRows = array_merge($failedRows, $singleResult['failed_rows']);
                if ($singleResult['mutated_product']) {
                    $mutatedProducts[] = $singleResult['mutated_product'];
                    $existingProductsCache[$singleResult['mutated_product']['product']->name] = $singleResult['mutated_product']['product'];
                    $mutatedInventory = $mutatedInventory || (bool) ($entry['data']['track_inventory'] ?? false);
                }
            }

            return [
                'success_count' => $successCount,
                'failed_rows' => $failedRows,
                'mutated_products' => $mutatedProducts,
                'mutated_inventory' => $mutatedInventory,
            ];
        }
    }

    /**
     * Resolve SaaS feature gates once per chunk/business.
     *
     * @return array{variant: bool, recipe: bool, modifier: bool, inventory: bool}
     */
    protected function resolveBusinessFeatures(Business $business): array
    {
        $hasActiveSub = (bool) $business->getActiveSubscriptionWithPlan();

        return [
            'variant' => ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_VARIANT),
            'recipe' => ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_BOM),
            'modifier' => ! $hasActiveSub || $business->hasFeature(FeatureEnum::PRODUCT_MODIFIER),
            'inventory' => ! $hasActiveSub || $business->hasFeature(FeatureEnum::INVENTORY_MANAGEMENT),
        ];
    }

    /**
     * Apply ProductService product-type & feature-gating normalization rules.
     *
     * @param  array<string, mixed>  $data
     * @param  array{variant: bool, recipe: bool, modifier: bool, inventory: bool}  $features
     * @return array<string, mixed>
     */
    protected function normalizeProductAttributes(array $data, array $features, ?Product $existing): array
    {
        unset($data['_target_outlet_ids']);

        $productType = $data['product_type'] ?? ($existing?->product_type?->value ?? $existing?->product_type ?? 'basic');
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

        $data['product_type'] = $productType;
        $data['has_variant'] = $features['variant'] && (bool) ($data['has_variant'] ?? ($existing?->has_variant ?? false));
        $data['has_recipe'] = $features['recipe'] && (bool) ($data['has_recipe'] ?? ($existing?->has_recipe ?? false));
        $data['has_modifier'] = $features['modifier'] && (bool) ($data['has_modifier'] ?? ($existing?->has_modifier ?? false));
        $data['track_inventory'] = $features['inventory'] && (bool) ($data['track_inventory'] ?? ($existing?->track_inventory ?? false));
        $data['is_show'] = (bool) ($data['is_show'] ?? ($existing?->is_show ?? true));
        $data['sellable'] = (bool) ($data['sellable'] ?? ($existing?->sellable ?? true));
        $data['purchasable'] = (bool) ($data['purchasable'] ?? ($existing?->purchasable ?? false));

        return $data;
    }

    /**
     * Bulk insert brand-new products and all child records in flat SQL batches.
     *
     * @param  array<int, array{data: array<string, mixed>, rows: array<int, array<string, mixed>>}>  $createQueue
     * @param  array<int, string>  $activeOutletIds
     * @param  array<int, array<string, mixed>>  $pendingInitialStocks
     * @param  array<string, array<string, bool>>  $nudgeOutlets
     * @return array{
     *     success_count: int,
     *     mutated_products: array<int, array{product: Product, data: array<string, mixed>}>,
     *     mutated_inventory: bool
     * }
     */
    protected function bulkCreateProducts(
        array $createQueue,
        Business $business,
        array $activeOutletIds,
        Carbon $now,
        array &$pendingInitialStocks,
        array &$nudgeOutlets
    ): array {
        $productRows = [];
        $outletProductRows = [];
        $variantGroupRows = [];
        $variantOptionRows = [];
        $productItemRows = [];
        $pivotOptionRows = [];
        $priceRows = [];
        $inventoryItemRows = [];
        $inventoryBalanceRows = [];

        $mutatedProducts = [];
        $successCount = 0;
        $mutatedInventory = false;

        foreach ($createQueue as $entry) {
            $data = $entry['data'];
            $productId = (string) Str::uuid();
            $isService = $data['product_type'] === 'service';
            $isBasic = $data['product_type'] === 'basic';

            $productRecord = [
                'id' => $productId,
                'business_id' => $business->id,
                'product_category_id' => $data['product_category_id'] ?? null,
                'product_type' => $data['product_type'],
                'has_variant' => (bool) $data['has_variant'],
                'has_modifier' => (bool) $data['has_modifier'],
                'has_recipe' => (bool) $data['has_recipe'],
                'track_inventory' => (bool) $data['track_inventory'],
                'code' => $data['code'] ?? null,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'image_url' => $data['image_url'] ?? null,
                'sort_order' => 0,
                'is_show' => (bool) $data['is_show'],
                'sellable' => (bool) $data['sellable'],
                'purchasable' => (bool) $data['purchasable'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $productRows[] = $productRecord;

            // Resolve outlets for new product
            $enabledOutletIds = $this->appendOutletPivotRowsForCreate(
                $productId,
                $data['outlets'] ?? null,
                $activeOutletIds,
                $now,
                $outletProductRows,
                $nudgeOutlets
            );

            if (! $data['has_variant']) {
                $defaultSku = ! empty($data['code'])
                    ? (string) $data['code']
                    : ('PRD-'.strtoupper(Str::random(6)));
                $data['code'] = ! empty($data['code']) ? $data['code'] : $defaultSku;

                $itemId = (string) Str::uuid();
                $productItemRows[] = [
                    'id' => $itemId,
                    'business_id' => $business->id,
                    'product_id' => $productId,
                    'uom_id' => $data['track_inventory'] ? ($data['uom_id'] ?? null) : null,
                    'item_type' => 'variant_sku',
                    'name' => $data['name'],
                    'variant_combination' => null,
                    'sku' => $defaultSku,
                    'barcode' => ! empty($data['barcode']) ? $data['barcode'] : null,
                    'track_inventory' => (bool) $data['track_inventory'],
                    'is_show' => (bool) $data['is_show'],
                    'sellable' => (bool) $data['sellable'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $this->markNudgeOutlets($nudgeOutlets['product_item'], $enabledOutletIds, $activeOutletIds);

                $priceRows[] = [
                    'id' => (string) Str::uuid(),
                    'product_id' => $productId,
                    'outlet_id' => null,
                    'product_item_id' => $itemId,
                    'amount' => (float) $data['base_price'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $this->markNudgeOutlets($nudgeOutlets['product_price'], $enabledOutletIds, $activeOutletIds);

                if ($data['track_inventory'] && ! $isService) {
                    $mutatedInventory = true;
                    $invItemId = (string) Str::uuid();
                    $minStock = (float) ($data['minimum_stock'] ?? ($data['min_stock'] ?? 0));

                    $inventoryItemRows[] = [
                        'id' => $invItemId,
                        'business_id' => $business->id,
                        'product_item_id' => $itemId,
                        'name' => $data['name'],
                        'uom_id' => $data['uom_id'] ?? null,
                        'minimum_stock' => $minStock,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $initialStockMap = $this->resolveDesiredInitialStockByOutlet($data, $enabledOutletIds);
                    foreach ($enabledOutletIds as $outletId) {
                        $stockSpec = $initialStockMap[$outletId] ?? null;
                        $qty = $stockSpec ? $stockSpec['qty'] : 0.0;
                        $cost = $stockSpec ? $stockSpec['cost'] : 0.0;

                        $inventoryBalanceRows[] = [
                            'id' => (string) Str::uuid(),
                            'business_id' => $business->id,
                            'outlet_id' => $outletId,
                            'inventory_item_id' => $invItemId,
                            'current_stock' => $qty,
                            'minimum_stock' => $minStock,
                            'average_cost' => $cost,
                            'last_cost' => $cost,
                            'total_value' => max(0, $qty * $cost),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $nudgeOutlets['inventory_balance'][$outletId] = true;

                        if ($qty > 0) {
                            $pendingInitialStocks[] = [
                                'outlet_id' => $outletId,
                                'inventory_item_id' => $invItemId,
                                'qty' => $qty,
                                'cost' => $cost,
                            ];
                        }
                    }
                }
            } else {
                // Parent base price row for variant product
                $priceRows[] = [
                    'id' => (string) Str::uuid(),
                    'product_id' => $productId,
                    'outlet_id' => null,
                    'product_item_id' => null,
                    'amount' => (float) $data['base_price'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $this->markNudgeOutlets($nudgeOutlets['product_price'], $enabledOutletIds, $activeOutletIds);

                $optionMap = [];
                foreach ($data['variants'] ?? [] as $idx => $vData) {
                    $vgId = (string) Str::uuid();
                    $variantGroupRows[] = [
                        'id' => $vgId,
                        'product_id' => $productId,
                        'name' => $vData['name'],
                        'sort_order' => $idx,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    foreach ($vData['options'] ?? [] as $oIdx => $oData) {
                        $optId = (string) Str::uuid();
                        $variantOptionRows[] = [
                            'id' => $optId,
                            'variant_group_id' => $vgId,
                            'name' => $oData['name'],
                            'sort_order' => $oIdx,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $optionMap[$vData['name'].':'.$oData['name']] = $optId;
                    }
                }

                foreach ($data['variant_combinations'] ?? [] as $comboIdx => $combo) {
                    $isTrackInventory = array_key_exists('track_inventory', $combo)
                        ? (bool) $combo['track_inventory']
                        : (bool) $data['track_inventory'];

                    $isSellable = $data['sellable'] && (array_key_exists('sellable', $combo) ? (bool) $combo['sellable'] : true);
                    $isShow = $data['is_show'] && (array_key_exists('is_show', $combo) ? (bool) $combo['is_show'] : true);
                    $isActive = array_key_exists('is_active', $combo) ? (bool) $combo['is_active'] : true;

                    $comboString = implode(' - ', $combo['options']);
                    $sku = ! empty($combo['sku'])
                        ? (string) $combo['sku']
                        : (($data['code'] ?: 'PRD').'-'.strtoupper(Str::random(4)));
                    $data['variant_combinations'][$comboIdx]['sku'] = $sku;

                    $itemId = (string) Str::uuid();
                    $itemName = $data['name'].' - '.$comboString;

                    $productItemRows[] = [
                        'id' => $itemId,
                        'business_id' => $business->id,
                        'product_id' => $productId,
                        'uom_id' => $isTrackInventory ? ($data['uom_id'] ?? null) : null,
                        'item_type' => 'variant_sku',
                        'name' => $itemName,
                        'variant_combination' => $comboString,
                        'sku' => $sku,
                        'barcode' => ! empty($combo['barcode']) ? $combo['barcode'] : null,
                        'track_inventory' => $isTrackInventory,
                        'is_show' => $isShow,
                        'sellable' => $isSellable,
                        'is_active' => $isActive,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $this->markNudgeOutlets($nudgeOutlets['product_item'], $enabledOutletIds, $activeOutletIds);

                    foreach ($combo['options'] as $groupName => $optName) {
                        $optId = $optionMap[$groupName.':'.$optName] ?? null;
                        if ($optId !== null) {
                            $pivotOptionRows[] = [
                                'product_item_id' => $itemId,
                                'variant_group_option_id' => $optId,
                            ];
                        }
                    }

                    if (isset($combo['price'])) {
                        $priceRows[] = [
                            'id' => (string) Str::uuid(),
                            'product_id' => $productId,
                            'outlet_id' => null,
                            'product_item_id' => $itemId,
                            'amount' => (float) $combo['price'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }

                    if ($isTrackInventory && $isActive && $isBasic) {
                        $mutatedInventory = true;
                        $invItemId = (string) Str::uuid();
                        $minStock = (float) ($combo['minimum_stock'] ?? $data['minimum_stock'] ?? $data['min_stock'] ?? 0);

                        $inventoryItemRows[] = [
                            'id' => $invItemId,
                            'business_id' => $business->id,
                            'product_item_id' => $itemId,
                            'name' => $itemName,
                            'uom_id' => $data['uom_id'] ?? null,
                            'minimum_stock' => $minStock,
                            'is_active' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];

                        $initialStockMap = $this->resolveDesiredInitialStockByOutlet($combo, $enabledOutletIds);
                        foreach ($enabledOutletIds as $outletId) {
                            $stockSpec = $initialStockMap[$outletId] ?? null;
                            $qty = $stockSpec ? $stockSpec['qty'] : 0.0;
                            $cost = $stockSpec ? $stockSpec['cost'] : 0.0;

                            $inventoryBalanceRows[] = [
                                'id' => (string) Str::uuid(),
                                'business_id' => $business->id,
                                'outlet_id' => $outletId,
                                'inventory_item_id' => $invItemId,
                                'current_stock' => $qty,
                                'minimum_stock' => $minStock,
                                'average_cost' => $cost,
                                'last_cost' => $cost,
                                'total_value' => max(0, $qty * $cost),
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                            $nudgeOutlets['inventory_balance'][$outletId] = true;

                            if ($qty > 0) {
                                $pendingInitialStocks[] = [
                                    'outlet_id' => $outletId,
                                    'inventory_item_id' => $invItemId,
                                    'qty' => $qty,
                                    'cost' => $cost,
                                ];
                            }
                        }
                    }
                }
            }

            $hydratedProduct = new Product;
            $hydratedProduct->forceFill($productRecord);
            $hydratedProduct->exists = true;
            $hydratedProduct->syncOriginal();
            $mutatedProducts[] = ['product' => $hydratedProduct, 'data' => $data];
            $successCount += count($entry['rows']);
        }

        $this->chunkedInsert('products', $productRows);
        $this->chunkedInsert('outlet_product', $outletProductRows);
        $this->chunkedInsert('variant_groups', $variantGroupRows);
        $this->chunkedInsert('variant_group_options', $variantOptionRows);
        $this->chunkedInsert('product_items', $productItemRows);
        $this->chunkedInsert('product_item_variant_group_options', $pivotOptionRows);
        $this->chunkedInsert('product_prices', $priceRows);
        $this->chunkedInsert('inventory_items', $inventoryItemRows);
        $this->chunkedInsert('inventory_balances', $inventoryBalanceRows);

        return [
            'success_count' => $successCount,
            'mutated_products' => $mutatedProducts,
            'mutated_inventory' => $mutatedInventory,
        ];
    }

    /**
     * Batch-preload relations for existing products in the chunk and perform bulk updates/inserts.
     *
     * @param  array<int, array{product: Product, data: array<string, mixed>, rows: array<int, array<string, mixed>>}>  $updateQueue
     * @param  array<int, string>  $activeOutletIds
     * @param  array<int, array<string, mixed>>  $pendingInitialStocks
     * @param  array<string, array<string, bool>>  $nudgeOutlets
     * @return array{
     *     success_count: int,
     *     mutated_products: array<int, array{product: Product, data: array<string, mixed>}>,
     *     mutated_inventory: bool
     * }
     */
    protected function bulkUpdateProducts(
        array $updateQueue,
        Business $business,
        array $activeOutletIds,
        Carbon $now,
        array &$pendingInitialStocks,
        array &$nudgeOutlets
    ): array {
        $productIds = array_values(array_unique(array_map(fn ($e) => $e['product']->id, $updateQueue)));

        // 1. Batch preload all child state for the entire chunk (bounded O(1) queries)
        $existingOutletPivots = DB::table('outlet_product')
            ->whereIn('product_id', $productIds)
            ->get(['outlet_id', 'product_id', 'is_enabled', 'is_available'])
            ->groupBy('product_id');

        $existingItems = DB::table('product_items')
            ->whereIn('product_id', $productIds)
            ->whereNull('deleted_at')
            ->get()
            ->groupBy('product_id');

        $allItemIds = $existingItems->flatten(1)->pluck('id')->all();

        $existingInventoryItems = empty($allItemIds)
            ? collect()
            : DB::table('inventory_items')
                ->where('business_id', $business->id)
                ->whereIn('product_item_id', $allItemIds)
                ->get()
                ->keyBy('product_item_id');

        $allInventoryItemIds = $existingInventoryItems->pluck('id')->all();

        $existingBalancesByInvAndOutlet = [];
        $existingMovementsByInvAndOutlet = [];
        if (! empty($allInventoryItemIds)) {
            $balances = DB::table('inventory_balances')
                ->whereIn('inventory_item_id', $allInventoryItemIds)
                ->get(['id', 'inventory_item_id', 'outlet_id', 'current_stock', 'minimum_stock']);

            foreach ($balances as $bal) {
                $existingBalancesByInvAndOutlet[$bal->inventory_item_id][$bal->outlet_id] = $bal;
            }

            $movements = DB::table('inventory_movements')
                ->whereIn('inventory_item_id', $allInventoryItemIds)
                ->select(['inventory_item_id', 'outlet_id'])
                ->distinct()
                ->get();

            foreach ($movements as $mov) {
                $existingMovementsByInvAndOutlet[$mov->inventory_item_id][$mov->outlet_id] = true;
            }
        }

        $existingPricesByProduct = DB::table('product_prices')
            ->whereIn('product_id', $productIds)
            ->get()
            ->groupBy('product_id');

        $existingVariantGroups = DB::table('variant_groups')
            ->whereIn('product_id', $productIds)
            ->get()
            ->groupBy('product_id');

        $allGroupIds = $existingVariantGroups->flatten(1)->pluck('id')->all();
        $existingVariantOptions = empty($allGroupIds)
            ? collect()
            : DB::table('variant_group_options')
                ->whereIn('variant_group_id', $allGroupIds)
                ->get()
                ->groupBy('variant_group_id');

        $existingItemOptions = empty($allItemIds)
            ? collect()
            : DB::table('product_item_variant_group_options')
                ->whereIn('product_item_id', $allItemIds)
                ->get()
                ->groupBy('product_item_id');

        // Accumulators for batch writes
        $outletPivotInserts = [];
        $outletPivotUpdates = [];
        $groupInserts = [];
        $groupSortUpdates = [];
        $groupIdsToDelete = [];
        $optionInserts = [];
        $optionSortUpdates = [];
        $optionIdsToDelete = [];
        $itemInserts = [];
        $itemUpdates = [];
        $itemIdsToSoftDelete = [];
        $itemIdsToDeactivate = [];
        $pivotOptionInserts = [];
        $pivotOptionItemIdsToResync = [];
        $priceInserts = [];
        $priceAmountUpdates = [];
        $priceIdsToDelete = [];
        $invItemInserts = [];
        $invItemUpdates = [];
        $invItemIdsToDeactivate = [];
        $balanceInserts = [];
        $balanceMinStockUpdates = [];
        $balanceUpdatesForInitialStock = [];
        $productIdsToClearModGroups = [];
        $productIdsToDeactivateRecipes = [];
        $productIdsToClearBundles = [];

        $mutatedProducts = [];
        $successCount = 0;
        $mutatedInventory = false;

        foreach ($updateQueue as $entry) {
            /** @var Product $product */
            $product = $entry['product'];
            $data = $entry['data'];
            $productId = $product->id;
            $isBasic = $data['product_type'] === 'basic';

            $productAttrs = [
                'product_category_id' => $data['product_category_id'] ?? $product->product_category_id,
                'product_type' => $data['product_type'],
                'has_variant' => (bool) $data['has_variant'],
                'has_modifier' => (bool) $data['has_modifier'],
                'has_recipe' => (bool) $data['has_recipe'],
                'track_inventory' => (bool) $data['track_inventory'],
                'code' => array_key_exists('code', $data) ? $data['code'] : $product->code,
                'name' => $data['name'] ?? $product->name,
                'description' => $data['description'] ?? $product->description,
                'image_url' => $data['image_url'] ?? $product->image_url,
                'is_show' => (bool) $data['is_show'],
                'sellable' => (bool) $data['sellable'],
                'purchasable' => (bool) $data['purchasable'],
            ];

            $dirty = [];
            foreach ($productAttrs as $col => $val) {
                $currentVal = $product->getRawOriginal($col) ?? $product->{$col};
                if ($currentVal instanceof \BackedEnum) {
                    $currentVal = $currentVal->value;
                }
                if (is_bool($val)) {
                    if ((bool) $currentVal !== $val) {
                        $dirty[$col] = $val;
                    }
                } elseif ((string) ($currentVal ?? '') !== (string) ($val ?? '')) {
                    $dirty[$col] = $val;
                }
            }

            if (! empty($dirty)) {
                $dirty['updated_at'] = $now;
                DB::table('products')->where('id', $productId)->update($dirty);
                $product->forceFill($dirty);
            }

            // Outlets diff
            $productPivots = ($existingOutletPivots->get($productId) ?? collect())->keyBy('outlet_id');
            $enabledOutletIds = $this->diffOutletPivotsForUpdate(
                $productId,
                $data['outlets'] ?? null,
                $activeOutletIds,
                $productPivots,
                $now,
                $outletPivotInserts,
                $outletPivotUpdates,
                $nudgeOutlets
            );

            $productItems = $existingItems->get($productId) ?? collect();
            $productPrices = $existingPricesByProduct->get($productId) ?? collect();

            if ($isBasic && ! $data['has_variant']) {
                $defaultItem = $productItems->firstWhere('variant_combination', null) ?? $productItems->first();

                $sku = array_key_exists('code', $data) ? $data['code'] : ($defaultItem?->sku ?: $product->code);
                if (empty($sku)) {
                    $sku = 'PRD-'.strtoupper(Str::random(6));
                }
                $barcode = array_key_exists('barcode', $data) ? $data['barcode'] : $defaultItem?->barcode;

                if (! $defaultItem) {
                    $itemId = (string) Str::uuid();
                    $itemInserts[] = [
                        'id' => $itemId,
                        'business_id' => $business->id,
                        'product_id' => $productId,
                        'uom_id' => $data['track_inventory'] ? ($data['uom_id'] ?? null) : null,
                        'item_type' => 'variant_sku',
                        'name' => $product->name,
                        'variant_combination' => null,
                        'sku' => $sku,
                        'barcode' => ! empty($barcode) ? $barcode : null,
                        'track_inventory' => (bool) $data['track_inventory'],
                        'is_show' => (bool) $data['is_show'],
                        'sellable' => (bool) $data['sellable'],
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $this->markNudgeOutlets($nudgeOutlets['product_item'], $enabledOutletIds, $activeOutletIds);
                } else {
                    $itemId = $defaultItem->id;
                    $targetUomId = $data['track_inventory'] ? ($data['uom_id'] ?? $defaultItem->uom_id) : null;
                    $itemUpdatePayload = [
                        'name' => $product->name,
                        'variant_combination' => null,
                        'sku' => $sku,
                        'barcode' => ! empty($barcode) ? $barcode : null,
                        'track_inventory' => (bool) $data['track_inventory'],
                        'uom_id' => $targetUomId,
                        'is_show' => (bool) $data['is_show'],
                        'sellable' => (bool) $data['sellable'],
                        'is_active' => true,
                    ];

                    if ($this->rowHasChanges($defaultItem, $itemUpdatePayload)) {
                        $itemUpdatePayload['updated_at'] = $now;
                        $itemUpdates[$itemId] = $itemUpdatePayload;
                        $this->markNudgeOutlets($nudgeOutlets['product_item'], $enabledOutletIds, $activeOutletIds);
                    }
                }

                if ($productItems->count() > 1) {
                    foreach ($productItems as $extraItem) {
                        if ($extraItem->id !== $itemId) {
                            $itemIdsToSoftDelete[] = $extraItem->id;
                            $extraInv = $existingInventoryItems->get($extraItem->id);
                            if ($extraInv) {
                                $invItemIdsToDeactivate[] = $extraInv->id;
                            }
                        }
                    }
                }

                foreach ($existingVariantGroups->get($productId) ?? collect() as $oldVg) {
                    $groupIdsToDelete[] = $oldVg->id;
                }

                $existingInv = $existingInventoryItems->get($itemId);
                if ($data['track_inventory']) {
                    $mutatedInventory = true;
                    $this->planInventorySyncForUpdate(
                        $business,
                        $itemId,
                        $product->name,
                        $data['uom_id'] ?? null,
                        $data,
                        $enabledOutletIds,
                        $existingInv,
                        $existingBalancesByInvAndOutlet,
                        $existingMovementsByInvAndOutlet,
                        $now,
                        $invItemInserts,
                        $invItemUpdates,
                        $balanceInserts,
                        $balanceMinStockUpdates,
                        $balanceUpdatesForInitialStock,
                        $pendingInitialStocks,
                        $nudgeOutlets
                    );
                } elseif ($existingInv && (bool) $existingInv->is_active) {
                    $invItemIdsToDeactivate[] = $existingInv->id;
                }

                // Base price update
                if (isset($data['base_price'])) {
                    $existingBasePrice = $productPrices->firstWhere('outlet_id', null);
                    $newAmount = (float) $data['base_price'];
                    if (! $existingBasePrice || (float) $existingBasePrice->amount !== $newAmount || $existingBasePrice->product_item_id !== $itemId) {
                        if ($existingBasePrice) {
                            $priceIdsToDelete[] = $existingBasePrice->id;
                        }
                        $priceInserts[] = [
                            'id' => (string) Str::uuid(),
                            'product_id' => $productId,
                            'outlet_id' => null,
                            'product_item_id' => $itemId,
                            'amount' => $newAmount,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $this->markNudgeOutlets($nudgeOutlets['product_price'], $enabledOutletIds, $activeOutletIds);
                    }
                }
            } elseif ($isBasic && $data['has_variant']) {
                // Variant product update
                $existingGroups = ($existingVariantGroups->get($productId) ?? collect())->keyBy('name');
                $optionMap = [];
                $keptGroupIds = [];

                foreach ($data['variants'] ?? [] as $idx => $vData) {
                    $vg = $existingGroups->get($vData['name']);
                    if (! $vg) {
                        $vgId = (string) Str::uuid();
                        $groupInserts[] = [
                            'id' => $vgId,
                            'product_id' => $productId,
                            'name' => $vData['name'],
                            'sort_order' => $idx,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $existingOpts = collect();
                    } else {
                        $vgId = $vg->id;
                        if ((int) $vg->sort_order !== (int) $idx) {
                            $groupSortUpdates[$vgId] = $idx;
                        }
                        $existingOpts = ($existingVariantOptions->get($vgId) ?? collect())->keyBy('name');
                    }
                    $keptGroupIds[] = $vgId;

                    $keptOptionIds = [];
                    foreach ($vData['options'] ?? [] as $oIdx => $oData) {
                        $opt = $existingOpts->get($oData['name']);
                        if (! $opt) {
                            $optId = (string) Str::uuid();
                            $optionInserts[] = [
                                'id' => $optId,
                                'variant_group_id' => $vgId,
                                'name' => $oData['name'],
                                'sort_order' => $oIdx,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        } else {
                            $optId = $opt->id;
                            if ((int) $opt->sort_order !== (int) $oIdx) {
                                $optionSortUpdates[$optId] = $oIdx;
                            }
                        }
                        $keptOptionIds[] = $optId;
                        $optionMap[$vData['name'].':'.$oData['name']] = $optId;
                    }

                    foreach ($existingOpts as $oldOpt) {
                        if (! in_array($oldOpt->id, $keptOptionIds, true)) {
                            $optionIdsToDelete[] = $oldOpt->id;
                        }
                    }
                }

                foreach ($existingGroups as $oldGroup) {
                    if (! in_array($oldGroup->id, $keptGroupIds, true)) {
                        $groupIdsToDelete[] = $oldGroup->id;
                    }
                }

                $existingBySku = $productItems->whereNotNull('sku')->keyBy('sku');
                $existingByCombo = $productItems->whereNotNull('variant_combination')->keyBy('variant_combination');
                $processedItemIds = [];

                foreach ($data['variant_combinations'] ?? [] as $comboIdx => $combo) {
                    $optIds = [];
                    foreach ($combo['options'] as $groupName => $optName) {
                        if (isset($optionMap[$groupName.':'.$optName])) {
                            $optIds[] = $optionMap[$groupName.':'.$optName];
                        }
                    }

                    $comboString = implode(' - ', $combo['options']);
                    $existingItem = ! empty($combo['sku']) ? $existingBySku->get($combo['sku']) : null;
                    if (! $existingItem) {
                        $existingItem = $existingByCombo->get($comboString);
                    }

                    $isTrackInventory = array_key_exists('track_inventory', $combo)
                        ? (bool) $combo['track_inventory']
                        : (bool) $data['track_inventory'];
                    $isSellable = $data['sellable'] && (array_key_exists('sellable', $combo) ? (bool) $combo['sellable'] : true);
                    $isShow = $data['is_show'] && (array_key_exists('is_show', $combo) ? (bool) $combo['is_show'] : true);
                    $isActive = array_key_exists('is_active', $combo) ? (bool) $combo['is_active'] : true;

                    $sku = array_key_exists('sku', $combo) && ! empty($combo['sku'])
                        ? (string) $combo['sku']
                        : ($existingItem?->sku ?: (($product->code ?: 'PRD').'-'.strtoupper(Str::random(4))));
                    $data['variant_combinations'][$comboIdx]['sku'] = $sku;

                    $itemName = $product->name.' - '.$comboString;

                    if (! $existingItem) {
                        $itemId = (string) Str::uuid();
                        $itemInserts[] = [
                            'id' => $itemId,
                            'business_id' => $business->id,
                            'product_id' => $productId,
                            'uom_id' => $isTrackInventory ? ($data['uom_id'] ?? null) : null,
                            'item_type' => 'variant_sku',
                            'name' => $itemName,
                            'variant_combination' => $comboString,
                            'sku' => $sku,
                            'barcode' => ! empty($combo['barcode']) ? $combo['barcode'] : null,
                            'track_inventory' => $isTrackInventory,
                            'is_show' => $isShow,
                            'sellable' => $isSellable,
                            'is_active' => $isActive,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $this->markNudgeOutlets($nudgeOutlets['product_item'], $enabledOutletIds, $activeOutletIds);

                        foreach ($optIds as $optId) {
                            $pivotOptionInserts[] = [
                                'product_item_id' => $itemId,
                                'variant_group_option_id' => $optId,
                            ];
                        }
                    } else {
                        $itemId = $existingItem->id;
                        $barcode = array_key_exists('barcode', $combo) && $combo['barcode'] !== ''
                            ? $combo['barcode']
                            : (array_key_exists('barcode', $combo) ? null : $existingItem->barcode);
                        $itemUpdatePayload = [
                            'name' => $itemName,
                            'variant_combination' => $comboString,
                            'sku' => $sku,
                            'barcode' => $barcode,
                            'uom_id' => $isTrackInventory ? ($data['uom_id'] ?? null) : null,
                            'track_inventory' => $isTrackInventory,
                            'is_show' => $isShow,
                            'sellable' => $isSellable,
                            'is_active' => $isActive,
                        ];

                        if ($this->rowHasChanges($existingItem, $itemUpdatePayload)) {
                            $itemUpdatePayload['updated_at'] = $now;
                            $itemUpdates[$itemId] = $itemUpdatePayload;
                            $this->markNudgeOutlets($nudgeOutlets['product_item'], $enabledOutletIds, $activeOutletIds);
                        }

                        if (! empty($optIds)) {
                            $currentOptIds = ($existingItemOptions->get($itemId) ?? collect())
                                ->pluck('variant_group_option_id')
                                ->all();
                            $sortedTarget = $optIds;
                            $sortedCurrent = $currentOptIds;
                            sort($sortedTarget);
                            sort($sortedCurrent);

                            if ($sortedTarget !== $sortedCurrent) {
                                $pivotOptionItemIdsToResync[] = $itemId;
                                foreach ($optIds as $optId) {
                                    $pivotOptionInserts[] = [
                                        'product_item_id' => $itemId,
                                        'variant_group_option_id' => $optId,
                                    ];
                                }
                            }
                        }
                    }

                    $processedItemIds[] = $itemId;

                    $existingInv = $existingInventoryItems->get($itemId);
                    if ($isTrackInventory && $isActive) {
                        $mutatedInventory = true;
                        $comboPayload = array_merge($combo, [
                            'minimum_stock' => $combo['minimum_stock'] ?? $data['minimum_stock'] ?? $data['min_stock'] ?? 0,
                        ]);
                        $this->planInventorySyncForUpdate(
                            $business,
                            $itemId,
                            $itemName,
                            $data['uom_id'] ?? null,
                            $comboPayload,
                            $enabledOutletIds,
                            $existingInv,
                            $existingBalancesByInvAndOutlet,
                            $existingMovementsByInvAndOutlet,
                            $now,
                            $invItemInserts,
                            $invItemUpdates,
                            $balanceInserts,
                            $balanceMinStockUpdates,
                            $balanceUpdatesForInitialStock,
                            $pendingInitialStocks,
                            $nudgeOutlets
                        );
                    } elseif ($existingInv) {
                        $invItemUpdates[$existingInv->id] = [
                            'name' => $itemName,
                            'uom_id' => $isTrackInventory ? ($data['uom_id'] ?? null) : null,
                            'is_active' => false,
                            'updated_at' => $now,
                        ];
                    }

                    if (isset($combo['price'])) {
                        $itemPrices = $productPrices->where('product_item_id', $itemId);
                        $basePriceRow = $itemPrices->firstWhere('outlet_id', null);
                        $newAmount = (float) $combo['price'];

                        if ($basePriceRow) {
                            if ((float) $basePriceRow->amount !== $newAmount) {
                                $priceAmountUpdates[$basePriceRow->id] = $newAmount;
                                $this->markNudgeOutlets($nudgeOutlets['product_price'], $enabledOutletIds, $activeOutletIds);
                            }
                        } else {
                            $priceInserts[] = [
                                'id' => (string) Str::uuid(),
                                'product_id' => $productId,
                                'outlet_id' => null,
                                'product_item_id' => $itemId,
                                'amount' => $newAmount,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                            $this->markNudgeOutlets($nudgeOutlets['product_price'], $enabledOutletIds, $activeOutletIds);
                        }
                    }
                }

                // Deactivate removed combinations
                foreach ($productItems as $oldItem) {
                    if (! in_array($oldItem->id, $processedItemIds, true) && (bool) $oldItem->is_active) {
                        $itemIdsToDeactivate[] = $oldItem->id;
                        $oldInv = $existingInventoryItems->get($oldItem->id);
                        if ($oldInv && (bool) $oldInv->is_active) {
                            $invItemIdsToDeactivate[] = $oldInv->id;
                        }
                        $this->markNudgeOutlets($nudgeOutlets['product_item'], $enabledOutletIds, $activeOutletIds);
                    }
                }
            } elseif (! $isBasic) {
                // Non-basic (service) product update
                foreach ($existingVariantGroups->get($productId) ?? collect() as $oldVg) {
                    $groupIdsToDelete[] = $oldVg->id;
                }

                $defaultItem = $productItems->first();
                $sku = array_key_exists('code', $data) ? $data['code'] : ($defaultItem?->sku ?: $product->code);
                if (empty($sku)) {
                    $sku = 'PRD-'.strtoupper(Str::random(6));
                }
                $barcode = array_key_exists('barcode', $data) ? $data['barcode'] : $defaultItem?->barcode;

                if (! $defaultItem) {
                    $itemId = (string) Str::uuid();
                    $itemInserts[] = [
                        'id' => $itemId,
                        'business_id' => $business->id,
                        'product_id' => $productId,
                        'uom_id' => null,
                        'item_type' => 'variant_sku',
                        'name' => $product->name,
                        'variant_combination' => null,
                        'sku' => $sku,
                        'barcode' => ! empty($barcode) ? $barcode : null,
                        'track_inventory' => false,
                        'is_show' => (bool) $data['is_show'],
                        'sellable' => (bool) $data['sellable'],
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                } else {
                    $itemId = $defaultItem->id;
                    $itemUpdatePayload = [
                        'name' => $product->name,
                        'variant_combination' => null,
                        'sku' => $sku,
                        'barcode' => ! empty($barcode) ? $barcode : null,
                        'track_inventory' => false,
                        'uom_id' => null,
                        'is_show' => (bool) $data['is_show'],
                        'sellable' => (bool) $data['sellable'],
                        'is_active' => true,
                    ];
                    if ($this->rowHasChanges($defaultItem, $itemUpdatePayload)) {
                        $itemUpdatePayload['updated_at'] = $now;
                        $itemUpdates[$itemId] = $itemUpdatePayload;
                    }
                }

                if (isset($data['base_price'])) {
                    $existingBasePrice = $productPrices->firstWhere('outlet_id', null);
                    $newAmount = (float) $data['base_price'];
                    if (! $existingBasePrice || (float) $existingBasePrice->amount !== $newAmount || $existingBasePrice->product_item_id !== $itemId) {
                        if ($existingBasePrice) {
                            $priceIdsToDelete[] = $existingBasePrice->id;
                        }
                        $priceInserts[] = [
                            'id' => (string) Str::uuid(),
                            'product_id' => $productId,
                            'outlet_id' => null,
                            'product_item_id' => $itemId,
                            'amount' => $newAmount,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $this->markNudgeOutlets($nudgeOutlets['product_price'], $enabledOutletIds, $activeOutletIds);
                    }
                }
            }

            if (! $data['has_modifier'] && $product->has_modifier) {
                $productIdsToClearModGroups[] = $productId;
            }
            if (! $data['has_recipe'] && $product->has_recipe) {
                $productIdsToDeactivateRecipes[] = $productId;
            }
            if ($data['product_type'] !== 'bundle') {
                // Only clean up if the product was previously a bundle
                $wasBundle = ($product->getRawOriginal('product_type') ?? $product->product_type?->value ?? $product->product_type) === 'bundle';
                if ($wasBundle) {
                    $productIdsToClearBundles[] = $productId;
                }
            }

            $mutatedProducts[] = ['product' => $product, 'data' => $data];
            $successCount += count($entry['rows']);
        }

        // Execute batched mutations
        $this->chunkedInsert('outlet_product', $outletPivotInserts);
        foreach ($outletPivotUpdates as $pivUpdate) {
            DB::table('outlet_product')
                ->where('product_id', $pivUpdate['product_id'])
                ->where('outlet_id', $pivUpdate['outlet_id'])
                ->update([
                    'is_enabled' => $pivUpdate['is_enabled'],
                    'is_available' => $pivUpdate['is_available'],
                    'updated_at' => $now,
                ]);
        }

        $this->chunkedInsert('variant_groups', $groupInserts);
        foreach ($groupSortUpdates as $vgId => $sortOrder) {
            DB::table('variant_groups')->where('id', $vgId)->update(['sort_order' => $sortOrder, 'updated_at' => $now]);
        }
        if (! empty($groupIdsToDelete)) {
            DB::table('variant_groups')->whereIn('id', $groupIdsToDelete)->delete();
        }

        $this->chunkedInsert('variant_group_options', $optionInserts);
        foreach ($optionSortUpdates as $optId => $sortOrder) {
            DB::table('variant_group_options')->where('id', $optId)->update(['sort_order' => $sortOrder, 'updated_at' => $now]);
        }
        if (! empty($optionIdsToDelete)) {
            DB::table('variant_group_options')->whereIn('id', $optionIdsToDelete)->delete();
        }

        $this->chunkedInsert('product_items', $itemInserts);
        foreach ($itemUpdates as $itemId => $payload) {
            DB::table('product_items')->where('id', $itemId)->update($payload);
        }
        if (! empty($itemIdsToDeactivate)) {
            DB::table('product_items')->whereIn('id', $itemIdsToDeactivate)->update([
                'is_active' => false,
                'updated_at' => $now,
            ]);
        }
        if (! empty($itemIdsToSoftDelete)) {
            DB::table('product_items')->whereIn('id', $itemIdsToSoftDelete)->update([
                'is_active' => false,
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (! empty($pivotOptionItemIdsToResync)) {
            DB::table('product_item_variant_group_options')->whereIn('product_item_id', $pivotOptionItemIdsToResync)->delete();
        }
        $this->chunkedInsert('product_item_variant_group_options', $pivotOptionInserts);

        if (! empty($priceIdsToDelete)) {
            DB::table('product_prices')->whereIn('id', $priceIdsToDelete)->delete();
        }
        foreach ($priceAmountUpdates as $priceId => $amount) {
            DB::table('product_prices')->where('id', $priceId)->update([
                'amount' => $amount,
                'updated_at' => $now,
            ]);
        }
        $this->chunkedInsert('product_prices', $priceInserts);

        $this->chunkedInsert('inventory_items', $invItemInserts);
        foreach ($invItemUpdates as $invId => $payload) {
            DB::table('inventory_items')->where('id', $invId)->update($payload);
        }
        if (! empty($invItemIdsToDeactivate)) {
            DB::table('inventory_items')->whereIn('id', $invItemIdsToDeactivate)->update([
                'is_active' => false,
                'updated_at' => $now,
            ]);
        }

        $this->chunkedInsert('inventory_balances', $balanceInserts);
        foreach ($balanceMinStockUpdates as $balId => $minStock) {
            DB::table('inventory_balances')->where('id', $balId)->update([
                'minimum_stock' => $minStock,
                'updated_at' => $now,
            ]);
        }
        foreach ($balanceUpdatesForInitialStock as $balId => $balPayload) {
            DB::table('inventory_balances')->where('id', $balId)->update([
                'current_stock' => $balPayload['current_stock'],
                'average_cost' => $balPayload['average_cost'],
                'last_cost' => $balPayload['last_cost'],
                'total_value' => $balPayload['total_value'],
                'updated_at' => $now,
            ]);
        }

        if (! empty($productIdsToClearModGroups)) {
            DB::table('product_modifier_groups')->whereIn('product_id', $productIdsToClearModGroups)->delete();
        }
        if (! empty($productIdsToDeactivateRecipes)) {
            DB::table('recipe_versions')->whereIn('product_id', $productIdsToDeactivateRecipes)->where('is_active', true)->update([
                'is_active' => false,
                'updated_at' => $now,
            ]);
        }
        if (! empty($productIdsToClearBundles)) {
            DB::table('product_bundle_items')->whereIn('bundle_product_id', $productIdsToClearBundles)->delete();
        }

        return [
            'success_count' => $successCount,
            'mutated_products' => $mutatedProducts,
            'mutated_inventory' => $mutatedInventory,
        ];
    }

    /**
     * Plan inventory_item, inventory_balance, and eligible initial_stock updates for an updated ProductItem.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $enabledOutletIds
     * @param  array<string, array<string, object>>  $existingBalancesByInvAndOutlet
     * @param  array<string, array<string, bool>>  $existingMovementsByInvAndOutlet
     * @param  array<int, array<string, mixed>>  $invItemInserts
     * @param  array<string, array<string, mixed>>  $invItemUpdates
     * @param  array<int, array<string, mixed>>  $balanceInserts
     * @param  array<string, float>  $balanceMinStockUpdates
     * @param  array<string, array<string, float>>  $balanceUpdatesForInitialStock
     * @param  array<int, array<string, mixed>>  $pendingInitialStocks
     * @param  array<string, array<string, bool>>  $nudgeOutlets
     */
    protected function planInventorySyncForUpdate(
        Business $business,
        string $itemId,
        string $itemName,
        ?string $uomId,
        array $data,
        array $enabledOutletIds,
        ?object $existingInv,
        array $existingBalancesByInvAndOutlet,
        array $existingMovementsByInvAndOutlet,
        Carbon $now,
        array &$invItemInserts,
        array &$invItemUpdates,
        array &$balanceInserts,
        array &$balanceMinStockUpdates,
        array &$balanceUpdatesForInitialStock,
        array &$pendingInitialStocks,
        array &$nudgeOutlets
    ): void {
        $minStock = array_key_exists('minimum_stock', $data)
            ? (float) $data['minimum_stock']
            : (array_key_exists('min_stock', $data) ? (float) $data['min_stock'] : (float) ($existingInv?->minimum_stock ?? 0));

        $isNewInventoryItem = $existingInv === null;
        if ($isNewInventoryItem) {
            $invItemId = (string) Str::uuid();
            $invItemInserts[] = [
                'id' => $invItemId,
                'business_id' => $business->id,
                'product_item_id' => $itemId,
                'name' => $itemName,
                'uom_id' => $uomId,
                'minimum_stock' => $minStock,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        } else {
            $invItemId = $existingInv->id;
            $invPayload = [
                'name' => $itemName,
                'uom_id' => $uomId ?? $existingInv->uom_id,
                'minimum_stock' => $minStock,
                'is_active' => true,
            ];
            if ($this->rowHasChanges($existingInv, $invPayload)) {
                $invPayload['updated_at'] = $now;
                $invItemUpdates[$invItemId] = $invPayload;
            }
        }

        $initialStockMap = $this->resolveDesiredInitialStockByOutlet($data, $enabledOutletIds);
        $existingBalances = $existingBalancesByInvAndOutlet[$invItemId] ?? [];
        $existingMovements = $existingMovementsByInvAndOutlet[$invItemId] ?? [];

        foreach ($enabledOutletIds as $outletId) {
            $existingBal = $existingBalances[$outletId] ?? null;
            $stockSpec = $initialStockMap[$outletId] ?? null;
            $desiredQty = $stockSpec ? $stockSpec['qty'] : 0.0;
            $desiredCost = $stockSpec ? $stockSpec['cost'] : 0.0;

            $hasExistingStock = $existingBal && (float) $existingBal->current_stock > 0;
            $hasAnyMovement = isset($existingMovements[$outletId]);
            $eligibleForInitialStock = $desiredQty > 0 && ($isNewInventoryItem || (! $hasExistingStock && ! $hasAnyMovement));

            if (! $existingBal) {
                $appliedQty = $eligibleForInitialStock ? $desiredQty : 0.0;
                $appliedCost = $eligibleForInitialStock ? $desiredCost : 0.0;

                $balanceInserts[] = [
                    'id' => (string) Str::uuid(),
                    'business_id' => $business->id,
                    'outlet_id' => $outletId,
                    'inventory_item_id' => $invItemId,
                    'current_stock' => $appliedQty,
                    'minimum_stock' => $minStock,
                    'average_cost' => $appliedCost,
                    'last_cost' => $appliedCost,
                    'total_value' => max(0, $appliedQty * $appliedCost),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $nudgeOutlets['inventory_balance'][$outletId] = true;

                if ($eligibleForInitialStock) {
                    $pendingInitialStocks[] = [
                        'outlet_id' => $outletId,
                        'inventory_item_id' => $invItemId,
                        'qty' => $appliedQty,
                        'cost' => $appliedCost,
                    ];
                }
            } else {
                if ((float) $existingBal->minimum_stock !== $minStock) {
                    $balanceMinStockUpdates[$existingBal->id] = $minStock;
                    $nudgeOutlets['inventory_balance'][$outletId] = true;
                }

                if ($eligibleForInitialStock) {
                    $balanceUpdatesForInitialStock[$existingBal->id] = [
                        'current_stock' => $desiredQty,
                        'average_cost' => $desiredCost,
                        'last_cost' => $desiredCost,
                        'total_value' => max(0, $desiredQty * $desiredCost),
                    ];
                    $nudgeOutlets['inventory_balance'][$outletId] = true;

                    $pendingInitialStocks[] = [
                        'outlet_id' => $outletId,
                        'inventory_item_id' => $invItemId,
                        'qty' => $desiredQty,
                        'cost' => $desiredCost,
                    ];
                }
            }
        }
    }

    /**
     * Consolidate initial stock entries into 1 StockOpeningBalance document per outlet per import session
     * and bulk insert stock_opening_balance_items + inventory_movements (non-P&L OpeningEquity).
     *
     * @param  array<int, array{outlet_id: string, inventory_item_id: string, qty: float, cost: float}>  $pendingInitialStocks
     * @param  array<string, Outlet>  $outletsById
     * @param  array<string, StockOpeningBalance>  $sessionAdjustmentsByOutlet
     * @param  array<string, array<string, bool>>  $nudgeOutlets
     */
    protected function applyBulkInitialStocks(
        array $pendingInitialStocks,
        Business $business,
        ?User $user,
        array $outletsById,
        array &$sessionAdjustmentsByOutlet,
        Carbon $now,
        array &$nudgeOutlets
    ): void {
        $openingItemRows = [];
        $movementRows = [];
        $actorId = $user?->id ?? User::where('business_id', $business->id)->value('id');

        foreach ($pendingInitialStocks as $entry) {
            $outletId = $entry['outlet_id'];
            $outlet = $outletsById[$outletId] ?? Outlet::where('business_id', $business->id)->find($outletId);
            if (! $outlet) {
                continue;
            }

            if (! isset($sessionAdjustmentsByOutlet[$outletId])) {
                $sessionAdjustmentsByOutlet[$outletId] = $this->stockOpeningBalanceService->createSystemBulkHeader(
                    business: $business,
                    outlet: $outlet,
                    user: $user,
                    source: 'product_import',
                    notes: 'Stok awal impor produk'
                );
            }

            $openingBalance = $sessionAdjustmentsByOutlet[$outletId];
            $qty = (float) $entry['qty'];
            $cost = (float) $entry['cost'];
            $totalValue = max(0, $qty * $cost);

            $openingItemRows[] = [
                'id' => (string) Str::uuid(),
                'stock_opening_balance_id' => $openingBalance->id,
                'inventory_item_id' => $entry['inventory_item_id'],
                'input_mode' => 'target',
                'system_qty_snapshot' => 0,
                'target_qty' => $qty,
                'qty_delta' => $qty,
                'old_average_cost' => 0,
                'new_average_cost' => $cost,
                'effective_unit_cost' => $cost,
                'value_delta' => $totalValue,
                'stock_before' => 0,
                'stock_after' => $qty,
                'notes' => 'Stok awal produk',
            ];

            $movementRows[] = [
                'id' => (string) Str::uuid(),
                'business_id' => $business->id,
                'outlet_id' => $outletId,
                'inventory_item_id' => $entry['inventory_item_id'],
                'movement_type' => InventoryMovementType::OpeningStock->value,
                'accounting_impact' => InventoryAccountingImpact::OpeningEquity->value,
                'qty_change' => $qty,
                'stock_before' => 0,
                'stock_after' => $qty,
                'cost' => $cost,
                'unit_cost' => $cost,
                'total_cost' => $qty * $cost,
                'pnl_effect_amount' => 0,
                'balance_value_after' => $totalValue,
                'reference_id' => $openingBalance->id,
                'reference_type' => StockOpeningBalance::class,
                'description' => 'Stok awal produk',
                'created_by' => $actorId,
                'created_at' => $now,
            ];

            $nudgeOutlets['inventory_balance'][$outletId] = true;
        }

        $this->chunkedInsert('stock_opening_balance_items', $openingItemRows);
        $this->chunkedInsert('inventory_movements', $movementRows);
    }

    /**
     * Build outlet_product rows for a newly created product and return its enabled outlet IDs.
     *
     * @param  array<int, array<string, mixed>>|null  $outletsData
     * @param  array<int, string>  $activeOutletIds
     * @param  array<int, array<string, mixed>>  $outletProductRows
     * @param  array<string, array<string, bool>>  $nudgeOutlets
     * @return array<int, string>
     */
    protected function appendOutletPivotRowsForCreate(
        string $productId,
        ?array $outletsData,
        array $activeOutletIds,
        Carbon $now,
        array &$outletProductRows,
        array &$nudgeOutlets
    ): array {
        $enabledOutletIds = [];

        if (! empty($outletsData)) {
            $seen = [];
            foreach ($outletsData as $out) {
                $outletId = (string) $out['outlet_id'];
                $isEnabled = (bool) ($out['is_enabled'] ?? true);
                $isAvailable = (bool) ($out['is_available'] ?? true);
                $seen[$outletId] = true;

                $outletProductRows[] = [
                    'outlet_id' => $outletId,
                    'product_id' => $productId,
                    'is_enabled' => $isEnabled,
                    'is_available' => $isAvailable,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $nudgeOutlets['product'][$outletId] = true;

                if ($isEnabled) {
                    $enabledOutletIds[] = $outletId;
                }
            }

            foreach ($activeOutletIds as $activeOutletId) {
                if (! isset($seen[$activeOutletId])) {
                    $outletProductRows[] = [
                        'outlet_id' => $activeOutletId,
                        'product_id' => $productId,
                        'is_enabled' => false,
                        'is_available' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $nudgeOutlets['product'][$activeOutletId] = true;
                }
            }

            return $enabledOutletIds;
        }

        foreach ($activeOutletIds as $outletId) {
            $outletProductRows[] = [
                'outlet_id' => $outletId,
                'product_id' => $productId,
                'is_enabled' => true,
                'is_available' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $nudgeOutlets['product'][$outletId] = true;
            $enabledOutletIds[] = $outletId;
        }

        return $enabledOutletIds;
    }

    /**
     * Diff outlet_product rows for an existing product without hard-detaching disabled outlets.
     *
     * @param  array<int, array<string, mixed>>|null  $outletsData
     * @param  array<int, string>  $activeOutletIds
     * @param  Collection<string, object>  $existingPivotsByOutlet
     * @param  array<int, array<string, mixed>>  $inserts
     * @param  array<int, array<string, mixed>>  $updates
     * @param  array<string, array<string, bool>>  $nudgeOutlets
     * @return array<int, string>
     */
    protected function diffOutletPivotsForUpdate(
        string $productId,
        ?array $outletsData,
        array $activeOutletIds,
        Collection $existingPivotsByOutlet,
        Carbon $now,
        array &$inserts,
        array &$updates,
        array &$nudgeOutlets
    ): array {
        $enabledOutletIds = [];

        if (! empty($outletsData)) {
            $desiredByOutlet = [];
            foreach ($outletsData as $out) {
                $outletId = (string) $out['outlet_id'];
                $isEnabled = (bool) ($out['is_enabled'] ?? true);
                $desiredByOutlet[$outletId] = [
                    'is_enabled' => $isEnabled,
                    'is_available' => (bool) ($out['is_available'] ?? true),
                ];
                if ($isEnabled) {
                    $enabledOutletIds[] = $outletId;
                }
            }

            $knownOutletIds = array_values(array_unique(array_merge(
                $activeOutletIds,
                $existingPivotsByOutlet->keys()->all()
            )));

            foreach ($knownOutletIds as $outletId) {
                $target = $desiredByOutlet[$outletId] ?? ['is_enabled' => false, 'is_available' => false];
                $existing = $existingPivotsByOutlet->get($outletId);

                if (! $existing) {
                    $inserts[] = [
                        'outlet_id' => $outletId,
                        'product_id' => $productId,
                        'is_enabled' => $target['is_enabled'],
                        'is_available' => $target['is_available'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $nudgeOutlets['product'][$outletId] = true;
                } elseif ((bool) $existing->is_enabled !== $target['is_enabled'] || (bool) $existing->is_available !== $target['is_available']) {
                    $updates[] = [
                        'product_id' => $productId,
                        'outlet_id' => $outletId,
                        'is_enabled' => $target['is_enabled'],
                        'is_available' => $target['is_available'],
                    ];
                    $nudgeOutlets['product'][$outletId] = true;
                }
            }

            return $enabledOutletIds;
        }

        foreach ($activeOutletIds as $outletId) {
            $enabledOutletIds[] = $outletId;
            $existing = $existingPivotsByOutlet->get($outletId);
            if (! $existing) {
                $inserts[] = [
                    'outlet_id' => $outletId,
                    'product_id' => $productId,
                    'is_enabled' => true,
                    'is_available' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $nudgeOutlets['product'][$outletId] = true;
            } elseif (! (bool) $existing->is_enabled || ! (bool) $existing->is_available) {
                $updates[] = [
                    'product_id' => $productId,
                    'outlet_id' => $outletId,
                    'is_enabled' => true,
                    'is_available' => true,
                ];
                $nudgeOutlets['product'][$outletId] = true;
            }
        }

        return $enabledOutletIds;
    }

    /**
     * Resolve desired positive initial stock per enabled outlet from either initial_stocks or legacy initial_stock.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $enabledOutletIds
     * @return array<string, array{qty: float, cost: float}>
     */
    protected function resolveDesiredInitialStockByOutlet(array $data, array $enabledOutletIds): array
    {
        $enabledLookup = array_flip($enabledOutletIds);
        $resolved = [];

        if (! empty($data['initial_stocks']) && is_array($data['initial_stocks'])) {
            foreach ($data['initial_stocks'] as $stockEntry) {
                $outletId = (string) ($stockEntry['outlet_id'] ?? '');
                if ($outletId === '' || ! isset($enabledLookup[$outletId])) {
                    continue;
                }

                $qty = isset($stockEntry['qty'])
                    ? (float) $stockEntry['qty']
                    : (isset($stockEntry['initial_stock']) ? (float) $stockEntry['initial_stock'] : 0.0);
                $cost = isset($stockEntry['purchase_price'])
                    ? (float) $stockEntry['purchase_price']
                    : (isset($stockEntry['unit_cost']) ? (float) $stockEntry['unit_cost'] : 0.0);

                if ($qty > 0) {
                    $resolved[$outletId] = ['qty' => $qty, 'cost' => $cost];
                }
            }

            return $resolved;
        }

        $qty = (float) ($data['initial_stock'] ?? 0);
        $cost = (float) ($data['purchase_price'] ?? $data['initial_cost'] ?? 0);
        if ($qty > 0 && ! empty($enabledOutletIds)) {
            $targetOutletId = (string) ($data['outlet_id'] ?? $enabledOutletIds[0]);
            if (isset($enabledLookup[$targetOutletId])) {
                $resolved[$targetOutletId] = ['qty' => $qty, 'cost' => $cost];
            }
        }

        return $resolved;
    }

    /**
     * Isolated per-product fallback executed only if a chunk-level DB error occurs.
     *
     * @param  array{data: array<string, mixed>, rows: array<int, array<string, mixed>>}  $entry
     * @param  array<string, Product>  $existingProductsCache
     * @return array{
     *     success_count: int,
     *     failed_rows: array<int, array<string, mixed>>,
     *     mutated_product: array{product: Product, data: array<string, mixed>}|null
     * }
     */
    protected function processSingleFallback(array $entry, array $existingProductsCache, ?Product $explicitExisting = null): array
    {
        $data = $entry['data'];
        $rows = $entry['rows'];
        $existing = $explicitExisting ?? ($existingProductsCache[$data['name']] ?? null);

        try {
            if ($existing) {
                if ($existing->has_variant && ! ($data['has_variant'] ?? false)) {
                    throw new Exception('Penonaktifan varian tidak dapat dilakukan melalui Impor. Silakan lakukan aksi ini secara manual melalui form produk di aplikasi.');
                }
                $saved = $this->productService->updateProduct($existing, $data);
            } else {
                $saved = $this->productService->createProduct($data);
            }

            return [
                'success_count' => count($rows),
                'failed_rows' => [],
                'mutated_product' => ['product' => $saved, 'data' => $data],
            ];
        } catch (Throwable $e) {
            $failedRows = [];
            foreach ($rows as $row) {
                $row['Error Message'] = $e->getMessage();
                $failedRows[] = $row;
            }

            return [
                'success_count' => 0,
                'failed_rows' => $failedRows,
                'mutated_product' => null,
            ];
        }
    }

    /**
     * Compare an existing stdClass row against candidate column values.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function rowHasChanges(object $existingRow, array $attributes): bool
    {
        foreach ($attributes as $col => $val) {
            $current = $existingRow->{$col} ?? null;
            if (is_bool($val)) {
                if ((bool) $current !== $val) {
                    return true;
                }
            } elseif (is_float($val) || is_int($val)) {
                if ((float) $current !== (float) $val) {
                    return true;
                }
            } elseif ((string) ($current ?? '') !== (string) ($val ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mark POS nudge outlets using enabled outlets or falling back to active business outlets.
     *
     * @param  array<string, bool>  $nudgeBucket
     * @param  array<int, string>  $enabledOutletIds
     * @param  array<int, string>  $activeOutletIds
     */
    protected function markNudgeOutlets(array &$nudgeBucket, array $enabledOutletIds, array $activeOutletIds): void
    {
        $targets = ! empty($enabledOutletIds) ? $enabledOutletIds : $activeOutletIds;
        foreach ($targets as $outletId) {
            $nudgeBucket[$outletId] = true;
        }
    }

    /**
     * Execute bulk inserts safely within PostgreSQL/SQLite parameter limits.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    protected function chunkedInsert(string $table, array $rows): void
    {
        if (empty($rows)) {
            return;
        }

        foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
