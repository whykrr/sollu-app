<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Events\Transaction\TransactionCompleted;
use App\Models\Inventory\InventoryBalance;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\App\Inventory\StockFreezeService;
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
                preverifiedStock: false,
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
        bool $preverifiedStock = false,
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

            if (! $settings['allow_negative_stock'] && ! $preverifiedStock) {
                $this->assertSufficientStock($locked, $outlet);
            }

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

        // Dispatch stock deduction event (listener handles FIFO/Moving Avg deduction)
        TransactionCompleted::dispatch($locked);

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

    private function assertSufficientStock(Transaction $transaction, Outlet $outlet): void
    {
        $inventoryItemIds = $transaction->items
            ->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($inventoryItemIds)) {
            return;
        }

        $balances = InventoryBalance::query()
            ->where('outlet_id', $outlet->id)
            ->whereIn('inventory_item_id', $inventoryItemIds)
            ->pluck('current_stock', 'inventory_item_id');

        $shortages = [];
        foreach ($transaction->items as $item) {
            $meta = is_array($item->metadata) ? $item->metadata : [];
            if (isset($meta['track_inventory']) && ! $meta['track_inventory']) {
                continue;
            }
            if (! $item->inventory_item_id) {
                continue;
            }

            $available = (float) ($balances[$item->inventory_item_id] ?? 0.0);
            $requested = (float) $item->qty;
            if ($available < $requested) {
                $shortages[] = "{$item->product_name} (tersedia: ".rtrim(rtrim(number_format($available, 4, ',', '.'), '0'), ',').', diminta: '.rtrim(rtrim(number_format($requested, 4, ',', '.'), '0'), ',').')';
            }
        }

        if (! empty($shortages)) {
            throw ValidationException::withMessages([
                'items' => 'Stok tidak mencukupi untuk menerbitkan faktur: '.implode('; ', $shortages).'.',
            ]);
        }
    }
}
