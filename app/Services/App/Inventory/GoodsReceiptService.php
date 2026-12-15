<?php

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryMovementType;
use App\Enums\LandedCostStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchaseReturnStatus;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\LandedCostReceipt;
use App\Models\Inventory\PurchaseOrder;
use App\Models\User;
use App\Services\App\Master\ActivityLogService;
use Illuminate\Support\Facades\DB;

class GoodsReceiptService
{
    public function __construct(
        protected ActivityLogService $activityLogService,
        protected InventoryCostingService $costingService,
        protected InventorySodService $inventorySodService,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {}

    /**
     * Catat penerimaan fisik barang untuk suatu Purchase Order (mendukung penerimaan sebagian / bertahap).
     */
    public function createReceipt(PurchaseOrder $po, array $data, User $receiver, bool $isDirectPurchase = false): GoodsReceipt
    {
        return DB::transaction(function () use ($po, $data, $receiver, $isDirectPurchase) {
            if (! in_array($po->status, [PurchaseOrderStatus::Ordered, PurchaseOrderStatus::PartialReceived], true)) {
                abort(403, 'Hanya pesanan berstatus Dipesan atau Diterima Sebagian yang dapat diproses penerimaannya.');
            }

            $this->inventorySodService->assertCanReceivePurchaseOrder($po, $receiver, $isDirectPurchase);

            $po->load(['outlet.business', 'items.inventoryItem', 'supplier']);
            $outlet = $po->outlet;
            $business = $outlet?->business ?? $receiver->business;

            // Generate nomor penerimaan unik (GR-YYYYMM-XXX)
            $count = GoodsReceipt::query()
                ->where('business_id', $business->id)
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count();

            $seq = $count + 1;
            do {
                $receiptNumber = 'GR-'.now()->format('Ym').'-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                $seq++;
            } while (GoodsReceipt::query()->where('business_id', $business->id)->where('receipt_number', $receiptNumber)->exists());

            $receipt = GoodsReceipt::create([
                'business_id' => $business->id,
                'outlet_id' => $outlet->id,
                'purchase_order_id' => $po->id,
                'receipt_number' => $receiptNumber,
                'delivery_order_number' => $data['delivery_order_number'] ?? null,
                'received_at' => $data['received_at'] ?? now(),
                'status' => GoodsReceiptStatus::Completed,
                'notes' => $data['notes'] ?? null,
                'received_by' => $receiver->id,
            ]);

            // Index input items berdasarkan id baris PO
            $inputs = collect($data['items'] ?? [])->keyBy(function ($item) {
                return $item['purchase_order_item_id'] ?? $item['id'] ?? null;
            });

            foreach ($po->items as $poItem) {
                if (! $inputs->has($poItem->id)) {
                    continue;
                }

                $input = $inputs->get($poItem->id);
                $receivedPurchaseQty = (float) ($input['qty_received'] ?? $input['received_purchase_qty'] ?? 0);

                if ($receivedPurchaseQty <= 0) {
                    continue;
                }

                $conversionFactor = (float) ($input['conversion_factor'] ?? $poItem->conversion_factor ?? 1.0);
                if ($conversionFactor <= 0) {
                    $conversionFactor = 1.0;
                }

                $receivedInventoryQty = $receivedPurchaseQty * $conversionFactor;

                // Kalkulasi total biaya dan HPP per unit stok persediaan (PRD Formula)
                $unitPurchasePrice = (float) $poItem->purchase_price;
                $qtyOrdered = (float) $poItem->qty_ordered;
                $discountAmount = (float) ($poItem->discount_amount ?? 0);
                $taxAmount = (float) ($poItem->tax_amount ?? 0);

                $proportionalDiscount = ($qtyOrdered > 0)
                    ? ($discountAmount / $qtyOrdered) * $receivedPurchaseQty
                    : 0;

                $proportionalTax = ($qtyOrdered > 0)
                    ? ($taxAmount / $qtyOrdered) * $receivedPurchaseQty
                    : 0;

                $totalCost = max(0, ($receivedPurchaseQty * $unitPurchasePrice) - $proportionalDiscount + $proportionalTax);
                $unitCost = ($receivedInventoryQty > 0) ? ($totalCost / $receivedInventoryQty) : 0;

                // 1. Catat Goods Receipt Item
                $receipt->items()->create([
                    'purchase_order_item_id' => $poItem->id,
                    'inventory_item_id' => $poItem->inventory_item_id,
                    'uom_id' => $input['uom_id'] ?? $poItem->uom_id,
                    'received_purchase_qty' => $receivedPurchaseQty,
                    'conversion_factor' => $conversionFactor,
                    'received_inventory_qty' => $receivedInventoryQty,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                ]);

                // 2. Akumulasi kuantitas diterima pada baris PO
                $poItem->qty_received = (float) $poItem->qty_received + $receivedPurchaseQty;
                $poItem->conversion_factor = $conversionFactor;
                $poItem->converted_qty = (float) $poItem->converted_qty + $receivedInventoryQty;
                $poItem->save();

                // 3. Masukkan stok dan perbarui nilai moving average
                $this->costingService->recordIncomingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $poItem->inventoryItem,
                    qty: $receivedInventoryQty,
                    unitCost: $unitCost,
                    movementType: InventoryMovementType::Purchase,
                    reference: $receipt,
                    description: 'Penerimaan PO '.$po->po_number.' (Surat Jalan: '.($receipt->delivery_order_number ?: '-').')',
                    user: $receiver
                );

                // 3b. Simpan harga beli terakhir murni pada saldo outlet (per satuan dasar)
                $receivedAt = $receipt->received_at ?? now();
                InventoryBalance::query()
                    ->where('business_id', $business->id)
                    ->where('outlet_id', $outlet->id)
                    ->where('inventory_item_id', $poItem->inventory_item_id)
                    ->update([
                        'last_purchase_cost' => $unitCost,
                        'last_purchased_at' => $receivedAt,
                    ]);

                // 4. Update riwayat harga beli terakhir pada supplier (lengkap dengan UOM & konversi)
                if ($po->supplier_id) {
                    $purchaseUomId = $input['uom_id'] ?? $poItem->uom_id ?? $poItem->inventoryItem?->uom_id;
                    $grossBasePrice = $conversionFactor > 0 ? ($unitPurchasePrice / $conversionFactor) : $unitPurchasePrice;

                    DB::table('supplier_inventory_items')->updateOrInsert(
                        [
                            'supplier_id' => $po->supplier_id,
                            'inventory_item_id' => $poItem->inventory_item_id,
                        ],
                        [
                            'last_purchase_price' => $unitPurchasePrice,
                            'last_purchase_uom_id' => $purchaseUomId,
                            'last_conversion_factor' => $conversionFactor,
                            'last_purchase_base_price' => $grossBasePrice,
                            'last_purchased_at' => $receivedAt,
                        ]
                    );
                }
            }

            // 5. Evaluasi dan perbarui status PO (Partial vs Received)
            $po->refresh();
            $allCompleted = $po->items->every(function ($item) {
                return (float) $item->qty_received >= (float) $item->qty_ordered;
            });

            $po->status = $allCompleted ? PurchaseOrderStatus::Received : PurchaseOrderStatus::PartialReceived;
            if (! $po->approved_by) {
                $po->approved_by = $receiver->id;
            }
            $po->save();

            // 6. Audit Logging
            $this->activityLogService->log($receipt, 'created', $receiver);
            $this->activityLogService->log($po, 'goods_received', $receiver);

            return $receipt;
        });
    }

