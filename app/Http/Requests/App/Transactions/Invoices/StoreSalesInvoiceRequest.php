<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\Invoices;

use App\Enums\PaymentTermEnum;
use App\Enums\PermissionEnum;
use App\Enums\SalesInvoiceTaxModeEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class StoreSalesInvoiceRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::SALES_INVOICE_CREATE->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'draft_id' => ['nullable', 'uuid'],
            'outlet_id' => ['required', 'uuid'],
            'customer_id' => ['nullable', 'uuid'],
            'invoice_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'payment_term' => ['nullable', 'string', Rule::in(array_column(PaymentTermEnum::cases(), 'value'))],
            'payment_term_code' => ['nullable', 'string', 'max:30'],
            'customer_po_number' => ['nullable', 'string', 'max:100'],
            'billing_address' => ['nullable', 'string', 'max:1000'],
            'shipping_address' => ['nullable', 'string', 'max:1000'],
            'tax_mode' => ['nullable', 'string', Rule::in(SalesInvoiceTaxModeEnum::values())],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'discount_type' => ['nullable', 'string', 'in:none,fixed,percentage,manual'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'shipping_fee' => ['nullable', 'numeric', 'min:0'],
            'other_fee' => ['nullable', 'numeric', 'min:0'],
            'terms_and_conditions' => ['nullable', 'string', 'max:3000'],
            'bank_info_snapshot' => ['nullable', 'string', 'max:1500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'action' => ['nullable', 'string', 'in:draft,submit_approval,issue'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.product_item_id' => ['nullable', 'uuid'],
            'items.*.inventory_item_id' => ['nullable', 'uuid'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_type' => ['nullable', 'string', 'in:fixed,percentage'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],

            'payment' => ['nullable', 'array'],
            'payment.payment_method_id' => ['nullable', 'uuid'],
            'payment.amount' => ['nullable', 'numeric', 'min:0'],
            'payment.payment_reference' => ['nullable', 'string', 'max:255'],
            'payment.payment_date' => ['nullable', 'date'],
            'payment.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
