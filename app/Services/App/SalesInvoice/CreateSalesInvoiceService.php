<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\PaymentTermEnum;
use App\Enums\PermissionEnum;
use App\Enums\SalesChannelEnum;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionTypeEnum;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Models\Master\Customer;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\Sales\TransactionInvoice;
use App\Models\User;
use App\Services\App\Inventory\StockFreezeService;
use App\Services\App\Transaction\TransactionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateSalesInvoiceService
{
    public function __construct(
        private readonly SalesInvoiceSettingResolver $settingResolver,
        private readonly SalesInvoiceCalculationService $calculationService,
        private readonly SalesInvoiceNumberService $numberService,
        private readonly IssueSalesInvoiceService $issueService,
        private readonly StockFreezeService $stockFreezeService,
        private readonly TransactionService $transactionService,
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * Create a new Sales Invoice (draft, pending approval, or immediately issued).
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, User $actor, bool $loadRelations = true): Transaction
    {
        $outlet = Outlet::where('business_id', $actor->business_id)
            ->select(['id', 'business_id', 'name', 'slug', 'is_stock_frozen'])
            ->find($data['outlet_id']);

        if (! $outlet) {
            throw ValidationException::withMessages([
                'outlet_id' => 'Outlet tidak ditemukan atau tidak tersedia untuk bisnis ini.',
            ]);
        }

        $settings = $this->settingResolver->resolve($outlet);

        if ($settings['require_customer'] && empty($data['customer_id'])) {
            throw ValidationException::withMessages([
                'customer_id' => 'Pelanggan wajib dipilih sesuai pengaturan outlet.',
            ]);
        }

        $customer = null;
        if (! empty($data['customer_id'])) {
            $customer = Customer::where('business_id', $actor->business_id)
                ->select(['id', 'name', 'address'])
                ->find($data['customer_id']);

            if (! $customer) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Pelanggan tidak ditemukan.',
                ]);
            }
        }

        $action = (string) ($data['action'] ?? 'draft'); // draft | submit_approval | issue
        $canOverridePrice = $actor->is_root_user || $actor->can(PermissionEnum::SALES_INVOICE_OVERRIDE_PRICE->value);
        $calculated = $this->calculationService->calculate(
            payload: $data,
            outlet: $outlet,
            settings: $settings,
            canOverridePrice: $canOverridePrice,
            validateStockNow: false,
        );
        $canApprove = $actor->is_root_user || $actor->can(PermissionEnum::SALES_INVOICE_APPROVE->value);

        // Determine SoD approval requirement
        $threshold = (float) $settings['approval_threshold_amount'];
        $exceedsThreshold = $settings['require_approval']
            && ($threshold <= 0 || $calculated['total'] >= $threshold);

        $belowCogsNeedsApproval = $calculated['has_below_cogs']
            && ! $canApprove;

        if ($belowCogsNeedsApproval && ! $settings['allow_below_cogs_with_approval'] && $action === 'issue') {
            throw ValidationException::withMessages([
                'items' => 'Harga jual di bawah modal (COGS) tidak diizinkan tanpa persetujuan supervisor.',
            ]);
        }

        $requiresApproval = ($action === 'submit_approval')
            || ($action === 'issue' && ! $canApprove && ($exceedsThreshold || $belowCogsNeedsApproval));

        if ($action === 'issue' && $requiresApproval) {
            $action = 'submit_approval';
        }

        if ($action === 'issue') {
            $this->stockFreezeService->assertNotFrozen($outlet);

            if (! $settings['allow_negative_stock'] && ! empty($calculated['stock_shortage_objects'])) {
                throw InsufficientStockException::forShortages(
                    shortages: $calculated['stock_shortage_objects'],
                    prefix: 'Stok tidak mencukupi untuk menerbitkan faktur',
                );
            }
        }

        $transactionDate = ! empty($data['invoice_date'])
            ? Carbon::parse((string) $data['invoice_date'])
            : now();

        $paymentTerm = PaymentTermEnum::tryFrom((string) ($data['payment_term'] ?? 'credit')) ?? PaymentTermEnum::Credit;
        $dueDate = ! empty($data['due_date'])
            ? Carbon::parse((string) $data['due_date'])
            : ($paymentTerm === PaymentTermEnum::Cash
                ? $transactionDate->copy()
                : $transactionDate->copy()->addDays((int) $settings['default_due_days']));

        $transaction = DB::transaction(function () use (
            $data,
            $outlet,
            $actor,
            $customer,
            $settings,
            $calculated,
            $action,
            $requiresApproval,
            $transactionDate,
            $paymentTerm,
            $dueDate,
            $loadRelations
        ): Transaction {
            $txNumber = $this->transactionService->generateTransactionNumber(
                $outlet,
                $transactionDate,
                SalesChannelEnum::Wholesale
            );

            $isDirectIssue = $action === 'issue';
            $initialStatus = match ($action) {
                'issue' => TransactionStatus::Completed,
                'submit_approval' => TransactionStatus::PendingApproval,
                default => TransactionStatus::Draft,
            };

            $initialPaymentStatus = match ($action) {
                'issue', 'submit_approval' => TransactionPaymentStatus::Unpaid,
                default => TransactionPaymentStatus::Draft,
            };

            $invoiceNumber = $isDirectIssue
                ? $this->numberService->generateOfficialNumber($outlet, $transactionDate)
                : $this->numberService->generateDraftNumber($outlet, $transactionDate);

            $transaction = Transaction::create([
                'id' => (string) Str::uuid(),
                'business_id' => $outlet->business_id,
                'outlet_id' => $outlet->id,
                'customer_id' => $customer?->id,
                'channel' => SalesChannelEnum::Wholesale,
                'type' => TransactionTypeEnum::Invoice,
                'transaction_number' => $txNumber,
                'transaction_date' => $transactionDate,
                'subtotal' => $calculated['subtotal'],
                'discount_type' => $calculated['discount_type'],
                'discount_value' => $calculated['discount_value'],
                'discount_amount' => $calculated['discount_amount'],
                'tax_amount' => $calculated['tax_amount'],
                'shipping_fee' => $calculated['shipping_fee'],
                'service_charge_amount' => $calculated['other_fee'],
                'total' => $calculated['total'],
                'total_paid' => 0.0,
                'balance_due' => $calculated['total'],
                'payment_status' => $initialPaymentStatus,
                'status' => $initialStatus,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $now = now();
            $itemRows = array_map(fn (array $item) => [
                'id' => (string) Str::uuid(),
                'transaction_id' => $transaction->id,
                'transaction_date' => $transactionDate,
                'business_id' => $outlet->business_id,
                'product_id' => $item['product_id'],
                'product_item_id' => $item['product_item_id'],
                'inventory_item_id' => $item['inventory_item_id'],
                'product_name' => $item['product_name'],
                'sku' => $item['sku'],
                'uom_name' => $item['uom_name'],
                'price' => $item['price'],
                'qty' => $item['qty'],
                'discount_amount' => $item['discount_amount'],
                'subtotal' => $item['subtotal'],
                'unit_cogs' => $item['unit_cogs'],
                'cogs_amount' => $item['cogs_amount'],
                'notes' => $item['notes'],
                'metadata' => json_encode($item['metadata']),
                'created_at' => $now,
                'updated_at' => $now,
            ], $calculated['items']);

            $transaction->items()->insert($itemRows);

            $invoice = TransactionInvoice::create([
                'id' => (string) Str::uuid(),
                'transaction_id' => $transaction->id,
                'transaction_date' => $transactionDate,
                'invoice_number' => $invoiceNumber,
                'invoice_date' => $transactionDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'payment_term' => $paymentTerm,
                'payment_term_code' => $data['payment_term_code'] ?? ($paymentTerm === PaymentTermEnum::Cash ? 'cash' : 'custom'),
                'customer_po_number' => $data['customer_po_number'] ?? null,
                'billing_address' => $data['billing_address'] ?? $customer?->address,
                'shipping_address' => $data['shipping_address'] ?? $customer?->address,
                'tax_mode' => $calculated['tax_mode'],
                'tax_rate' => $calculated['tax_rate'],
                'other_fee' => $calculated['other_fee'],
                'terms_and_conditions' => $data['terms_and_conditions'] ?? $settings['default_terms_and_conditions'],
                'bank_info_snapshot' => $data['bank_info_snapshot'] ?? $settings['default_bank_info'],
                'notes' => $data['notes'] ?? null,
                'status' => $initialStatus,
                'requires_approval' => $requiresApproval,
                'issued_by' => $isDirectIssue ? $actor->id : null,
                'issued_at' => $isDirectIssue ? $now : null,
                'created_by' => $actor->id,
            ]);

            if ($isDirectIssue) {
                $transaction->setRelation('outlet', $outlet);
                $transaction->setRelation('invoice', $invoice);

                return $this->issueService->issueLocked(
                    locked: $transaction,
                    outlet: $outlet,
                    settings: $settings,
                    actor: $actor,
                    initialPayment: $data['payment'] ?? null,
                    persistChanges: false,
                    loadRelations: $loadRelations,
                );
            }

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: $action === 'submit_approval' ? 'sales_invoice.submitted' : 'sales_invoice.draft_created',
                description: ($action === 'submit_approval' ? 'Pengajuan faktur penjualan ' : 'Draf faktur penjualan ')."({$transaction->transaction_number}) dibuat oleh {$actor->name}.",
                subject: $transaction,
                causer: $actor,
                businessId: $outlet->business_id,
                outletId: $outlet->id,
                properties: [
                    'status' => $initialStatus->value,
                    'total' => (float) $transaction->total,
                ]
            );

            return $loadRelations
                ? $transaction->fresh(['invoice', 'items', 'customer', 'outlet'])
                : $transaction;
        });

        return $transaction;
    }
}
