<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Contracts\Inventory\InventoryDeductionServiceInterface;
use App\DTOs\Inventory\StockDemandItem;
use App\Enums\AuditModuleEnum;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Inventory\InventoryBalance;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\App\Inventory\StockAvailabilityService;
use App\Services\App\Inventory\StockFreezeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IssueSalesInvoiceService
{
    public function __construct(
        private readonly SalesInvoiceSettingResolver $settingResolver,
        private readonly SalesInvoiceNumberService $numberService,
        private readonly RecordSalesInvoicePaymentService $paymentService,
        private readonly StockFreezeService $stockFreezeService,
        private readonly ActivityLoggerInterface $auditLogger,
        private readonly InventoryDeductionServiceInterface $deductionService,
        private readonly StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {}

    /**
     * Issue a Draft or PendingApproval sales invoice, assign official sequential number,
     * validate stock freeze & stock availability, optionally record initial payment, and deduct stock.
     *
     * @param  array<string, mixed>|null  $initialPayment
     */
    public function execute(
        Transaction $transaction,
        User $actor,
        ?array $initialPayment = null,
        ?User $approvedBy = null,
        bool $loadRelations = true
    ): Transaction {
        return DB::transaction(function () use ($transaction, $actor, $initialPayment, $approvedBy, $loadRelations) {
            /** @var Transaction $locked */
            $locked = Transaction::with(['outlet', 'invoice', 'items'])
                ->where('id', $transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            $outlet = $locked->outlet ?? Outlet::findOrFail($locked->outlet_id);
            $settings = $this->settingResolver->resolve($outlet);

            return $this->issueLocked(
                locked: $locked,
                outlet: $outlet,
                settings: $settings,
                actor: $actor,
                initialPayment: $initialPayment,
                approvedBy: $approvedBy,
                persistChanges: true,
                loadRelations: $loadRelations,
            );
        });
    }

    /**
     * Issue an already-locked Transaction inside an active DB transaction without redundant queries.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>|null  $initialPayment
     */
    public function issueLocked(
        Transaction $locked,
        Outlet $outlet,
        array $settings,
        User $actor,
        ?array $initialPayment = null,
        ?User $approvedBy = null,
        bool $persistChanges = true,
        bool $loadRelations = true,
    ): Transaction {
        $this->stockFreezeService->assertNotFrozen($outlet);

        $invoice = $locked->invoice;

        if ($persistChanges) {
            $allowedStatuses = [TransactionStatus::Draft, TransactionStatus::PendingApproval];
            if (! in_array($locked->status, $allowedStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya faktur berstatus Draf atau Menunggu Persetujuan yang dapat diterbitkan.',
                ]);
            }
        }

        // Always lock balances in deterministic order inside DB::transaction() to prevent TOCTOU races & deadlocks
        $lockedBalances = $this->lockAndVerifyStock(
            transaction: $locked,
            outlet: $outlet,
            allowNegativeStock: (bool) $settings['allow_negative_stock'],
        );

        if ($persistChanges) {
            $currentNumber = (string) ($invoice?->invoice_number ?? '');
            $needsOfficialNumber = $currentNumber === '' || str_starts_with($currentNumber, 'DRF/');

            $officialNumber = $needsOfficialNumber
                ? $this->numberService->generateOfficialNumber($outlet, $locked->transaction_date)
                : $currentNumber;

            $locked->status = TransactionStatus::Completed;
            $locked->payment_status = TransactionPaymentStatus::Unpaid;
            $locked->updated_by = $actor->id;
            $locked->save();

            if ($invoice) {
                $invoice->fill([
                    'invoice_number' => $officialNumber,
                    'status' => TransactionStatus::Completed,
                    'issued_by' => $actor->id,
                    'issued_at' => now(),
                ]);

                if ($approvedBy) {
                    $invoice->approved_by = $approvedBy->id;
                    $invoice->approved_at = now();
                }

                $invoice->save();
            }
        } else {
            $officialNumber = (string) ($invoice?->invoice_number ?? $locked->transaction_number);
        }

        // Ensure outlet/invoice relations stay hydrated on $locked to prevent lazy-loading downstream
        $locked->setRelation('outlet', $outlet);
        if ($invoice) {
            $locked->setRelation('invoice', $invoice);
        }

        // Record initial DP / payment if provided
        if (! empty($initialPayment) && (float) ($initialPayment['amount'] ?? 0) > 0) {
            $this->paymentService->execute(
                transaction: $locked,
                data: $initialPayment,
                actor: $actor,
                skipAuditLog: true,
                loadRelations: false,
            );
        }

        // Synchronously deduct stock and record InventoryMovement ledger inside the same atomic DB transaction
        $this->deductionService->deductFromTransaction($locked, $actor, $lockedBalances);

        $this->auditLogger->log(
            module: AuditModuleEnum::POS->value,
            action: $approvedBy ? 'sales_invoice.approved_and_issued' : 'sales_invoice.issued',
            description: "Faktur penjualan {$officialNumber} diterbitkan oleh {$actor->name}.",
            subject: $locked,
            causer: $actor,
            businessId: $outlet->business_id,
            outletId: $outlet->id,
            properties: [
                'invoice_number' => $officialNumber,
                'total' => (float) $locked->total,
                'approved_by' => $approvedBy?->id,
            ]
        );

        return $loadRelations
            ? $locked->fresh(['invoice', 'items', 'payments.paymentMethod', 'customer', 'outlet'])
            : $locked;
    }

    /**
     * Lock relevant outlet inventory balances and validate sufficiency when negative stock is disallowed.
     *
     * @return Collection<string, InventoryBalance>
     */
    private function lockAndVerifyStock(Transaction $transaction, Outlet $outlet, bool $allowNegativeStock): Collection
    {
        $transaction->loadMissing([
            'items.product:id,business_id,product_type,track_inventory,has_recipe,has_variant',
        ]);

        $demands = [];
        $invItemIds = [];
        $recipeLines = [];

        foreach ($transaction->items as $item) {
            $meta = is_array($item->metadata) ? $item->metadata : [];
            if (isset($meta['track_inventory']) && ! $meta['track_inventory']) {
                continue;
            }

            $product = $item->product;
            $productType = $product?->product_type?->value ?? (string) ($product?->product_type ?? '');
            $isRecipeProduct = (bool) ($product?->has_recipe && ! in_array($productType, ['service', 'bundle'], true));

            if ($isRecipeProduct) {
                $recipeLines[] = [
                    'key' => (string) $item->id,
                    'product_id' => (string) $item->product_id,
                    'product_item_id' => $item->product_item_id ? (string) $item->product_item_id : null,
                    'qty' => (float) $item->qty,
                ];

                continue;
            }

            if (! $item->inventory_item_id) {
                continue;
            }

            $invItemId = (string) $item->inventory_item_id;
            $invItemIds[] = $invItemId;

            if (! $allowNegativeStock) {
                $demands[] = new StockDemandItem(
                    inventoryItemId: $invItemId,
                    qty: (float) $item->qty,
                    name: (string) ($item->product_name ?: 'Item'),
                    uomName: $item->uom_name,
                    trackInventory: true,
                );
            }
        }

        if ($recipeLines !== []) {
            $resolvedRecipes = $this->stockAvailabilityService->resolveRecipeDemands($outlet, $recipeLines);
            foreach ($resolvedRecipes as $recipeInfo) {
                foreach ($recipeInfo['demands'] as $demand) {
                    $invItemIds[] = $demand->inventoryItemId;
                    if (! $allowNegativeStock) {
                        $demands[] = $demand;
                    }
                }
            }
        }

        if ($invItemIds === []) {
            return collect();
        }

        if (! $allowNegativeStock) {
            return $this->stockAvailabilityService->assertAvailable(
                outlet: $outlet,
                demands: $demands,
                lock: true,
                respectNegativeSetting: false,
                errorPrefix: 'Stok tidak mencukupi untuk menerbitkan faktur',
            );
        }

        return $this->stockAvailabilityService->lockBalances($outlet, $invItemIds);
    }
}
