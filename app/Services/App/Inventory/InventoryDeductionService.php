<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Contracts\Inventory\InventoryDeductionServiceInterface;
use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryMovement;
use App\Models\Master\RecipeVersion;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryDeductionService implements InventoryDeductionServiceInterface
{
    public function __construct(
        protected InventoryCostingService $costingService
    ) {}

    public function deductFromTransaction(
        Transaction $transaction,
        ?User $actor = null,
        ?Collection $preloadedBalances = null,
    ): void {
        DB::transaction(function () use ($transaction, $actor, $preloadedBalances) {
            if ($this->hasMovementsForTransaction($transaction, [
                InventoryMovementType::Sale->value,
                InventoryMovementType::RecipeDeduction->value,
            ])) {
                return;
            }

            $this->loadTransactionInventoryContext($transaction);

            $outlet = $transaction->outlet;
            $business = $outlet?->business ?? Business::find($transaction->business_id ?? auth()->user()?->business_id);
            $resolvedActor = $actor ?? auth()->user() ?? $transaction->creator;

            if (! $outlet || ! $business) {
                return;
            }

            $docNumber = $this->resolveDocumentReferenceNumber($transaction);
            $effectiveAt = $transaction->created_at;
            $balanceCache = $preloadedBalances ?? collect();

            foreach ($transaction->items as $item) {
                if ($this->shouldSkipItem($item)) {
                    continue;
                }

                $itemTotalCogs = 0.0;
                $itemQty = (float) $item->qty;

                // 2. Skenario F&B: Produk Ber-Resep (BOM - Bill of Materials)
                $activeRecipe = $this->resolveActiveRecipe($item);
                $recipeItems = $activeRecipe ? ($activeRecipe->items ?? $activeRecipe->recipeItems ?? null) : null;

                if ($activeRecipe && $recipeItems && $recipeItems->isNotEmpty()) {
                    foreach ($recipeItems as $recipeItem) {
                        $rawItem = $recipeItem->inventoryItem
                            ?? $recipeItem->productItem?->inventoryItem
                            ?? ($recipeItem->product_item_id ? InventoryItem::where('product_item_id', $recipeItem->product_item_id)->first() : null)
                            ?? ($recipeItem->inventory_item_id ? InventoryItem::find($recipeItem->inventory_item_id) : null);

                        if ($rawItem && $rawItem->track_inventory) {
                            $rawQtyToDeduct = ((float) $recipeItem->qty) * $itemQty;
                            if ($rawQtyToDeduct > 0) {
                                $result = $this->costingService->recordOutgoingStock(
                                    business: $business,
                                    outlet: $outlet,
                                    item: $rawItem,
                                    qty: $rawQtyToDeduct,
                                    movementType: InventoryMovementType::RecipeDeduction,
                                    reference: $transaction,
                                    description: 'Bahan Resep: '.$item->product_name.' ('.$docNumber.')',
                                    user: $resolvedActor,
                                    preloadedBalance: $balanceCache->get($rawItem->id),
                                    effectiveAt: $effectiveAt,
                                );
                                $this->cacheResolvedBalance($balanceCache, $outlet->id, $rawItem->id);
                                $itemTotalCogs += $result['total_cogs'];
                            }
                        }
                    }

                    // Pengurangan stok modifier resep jika ada
                    if ($item->modifiers) {
                        foreach ($item->modifiers as $itemModifier) {
                            if ($itemModifier->modifierOption && $itemModifier->modifierOption->modifierRecipeItems) {
                                foreach ($itemModifier->modifierOption->modifierRecipeItems as $modRecipeItem) {
                                    $rawModItem = $modRecipeItem->inventoryItem
                                        ?? $modRecipeItem->productItem?->inventoryItem
                                        ?? ($modRecipeItem->product_item_id ? InventoryItem::where('product_item_id', $modRecipeItem->product_item_id)->first() : null);

                                    if ($rawModItem && $rawModItem->track_inventory) {
                                        $modQtyToDeduct = ((float) $modRecipeItem->qty) * $itemQty * ((float) $itemModifier->qty);
                                        if ($modQtyToDeduct > 0) {
                                            $result = $this->costingService->recordOutgoingStock(
                                                business: $business,
                                                outlet: $outlet,
                                                item: $rawModItem,
                                                qty: $modQtyToDeduct,
                                                movementType: InventoryMovementType::RecipeDeduction,
                                                reference: $transaction,
                                                description: 'Topping Resep: '.$itemModifier->modifierOption->name.' ('.$docNumber.')',
                                                user: $resolvedActor,
                                                preloadedBalance: $balanceCache->get($rawModItem->id),
                                                effectiveAt: $effectiveAt,
                                            );
                                            $this->cacheResolvedBalance($balanceCache, $outlet->id, $rawModItem->id);
                                            $itemTotalCogs += $result['total_cogs'];
                                        }
                                    }
                                }
                            }
                        }
                    }
                } else {
                    // 3. Skenario Retail: Produk Langsung (Direct Variant SKU / Basic Inventory Item)
                    $inventoryItems = $this->resolveDirectInventoryItems($item);

                    foreach ($inventoryItems as $inventoryItem) {
                        if (! $this->isInventoryItemTracked($item, $inventoryItem)) {
                            continue;
                        }

                        if ($itemQty > 0) {
                            $result = $this->costingService->recordOutgoingStock(
                                business: $business,
                                outlet: $outlet,
                                item: $inventoryItem,
                                qty: $itemQty,
                                movementType: InventoryMovementType::Sale,
                                reference: $transaction,
                                description: 'Penjualan: '.$item->product_name.' ('.$docNumber.')',
                                user: $resolvedActor,
                                preloadedBalance: $balanceCache->get($inventoryItem->id),
                                effectiveAt: $effectiveAt,
                            );
                            $this->cacheResolvedBalance($balanceCache, $outlet->id, $inventoryItem->id);
                            $itemTotalCogs += $result['total_cogs'];
                        }
                    }
                }

                // 3. Simpan snapshot COGS pada transaction_items untuk pelaporan Laba Rugi instan
                $unitCogs = $itemQty > 0 ? ($itemTotalCogs / $itemQty) : 0.0;
                $item->unit_cogs = $unitCogs;
                $item->cogs_amount = $itemTotalCogs;
                if ($item->isDirty(['unit_cogs', 'cogs_amount'])) {
                    $item->save();
                }
            }
        });
    }

    public function restoreFromTransaction(
        Transaction $transaction,
        ?User $actor = null,
        ?Collection $preloadedBalances = null,
    ): void {
        DB::transaction(function () use ($transaction, $actor, $preloadedBalances) {
            if ($this->hasMovementsForTransaction($transaction, [
                InventoryMovementType::SaleReturn->value,
                InventoryMovementType::RecipeReturn->value,
            ])) {
                return;
            }

            $this->loadTransactionInventoryContext($transaction);

            $outlet = $transaction->outlet;
            $business = $outlet?->business ?? Business::find($transaction->business_id ?? auth()->user()?->business_id);
            $resolvedActor = $actor ?? auth()->user() ?? $transaction->creator;

            if (! $outlet || ! $business) {
                return;
            }

            $docNumber = $this->resolveDocumentReferenceNumber($transaction);
            $effectiveAt = $transaction->created_at;
            $balanceCache = $preloadedBalances ?? collect();

            foreach ($transaction->items as $item) {
                if ($this->shouldSkipItem($item)) {
                    continue;
                }

                $itemQty = (float) $item->qty;

                // Skenario Resep F&B
                $activeRecipe = $this->resolveActiveRecipe($item);
                $recipeItems = $activeRecipe ? ($activeRecipe->items ?? $activeRecipe->recipeItems ?? null) : null;

                if ($activeRecipe && $recipeItems && $recipeItems->isNotEmpty()) {
                    foreach ($recipeItems as $recipeItem) {
                        $rawItem = $recipeItem->inventoryItem
                            ?? $recipeItem->productItem?->inventoryItem
                            ?? ($recipeItem->product_item_id ? InventoryItem::where('product_item_id', $recipeItem->product_item_id)->first() : null)
                            ?? ($recipeItem->inventory_item_id ? InventoryItem::find($recipeItem->inventory_item_id) : null);

                        if ($rawItem && $rawItem->track_inventory) {
                            $rawQty = ((float) $recipeItem->qty) * $itemQty;
                            if ($rawQty > 0) {
                                $lockedBalance = $balanceCache->get($rawItem->id);
                                $unitCost = $lockedBalance !== null
                                    ? (float) $lockedBalance->average_cost
                                    : (float) ($rawItem->balances()->where('outlet_id', $outlet->id)->value('average_cost') ?? 0);
                                $this->costingService->recordIncomingStock(
                                    business: $business,
                                    outlet: $outlet,
                                    item: $rawItem,
                                    qty: $rawQty,
                                    unitCost: $unitCost,
                                    movementType: InventoryMovementType::RecipeReturn,
                                    reference: $transaction,
                                    description: 'Pembatalan Resep: '.$item->product_name.' ('.$docNumber.')',
                                    user: $resolvedActor,
                                    preloadedBalance: $lockedBalance,
                                );
                                $this->cacheResolvedBalance($balanceCache, $outlet->id, $rawItem->id);
                            }
                        }
                    }

                    // Kembalikan stok modifier jika ada
                    if ($item->modifiers) {
                        foreach ($item->modifiers as $itemModifier) {
                            if ($itemModifier->modifierOption && $itemModifier->modifierOption->modifierRecipeItems) {
                                foreach ($itemModifier->modifierOption->modifierRecipeItems as $modRecipeItem) {
                                    $rawModItem = $modRecipeItem->inventoryItem;
                                    if ($rawModItem && $rawModItem->track_inventory) {
                                        $modQty = ((float) $modRecipeItem->qty) * $itemQty * ((float) $itemModifier->qty);
                                        if ($modQty > 0) {
                                            $lockedBalance = $balanceCache->get($rawModItem->id);
                                            $unitCost = $lockedBalance !== null
                                                ? (float) $lockedBalance->average_cost
                                                : (float) ($rawModItem->balances()->where('outlet_id', $outlet->id)->value('average_cost') ?? 0);
                                            $this->costingService->recordIncomingStock(
                                                business: $business,
                                                outlet: $outlet,
                                                item: $rawModItem,
                                                qty: $modQty,
                                                unitCost: $unitCost,
                                                movementType: InventoryMovementType::RecipeReturn,
                                                reference: $transaction,
                                                description: 'Pembatalan Topping Resep: '.$itemModifier->modifierOption->name.' ('.$docNumber.')',
                                                user: $resolvedActor,
                                                preloadedBalance: $lockedBalance,
                                            );
                                            $this->cacheResolvedBalance($balanceCache, $outlet->id, $rawModItem->id);
                                        }
                                    }
                                }
                            }
                        }
                    }
                } else {
                    // Skenario Retail
                    $inventoryItems = $this->resolveDirectInventoryItems($item);

                    foreach ($inventoryItems as $inventoryItem) {
                        if (! $this->isInventoryItemTracked($item, $inventoryItem)) {
                            continue;
                        }

                        if ($itemQty <= 0) {
                            continue;
                        }

                        $lockedBalance = $balanceCache->get($inventoryItem->id);
                        $unitCost = (float) $item->unit_cogs > 0
                            ? (float) $item->unit_cogs
                            : ($lockedBalance !== null
                                ? (float) $lockedBalance->average_cost
                                : (float) ($inventoryItem->balances()->where('outlet_id', $outlet->id)->value('average_cost') ?? 0));

                        $this->costingService->recordIncomingStock(
                            business: $business,
                            outlet: $outlet,
                            item: $inventoryItem,
                            qty: $itemQty,
                            unitCost: $unitCost,
                            movementType: InventoryMovementType::SaleReturn,
                            reference: $transaction,
                            description: 'Retur/Pembatalan Penjualan: '.$item->product_name.' ('.$docNumber.')',
                            user: $resolvedActor,
                            preloadedBalance: $lockedBalance,
                        );
                        $this->cacheResolvedBalance($balanceCache, $outlet->id, $inventoryItem->id);
                    }
                }
            }
        });
    }

    /**
     * @param  array<int, string>  $movementTypes
     */
    private function hasMovementsForTransaction(Transaction $transaction, array $movementTypes): bool
    {
        return InventoryMovement::query()
            ->where('reference_type', Transaction::class)
            ->where('reference_id', $transaction->id)
            ->whereIn('movement_type', $movementTypes)
            ->exists();
    }

    private function shouldSkipItem(TransactionItem $item): bool
    {
        $metadata = is_array($item->metadata) ? $item->metadata : (json_decode((string) $item->metadata, true) ?? []);
        if (isset($metadata['track_inventory']) && ! $metadata['track_inventory']) {
            return true;
        }

        if ($item->product && ! $item->product->track_inventory && ! $item->product->has_recipe) {
            return true;
        }

        if ($item->product && method_exists($item->product, 'isService') && $item->product->isService()) {
            return true;
        }

        return false;
    }

    /**
     * @return Collection<int, InventoryItem>
     */
    private function resolveDirectInventoryItems(TransactionItem $item): Collection
    {
        $inventoryItems = collect();

        if ($item->inventory_item_id) {
            $invItem = $item->inventoryItem ?? InventoryItem::find($item->inventory_item_id);
            if ($invItem) {
                $inventoryItems->push($invItem);
            }
        }

        if ($inventoryItems->isEmpty() && $item->product_item_id) {
            $invItem = $item->productItem?->inventoryItem
                ?? InventoryItem::where('product_item_id', $item->product_item_id)->first();
            if ($invItem) {
                $inventoryItems->push($invItem);
            }
        }

        if ($inventoryItems->isEmpty() && $item->product) {
            $invItem = $item->product->inventoryItems()->first();
            if ($invItem) {
                $inventoryItems->push($invItem);
            }
        }

        return $inventoryItems;
    }

    private function isInventoryItemTracked(TransactionItem $item, InventoryItem $inventoryItem): bool
    {
        if (! $inventoryItem->track_inventory) {
            return false;
        }

        $productItem = $inventoryItem->relationLoaded('productItem')
            ? $inventoryItem->productItem
            : ($item->relationLoaded('productItem') ? $item->productItem : null);

        if ($productItem && ! $productItem->track_inventory) {
            return false;
        }

        return true;
    }

    private function resolveDocumentReferenceNumber(Transaction $transaction): string
    {
        $invoiceNumber = $transaction->relationLoaded('invoice')
            ? $transaction->invoice?->invoice_number
            : null;

        return (string) ($invoiceNumber ?: $transaction->transaction_number ?: $transaction->id);
    }

    /**
     * Cache newly created InventoryBalance in case multiple lines in the same transaction share the SKU.
     *
     * @param  Collection<string, InventoryBalance>  $balanceCache
     */
    private function cacheResolvedBalance(Collection $balanceCache, string $outletId, string $inventoryItemId): void
    {
        if ($balanceCache->has($inventoryItemId)) {
            return;
        }

        $created = InventoryBalance::query()
            ->where('outlet_id', $outletId)
            ->where('inventory_item_id', $inventoryItemId)
            ->first();

        if ($created !== null) {
            $balanceCache->put($inventoryItemId, $created);
        }
    }

    private function resolveActiveRecipe(TransactionItem $item): ?RecipeVersion
    {
        if ($item->product_item_id && $item->productItem && $item->productItem->relationLoaded('recipeVersions')) {
            $variantRecipe = $item->productItem->recipeVersions
                ->where('is_active', true)
                ->sortByDesc('version_number')
                ->first();

            if ($variantRecipe instanceof RecipeVersion) {
                return $variantRecipe;
            }
        }

        $product = $item->product;
        if (! $product) {
            return null;
        }

        $activeRecipe = $product->activeRecipeVersion ?? $product->activeRecipe;
        if ($activeRecipe instanceof RecipeVersion && $activeRecipe->product_item_id === null) {
            return $activeRecipe;
        }

        if ($activeRecipe instanceof RecipeVersion && $activeRecipe->product_item_id === $item->product_item_id) {
            return $activeRecipe;
        }

        // Prevent cross-variant recipe bleed when Product::activeRecipe picked another variant's recipe
        if ($product->has_recipe) {
            return RecipeVersion::query()
                ->with('items.productItem.inventoryItem')
                ->where('product_id', $product->id)
                ->whereNull('product_item_id')
                ->where('is_active', true)
                ->orderByDesc('version_number')
                ->first();
        }

        return null;
    }

    private function loadTransactionInventoryContext(Transaction $transaction): void
    {
        $transaction->loadMissing([
            'items.product:id,business_id,product_type,track_inventory,has_recipe,has_variant',
            'outlet.business',
        ]);

        $itemsWithInvId = $transaction->items->filter(fn ($item) => ! empty($item->inventory_item_id));
        if ($itemsWithInvId->isNotEmpty()) {
            $itemsWithInvId->loadMissing('inventoryItem');
        }

        $itemsNeedingProductItem = $transaction->items->filter(
            fn ($item) => empty($item->inventory_item_id) && ! empty($item->product_item_id)
        );
        if ($itemsNeedingProductItem->isNotEmpty()) {
            $itemsNeedingProductItem->loadMissing('productItem.inventoryItem');
        }

        $itemsWithRecipe = $transaction->items->filter(
            fn ($item) => $item->product && $item->product->has_recipe
        );
        if ($itemsWithRecipe->isNotEmpty()) {
            $itemsWithRecipe->loadMissing('product.activeRecipe.items.productItem.inventoryItem');

            $variantRecipeItems = $itemsWithRecipe->filter(fn ($item) => ! empty($item->product_item_id));
            if ($variantRecipeItems->isNotEmpty()) {
                $variantRecipeItems->loadMissing('productItem.recipeVersions.items.productItem.inventoryItem');
            }
        }

        $itemsNeedingFallback = $transaction->items->filter(
            fn ($item) => empty($item->inventory_item_id) && empty($item->product_item_id) && $item->product && $item->product->track_inventory && ! $item->product->has_recipe
        );
        if ($itemsNeedingFallback->isNotEmpty()) {
            $itemsNeedingFallback->loadMissing('product.inventoryItems');
        }
    }
}
