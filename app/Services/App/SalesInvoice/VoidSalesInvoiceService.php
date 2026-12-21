<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Contracts\Inventory\InventoryDeductionServiceInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\TransactionStatus;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\App\Inventory\StockAvailabilityService;
use App\Services\App\Inventory\StockFreezeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoidSalesInvoiceService
{
    public function __construct(
        private readonly InventoryDeductionServiceInterface $deductionService,
        private readonly StockFreezeService $stockFreezeService,
        private readonly ActivityLoggerInterface $auditLogger,
        private readonly StockAvailabilityService $stockAvailabilityService = new StockAvailabilityService,
    ) {}

    public function execute(Transaction $transaction, User $actor, string $reason, bool $loadRelations = true): Transaction
    {
        return DB::transaction(function () use ($transaction, $actor, $reason, $loadRelations): Transaction {
            /** @var Transaction $locked */
            $locked = Transaction::with([
                'outlet:id,business_id,name,slug,is_stock_frozen',
                'invoice',
                'items.product:id,business_id,product_type,track_inventory,has_recipe,has_variant',
            ])
                ->where('id', $transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->business_id !== $actor->business_id && $locked->outlet?->business_id !== $actor->business_id) {
                abort(403, 'Anda tidak memiliki akses ke faktur ini.');
            }

            if (in_array($locked->status, [TransactionStatus::Void, TransactionStatus::Cancelled], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Faktur ini sudah dibatalkan sebelumnya.',
                ]);
            }

            if ($locked->status === TransactionStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => 'Gunakan aksi Hapus untuk draf faktur yang belum diterbitkan.',
                ]);
            }

            $wasIssued = $locked->status === TransactionStatus::Completed;
            $outlet = $locked->outlet ?? Outlet::findOrFail($locked->outlet_id);

            if ($wasIssued) {
                $this->stockFreezeService->assertNotFrozen($outlet);
            }

            $now = now();
            $locked->update([
                'status' => TransactionStatus::Void,
                'voided_by' => $actor->id,
                'voided_at' => $now,
                'void_reason' => $reason,
                'updated_by' => $actor->id,
            ]);

            if ($locked->invoice) {
                $locked->invoice->update([
                    'status' => TransactionStatus::Void,
                    'voided_by' => $actor->id,
                    'voided_at' => $now,
                    'void_reason' => $reason,
                ]);
            }

            if ($wasIssued) {
                $invItemIds = [];
                $recipeLines = [];

                foreach ($locked->items as $item) {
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

                    if ($item->inventory_item_id) {
                        $invItemIds[] = (string) $item->inventory_item_id;
                    }
                }

                if ($recipeLines !== []) {
                    $resolvedRecipes = $this->stockAvailabilityService->resolveRecipeDemands($outlet, $recipeLines);
                    foreach ($resolvedRecipes as $recipeInfo) {
                        foreach ($recipeInfo['demands'] as $demand) {
                            $invItemIds[] = $demand->inventoryItemId;
                        }
                    }
                }

                $lockedBalances = $invItemIds !== []
                    ? $this->stockAvailabilityService->lockBalances($outlet, $invItemIds)
                    : collect();

                $this->deductionService->restoreFromTransaction($locked, $actor, $lockedBalances);
            }

            $invoiceNumber = $locked->invoice?->invoice_number ?? $locked->transaction_number;
            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: 'sales_invoice.voided',
                description: "Faktur {$invoiceNumber} dibatalkan (Void) oleh {$actor->name}. Alasan: {$reason}",
                subject: $locked,
                causer: $actor,
                businessId: $outlet->business_id,
                outletId: $outlet->id,
                properties: [
                    'reason' => $reason,
                    'stock_restored' => $wasIssued,
                ]
            );

            return $loadRelations
                ? $locked->fresh(['invoice', 'items', 'payments.paymentMethod', 'customer', 'outlet'])
                : $locked;
        });
    }
}
