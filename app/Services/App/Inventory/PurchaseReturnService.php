<?php

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseReturnStatus;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PurchaseReturn;
use App\Models\Outlet;
use App\Models\User;
use App\Services\App\Master\ActivityLogService;
use Illuminate\Support\Facades\DB;

class PurchaseReturnService
{
    public function __construct(
        protected ActivityLogService $activityLogService,
        protected InventoryCostingService $costingService,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {}

    /**
     * Buat dokumen retur pembelian ke pemasok dan kurangi persediaan fisik barang.
     */
    public function createReturn(array $data, User $creator): PurchaseReturn
    {
        return DB::transaction(function () use ($data, $creator) {
            $businessId = $creator->business_id;
            $outletId = $data['outlet_id'];
            $outlet = Outlet::query()->where('business_id', $businessId)->findOrFail($outletId);
            $business = $creator->business;

            // Generate nomor retur unik (PR-YYYYMM-XXX)
            $count = PurchaseReturn::query()
                ->where('business_id', $businessId)
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count();

            $seq = $count + 1;
            do {
                $returnNumber = 'PR-'.now()->format('Ym').'-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                $seq++;
            } while (PurchaseReturn::query()->where('business_id', $businessId)->where('return_number', $returnNumber)->exists());

            $return = PurchaseReturn::create([
                'business_id' => $businessId,
                'outlet_id' => $outletId,
                'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'return_number' => $returnNumber,
                'return_date' => $data['return_date'] ?? now()->format('Y-m-d'),
                'reason' => $data['reason'] ?? null,
                'total_return_amount' => 0,
                'status' => PurchaseReturnStatus::Completed,
                'created_by' => $creator->id,
            ]);

            $totalReturnAmount = 0;
            $items = $data['items'] ?? [];
            $preparedLines = [];
            $stockDemands = [];

            foreach ($items as $itemData) {
                $goodsReceiptItemId = $itemData['goods_receipt_item_id'] ?? null;
                $grItem = null;

                if ($goodsReceiptItemId) {
                    $grItem = GoodsReceiptItem::query()->find($goodsReceiptItemId);
                }

                $inventoryItemId = $grItem?->inventory_item_id ?? $itemData['inventory_item_id'];
                $inventoryItem = InventoryItem::query()
                    ->with('uom')
                    ->where('business_id', $businessId)
                    ->findOrFail($inventoryItemId);

                $returnPurchaseQty = (float) $itemData['return_purchase_qty'];
                if ($returnPurchaseQty <= 0) {
                    continue;
                }

                if ($grItem) {
                    $receipt = $grItem->goodsReceipt ?? GoodsReceipt::with(['purchaseOrder.supplier'])->find($grItem->goods_receipt_id);
                    $receiptStatus = $receipt?->status;

                    if ($receiptStatus === GoodsReceiptStatus::Voided || $receiptStatus === 'voided') {
                        abort(422, 'Penerimaan barang untuk surat jalan ini sudah dibatalkan sehingga tidak dapat diretur.');
                    }

                    // Validasi masa retur (Return Period Window)
                    if ($receipt && ! $receipt->is_returnable) {
                        $allowedDays = $receipt->purchaseOrder?->supplier?->getEffectiveReturnPeriodDays() ?? 7;
                        abort(422, 'Batas waktu retur untuk surat jalan '.$receipt->receipt_number.' telah berakhir (maksimal '.$allowedDays.' hari sejak penerimaan fisik).');
                    }

                    $conversionFactor = (float) $grItem->conversion_factor;
                    $maxReturnable = (float) $grItem->remaining_returnable_qty;

                    if ($returnPurchaseQty > $maxReturnable + 0.0001) {
                        abort(422, 'Kuantitas retur untuk '.$inventoryItem->name.' melebihi sisa penerimaan fisik surat jalan terkait.');
                    }

                    $unitCost = (float) ($itemData['unit_cost'] ?? $grItem->purchase_unit_cost ?? $grItem->unit_cost);
                } else {
                    $conversionFactor = (float) ($itemData['conversion_factor'] ?? 1.0);
                    if ($conversionFactor <= 0) {
                        $conversionFactor = 1.0;
                    }
                    $unitCost = (float) ($itemData['unit_cost'] ?? 0);
                }

                $returnInventoryQty = $returnPurchaseQty * $conversionFactor;
                $subtotal = $returnPurchaseQty * $unitCost;
                $totalReturnAmount += $subtotal;

                $stockDemands[] = new StockDemandItem(
                    inventoryItemId: (string) $inventoryItemId,
                    qty: $returnInventoryQty,
                    name: (string) $inventoryItem->name,
                    uomName: $inventoryItem->uom?->name,
                    trackInventory: true,
                );

                $preparedLines[] = [
                    'inventory_item' => $inventoryItem,
                    'inventory_item_id' => $inventoryItemId,
                    'goods_receipt_item_id' => $goodsReceiptItemId,
                    'uom_id' => $itemData['uom_id'] ?? $grItem?->uom_id ?? null,
                    'return_purchase_qty' => $returnPurchaseQty,
                    'conversion_factor' => $conversionFactor,
                    'return_inventory_qty' => $returnInventoryQty,
                    'unit_cost' => $unitCost,
                    'subtotal' => $subtotal,
                ];
            }

            $lockedBalances = $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $stockDemands,
                lock: true,
                respectNegativeSetting: true,
                errorPrefix: 'Stok di outlet saat ini tidak mencukupi untuk diretur',
            );

            foreach ($preparedLines as $line) {
                $inventoryItem = $line['inventory_item'];
                $inventoryItemId = $line['inventory_item_id'];

                // 1. Catat baris retur
                $return->items()->create([
                    'inventory_item_id' => $inventoryItemId,
                    'goods_receipt_item_id' => $line['goods_receipt_item_id'],
                    'uom_id' => $line['uom_id'],
                    'return_purchase_qty' => $line['return_purchase_qty'],
                    'conversion_factor' => $line['conversion_factor'],
                    'return_inventory_qty' => $line['return_inventory_qty'],
                    'unit_cost' => $line['unit_cost'],
                    'subtotal' => $line['subtotal'],
                ]);

                // 2. Potong stok keluar persediaan dengan exact Moving Average unwind terhadap harga perolehan asal
                $inventoryUnitCost = $line['return_inventory_qty'] > 0
                    ? ((float) $line['subtotal'] / (float) $line['return_inventory_qty'])
                    : (float) $line['unit_cost'];

                $this->costingService->reverseIncomingAtOriginalCost(
                    business: $business,
                    outlet: $outlet,
                    item: $inventoryItem,
                    qty: $line['return_inventory_qty'],
                    originalUnitCost: $inventoryUnitCost,
                    movementType: InventoryMovementType::PurchaseReturn,
                    reference: $return,
                    description: 'Retur pembelian ke supplier ('.$return->return_number.')',
                    user: $creator,
                    preloadedBalance: $lockedBalances->get($inventoryItemId),
                );
            }

            $return->total_return_amount = $totalReturnAmount;
            $return->save();

            $this->activityLogService->log($return, 'created', $creator);

            return $return;
        });
    }

