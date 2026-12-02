<?php

declare(strict_types=1);

namespace App\Services\App\Transaction;

use App\DTOs\Transaction\CreateTransactionItemDTO;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\InventoryItem;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class StockGuardService
{
    public function __construct(
        protected TransactionSodService $sodService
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

        // 2. Evaluasi ketersediaan saldo fisik
        $insufficientItem = null;

        foreach ($items as $item) {
            $itemData = $item instanceof CreateTransactionItemDTO
                ? $item->toArray()
                : (is_array($item) ? $item : (array) $item);

            // Item non-inventory / jasa lewati
            if (isset($itemData['track_inventory']) && ! $itemData['track_inventory']) {
                continue;
            }

            $productName = $itemData['product_name'] ?? 'Item';
            $requestedQty = (float) ($itemData['qty'] ?? $itemData['qty_deducted'] ?? 1);

            // Dukungan pengecekan in-memory/test
            if (array_key_exists('stock', $itemData) || array_key_exists('current_stock', $itemData)) {
                $availableStock = (float) ($itemData['stock'] ?? $itemData['current_stock'] ?? 0);
                if ($availableStock < $requestedQty) {
                    $insufficientItem = [
                        'name' => $productName,
                        'current_stock' => $availableStock,
                        'requested_qty' => $requestedQty,
                    ];
                    break;
                }

                continue;
            }

            // Lookup inventory_item_id
            $invItemId = $itemData['inventory_item_id'] ?? null;
            if (! $invItemId && ! empty($itemData['product_id'])) {
                $invItemId = InventoryItem::where('product_id', $itemData['product_id'])
                    ->where('business_id', $outlet->business_id)
                    ->value('id');
            }

            if ($invItemId && ! empty($outlet->id)) {
                $balanceStock = (float) (InventoryBalance::where('outlet_id', $outlet->id)
                    ->where('inventory_item_id', $invItemId)
                    ->value('current_stock') ?? 0.0);

                if ($balanceStock < $requestedQty) {
                    $insufficientItem = [
                        'name' => $productName,
                        'current_stock' => $balanceStock,
                        'requested_qty' => $requestedQty,
                    ];
                    break;
                }
            }
        }

        // 3. Jika ditemukan stok tidak mencukupi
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

            // Lempar InsufficientStockException jika tidak ada otorisasi
            throw InsufficientStockException::forItem(
                productName: $insufficientItem['name'],
                currentStock: $insufficientItem['current_stock'],
                requestedQty: $insufficientItem['requested_qty']
            );
        }
    }
}
