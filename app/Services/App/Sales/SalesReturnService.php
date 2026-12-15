<?php

declare(strict_types=1);

namespace App\Services\App\Sales;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\DTOs\Inventory\StockDemandItem;
use App\Enums\AuditModuleEnum;
use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\FeatureEnum;
use App\Enums\InventoryAccountingImpact;
use App\Enums\InventoryMovementType;
use App\Enums\SalesChannelEnum;
use App\Enums\SalesReturnDisposition;
use App\Enums\SalesReturnRefundMethod;
use App\Enums\SalesReturnStatus;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Helpers\SelectedOutlet;
use App\Models\Business;
use App\Models\Inventory\InventoryMovement;
use App\Models\Outlet;
use App\Models\Sales\SalesReturn;
use App\Models\Sales\Transaction;
use App\Models\Transactions\CashCategory;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use App\Services\App\CashFlow\CreateCashTransactionService;
use App\Services\App\CashFlow\VoidCashTransactionService;
use App\Services\App\Inventory\InventoryCostingService;
use App\Services\App\Inventory\InventoryDocumentNumberService;
use App\Services\App\Inventory\InventorySodService;
use App\Services\App\Inventory\StockAvailabilityService;
use App\Services\App\Inventory\StockFreezeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesReturnService
{
    public function __construct(
        protected InventoryCostingService $costingService,
        protected InventorySodService $sodService,
        protected StockAvailabilityService $stockAvailabilityService,
        protected InventoryDocumentNumberService $numberService,
        protected StockFreezeService $stockFreezeService,
        protected CreateCashTransactionService $createCashService,
        protected VoidCashTransactionService $voidCashService,
        protected ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * Ambil detail transaksi beserta kuantitas sisa yang masih dapat diretur per item (anti N+1).
     *
     * @return array<string, mixed>
     */
    public function getTransactionReturnPreview(Transaction $transaction, string $businessId, ?string $excludeReturnId = null): array
    {
        if ($transaction->business_id !== $businessId) {
            abort(403, 'Transaksi tidak termasuk dalam bisnis aktif.');
        }

        if ($transaction->status !== TransactionStatus::Completed) {
            throw ValidationException::withMessages([
                'transaction_id' => 'Hanya transaksi berstatus Selesai yang dapat diretur.',
            ]);
        }

        $transaction->load([
            'outlet:id,name,is_stock_frozen',
            'customer:id,name',
            'invoice:id,transaction_id,invoice_number',
            'items' => fn ($q) => $q->select([
                'id', 'transaction_id', 'product_id', 'product_item_id', 'inventory_item_id',
                'product_name', 'qty', 'price', 'discount_amount', 'subtotal', 'unit_cogs', 'cogs_amount',
            ]),
            'items.productItem:id,track_inventory',
            'items.productItem.inventoryItem:id,product_item_id',
            'items.inventoryItem:id,product_item_id',
        ]);

        $returnedByItem = $this->getAlreadyReturnedQtyByItem(
            businessId: $businessId,
            transactionId: $transaction->id,
            excludeReturnId: $excludeReturnId,
        );

        $recipeUsed = InventoryMovement::query()
            ->where('business_id', $businessId)
            ->where('reference_type', Transaction::class)
            ->where('reference_id', $transaction->id)
            ->where('movement_type', InventoryMovementType::RecipeDeduction->value)
            ->exists();

        $items = $transaction->items->map(function ($item) use ($returnedByItem, $recipeUsed): array {
            $sold = (float) $item->qty;
            $already = (float) ($returnedByItem[$item->id] ?? 0.0);
            $remaining = max(0.0, $sold - $already);

            $invItem = $item->inventoryItem ?? $item->productItem?->inventoryItem;
            $isTracked = $invItem !== null && (bool) $invItem->track_inventory;
            $isRecipe = $recipeUsed && ! $isTracked;

            $defaultDisposition = match (true) {
                $isTracked && ! $recipeUsed => SalesReturnDisposition::Restock->value,
                $isTracked || $isRecipe => SalesReturnDisposition::Scrap->value,
                default => SalesReturnDisposition::NoStock->value,
            };

            return [
                'transaction_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_item_id' => $item->product_item_id,
                'inventory_item_id' => $invItem?->id ?? $item->inventory_item_id,
                'product_name' => $item->product_name,
                'qty_sold' => $sold,
                'already_returned_qty' => $already,
                'remaining_returnable_qty' => $remaining,
                'unit_price' => (float) $item->price,
                'discount_amount' => (float) $item->discount_amount,
                'subtotal' => (float) $item->subtotal,
                'unit_cogs' => (float) $item->unit_cogs,
                'cogs_amount' => (float) $item->cogs_amount,
                'is_tracked' => $isTracked,
                'is_recipe_item' => $recipeUsed,
                'default_disposition' => $defaultDisposition,
            ];
        })->values()->all();

        $alreadyRefundedTotal = (float) SalesReturn::query()
            ->where('business_id', $businessId)
            ->where('transaction_id', $transaction->id)
            ->whereIn('status', [SalesReturnStatus::PendingApproval->value, SalesReturnStatus::Approved->value])
            ->when($excludeReturnId, fn ($q) => $q->where('id', '!=', $excludeReturnId))
            ->sum('total_refund_amount');

        return [
            'id' => $transaction->id,
            'transaction_number' => $transaction->transaction_number,
            'invoice_number' => $transaction->invoice?->invoice_number,
            'transaction_date' => $transaction->transaction_date?->toDateTimeString(),
            'channel' => $transaction->channel?->value ?? (string) $transaction->channel,
            'outlet_id' => $transaction->outlet_id,
            'outlet_name' => $transaction->outlet?->name,
            'customer_id' => $transaction->customer_id,
            'customer_name' => $transaction->customer?->name ?? 'Pelanggan Umum',
            'subtotal' => (float) $transaction->subtotal,
            'discount_amount' => (float) $transaction->discount_amount,
            'tax_amount' => (float) $transaction->tax_amount,
            'total' => (float) $transaction->total,
            'total_paid' => (float) $transaction->total_paid,
            'balance_due' => (float) $transaction->balance_due,
            'already_refunded_total' => $alreadyRefundedTotal,
            'payment_status' => $transaction->payment_status?->value ?? (string) $transaction->payment_status,
            'items' => $items,
        ];
    }

    /**
     * Buat dokumen retur penjualan (Draf, Pengajuan SoD, atau langsung Selesai).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): SalesReturn
    {
        return DB::transaction(function () use ($data, $actor): SalesReturn {
            $business = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $transaction = Transaction::query()
                ->with(['outlet.business', 'items.productItem.inventoryItem', 'items.inventoryItem'])
                ->where('business_id', $actor->business_id)
                ->lockForUpdate()
                ->findOrFail($data['transaction_id']);

            $this->assertOutletAccess($actor, (string) $transaction->outlet_id);

            if ($transaction->status !== TransactionStatus::Completed) {
                throw ValidationException::withMessages([
                    'transaction_id' => 'Hanya transaksi penjualan berstatus Selesai yang dapat diretur.',
                ]);
            }

            $outlet = $transaction->outlet;
            $saveAsDraft = filter_var($data['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->sodService->canBypass($business, $actor)
                && $this->sodService->isSupervisionEnabledFor($business, 'sales_return');

            $status = match (true) {
                $saveAsDraft => SalesReturnStatus::Draft,
                $requiresSupervision => SalesReturnStatus::PendingApproval,
                default => SalesReturnStatus::Approved,
            };

            $computed = $this->buildPreparedItems($transaction, $data['items'], (string) $actor->business_id);

            $returnDate = ! empty($data['return_date'])
                ? Carbon::parse((string) $data['return_date'])
                : now();

            $returnNumber = $this->numberService->generate(
                table: 'sales_returns',
                column: 'return_number',
                businessId: (string) $actor->business_id,
                prefix: 'SR',
                timestamp: $returnDate,
            );

            $salesReturn = SalesReturn::create([
                'business_id' => $actor->business_id,
                'outlet_id' => $outlet->id,
                'transaction_id' => $transaction->id,
                'transaction_date' => $transaction->transaction_date ?? $transaction->created_at ?? now(),
                'customer_id' => $transaction->customer_id,
                'return_number' => $returnNumber,
                'return_date' => $returnDate,
                'channel' => $transaction->channel ?? SalesChannelEnum::POS,
                'status' => $status,
                'requires_approval' => $requiresSupervision,
                'refund_method' => $data['refund_method'] ?? SalesReturnRefundMethod::CreditNote->value,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'post_to_cash_flow' => filter_var($data['post_to_cash_flow'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'subtotal_returned' => $computed['totals']['subtotal_returned'],
                'discount_returned' => $computed['totals']['discount_returned'],
                'tax_returned' => $computed['totals']['tax_returned'],
                'total_refund_amount' => $computed['totals']['total_refund_amount'],
                'ar_credit_applied' => 0,
                'cash_refund_amount' => 0,
                'total_cogs_reversed' => $computed['totals']['total_cogs_reversed'],
                'total_scrap_loss' => $computed['totals']['total_scrap_loss'],
                'reason' => trim((string) $data['reason']),
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'approved_by' => $status === SalesReturnStatus::Approved ? $actor->id : null,
                'approved_at' => $status === SalesReturnStatus::Approved ? now() : null,
            ]);

            $salesReturn->items()->createMany($computed['items']);

            if ($status === SalesReturnStatus::Approved) {
                $this->applyApprovedEffects($salesReturn, $transaction, $business, $outlet, $actor);
            }

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: $status === SalesReturnStatus::Approved ? 'sales_return.created_and_approved' : 'sales_return.created',
                description: "Retur penjualan {$salesReturn->return_number} atas transaksi {$transaction->transaction_number} (Rp ".number_format($salesReturn->total_refund_amount, 0, ',', '.').').',
                subject: $salesReturn,
                causer: $actor,
                businessId: (string) $actor->business_id,
                outletId: (string) $outlet->id,
                properties: [
                    'transaction_id' => $transaction->id,
                    'status' => $status->value,
                    'total_refund_amount' => $salesReturn->total_refund_amount,
                    'ar_credit_applied' => $salesReturn->ar_credit_applied,
                    'cash_refund_amount' => $salesReturn->cash_refund_amount,
                    'post_to_cash_flow' => $salesReturn->post_to_cash_flow,
                ],
            );

            return $salesReturn->fresh(['items', 'transaction', 'outlet', 'customer', 'cashTransaction']);
        });
    }

    /**
     * Perbarui draf retur penjualan.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(SalesReturn $salesReturn, array $data, User $actor): SalesReturn
    {
        $this->assertOutletAccess($actor, (string) $salesReturn->outlet_id);

        if ($salesReturn->status !== SalesReturnStatus::Draft) {
            throw new \DomainException('Hanya retur penjualan berstatus Draf yang dapat diubah.');
        }

        return DB::transaction(function () use ($salesReturn, $data, $actor): SalesReturn {
            $locked = SalesReturn::query()->where('id', $salesReturn->id)->lockForUpdate()->firstOrFail();
            $business = Business::findCached((string) $actor->business_id) ?? $actor->business;
            $transaction = Transaction::query()
                ->with(['outlet.business', 'items.productItem.inventoryItem', 'items.inventoryItem'])
                ->where('business_id', $actor->business_id)
                ->lockForUpdate()
                ->findOrFail($locked->transaction_id);

            $saveAsDraft = filter_var($data['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $requiresSupervision = ! $saveAsDraft
                && ! $this->sodService->canBypass($business, $actor)
                && $this->sodService->isSupervisionEnabledFor($business, 'sales_return');

            $status = match (true) {
                $saveAsDraft => SalesReturnStatus::Draft,
                $requiresSupervision => SalesReturnStatus::PendingApproval,
                default => SalesReturnStatus::Approved,
            };

            $computed = $this->buildPreparedItems($transaction, $data['items'], (string) $actor->business_id, $locked->id);

            $locked->update([
                'return_date' => ! empty($data['return_date']) ? Carbon::parse((string) $data['return_date']) : $locked->return_date,
                'status' => $status,
                'requires_approval' => $requiresSupervision,
                'refund_method' => $data['refund_method'] ?? $locked->refund_method?->value,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'post_to_cash_flow' => filter_var($data['post_to_cash_flow'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'subtotal_returned' => $computed['totals']['subtotal_returned'],
                'discount_returned' => $computed['totals']['discount_returned'],
                'tax_returned' => $computed['totals']['tax_returned'],
                'total_refund_amount' => $computed['totals']['total_refund_amount'],
                'total_cogs_reversed' => $computed['totals']['total_cogs_reversed'],
                'total_scrap_loss' => $computed['totals']['total_scrap_loss'],
                'reason' => trim((string) $data['reason']),
                'notes' => $data['notes'] ?? null,
                'approved_by' => $status === SalesReturnStatus::Approved ? $actor->id : null,
                'approved_at' => $status === SalesReturnStatus::Approved ? now() : null,
            ]);

            $locked->items()->delete();
            $locked->items()->createMany($computed['items']);

            if ($status === SalesReturnStatus::Approved) {
                $this->applyApprovedEffects($locked, $transaction, $business, $transaction->outlet, $actor);
            }

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: $status === SalesReturnStatus::Approved ? 'sales_return.updated_and_approved' : 'sales_return.updated',
                description: "Memperbarui retur penjualan {$locked->return_number}.",
                subject: $locked,
                causer: $actor,
                businessId: (string) $actor->business_id,
                outletId: (string) $locked->outlet_id,
            );

            return $locked->fresh(['items', 'transaction', 'outlet', 'customer', 'cashTransaction']);
        });
    }

    public function delete(SalesReturn $salesReturn, User $actor): void
    {
        $this->assertOutletAccess($actor, (string) $salesReturn->outlet_id);

        if (! in_array($salesReturn->status, [SalesReturnStatus::Draft, SalesReturnStatus::Rejected], true)) {
            throw new \DomainException('Hanya retur penjualan berstatus Draf atau Ditolak yang dapat dihapus.');
        }

        DB::transaction(function () use ($salesReturn, $actor): void {
            $number = $salesReturn->return_number;
            $outletId = $salesReturn->outlet_id;
            $businessId = $salesReturn->business_id;
            $salesReturn->delete();

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'sales_return.deleted',
                description: "Menghapus retur penjualan {$number}.",
                subject: null,
                causer: $actor,
                businessId: (string) $businessId,
                outletId: (string) $outletId,
                properties: ['return_number' => $number],
            );
        });
    }

    public function approve(SalesReturn $salesReturn, User $actor): SalesReturn
    {
        return DB::transaction(function () use ($salesReturn, $actor): SalesReturn {
            $locked = SalesReturn::query()->with(['items', 'outlet.business'])->where('id', $salesReturn->id)->lockForUpdate()->firstOrFail();
            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if (! in_array($locked->status, [SalesReturnStatus::Draft, SalesReturnStatus::PendingApproval], true)) {
                throw new \DomainException('Hanya retur penjualan berstatus Draf atau Pengajuan yang dapat disetujui.');
            }

            $this->sodService->assertCanApproveSalesReturn($locked, $actor);

            $transaction = Transaction::query()
                ->where('business_id', $locked->business_id)
                ->lockForUpdate()
                ->findOrFail($locked->transaction_id);

            if ($transaction->status !== TransactionStatus::Completed) {
                throw new \DomainException('Transaksi asal sudah tidak berstatus Selesai.');
            }

            $locked->update([
                'status' => SalesReturnStatus::Approved,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $this->applyApprovedEffects($locked, $transaction, $locked->outlet->business, $locked->outlet, $actor);

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'sales_return.approved',
                description: "Menyetujui retur penjualan {$locked->return_number} (Rp ".number_format($locked->total_refund_amount, 0, ',', '.').').',
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
                properties: [
                    'ar_credit_applied' => $locked->ar_credit_applied,
                    'cash_refund_amount' => $locked->cash_refund_amount,
                    'cash_transaction_id' => $locked->cash_transaction_id,
                ],
            );

            return $locked->fresh(['items', 'transaction', 'outlet', 'customer', 'cashTransaction']);
        });
    }

    public function reject(SalesReturn $salesReturn, User $actor, string $reason): SalesReturn
    {
        return DB::transaction(function () use ($salesReturn, $actor, $reason): SalesReturn {
            $locked = SalesReturn::query()->where('id', $salesReturn->id)->lockForUpdate()->firstOrFail();
            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if ($locked->status !== SalesReturnStatus::PendingApproval) {
                throw new \DomainException('Hanya retur penjualan berstatus Pengajuan yang dapat ditolak.');
            }

            $this->sodService->assertCanApproveSalesReturn($locked, $actor);

            $locked->update([
                'status' => SalesReturnStatus::Rejected,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => trim($reason),
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'sales_return.rejected',
                description: "Menolak retur penjualan {$locked->return_number}. Alasan: {$reason}",
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
                properties: ['reason' => $reason],
            );

            return $locked->fresh(['items', 'transaction', 'outlet', 'customer']);
        });
    }

    public function void(SalesReturn $salesReturn, User $actor, string $reason): SalesReturn
    {
        return DB::transaction(function () use ($salesReturn, $actor, $reason): SalesReturn {
            $locked = SalesReturn::query()
                ->with(['items.inventoryItem.uom', 'outlet.business'])
                ->where('id', $salesReturn->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertOutletAccess($actor, (string) $locked->outlet_id);

            if ($locked->status !== SalesReturnStatus::Approved) {
                throw new \DomainException('Hanya retur penjualan berstatus Selesai yang dapat dibatalkan (Void).');
            }

            $outlet = $locked->outlet;
            $business = $outlet->business;

            $touchesInventory = $locked->items->contains(
                fn ($item) => $item->disposition !== SalesReturnDisposition::NoStock && ! empty($item->inventory_item_id)
            );
            if ($touchesInventory) {
                $this->stockFreezeService->assertNotFrozen($outlet);
            }

            // 1. Validasi stok cukup untuk menarik kembali barang Restock
            $restockDemands = [];
            foreach ($locked->items as $item) {
                if ($item->disposition === SalesReturnDisposition::Restock && ! empty($item->inventory_item_id) && (float) $item->qty_returned > 0) {
                    $restockDemands[] = new StockDemandItem(
                        inventoryItemId: (string) $item->inventory_item_id,
                        qty: (float) $item->qty_returned,
                        name: (string) $item->product_name,
                        uomName: $item->inventoryItem?->uom?->name,
                        trackInventory: true,
                    );
                }
            }

            $lockedBalances = ! empty($restockDemands)
                ? $this->stockAvailabilityService->assertAvailable(
                    outlet: $outlet,
                    demands: $restockDemands,
                    lock: true,
                    respectNegativeSetting: true,
                    errorPrefix: 'Retur penjualan tidak dapat di-Void karena stok barang restock sudah terpakai',
                )
                : collect();

            // 2. Balikkan mutasi inventori secara simetris
            foreach ($locked->items as $item) {
                if (empty($item->inventory_item_id) || ! $item->inventoryItem) {
                    continue;
                }

                if ($item->disposition === SalesReturnDisposition::Restock && (float) $item->qty_returned > 0) {
                    $this->costingService->reverseIncomingAtOriginalCost(
                        business: $business,
                        outlet: $outlet,
                        item: $item->inventoryItem,
                        qty: (float) $item->qty_returned,
                        originalUnitCost: (float) $item->unit_cogs_snapshot,
                        movementType: InventoryMovementType::SalesReturnVoid,
                        reference: $locked,
                        description: "Void retur penjualan {$locked->return_number} (tarik kembali restock) - {$reason}",
                        user: $actor,
                        preloadedBalance: $lockedBalances->get($item->inventory_item_id),
                    );
                } elseif ($item->disposition === SalesReturnDisposition::Scrap && (float) $item->scrap_loss_amount > 0) {
                    $this->costingService->recordNonPhysicalPnlMovement(
                        business: $business,
                        outlet: $outlet,
                        item: $item->inventoryItem,
                        amount: (float) $item->scrap_loss_amount,
                        movementType: InventoryMovementType::SalesReturnScrap,
                        referenceQty: (float) $item->qty_returned,
                        unitCost: (float) $item->unit_cogs_snapshot,
                        reference: $locked,
                        description: "Void retur penjualan {$locked->return_number} (pembalikan beban scrap) - {$reason}",
                        user: $actor,
                        isReversal: true,
                    );
                }
            }

            // 3. Pulihkan piutang faktur (balance_due & payment_status)
            if ((float) $locked->ar_credit_applied > 0.0001) {
                $transaction = Transaction::query()
                    ->where('business_id', $locked->business_id)
                    ->lockForUpdate()
                    ->find($locked->transaction_id);

                if ($transaction) {
                    $newBalanceDue = min((float) $transaction->total, (float) $transaction->balance_due + (float) $locked->ar_credit_applied);
                    $transaction->balance_due = $newBalanceDue;
                    $transaction->payment_status = $this->resolvePaymentStatus(
                        total: (float) $transaction->total,
                        totalPaid: (float) $transaction->total_paid,
                        balanceDue: $newBalanceDue,
                    );
                    $transaction->save();
                }
            }

            // 4. Void CashTransaction otomatis jika sebelumnya tercatat
            if (! empty($locked->cash_transaction_id)) {
                $cashTx = CashTransaction::query()->find($locked->cash_transaction_id);
                if ($cashTx && $cashTx->status === CashFlowStatusEnum::Posted) {
                    $this->voidCashService->execute(
                        cashTx: $cashTx,
                        actor: $actor,
                        reason: "Void otomatis dari retur penjualan {$locked->return_number}: {$reason}",
                        loadRelations: false,
                    );
                }
            }

            $locked->update([
                'status' => SalesReturnStatus::Voided,
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'void_reason' => trim($reason),
            ]);

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'sales_return.voided',
                description: "Membatalkan (Void) retur penjualan {$locked->return_number}. Alasan: {$reason}",
                subject: $locked,
                causer: $actor,
                businessId: (string) $locked->business_id,
                outletId: (string) $locked->outlet_id,
                properties: ['reason' => $reason],
            );

            return $locked->fresh(['items', 'transaction', 'outlet', 'customer', 'cashTransaction']);
        });
    }

    /**
     * Eksekusi mutasi stok, potongan piutang AR, dan pencatatan Cash Flow opsional saat retur Selesai.
     */
    private function applyApprovedEffects(
        SalesReturn $salesReturn,
        Transaction $transaction,
        Business $business,
        Outlet $outlet,
        User $actor,
    ): void {
        $salesReturn->loadMissing('items.inventoryItem');

        $inventoryItemIds = $salesReturn->items
            ->filter(fn ($item) => $item->disposition !== SalesReturnDisposition::NoStock && ! empty($item->inventory_item_id))
            ->pluck('inventory_item_id')
            ->unique()
            ->values()
            ->all();

        $lockedBalances = collect();
        if (! empty($inventoryItemIds)) {
            $this->stockFreezeService->assertNotFrozen($outlet);
            $lockedBalances = $this->stockAvailabilityService->lockBalances($outlet, $inventoryItemIds);
        }

        foreach ($salesReturn->items as $item) {
            if (empty($item->inventory_item_id) || ! $item->inventoryItem) {
                continue;
            }

            if ($item->disposition === SalesReturnDisposition::Restock && (float) $item->qty_returned > 0) {
                $this->costingService->recordIncomingStock(
                    business: $business,
                    outlet: $outlet,
                    item: $item->inventoryItem,
                    qty: (float) $item->qty_returned,
                    unitCost: (float) $item->unit_cogs_snapshot,
                    movementType: InventoryMovementType::SalesReturnRestock,
                    reference: $salesReturn,
                    description: "Retur penjualan {$salesReturn->return_number} (Restock) - {$item->product_name}",
                    user: $actor,
                    preloadedBalance: $lockedBalances->get($item->inventory_item_id),
                    accountingImpact: InventoryAccountingImpact::Neutral,
                    pnlEffectAmount: 0.0,
                );
            } elseif ($item->disposition === SalesReturnDisposition::Scrap && (float) $item->scrap_loss_amount > 0) {
                $this->costingService->recordNonPhysicalPnlMovement(
                    business: $business,
                    outlet: $outlet,
                    item: $item->inventoryItem,
                    amount: (float) $item->scrap_loss_amount,
                    movementType: InventoryMovementType::SalesReturnScrap,
                    referenceQty: (float) $item->qty_returned,
                    unitCost: (float) $item->unit_cogs_snapshot,
                    reference: $salesReturn,
                    description: "Retur penjualan {$salesReturn->return_number} (Rusak / Scrap) - {$item->product_name}",
                    user: $actor,
                    isReversal: false,
                    preloadedBalance: $lockedBalances->get($item->inventory_item_id),
                );
            }
        }

        // Settlement finansial: potong piutang faktur (balance_due) terlebih dahulu
        $refundTotal = (float) $salesReturn->total_refund_amount;
        $currentBalanceDue = max(0.0, (float) $transaction->balance_due);
        $arCreditApplied = min($currentBalanceDue, $refundTotal);
        $cashRefundAmount = max(0.0, round($refundTotal - $arCreditApplied, 4));

        if ($arCreditApplied > 0.0001) {
            $newBalanceDue = max(0.0, round($currentBalanceDue - $arCreditApplied, 4));
            $transaction->balance_due = $newBalanceDue;
            $transaction->payment_status = $this->resolvePaymentStatus(
                total: (float) $transaction->total,
                totalPaid: (float) $transaction->total_paid,
                balanceDue: $newBalanceDue,
            );
            $transaction->save();
        }

        // Opsi sinkron Kas & Arus Kas (dikecualikan dari OPEX Laba Rugi via CashFlowSourceEnum::SalesReturn)
        $cashTransactionId = null;
        if (
            $salesReturn->post_to_cash_flow
            && $cashRefundAmount > 0.0001
            && $business->hasFeature(FeatureEnum::CASH_FLOW)
        ) {
            $refundCategory = $this->resolveOrCreateRefundCategory($business, $actor);
            $cashTx = $this->createCashService->execute(
                data: [
                    'outlet_id' => $outlet->id,
                    'cash_category_id' => $refundCategory->id,
                    'payment_method_id' => $salesReturn->payment_method_id,
                    'transaction_date' => $salesReturn->return_date?->toDateTimeString() ?? now()->toDateTimeString(),
                    'amount' => $cashRefundAmount,
                    'counterparty_name' => $salesReturn->customer?->name ?? 'Pelanggan Umum',
                    'description' => "Refund retur penjualan {$salesReturn->return_number} (Trx: {$transaction->transaction_number})",
                    'action' => 'post',
                ],
                actor: $actor,
                loadRelations: false,
                source: CashFlowSourceEnum::SalesReturn,
                autoPostFromSystem: true,
            );
            $cashTransactionId = $cashTx->id;
        }

        $salesReturn->update([
            'ar_credit_applied' => $arCreditApplied,
            'cash_refund_amount' => $cashRefundAmount,
            'cash_transaction_id' => $cashTransactionId,
        ]);
    }

    /**
     * Hitung baris item retur secara deterministik dengan proteksi anti over-return & proporsi diskon/pajak.
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array{items: array<int, array<string, mixed>>, totals: array<string, float>}
     */
    private function buildPreparedItems(
        Transaction $transaction,
        array $rawItems,
        string $businessId,
        ?string $excludeReturnId = null,
    ): array {
        $txItemsById = $transaction->items->keyBy('id');
        $alreadyReturned = $this->getAlreadyReturnedQtyByItem($businessId, $transaction->id, $excludeReturnId);

        $txSubtotal = (float) $transaction->subtotal;
        $sumItemDiscounts = (float) $transaction->items->sum('discount_amount');
        $txLevelDiscount = max(0.0, (float) $transaction->discount_amount - $sumItemDiscounts);
        $txTax = (float) $transaction->tax_amount;
        $txNetBase = max(0.0, $txSubtotal - (float) $transaction->discount_amount);

        $alreadyRefundedTotal = (float) SalesReturn::query()
            ->where('business_id', $businessId)
            ->where('transaction_id', $transaction->id)
            ->whereIn('status', [SalesReturnStatus::PendingApproval->value, SalesReturnStatus::Approved->value])
            ->when($excludeReturnId, fn ($q) => $q->where('id', '!=', $excludeReturnId))
            ->sum('total_refund_amount');

        $prepared = [];
        $totals = [
            'subtotal_returned' => 0.0,
            'discount_returned' => 0.0,
            'tax_returned' => 0.0,
            'total_refund_amount' => 0.0,
            'total_cogs_reversed' => 0.0,
            'total_scrap_loss' => 0.0,
        ];

        $seenIds = [];
        foreach ($rawItems as $row) {
            $txItemId = (string) ($row['transaction_item_id'] ?? '');
            if ($txItemId === '' || isset($seenIds[$txItemId])) {
                continue;
            }
            $seenIds[$txItemId] = true;

            $txItem = $txItemsById->get($txItemId);
            if (! $txItem) {
                throw ValidationException::withMessages([
                    'items' => 'Salah satu baris item tidak ditemukan pada transaksi asal.',
                ]);
            }

            $qtySold = (float) $txItem->qty;
            $qtyReturned = round((float) ($row['qty_returned'] ?? 0), 4);
            if ($qtyReturned <= 0) {
                continue;
            }

            $remaining = max(0.0, $qtySold - (float) ($alreadyReturned[$txItemId] ?? 0.0));
            if ($qtyReturned > $remaining + 0.0001) {
                throw ValidationException::withMessages([
                    'items' => "Kuantitas retur {$txItem->product_name} ({$qtyReturned}) melebihi sisa yang dapat diretur ({$remaining}).",
                ]);
            }

            $invItem = $txItem->inventoryItem ?? $txItem->productItem?->inventoryItem;
            $isTracked = $invItem !== null && (bool) $invItem->track_inventory;

            $requestedDisposition = SalesReturnDisposition::tryFrom((string) ($row['disposition'] ?? ''))
                ?? ($isTracked ? SalesReturnDisposition::Restock : SalesReturnDisposition::NoStock);

            if (! $isTracked && $requestedDisposition === SalesReturnDisposition::Restock) {
                $requestedDisposition = SalesReturnDisposition::NoStock;
            }

            $unitPrice = (float) $txItem->price;
            $ratio = $qtySold > 0 ? ($qtyReturned / $qtySold) : 0.0;
            $lineSubtotal = round($unitPrice * $qtyReturned, 4);
            $itemDiscountShare = round((float) $txItem->discount_amount * $ratio, 4);
            $txDiscountShare = ($txSubtotal > 0 && $txLevelDiscount > 0)
                ? round($txLevelDiscount * ($lineSubtotal / $txSubtotal), 4)
                : 0.0;
            $discountReturned = min($lineSubtotal, round($itemDiscountShare + $txDiscountShare, 4));
            $netLine = max(0.0, $lineSubtotal - $discountReturned);
            $taxReturned = ($txTax > 0 && $txNetBase > 0)
                ? round($txTax * ($netLine / $txNetBase), 4)
                : 0.0;
            $subtotalRefund = round($netLine + $taxReturned, 4);

            $unitCogs = (float) $txItem->unit_cogs;
            $cogsReversed = ($isTracked && $requestedDisposition !== SalesReturnDisposition::NoStock)
                ? round($unitCogs * $qtyReturned, 4)
                : 0.0;
            $scrapLoss = $requestedDisposition === SalesReturnDisposition::Scrap ? $cogsReversed : 0.0;

            $prepared[] = [
                'transaction_item_id' => $txItem->id,
                'product_id' => $txItem->product_id,
                'product_item_id' => $txItem->product_item_id,
                'inventory_item_id' => $isTracked ? $invItem->id : $txItem->inventory_item_id,
                'product_name' => $txItem->product_name,
                'qty_sold_snapshot' => $qtySold,
                'qty_returned' => $qtyReturned,
                'unit_price' => $unitPrice,
                'discount_amount' => $discountReturned,
                'tax_amount' => $taxReturned,
                'subtotal_refund' => $subtotalRefund,
                'unit_cogs_snapshot' => $unitCogs,
                'cogs_reversed' => $cogsReversed,
                'disposition' => $requestedDisposition->value,
                'scrap_loss_amount' => $scrapLoss,
                'notes' => $row['notes'] ?? null,
            ];

            $totals['subtotal_returned'] += $lineSubtotal;
            $totals['discount_returned'] += $discountReturned;
            $totals['tax_returned'] += $taxReturned;
            $totals['total_refund_amount'] += $subtotalRefund;
            $totals['total_cogs_reversed'] += $cogsReversed;
            $totals['total_scrap_loss'] += $scrapLoss;
        }

        if (empty($prepared)) {
            throw ValidationException::withMessages([
                'items' => 'Belum ada barang yang dipilih dengan jumlah retur lebih dari 0 nih.',
            ]);
        }

        // Proteksi pembulatan agar total retur kumulatif tidak pernah melebihi nominal transaksi
        $maxRefundableTotal = max(0.0, (float) $transaction->total - $alreadyRefundedTotal);
        if ($totals['total_refund_amount'] > $maxRefundableTotal + 0.01) {
            $totals['total_refund_amount'] = round($maxRefundableTotal, 4);
        }

        return [
            'items' => $prepared,
            'totals' => array_map(fn (float $v) => round($v, 4), $totals),
        ];
    }

    /**
     * @return array<string, float>
     */
    private function getAlreadyReturnedQtyByItem(string $businessId, string $transactionId, ?string $excludeReturnId = null): array
    {
        return DB::table('sales_return_items as sri')
            ->join('sales_returns as sr', 'sri.sales_return_id', '=', 'sr.id')
            ->where('sr.business_id', $businessId)
            ->where('sr.transaction_id', $transactionId)
            ->whereIn('sr.status', [SalesReturnStatus::PendingApproval->value, SalesReturnStatus::Approved->value])
            ->when($excludeReturnId, fn ($q) => $q->where('sr.id', '!=', $excludeReturnId))
            ->selectRaw('sri.transaction_item_id, COALESCE(SUM(sri.qty_returned), 0) as total_returned')
            ->groupBy('sri.transaction_item_id')
            ->pluck('total_returned', 'transaction_item_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    private function resolvePaymentStatus(float $total, float $totalPaid, float $balanceDue): TransactionPaymentStatus
    {
        if ($balanceDue <= 0.0001) {
            return TransactionPaymentStatus::Paid;
        }

        if ($totalPaid > 0.0001 || $balanceDue < ($total - 0.0001)) {
            return TransactionPaymentStatus::Partial;
        }

        return TransactionPaymentStatus::Unpaid;
    }

    private function resolveOrCreateRefundCategory(Business $business, User $actor): CashCategory
    {
        $existing = CashCategory::query()
            ->where('business_id', $business->id)
            ->where('code', 'SALES_REFUND')
            ->first();

        if ($existing) {
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return $existing;
        }

        return CashCategory::create([
            'id' => (string) Str::uuid(),
            'business_id' => $business->id,
            'type' => CashFlowTypeEnum::CashOut,
            'name' => 'Refund Retur Penjualan',
            'code' => 'SALES_REFUND',
            'description' => 'Pengeluaran kas otomatis dari pengembalian dana retur penjualan (dikecualikan dari OPEX Laba Rugi).',
            'is_system' => true,
            'is_active' => true,
            'sort_order' => 999,
            'created_by' => $actor->id,
        ]);
    }

    private function assertOutletAccess(User $actor, string $outletId): void
    {
        if (! $actor->is_root_user && ! SelectedOutlet::make($actor)->findAccessibleOutlet($outletId)) {
            abort(403, 'Kamu tidak memiliki akses ke outlet ini.');
        }
    }
}
