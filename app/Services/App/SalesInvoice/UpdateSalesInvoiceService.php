<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Contracts\Audit\ActivityLoggerInterface;
use App\Enums\AuditModuleEnum;
use App\Enums\PaymentTermEnum;
use App\Enums\PermissionEnum;
use App\Enums\TransactionPaymentStatus;
use App\Enums\TransactionStatus;
use App\Exceptions\Transaction\InsufficientStockException;
use App\Models\Master\Customer;
use App\Models\Outlet;
use App\Models\Sales\Transaction;
use App\Models\User;
use App\Services\App\Inventory\StockFreezeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UpdateSalesInvoiceService
{
    public function __construct(
        private readonly SalesInvoiceSettingResolver $settingResolver,
        private readonly SalesInvoiceCalculationService $calculationService,
        private readonly IssueSalesInvoiceService $issueService,
        private readonly StockFreezeService $stockFreezeService,
        private readonly ActivityLoggerInterface $auditLogger,
    ) {}

    /**
     * Update an existing Draft sales invoice and optionally submit for approval or issue it.
     *
     * @param  array<string, mixed>  $data
     */
    public function execute(Transaction $transaction, array $data, User $actor, bool $loadRelations = true): Transaction
    {
        return DB::transaction(function () use ($transaction, $data, $actor, $loadRelations): Transaction {
            /** @var Transaction $locked */
            $locked = Transaction::with(['outlet:id,business_id,name,slug,is_stock_frozen', 'invoice'])
                ->where('id', $transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->business_id !== $actor->business_id && $locked->outlet?->business_id !== $actor->business_id) {
                abort(403, 'Anda tidak memiliki akses ke faktur ini.');
            }

            if ($locked->status !== TransactionStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya faktur berstatus Draf yang dapat diubah.',
                ]);
            }

            $outlet = $locked->outlet ?? Outlet::select(['id', 'business_id', 'name', 'slug', 'is_stock_frozen'])->findOrFail($locked->outlet_id);
            $settings = $this->settingResolver->resolve($outlet);

            $customerId = array_key_exists('customer_id', $data) ? $data['customer_id'] : $locked->customer_id;
            if ($settings['require_customer'] && empty($customerId)) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Pelanggan wajib dipilih sesuai pengaturan outlet.',
                ]);
            }

            $customer = null;
            if (! empty($customerId)) {
                $customer = Customer::where('business_id', $actor->business_id)
                    ->select(['id', 'name', 'address'])
                    ->find($customerId);

                if (! $customer && ! empty($data['customer_id'])) {
                    throw ValidationException::withMessages([
                        'customer_id' => 'Pelanggan tidak ditemukan.',
                    ]);
                }
            }

            $action = (string) ($data['action'] ?? 'draft');
            $canOverridePrice = $actor->is_root_user || $actor->can(PermissionEnum::SALES_INVOICE_OVERRIDE_PRICE->value);
            $calculated = $this->calculationService->calculate(
                payload: $data,
                outlet: $outlet,
                settings: $settings,
                canOverridePrice: $canOverridePrice,
                validateStockNow: false,
            );

            $canApprove = $actor->is_root_user || $actor->can(PermissionEnum::SALES_INVOICE_APPROVE->value);
            $threshold = (float) $settings['approval_threshold_amount'];
            $exceedsThreshold = $settings['require_approval']
                && ($threshold <= 0 || $calculated['total'] >= $threshold);

            $belowCogsNeedsApproval = $calculated['has_below_cogs'] && ! $canApprove;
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

            $paymentTerm = PaymentTermEnum::tryFrom((string) ($data['payment_term'] ?? $locked->invoice?->payment_term?->value ?? 'credit'))
                ?? PaymentTermEnum::Credit;
            $invoiceDate = ! empty($data['invoice_date'])
                ? Carbon::parse((string) $data['invoice_date'])
                : ($locked->invoice?->invoice_date ? Carbon::parse($locked->invoice->invoice_date) : $locked->transaction_date);
            $dueDate = ! empty($data['due_date'])
                ? Carbon::parse((string) $data['due_date'])
                : ($paymentTerm === PaymentTermEnum::Cash
                    ? $invoiceDate->copy()
                    : $invoiceDate->copy()->addDays((int) $settings['default_due_days']));

            $nextStatus = $action === 'submit_approval'
                ? TransactionStatus::PendingApproval
                : TransactionStatus::Draft;

            $nextPaymentStatus = $action === 'submit_approval'
                ? TransactionPaymentStatus::Unpaid
                : TransactionPaymentStatus::Draft;

            $locked->fill([
                'customer_id' => $customer?->id,
                'subtotal' => $calculated['subtotal'],
                'discount_type' => $calculated['discount_type'],
                'discount_value' => $calculated['discount_value'],
                'discount_amount' => $calculated['discount_amount'],
                'tax_amount' => $calculated['tax_amount'],
                'shipping_fee' => $calculated['shipping_fee'],
                'service_charge_amount' => $calculated['other_fee'],
                'total' => $calculated['total'],
                'balance_due' => $calculated['total'],
                'status' => $nextStatus,
                'payment_status' => $nextPaymentStatus,
                'notes' => $data['notes'] ?? $locked->notes,
                'updated_by' => $actor->id,
            ]);

            if ($action !== 'issue') {
                $locked->save();
            }

            // Replace line items cleanly in bulk
            $locked->items()->delete();
            $now = now();
            $itemRows = array_map(fn (array $item) => [
                'id' => (string) Str::uuid(),
                'transaction_id' => $locked->id,
                'transaction_date' => $locked->transaction_date,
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

            $locked->items()->insert($itemRows);
            $locked->unsetRelation('items');

            if ($locked->invoice) {
                $locked->invoice->fill([
                    'invoice_date' => $invoiceDate->toDateString(),
                    'due_date' => $dueDate->toDateString(),
                    'payment_term' => $paymentTerm,
                    'payment_term_code' => $data['payment_term_code'] ?? $locked->invoice->payment_term_code,
                    'customer_po_number' => $data['customer_po_number'] ?? $locked->invoice->customer_po_number,
                    'billing_address' => $data['billing_address'] ?? $customer?->address ?? $locked->invoice->billing_address,
                    'shipping_address' => $data['shipping_address'] ?? $customer?->address ?? $locked->invoice->shipping_address,
                    'tax_mode' => $calculated['tax_mode'],
                    'tax_rate' => $calculated['tax_rate'],
                    'other_fee' => $calculated['other_fee'],
                    'terms_and_conditions' => $data['terms_and_conditions'] ?? $locked->invoice->terms_and_conditions,
                    'bank_info_snapshot' => $data['bank_info_snapshot'] ?? $locked->invoice->bank_info_snapshot,
                    'notes' => $data['notes'] ?? $locked->invoice->notes,
                    'status' => $nextStatus,
                    'requires_approval' => $requiresApproval,
                ]);

                if ($action !== 'issue') {
                    $locked->invoice->save();
                }
            }

            if ($action === 'issue') {
                return $this->issueService->issueLocked(
                    locked: $locked,
                    outlet: $outlet,
                    settings: $settings,
                    actor: $actor,
                    initialPayment: $data['payment'] ?? null,
                    persistChanges: true,
                    loadRelations: $loadRelations,
                );
            }

            $this->auditLogger->log(
                module: AuditModuleEnum::POS->value,
                action: $action === 'submit_approval' ? 'sales_invoice.submitted' : 'sales_invoice.draft_updated',
                description: "Draf faktur {$locked->transaction_number} diperbarui oleh {$actor->name}.",
                subject: $locked,
                causer: $actor,
                businessId: $outlet->business_id,
                outletId: $outlet->id,
            );

            return $loadRelations
                ? $locked->fresh(['invoice', 'items', 'customer', 'outlet'])
                : $locked;
        });
    }
}
