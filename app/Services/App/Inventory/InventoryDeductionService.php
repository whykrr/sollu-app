<?php

namespace App\Services\App\Inventory;

use App\Contracts\Inventory\InventoryDeductionServiceInterface;
use App\Enums\InventoryMovementType;
use App\Models\Business;
use App\Models\Inventory\InventoryItem;
use App\Models\Sales\Transaction;
use Illuminate\Support\Facades\DB;

class InventoryDeductionService implements InventoryDeductionServiceInterface
{
    public function __construct(
        protected InventoryCostingService $costingService
    ) {}

    public function deductFromTransaction(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $this->loadTransactionInventoryContext($transaction);

            $outlet = $transaction->outlet;
            $business = $outlet?->business ?? Business::find($transaction->business_id ?? auth()->user()?->business_id);
            $actor = auth()->user() ?? $transaction->createdBy;

            if (! $outlet || ! $business) {
                return;
            }

            foreach ($transaction->items as $item) {
                // 1. Pengecekan metadata item (jasa track_inventory == false -> short-circuit instan)
                $metadata = is_array($item->metadata) ? $item->metadata : (json_decode((string) $item->metadata, true) ?? []);
                if (isset($metadata['track_inventory']) && ! $metadata['track_inventory']) {
                    continue;
                }

                if ($item->product && ! $item->product->track_inventory && ! $item->product->has_recipe) {
                    continue;
                }

                if ($item->product && method_exists($item->product, 'isService') && $item->product->isService()) {
                    continue;
                }

                $itemTotalCogs = 0.0;
                $itemQty = (float) $item->qty;

                // 2. Skenario F&B: Produk Ber-Resep (BOM - Bill of Materials)
                $activeRecipe = $item->product?->activeRecipeVersion ?? $item->product?->activeRecipe;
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
                                    description: 'Bahan Resep: '.$item->product_name.' ('.($transaction->receipt_number ?? $transaction->transaction_number ?? $transaction->id).')',
                                    user: $actor
                                );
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
                                                description: 'Topping Resep: '.$itemModifier->modifierOption->name.' ('.($transaction->receipt_number ?? $transaction->transaction_number ?? $transaction->id).')',
                                                user: $actor
                                            );
                                            $itemTotalCogs += $result['total_cogs'];
                                        }
                                    }
                                }
                            }
                        }
                    }
                } else {
                    // 3. Skenario Retail: Produk Langsung (Direct Variant SKU / Basic Inventory Item)
                    $inventoryItems = collect();

                    if ($item->inventory_item_id) {
                        $invItem = $item->inventoryItem ?? InventoryItem::find($item->inventory_item_id);
                        if ($invItem) {
                            $inventoryItems->push($invItem);
                        }
                    }

                    if ($inventoryItems->isEmpty() && $item->product) {
                        $product = $item->product;
                        if ($product->has_variant && $item->variant_group_option_id) {
                            $invItem = $product->inventoryItems()
                                ->whereHas('variantGroupOptions', function ($q) use ($item) {
                                    $q->where('variant_group_options.id', $item->variant_group_option_id);
                                })
                                ->whereHas('balances', function ($q) use ($outlet) {
                                    $q->where('outlet_id', $outlet->id);
                                })->first();

                            if ($invItem) {
                                $inventoryItems->push($invItem);
                            }
                        } else {
                            $invItem = $product->inventoryItems()->first();
                            if ($invItem) {
                                $inventoryItems->push($invItem);
                            }
                        }
                    }

                    foreach ($inventoryItems as $inventoryItem) {
                        if (! $inventoryItem->track_inventory) {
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
                                description: 'Penjualan: '.$item->product_name.' ('.($transaction->receipt_number ?? $transaction->transaction_number ?? $transaction->id).')',
                                user: $actor
                            );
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

    public function restoreFromTransaction(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $this->loadTransactionInventoryContext($transaction);

            $outlet = $transaction->outlet;
            $business = $outlet?->business ?? Business::find($transaction->business_id ?? auth()->user()?->business_id);
            $actor = auth()->user() ?? $transaction->createdBy;

            if (! $outlet || ! $business) {
                return;
            }

            foreach ($transaction->items as $item) {
                // Pengabaian Cerdas
                $metadata = is_array($item->metadata) ? $item->metadata : (json_decode((string) $item->metadata, true) ?? []);
                if (isset($metadata['track_inventory']) && ! $metadata['track_inventory']) {
                    continue;
                }

                if ($item->product && ! $item->product->track_inventory && ! $item->product->has_recipe) {
                    continue;
                }

                if ($item->product && method_exists($item->product, 'isService') && $item->product->isService()) {
                    continue;
                }

                $itemQty = (float) $item->qty;

                // Skenario Resep F&B
                $activeRecipe = $item->product?->activeRecipeVersion ?? $item->product?->activeRecipe;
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
                                $unitCost = (float) ($rawItem->balances()->where('outlet_id', $outlet->id)->value('average_cost') ?? 0);
                                $this->costingService->recordIncomingStock(
                                    business: $business,
                                    outlet: $outlet,
                                    item: $rawItem,
                                    qty: $rawQty,
                                    unitCost: $unitCost,
                                    movementType: InventoryMovementType::RecipeReturn,
                                    reference: $transaction,
                                    description: 'Pembatalan Resep: '.$item->product_name.' ('.($transaction->receipt_number ?? $transaction->transaction_number ?? $transaction->id).')',
                                    user: $actor
                                );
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
                                            $unitCost = (float) ($rawModItem->balances()->where('outlet_id', $outlet->id)->value('average_cost') ?? 0);
                                            $this->costingService->recordIncomingStock(
                                                business: $business,
                                                outlet: $outlet,
                                                item: $rawModItem,
                                                qty: $modQty,
                                                unitCost: $unitCost,
                                                movementType: InventoryMovementType::RecipeReturn,
                                                reference: $transaction,
                                                description: 'Pembatalan Topping Resep: '.$itemModifier->modifierOption->name.' ('.($transaction->receipt_number ?? $transaction->id).')',
                                                user: $actor
                                            );
                                        }
                                    }
                                }
                            }
                        }
                    }
                } else {
                    // Skenario Retail
                    $inventoryItems = collect();

                    if ($item->inventory_item_id) {
                        $invItem = $item->inventoryItem ?? InventoryItem::find($item->inventory_item_id);
                        if ($invItem) {
                            $inventoryItems->push($invItem);
                        }
                    }

                    if ($inventoryItems->isEmpty() && $item->product) {
                        $product = $item->product;
                        if ($product->has_variant && $item->variant_group_option_id) {
                            $invItem = $product->inventoryItems()
                                ->whereHas('variantGroupOptions', function ($q) use ($item) {
                                    $q->where('variant_group_options.id', $item->variant_group_option_id);
                                })
                                ->whereHas('balances', function ($q) use ($outlet) {
                                    $q->where('outlet_id', $outlet->id);
                                })->first();

                            if ($invItem) {
                                $inventoryItems->push($invItem);
                            }
                        } else {
                            $invItem = $product->inventoryItems()->first();
                            if ($invItem) {
                                $inventoryItems->push($invItem);
                            }
                        }
                    }

                    foreach ($inventoryItems as $inventoryItem) {
                        if (! $inventoryItem->track_inventory) {
                            continue;
                        }

                        $unitCost = (float) $item->unit_cogs > 0
                            ? (float) $item->unit_cogs
                            : (float) ($inventoryItem->balances()->where('outlet_id', $outlet->id)->value('average_cost') ?? 0);

                        $this->costingService->recordIncomingStock(
                            business: $business,
                            outlet: $outlet,
                            item: $inventoryItem,
                            qty: $itemQty,
                            unitCost: $unitCost,
                            movementType: InventoryMovementType::SaleReturn,
                            reference: $transaction,
                            description: 'Retur/Pembatalan Penjualan: '.$item->product_name.' ('.($transaction->receipt_number ?? $transaction->id).')',
                            user: $actor
                        );
                    }
                }
            }
        });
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

        $productsWithRecipe = $transaction->items
            ->pluck('product')
            ->filter(fn ($product) => $product && $product->has_recipe)
            ->unique('id')
            ->values();

        if ($productsWithRecipe->isNotEmpty()) {
            $productsWithRecipe->loadMissing('activeRecipe.items.productItem.inventoryItem');
        }

        $productsNeedingFallback = $transaction->items
            ->filter(fn ($item) => empty($item->inventory_item_id) && $item->product && $item->product->track_inventory && ! $item->product->has_recipe)
            ->pluck('product')
            ->unique('id')
            ->values();

        if ($productsNeedingFallback->isNotEmpty()) {
            $productsNeedingFallback->loadMissing('inventoryItems');
        }
    }
}
