<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\DTOs\Inventory\StockDemandItem;
use App\DTOs\Inventory\StockShortage;
use App\Enums\SalesInvoiceTaxModeEnum;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Outlet;
use App\Services\App\Inventory\StockAvailabilityService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesInvoiceCalculationService
{
    public function __construct(
        private readonly StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {}

    /**
     * Prefetch products, product items, prices, and inventory balances in bounded O(1) queries.
     * Uses flat DB query for inventory_items + inventory_balances to bypass InventoryItem::$with recursion.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{
     *   products: Collection<string, Product>,
     *   productItems: Collection<string, ProductItem>,
     *   invByInventoryItemId: Collection<string, object>,
     *   invByProductItemId: Collection<string, object>,
     *   invByProductId: Collection<string, object>
     * }
     */
    public function prefetchCatalogAndStock(array $items, Outlet $outlet): array
    {
        $productIds = array_values(array_unique(array_filter(array_column($items, 'product_id'))));
        $productItemIds = array_values(array_unique(array_filter(array_column($items, 'product_item_id'))));

        $products = empty($productIds)
            ? collect()
            : Product::query()
                ->where('business_id', $outlet->business_id)
                ->whereIn('id', $productIds)
                ->select(['id', 'business_id', 'name', 'code', 'product_type', 'track_inventory', 'has_recipe', 'sellable'])
                ->with([
                    'prices' => fn ($q) => $q->select(['id', 'product_id', 'product_item_id', 'outlet_id', 'amount'])
                        ->where(fn ($sub) => $sub->where('outlet_id', $outlet->id)->orWhereNull('outlet_id')),
                ])
                ->get()
                ->keyBy('id');

        $productItems = empty($productItemIds)
            ? collect()
            : ProductItem::query()
                ->where('business_id', $outlet->business_id)
                ->whereIn('id', $productItemIds)
                ->select(['id', 'product_id', 'uom_id', 'name', 'sku', 'variant_combination', 'track_inventory', 'sellable', 'is_active'])
                ->with([
                    'uom:id,name',
                ])
                ->get()
                ->keyBy('id');

        $explicitInvIds = array_values(array_unique(array_filter(array_column($items, 'inventory_item_id'))));

        $invRows = (empty($productIds) && empty($productItemIds) && empty($explicitInvIds))
            ? collect()
            : DB::table('inventory_items as ii')
                ->join('product_items as pi', 'pi.id', '=', 'ii.product_item_id')
                ->leftJoin('inventory_balances as ib', function ($join) use ($outlet) {
                    $join->on('ib.inventory_item_id', '=', 'ii.id')
                        ->where('ib.outlet_id', '=', $outlet->id);
                })
                ->where('ii.business_id', $outlet->business_id)
                ->where('ii.is_active', true)
                ->where('pi.is_active', true)
                ->whereNull('pi.deleted_at')
                ->where(function ($q) use ($explicitInvIds, $productItemIds, $productIds) {
                    if (! empty($explicitInvIds)) {
                        $q->orWhereIn('ii.id', $explicitInvIds);
                    }
                    if (! empty($productItemIds)) {
                        $q->orWhereIn('ii.product_item_id', $productItemIds);
                    }
                    if (! empty($productIds)) {
                        $q->orWhereIn('pi.product_id', $productIds);
                    }
                })
                ->select([
                    'ii.id as inventory_item_id',
                    'ii.product_item_id',
                    'pi.product_id',
                    DB::raw('COALESCE(ib.current_stock, 0) as current_stock'),
                    DB::raw('COALESCE(ib.average_cost, 0) as average_cost'),
                ])
                ->get();

        return [
            'products' => $products,
            'productItems' => $productItems,
            'invByInventoryItemId' => $invRows->keyBy('inventory_item_id'),
            'invByProductItemId' => $invRows->keyBy('product_item_id'),
            'invByProductId' => $invRows->keyBy('product_id'),
        ];
    }

    /**
     * Resolve catalog price, COGS, stock info, and compute all invoice totals.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function calculate(
        array $payload,
        Outlet $outlet,
        array $settings,
        bool $canOverridePrice,
        bool $validateStockNow = false
    ): array {
        $rawItems = $payload['items'] ?? [];
        $prefetched = $this->prefetchCatalogAndStock($rawItems, $outlet);

        $products = $prefetched['products'];
        $productItems = $prefetched['productItems'];
        $invByInventoryItemId = $prefetched['invByInventoryItemId'];
        $invByProductItemId = $prefetched['invByProductItemId'];
        $invByProductId = $prefetched['invByProductId'];

        $resolvedItems = [];
        $subtotal = 0.0;
        $hasBelowCogs = false;
        $stockDemands = [];
        $recipeLines = [];
        $effectivePrices = [];

        foreach ($rawItems as $index => $row) {
            $productId = (string) ($row['product_id'] ?? '');
            /** @var Product|null $product */
            $product = $products->get($productId);
            if (! $product) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => 'Produk tidak ditemukan atau tidak tersedia untuk bisnis ini.',
                ]);
            }

            $productItemId = ! empty($row['product_item_id']) ? (string) $row['product_item_id'] : null;
            /** @var ProductItem|null $productItem */
            $productItem = $productItemId ? $productItems->get($productItemId) : null;

            $catalogPrice = $this->resolveCatalogPrice($product, $productItem, $outlet->id);
            $requestedPrice = array_key_exists('price', $row) && $row['price'] !== null
                ? (float) $row['price']
                : $catalogPrice;

            // Enforce custom price policy
            $isPriceModified = abs($requestedPrice - $catalogPrice) > 0.01;
            if ($isPriceModified && (! $settings['allow_custom_price'] || ! $canOverridePrice)) {
                throw ValidationException::withMessages([
                    "items.{$index}.price" => 'Anda tidak diizinkan mengubah harga jual katalog pada outlet ini.',
                ]);
            }

            $qty = max(0.0001, (float) ($row['qty'] ?? 1));
            $lineGross = round($qty * $requestedPrice, 4);

            $discountType = (string) ($row['discount_type'] ?? 'fixed');
            $discountValue = max(0.0, (float) ($row['discount_value'] ?? $row['discount_amount'] ?? 0));
            $itemDiscount = $discountType === 'percentage'
                ? round(($lineGross * min(100.0, $discountValue)) / 100.0, 4)
                : min($lineGross, $discountValue);

            $lineSubtotal = max(0.0, round($lineGross - $itemDiscount, 4));
            $subtotal += $lineSubtotal;

            $invRecord = ! empty($row['inventory_item_id'])
                ? $invByInventoryItemId->get((string) $row['inventory_item_id'])
                : ($productItemId
                    ? $invByProductItemId->get($productItemId)
                    : $invByProductId->get($productId));

            $inventoryItemId = ! empty($row['inventory_item_id'])
                ? (string) $row['inventory_item_id']
                : ($invRecord?->inventory_item_id ?? null);

            $unitCogs = (float) ($invRecord?->average_cost ?? 0.0);
            $effectiveUnitPrice = $qty > 0 ? ($lineSubtotal / $qty) : $requestedPrice;
            $effectivePrices[$index] = $effectiveUnitPrice;

            $displayName = $productItem && $productItem->name && $productItem->name !== $product->name
                ? "{$product->name} - {$productItem->name}"
                : $product->name;

            $productType = $product->product_type?->value ?? (string) $product->product_type;
            $isRecipeProduct = (bool) ($product->has_recipe && ! in_array($productType, ['service', 'bundle'], true));
            $tracksInventory = (bool) (
                ! $isRecipeProduct
                && $product->track_inventory
                && ($productItem ? (bool) $productItem->track_inventory : true)
                && ! in_array($productType, ['service', 'bundle'], true)
            );

            if ($isRecipeProduct) {
                $unitCogs = 0.0;
                $recipeLines[] = [
                    'key' => $index,
                    'product_id' => (string) $product->id,
                    'product_item_id' => $productItem?->id ? (string) $productItem->id : null,
                    'qty' => $qty,
                ];
            } else {
                if ($unitCogs > 0 && $effectiveUnitPrice < $unitCogs) {
                    $hasBelowCogs = true;
                }

                if ($tracksInventory && $inventoryItemId) {
                    $stockDemands[] = new StockDemandItem(
                        inventoryItemId: $inventoryItemId,
                        qty: $qty,
                        name: $displayName,
                        uomName: $productItem?->uom?->name,
                        trackInventory: true,
                    );
                }
            }

            $resolvedItems[$index] = [
                'product_id' => $product->id,
                'product_item_id' => $productItem?->id,
                'inventory_item_id' => $inventoryItemId,
                'product_name' => $displayName,
                'sku' => $productItem?->sku ?? $product->code,
                'uom_name' => $productItem?->uom?->name ?? 'Pcs',
                'price' => $requestedPrice,
                'qty' => $qty,
                'discount_amount' => $itemDiscount,
                'subtotal' => $lineSubtotal,
                'unit_cogs' => $unitCogs,
                'cogs_amount' => round($unitCogs * $qty, 4),
                'notes' => $row['notes'] ?? null,
                'metadata' => [
                    'track_inventory' => $tracksInventory,
                    'is_recipe' => $isRecipeProduct,
                    'catalog_price' => $catalogPrice,
                    'discount_type' => $discountType,
                    'discount_value' => $discountValue,
                ],
            ];
        }

        if ($recipeLines !== []) {
            $resolvedRecipes = $this->stockAvailabilityService->resolveRecipeDemands($outlet, $recipeLines);
            foreach ($recipeLines as $recipeLine) {
                $idx = $recipeLine['key'];
                $recipeInfo = $resolvedRecipes[$idx] ?? null;
                if (! $recipeInfo) {
                    continue;
                }

                $recipeUnitCogs = (float) $recipeInfo['unit_cogs'];
                $resolvedItems[$idx]['unit_cogs'] = $recipeUnitCogs;
                $resolvedItems[$idx]['cogs_amount'] = round($recipeUnitCogs * (float) $resolvedItems[$idx]['qty'], 4);
                $resolvedItems[$idx]['metadata']['track_inventory'] = (bool) $recipeInfo['has_tracked_ingredients'];

                if ($recipeUnitCogs > 0 && ($effectivePrices[$idx] ?? 0.0) < $recipeUnitCogs) {
                    $hasBelowCogs = true;
                }

                foreach ($recipeInfo['demands'] as $demand) {
                    $stockDemands[] = $demand;
                }
            }
        }

        $stockCheck = $this->stockAvailabilityService->check(
            outlet: $outlet,
            demands: $stockDemands,
            lock: false,
            preloadedBalances: $recipeLines === [] ? $invByInventoryItemId : null,
            respectNegativeSetting: false,
        );

        $stockShortages = array_map(
            static fn (StockShortage $s): array => [
                'name' => $s->name,
                'available' => $s->available,
                'requested' => $s->requested,
            ],
            $stockCheck->shortages
        );

        if ($validateStockNow && ! $settings['allow_negative_stock'] && $stockCheck->hasShortages()) {
            throw InsufficientStockException::forShortages(
                shortages: $stockCheck->shortages,
                prefix: 'Stok tidak mencukupi untuk menerbitkan faktur',
            );
        }

        // Document-level discount
        $txDiscountType = (string) ($payload['discount_type'] ?? 'none');
        $txDiscountValue = max(0.0, (float) ($payload['discount_value'] ?? 0));
        $txDiscountAmount = match ($txDiscountType) {
            'percentage' => round(($subtotal * min(100.0, $txDiscountValue)) / 100.0, 4),
            'fixed', 'manual' => min($subtotal, $txDiscountValue),
            default => 0.0,
        };

        $taxableBase = max(0.0, round($subtotal - $txDiscountAmount, 4));
        $taxMode = (string) ($payload['tax_mode'] ?? $settings['default_tax_mode']);
        $taxRate = array_key_exists('tax_rate', $payload) && $payload['tax_rate'] !== null
            ? max(0.0, (float) $payload['tax_rate'])
            : ($settings['auto_apply_outlet_tax'] ? (float) $settings['default_tax_rate'] : 0.0);

        if ($taxRate <= 0) {
            $taxAmount = 0.0;
        } elseif ($taxMode === SalesInvoiceTaxModeEnum::Inclusive->value) {
            $taxAmount = round($taxableBase * ($taxRate / (100.0 + $taxRate)), 4);
        } else {
            $taxAmount = round($taxableBase * ($taxRate / 100.0), 4);
        }

        $shippingFee = max(0.0, (float) ($payload['shipping_fee'] ?? 0));
        $otherFee = max(0.0, (float) ($payload['other_fee'] ?? 0));

        $grandTotal = $taxMode === SalesInvoiceTaxModeEnum::Inclusive->value
            ? round($taxableBase + $shippingFee + $otherFee, 4)
            : round($taxableBase + $taxAmount + $shippingFee + $otherFee, 4);

        return [
            'items' => $resolvedItems,
            'subtotal' => round($subtotal, 4),
            'discount_type' => $txDiscountType,
            'discount_value' => $txDiscountValue,
            'discount_amount' => $txDiscountAmount,
            'tax_mode' => $taxMode,
            'tax_rate' => $taxRate,
            'tax_amount' => $taxAmount,
            'shipping_fee' => $shippingFee,
            'other_fee' => $otherFee,
            'total' => $grandTotal,
            'has_below_cogs' => $hasBelowCogs,
            'stock_shortages' => $stockShortages,
            'stock_shortage_objects' => $stockCheck->shortages,
        ];
    }

    private function resolveCatalogPrice(Product $product, ?ProductItem $productItem, string $outletId): float
    {
        if ($product->relationLoaded('prices')) {
            if ($productItem) {
                $itemPrices = $product->prices->where('product_item_id', $productItem->id);
                $outletPrice = $itemPrices->firstWhere('outlet_id', $outletId);
                $generalPrice = $itemPrices->firstWhere('outlet_id', null);
                if ($outletPrice || $generalPrice) {
                    return (float) ($outletPrice?->amount ?? $generalPrice?->amount ?? 0);
                }
            }

            $productLevelPrices = $product->prices->whereNull('product_item_id');
            $outletPrice = $productLevelPrices->firstWhere('outlet_id', $outletId);
            $generalPrice = $productLevelPrices->firstWhere('outlet_id', null);

            return (float) ($outletPrice?->amount ?? $generalPrice?->amount ?? 0);
        }

        return 0.0;
    }
}