    /**
     * Batalkan (void) retur pembelian dan kembalikan stok fisik barang.
     */
    public function voidReturn(PurchaseReturn $return, User $voider, ?string $reason = null): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $voider, $reason) {
            if ($return->status === PurchaseReturnStatus::Voided) {
                throw new \DomainException('Retur pembelian ini sudah dibatalkan sebelumnya.');
            }

            $return->load(['items.inventoryItem', 'outlet.business']);
            $outlet = $return->outlet;
            $business = $outlet?->business ?? $voider->business;

            foreach ($return->items as $item) {
                $qtyToRestore = (float) $item->return_inventory_qty;

                if ($qtyToRestore > 0) {
                    $inventoryUnitCost = ((float) $item->return_inventory_qty > 0)
                        ? ((float) $item->subtotal / (float) $item->return_inventory_qty)
                        : (float) $item->unit_cost;

                    $this->costingService->recordIncomingStock(
                        business: $business,
                        outlet: $outlet,
                        item: $item->inventoryItem,
                        qty: $qtyToRestore,
                        unitCost: $inventoryUnitCost,
                        movementType: InventoryMovementType::PurchaseReturnVoid,
                        reference: $return,
                        description: 'Void retur pembelian '.$return->return_number.($reason ? ' - Alasan: '.$reason : ''),
                        user: $voider,
                        accountingImpact: InventoryAccountingImpact::Neutral,
                        pnlEffectAmount: 0.0,
                    );
                }
            }

            $return->status = PurchaseReturnStatus::Voided;
            $return->voided_at = now();
            $return->voided_by = $voider->id;
            $return->void_reason = $reason;
            $return->reason = trim(($return->reason ? $return->reason."\n" : '').'Dibatalkan oleh '.$voider->name.($reason ? ': '.$reason : ''));
            $return->save();

            $this->activityLogService->log($return, 'voided', $voider);

            return $return;
        });
    }
}
