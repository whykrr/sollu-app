<?php

declare(strict_types=1);

namespace App\Services\App\Transaction;

use App\DTOs\Inventory\StockDemandItem;
use App\DTOs\Transaction\CreateTransactionItemDTO;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Models\Inventory\InventoryItem;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Inventory\StockAvailabilityService;
use Illuminate\Validation\ValidationException;

class StockGuardService
{
    public function __construct(
        protected TransactionSodService $sodService,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {}

    /**
     * Cek apakah outlet mengizinkan penjualan stok negatif.
     */
    public function isNegativeStockAllowed(Outlet $outlet): bool
    {
        return $this->sodService->isNegativeStockAllowed($outlet);
    }

    /**
     * Validasi stok fisik sebelum checkout/transaksi dibuat.
     *
     * @param  array<int, mixed>  $items
     *
     * @throws InsufficientStockException
     * @throws ValidationException
     */
    public function validateStockAvailability(
        array $items,
        Outlet $outlet,
        User $actor,
        ?User $supervisor = null,
        ?string $supervisorPin = null
    ): void {
        // 1. Jika outlet mengizinkan stok negatif, izinkan langsung tanpa otorisasi tambahan
        if ($this->isNegativeStockAllowed($outlet)) {
            return;
        }

        // 2. Normalisasi item & batch-lookup inventory_item_id jika belum tersedia
        $normalizedItems = [];
        $productIdsToResolve = [];

        foreach ($items as $item) {
            $itemData = $item instanceof CreateTransactionItemDTO
                ? $item->toArray()
                : (is_array($item) ? $item : (array) $item);

            if (isset($itemData['track_inventory']) && ! $itemData['track_inventory']) {
                continue;
            }

            $normalizedItems[] = $itemData;

            if (empty($itemData['inventory_item_id']) && ! empty($itemData['product_id'])
                && ! array_key_exists('stock', $itemData) && ! array_key_exists('current_stock', $itemData)) {
                $productIdsToResolve[] = (string) $itemData['product_id'];
            }
        }

        $productToInvMap = empty($productIdsToResolve)
            ? collect()
            : InventoryItem::query()
                ->whereIn('product_id', array_values(array_unique($productIdsToResolve)))
                ->where('business_id', $outlet->business_id)
                ->pluck('id', 'product_id');

        // 3. Evaluasi in-memory item & kumpulkan DB demands dalam 1 batch
        $insufficientItem = null;
        $demands = [];

        foreach ($normalizedItems as $itemData) {
            $productName = (string) ($itemData['product_name'] ?? 'Item');
            $requestedQty = (float) ($itemData['qty'] ?? $itemData['qty_deducted'] ?? 1);

            // Dukungan pengecekan in-memory/test
            if (array_key_exists('stock', $itemData) || array_key_exists('current_stock', $itemData)) {
                $availableStock = (float) ($itemData['stock'] ?? $itemData['current_stock'] ?? 0);
                if ($availableStock < $requestedQty - 0.0001) {
                    $insufficientItem = [
                        'name' => $productName,
                        'current_stock' => $availableStock,
                        'requested_qty' => $requestedQty,
                    ];
                    break;
                }

                continue;
            }

            $invItemId = $itemData['inventory_item_id'] ?? ($itemData['product_id'] ? $productToInvMap->get((string) $itemData['product_id']) : null);
            if ($invItemId && ! empty($outlet->id)) {
                $demands[] = new StockDemandItem(
                    inventoryItemId: (string) $invItemId,
                    qty: $requestedQty,
                    name: $productName,
                    uomName: $itemData['uom_name'] ?? null,
                    trackInventory: true,
                );
            }
        }

        if ($insufficientItem === null && $demands !== [] && ! empty($outlet->id)) {
            $checkResult = $this->stockAvailabilityService->check(
                outlet: $outlet,
                demands: $demands,
                lock: true,
                respectNegativeSetting: false,
            );

            if ($checkResult->hasShortages()) {
                $firstShortage = $checkResult->shortages[0];
                $insufficientItem = [
                    'name' => $firstShortage->name,
                    'current_stock' => $firstShortage->available,
                    'requested_qty' => $firstShortage->requested,
                ];
            }
        }

        // 4. Jika ditemukan stok tidak mencukupi
        if ($insufficientItem !== null) {
            // Root user bypass mutlak
            if ($actor->is_root_user) {
                return;
            }

            // Jika otorisasi supervisor disertakan, validasi via TransactionSodService
            if ($supervisor !== null) {
                $this->sodService->assertCanAuthorize(
                    actor: $actor,
                    supervisor: $supervisor,
                    pin: $supervisorPin,
                    actionName: 'penjualan stok minus'
                );

                return;
            }

            // Lempar InsufficientStockException (ValidationException 422) jika tidak ada otorisasi
            throw InsufficientStockException::forItem(
                productName: $insufficientItem['name'],
                currentStock: $insufficientItem['current_stock'],
                requestedQty: $insufficientItem['requested_qty']
            );
        }
    }
}
