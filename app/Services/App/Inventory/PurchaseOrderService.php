<?php

namespace App\Services\App\Inventory;

use App\DTOs\Inventory\StockDemandItem;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InventoryMovementType;
use App\Enums\PermissionEnum;
use App\Enums\PurchaseOrderStatus;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PurchaseOrder;
use App\Models\User;
use App\Services\App\Master\ActivityLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    protected InventorySodService $sodService;

    public function __construct(
        protected ActivityLogService $activityLogService,
        protected InventoryCostingService $costingService,
        ?InventorySodService $sodService = null,
        protected StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {
        $this->sodService = $sodService ?? app(InventorySodService::class);
    }

    /**
     * Buat Purchase Order baru (Draf, Menunggu Persetujuan, atau Dipesan).
     */
    public function createPO(array $data, User $creator, string $submitAction = 'draft'): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $creator, $submitAction) {
            $data['business_id'] = $creator->business_id;
            $data['created_by'] = $creator->id;

            $count = PurchaseOrder::query()
                ->where('business_id', $creator->business_id)
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count();

            $seq = $count + 1;
            do {
                $poNumber = 'PO-'.now()->format('Ym').'-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                $seq++;
            } while (PurchaseOrder::query()->where('business_id', $creator->business_id)->where('po_number', $poNumber)->exists());

            $data['po_number'] = $poNumber;

            $isSupervision = $this->sodService->isRuleEnabled($creator->business, 'purchase_order_approval');
            $action = $data['submit_action'] ?? $submitAction;
            unset($data['submit_action']);

            if (! isset($data['status'])) {
                if ($action === 'submit') {
                    if ($isSupervision) {
                        $data['status'] = PurchaseOrderStatus::PendingApproval;
                        $data['requires_approval'] = true;
                    } else {
                        $data['status'] = PurchaseOrderStatus::Ordered;
                        $data['requires_approval'] = false;
                        $data['approved_by'] = $creator->id;
                        $data['approved_at'] = now();
                    }
                } else {
                    $data['status'] = PurchaseOrderStatus::Draft;
                    $data['requires_approval'] = $isSupervision;
                }
            }

            $data['is_direct_purchase'] = (bool) ($data['is_direct_purchase'] ?? false);

            $totalAmount = 0;
            $items = $data['items'] ?? [];
            $this->assertTrackableItems($items, $creator->business_id);

            $po = PurchaseOrder::create($data);

            foreach ($items as $itemData) {
                $qty = (float) $itemData['qty_ordered'];
                $price = (float) $itemData['purchase_price'];
                $discount = (float) ($itemData['discount_amount'] ?? 0);
                $tax = (float) ($itemData['tax_amount'] ?? 0);
                $subtotal = max(0, ($qty * $price) - $discount + $tax);
                $totalAmount += $subtotal;

                $po->items()->create([
                    'inventory_item_id' => $itemData['inventory_item_id'],
                    'uom_id' => $itemData['uom_id'] ?? null,
                    'qty_ordered' => $qty,
                    'qty_received' => 0,
                    'purchase_price' => $price,
                    'discount_amount' => $discount,
                    'tax_amount' => $tax,
                    'subtotal' => $subtotal,
                    'conversion_factor' => max(0.0001, (float) ($itemData['conversion_factor'] ?? 1)),
                ]);
            }

            $po->update(['total_amount' => $totalAmount]);

            $this->activityLogService->log($po, 'created', $creator);

            return $po;
        });
    }

    /**
     * Update Purchase Order (hanya jika berstatus Draft atau Rejected untuk revisi).
     */
    public function updatePO(PurchaseOrder $po, array $data, User $updater, ?string $submitAction = null): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $data, $updater, $submitAction) {
            $isRejected = $po->status === PurchaseOrderStatus::Rejected;
            if (! in_array($po->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Rejected], true)) {
                abort(403, 'Hanya PO berstatus Draf atau Ditolak yang dapat diubah.');
            }

            $business = $po->business ?? $po->outlet?->business ?? $updater->business;
            if ($isRejected) {
                $this->sodService->assertCanEditRejectedDocument(
                    $updater,
                    $po->created_by,
                    PermissionEnum::PURCHASE_CREATE,
                    PermissionEnum::PURCHASE_UPDATE,
                    $business,
                );
            }

            $action = $isRejected ? 'submit' : ($data['submit_action'] ?? $submitAction);
            unset($data['submit_action']);

            $isSupervision = $this->sodService->isRuleEnabled($business, 'purchase_order_approval');

            if ($isRejected) {
                $data['rejected_by'] = null;
                $data['rejected_at'] = null;
                $data['rejection_reason'] = null;
                $data['status'] = PurchaseOrderStatus::Draft;
            }

            if ($action === 'submit') {
                if ($isSupervision) {
                    $data['status'] = PurchaseOrderStatus::PendingApproval;
                    $data['requires_approval'] = true;
                } else {
                    $data['status'] = PurchaseOrderStatus::Ordered;
                    $data['requires_approval'] = false;
                    $data['approved_by'] = $updater->id;
                    $data['approved_at'] = now();
                }
            } elseif ($action === 'draft') {
                $data['status'] = PurchaseOrderStatus::Draft;
                $data['requires_approval'] = $isSupervision;
            }

            $po->update($data);

            if (isset($data['items'])) {
                $this->assertTrackableItems($data['items'], $po->business_id ?? $updater->business_id);
                $po->items()->delete();
                $totalAmount = 0;

                foreach ($data['items'] as $itemData) {
                    $qty = (float) $itemData['qty_ordered'];
                    $price = (float) $itemData['purchase_price'];
                    $discount = (float) ($itemData['discount_amount'] ?? 0);
                    $tax = (float) ($itemData['tax_amount'] ?? 0);
                    $subtotal = max(0, ($qty * $price) - $discount + $tax);
                    $totalAmount += $subtotal;

                    $po->items()->create([
                        'inventory_item_id' => $itemData['inventory_item_id'],
                        'uom_id' => $itemData['uom_id'] ?? null,
                        'qty_ordered' => $qty,
                        'qty_received' => 0,
                        'purchase_price' => $price,
                        'discount_amount' => $discount,
                        'tax_amount' => $tax,
                        'subtotal' => $subtotal,
                        'conversion_factor' => max(0.0001, (float) ($itemData['conversion_factor'] ?? 1)),
                    ]);
                }

                $po->update(['total_amount' => $totalAmount]);
            }

            $this->activityLogService->log($po, 'updated', $updater);

            return $po;
        });
    }

    /**
     * Ajukan draf atau revisi PO untuk persetujuan supervisor (atau langsung Dipesan pada mode fleksibel).
     */
    public function submitForApproval(PurchaseOrder $po, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $user) {
            if (! in_array($po->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Rejected], true)) {
                abort(403, 'Hanya PO berstatus Draf atau Ditolak yang dapat diajukan.');
            }

            $business = $po->business ?? $po->outlet?->business ?? $user->business;
            if ($po->status === PurchaseOrderStatus::Rejected) {
                $this->sodService->assertCanEditRejectedDocument(
                    $user,
                    $po->created_by,
                    PermissionEnum::PURCHASE_CREATE,
                    PermissionEnum::PURCHASE_UPDATE,
                    $business,
                );
            }

            $isSupervision = $this->sodService->isRuleEnabled($business, 'purchase_order_approval');

            $po->rejected_by = null;
            $po->rejected_at = null;
            $po->rejection_reason = null;

            if ($isSupervision) {
                $po->status = PurchaseOrderStatus::PendingApproval;
                $po->requires_approval = true;
                $po->save();

                $this->activityLogService->log($po, 'submitted', $user);
            } else {
                $po->status = PurchaseOrderStatus::Ordered;
                $po->requires_approval = false;
                $po->approved_by = $user->id;
                $po->approved_at = now();
                $po->save();

                $this->activityLogService->log($po, 'ordered', $user);
            }

            return $po;
        });
    }

    /**
     * Setujui pengajuan PO (Verifikasi 2 Langkah & SoD) menjadi Dipesan (Ordered).
     */
    public function approve(PurchaseOrder $po, User $approver): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $approver) {
            if ($po->status !== PurchaseOrderStatus::PendingApproval) {
                abort(403, 'Hanya PO berstatus Menunggu Persetujuan yang dapat disetujui.');
            }

            $this->sodService->assertUserHasValidationPermission($approver, PermissionEnum::PURCHASE_VALIDATE);
            $this->sodService->assertCanApprovePurchaseOrder($po, $approver);

            $po->status = PurchaseOrderStatus::Ordered;
            $po->approved_by = $approver->id;
            $po->approved_at = now();
            $po->rejected_by = null;
            $po->rejected_at = null;
            $po->rejection_reason = null;
            $po->save();

            $this->activityLogService->log($po, 'approved', $approver);

            return $po;
        });
    }

    /**
     * Tolak pengajuan PO disertai alasan penolakan (dapat direvisi kembali oleh pembuat).
     */
    public function reject(PurchaseOrder $po, User $rejector, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $rejector, $reason) {
            if ($po->status !== PurchaseOrderStatus::PendingApproval) {
                abort(403, 'Hanya PO berstatus Menunggu Persetujuan yang dapat ditolak.');
            }

            $this->sodService->assertUserHasValidationPermission($rejector, PermissionEnum::PURCHASE_VALIDATE);
            $this->sodService->assertCanApprovePurchaseOrder($po, $rejector);

            $po->status = PurchaseOrderStatus::Rejected;
            $po->rejected_by = $rejector->id;
            $po->rejected_at = now();
            $po->rejection_reason = $reason;
            $po->save();

            $this->activityLogService->log($po, 'rejected', $rejector);

            return $po;
        });
    }

    /**
     * Kunci draf PO menjadi pesanan resmi (Ordered).
     */
    public function markAsOrdered(PurchaseOrder $po, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $user) {
            if ($po->status === PurchaseOrderStatus::PendingApproval) {
                return $this->approve($po, $user);
            }

            if ($po->status !== PurchaseOrderStatus::Draft) {
                abort(403, 'Hanya PO berstatus Draf yang dapat diproses menjadi Dipesan.');
            }

            $this->sodService->assertCanApprovePurchaseOrder($po, $user);

            $po->status = PurchaseOrderStatus::Ordered;
            $po->approved_by = $user->id;
            $po->approved_at = now();
            $po->save();

            $this->activityLogService->log($po, 'ordered', $user);

            return $po;
        });
    }

    /**
     * Batalkan pesanan PO yang belum diterima (Menunggu Persetujuan atau Dipesan).
     */
    public function cancel(PurchaseOrder $po, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $user) {
            if (! in_array($po->status, [PurchaseOrderStatus::PendingApproval, PurchaseOrderStatus::Ordered], true)) {
                abort(403, 'Hanya PO berstatus Menunggu Persetujuan atau Dipesan yang dapat dibatalkan.');
            }

            $po->status = PurchaseOrderStatus::Cancelled;
            $po->save();

            $this->activityLogService->log($po, 'cancelled', $user);

            return $po;
        });
    }

    /**
     * Alur Pembelian Langsung (Direct / Quick Purchase) satu langkah instan tanpa validasi.
     */
    public function directPurchase(array $data, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $user) {
            // 1. Buat PO dengan status Ordered (flag direct purchase)
            $data['status'] = PurchaseOrderStatus::Ordered;
            $data['is_direct_purchase'] = true;
            $data['requires_approval'] = false;
            $data['approved_by'] = $user->id;
            $data['approved_at'] = now();
            $po = $this->createPO($data, $user);

            // 2. Siapkan item untuk penerimaan fisik barang
            $receiptItems = [];
            foreach ($po->items as $index => $poItem) {
                $itemInput = $data['items'][$index] ?? [];
                $receiptItems[] = [
                    'id' => $poItem->id,
                    'purchase_order_item_id' => $poItem->id,
                    'qty_received' => $itemInput['qty_received'] ?? $poItem->qty_ordered,
                    'conversion_factor' => $itemInput['conversion_factor'] ?? 1.0,
                    'uom_id' => $itemInput['uom_id'] ?? $poItem->uom_id,
                ];
            }

            $receiptData = [
                'delivery_order_number' => $data['delivery_order_number'] ?? $data['reference_number'] ?? null,
                'received_at' => $data['received_at'] ?? now(),
                'notes' => $data['notes'] ?? 'Pembelian langsung (Direct Purchase)',
                'items' => $receiptItems,
            ];

            // 3. Eksekusi penerimaan barang dan pembentukan mutasi stok (bypass SoD untuk pembelian langsung)
            app(GoodsReceiptService::class)->createReceipt($po, $receiptData, $user, isDirectPurchase: true);

            return $po->fresh(['items', 'goodsReceipts']);
        });
    }

    /**
     * Proses penerimaan barang untuk PO (didelegasikan ke GoodsReceiptService).
     */
    public function receivePO(PurchaseOrder $po, array $receivedData, User $receiver): PurchaseOrder
    {
        app(GoodsReceiptService::class)->createReceipt($po, $receivedData, $receiver);

        return $po->fresh(['items', 'goodsReceipts']);
    }

    /**
     * Void seluruh penerimaan pada PO.
     */
    public function void(PurchaseOrder $po, User $voider, ?string $reason = null): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $voider, $reason) {
            if ($po->status !== PurchaseOrderStatus::Received && $po->status !== PurchaseOrderStatus::PartialReceived) {
                throw new \DomainException('Hanya PO berstatus Diterima yang dapat di-void.');
            }

            $receipts = $po->goodsReceipts()->where('status', GoodsReceiptStatus::Completed)->get();
            $goodsReceiptService = app(GoodsReceiptService::class);

            if ($receipts->isNotEmpty()) {
                foreach ($receipts as $receipt) {
                    $goodsReceiptService->voidReceipt($receipt, $voider, $reason);
                }
            } else {
                // Fallback untuk data PO historis
                $po->load(['outlet.business', 'items.inventoryItem.uom']);
                $outlet = $po->outlet;
                $business = $outlet?->business ?? $voider->business;

                $voidDemands = [];
                foreach ($po->items as $poItem) {
                    $qtyToReverse = (float) $poItem->converted_qty;
                    if ($qtyToReverse > 0 && $poItem->inventory_item_id) {
                        $voidDemands[] = new StockDemandItem(
                            inventoryItemId: (string) $poItem->inventory_item_id,
                            qty: $qtyToReverse,
                            name: (string) ($poItem->inventoryItem?->name ?? 'Barang'),
                            uomName: $poItem->inventoryItem?->uom?->name,
                            trackInventory: true,
                        );
                    }
                }

                $lockedBalances = $this->stockAvailabilityService->assertAvailable(
                    outlet: $outlet,
                    demands: $voidDemands,
                    lock: true,
                    respectNegativeSetting: true,
                    errorPrefix: 'Penerimaan PO tidak dapat dibatalkan karena stok fisik tidak mencukupi',
                );

                foreach ($po->items as $poItem) {
                    if ($poItem->converted_qty > 0) {
                        $this->costingService->recordOutgoingStock(
                            business: $business,
                            outlet: $outlet,
                            item: $poItem->inventoryItem,
                            qty: (float) $poItem->converted_qty,
                            movementType: InventoryMovementType::PurchaseVoid,
                            reference: $po,
                            description: 'Void penerimaan barang dari PO: '.$po->po_number.($reason ? ' - Alasan: '.$reason : ''),
                            user: $voider,
                            preloadedBalance: $lockedBalances->get($poItem->inventory_item_id),
                        );
                    }
                }
            }

            $po->status = PurchaseOrderStatus::Cancelled;
            $po->voided_at = now();
            $po->voided_by = $voider->id;
            $po->void_reason = $reason;
            $po->save();

            $this->activityLogService->log($po, 'voided', $voider);

            return $po;
        });
    }

    /**
     * Validate that all purchase order items belong to the business and have active stock tracking.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function assertTrackableItems(array $items, string $businessId): void
    {
        $itemIds = collect($items)
            ->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($itemIds)) {
            return;
        }

        $inventoryItems = InventoryItem::query()
            ->where('business_id', $businessId)
            ->whereIn('id', $itemIds)
            ->with('productItem')
            ->get()
            ->keyBy('id');

        foreach ($itemIds as $itemId) {
            $item = $inventoryItems->get($itemId);
            if (! $item || ! $item->isTrackable()) {
                $itemName = $item?->name ?? 'Barang';
                throw ValidationException::withMessages([
                    'items' => "Barang \"{$itemName}\" tidak dapat dibeli karena pelacakan stoknya sedang tidak aktif.",
                ]);
            }
        }
    }
}