    /**
     * Batalkan (void) dokumen penerimaan fisik barang dan lakukan pembalikan mutasi stok.
     */
    public function voidReceipt(GoodsReceipt $receipt, User $voider, ?string $reason = null): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $voider, $reason) {
            if ($receipt->status === GoodsReceiptStatus::Voided) {
                throw new \DomainException('Penerimaan barang ini sudah dibatalkan sebelumnya.');
            }

            $receipt->load(['purchaseOrder.items', 'items.inventoryItem', 'items.purchaseReturnItems.purchaseReturn', 'outlet.business']);
            $po = $receipt->purchaseOrder;
            $outlet = $receipt->outlet;
            $business = $outlet?->business ?? $voider->business;

            // 1. Validasi dependensi retur aktif
            foreach ($receipt->items as $receiptItem) {
                foreach ($receiptItem->purchaseReturnItems as $prItem) {
                    $pr = $prItem->purchaseReturn;
                    if ($pr && $pr->status !== PurchaseReturnStatus::Voided) {
                        throw new \DomainException("Penerimaan barang ini memiliki riwayat retur aktif ({$pr->return_number}). Silakan batalkan (void) retur terlebih dahulu sebelum membatalkan penerimaan.");
                    }
                }
            }

            // 1b. Validasi dependensi Landed Cost aktif (1 query index-backed)
            $activeLandedCostNumber = LandedCostReceipt::query()
                ->join('landed_costs', 'landed_cost_receipts.landed_cost_id', '=', 'landed_costs.id')
                ->where('landed_cost_receipts.goods_receipt_id', $receipt->id)
                ->whereIn('landed_costs.status', [LandedCostStatus::PendingApproval->value, LandedCostStatus::Approved->value])
                ->value('landed_costs.landed_cost_number');

            if ($activeLandedCostNumber) {
                throw new \DomainException("Penerimaan barang ini masih terikat dokumen Biaya Tambahan Pembelian aktif ({$activeLandedCostNumber}). Batalkan (Void) dokumen tersebut terlebih dahulu.");
            }

            // 2. Validasi ketersediaan stok fisik & row locking di outlet (Anti-Negative Stock Guard)
            $voidDemands = [];
            foreach ($receipt->items as $receiptItem) {
                $qtyToReverse = (float) $receiptItem->received_inventory_qty;
                if ($qtyToReverse > 0 && $receiptItem->inventory_item_id) {
                    $voidDemands[] = new StockDemandItem(
                        inventoryItemId: (string) $receiptItem->inventory_item_id,
                        qty: $qtyToReverse,
                        name: (string) ($receiptItem->inventoryItem?->name ?? 'Barang'),
                        uomName: $receiptItem->inventoryItem?->uom?->name,
                        trackInventory: true,
                    );
                }
            }

            $lockedBalances = $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $voidDemands,
                lock: true,
                respectNegativeSetting: true,
                errorPrefix: 'Penerimaan barang tidak dapat dibatalkan karena stok fisik tidak mencukupi',
            );

            foreach ($receipt->items as $receiptItem) {
                $qtyToReverse = (float) $receiptItem->received_inventory_qty;

                if ($qtyToReverse > 0) {
                    // 1. Catat mutasi stok keluar pembalik bertipe purchase_void dengan exact Moving Average unwind
                    $this->costingService->reverseIncomingAtOriginalCost(
                        business: $business,
                        outlet: $outlet,
                        item: $receiptItem->inventoryItem,
                        qty: $qtyToReverse,
                        originalUnitCost: (float) $receiptItem->unit_cost,
                        movementType: InventoryMovementType::PurchaseVoid,
                        reference: $receipt,
                        description: 'Void penerimaan barang '.$receipt->receipt_number.($reason ? ' - Alasan: '.$reason : ''),
                        user: $voider,
                        preloadedBalance: $lockedBalances->get($receiptItem->inventory_item_id),
                    );

                    // 2. Kurangi kembali akumulasi qty_received pada baris PO
                    if ($receiptItem->purchaseOrderItem) {
                        $poItem = $receiptItem->purchaseOrderItem;
                        $poItem->qty_received = max(0, (float) $poItem->qty_received - (float) $receiptItem->received_purchase_qty);
                        $poItem->converted_qty = max(0, (float) $poItem->converted_qty - (float) $receiptItem->received_inventory_qty);
                        $poItem->save();
                    }
                }
            }

            // 4. Ubah status receipt menjadi voided
            $receipt->status = GoodsReceiptStatus::Voided;
            $receipt->voided_at = now();
            $receipt->voided_by = $voider->id;
            $receipt->void_reason = $reason;
            $receipt->notes = trim(($receipt->notes ? $receipt->notes."\n" : '').'Dibatalkan oleh '.$voider->name.($reason ? ': '.$reason : ''));
            $receipt->save();

            // 4b. Rekonsiliasi harga beli terakhir ke penerimaan completed sebelumnya (atau null)
            $affectedItemIds = $receipt->items->pluck('inventory_item_id')->unique()->values()->all();
            $this->reconcileLastPurchaseAfterVoid($business->id, $outlet->id, $po?->supplier_id, $affectedItemIds);

            // 5. Evaluasi ulang status PO
            if ($po) {
                $po->refresh();
                $totalReceived = $po->items->sum('qty_received');

                if ($totalReceived <= 0) {
                    $po->status = PurchaseOrderStatus::Ordered;
                } else {
                    $allCompleted = $po->items->every(function ($item) {
                        return (float) $item->qty_received >= (float) $item->qty_ordered;
                    });
                    $po->status = $allCompleted ? PurchaseOrderStatus::Received : PurchaseOrderStatus::PartialReceived;
                }
                $po->save();
            }

            // 6. Audit Logging
            $this->activityLogService->log($receipt, 'voided', $voider);
            if ($po) {
                $this->activityLogService->log($po, 'receipt_voided', $voider);
            }

            return $receipt;
        });
    }

    /**
     * Rekonsiliasi kolom harga beli terakhir pada saldo outlet dan supplier setelah penerimaan di-void.
     *
     * @param  array<int, string>  $itemIds
     */
    protected function reconcileLastPurchaseAfterVoid(
        string $businessId,
        string $outletId,
        ?string $supplierId,
        array $itemIds
    ): void {
        if (empty($itemIds)) {
            return;
        }

        // 1. Rekonsiliasi per outlet (inventory_balances)
        $latestOutletRows = DB::table('goods_receipt_items as gri')
            ->join('goods_receipts as gr', 'gri.goods_receipt_id', '=', 'gr.id')
            ->where('gr.business_id', $businessId)
            ->where('gr.outlet_id', $outletId)
            ->where('gr.status', GoodsReceiptStatus::Completed->value)
            ->whereIn('gri.inventory_item_id', $itemIds)
            ->orderByDesc('gr.received_at')
            ->orderByDesc('gr.created_at')
            ->get([
                'gri.inventory_item_id',
                'gri.unit_cost',
                'gr.received_at',
            ])
            ->unique('inventory_item_id')
            ->keyBy('inventory_item_id');

        foreach ($itemIds as $itemId) {
            $latest = $latestOutletRows->get($itemId);
            InventoryBalance::query()
                ->where('business_id', $businessId)
                ->where('outlet_id', $outletId)
                ->where('inventory_item_id', $itemId)
                ->update([
                    'last_purchase_cost' => $latest ? (float) $latest->unit_cost : null,
                    'last_purchased_at' => $latest?->received_at,
                ]);
        }

        // 2. Rekonsiliasi per supplier (supplier_inventory_items)
        if ($supplierId) {
            $latestSupplierRows = DB::table('goods_receipt_items as gri')
                ->join('goods_receipts as gr', 'gri.goods_receipt_id', '=', 'gr.id')
                ->join('purchase_orders as po', 'gr.purchase_order_id', '=', 'po.id')
                ->leftJoin('purchase_order_items as poi', 'gri.purchase_order_item_id', '=', 'poi.id')
                ->where('gr.business_id', $businessId)
                ->where('po.supplier_id', $supplierId)
                ->where('gr.status', GoodsReceiptStatus::Completed->value)
                ->whereIn('gri.inventory_item_id', $itemIds)
                ->orderByDesc('gr.received_at')
                ->orderByDesc('gr.created_at')
                ->get([
                    'gri.inventory_item_id',
                    'gri.uom_id',
                    'gri.conversion_factor',
                    'gri.unit_cost',
                    'gr.received_at',
                    'poi.purchase_price as po_purchase_price',
                ])
                ->unique('inventory_item_id')
                ->keyBy('inventory_item_id');

            foreach ($itemIds as $itemId) {
                $latest = $latestSupplierRows->get($itemId);
                if ($latest) {
                    $factor = (float) ($latest->conversion_factor ?: 1);
                    $grossPrice = $latest->po_purchase_price !== null
                        ? (float) $latest->po_purchase_price
                        : ((float) $latest->unit_cost * $factor);
                    $basePrice = $factor > 0 ? ($grossPrice / $factor) : $grossPrice;

                    DB::table('supplier_inventory_items')
                        ->where('supplier_id', $supplierId)
                        ->where('inventory_item_id', $itemId)
                        ->update([
                            'last_purchase_price' => $grossPrice,
                            'last_purchase_uom_id' => $latest->uom_id,
                            'last_conversion_factor' => $factor,
                            'last_purchase_base_price' => $basePrice,
                            'last_purchased_at' => $latest->received_at,
                        ]);
                } else {
                    DB::table('supplier_inventory_items')
                        ->where('supplier_id', $supplierId)
                        ->where('inventory_item_id', $itemId)
                        ->update([
                            'last_purchase_price' => null,
                            'last_purchase_uom_id' => null,
                            'last_conversion_factor' => null,
                            'last_purchase_base_price' => null,
                            'last_purchased_at' => null,
                        ]);
                }
            }
        }
    }
}
