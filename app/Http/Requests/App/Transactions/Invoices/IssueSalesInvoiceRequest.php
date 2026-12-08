<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\Invoices;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class IssueSalesInvoiceRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::SALES_INVOICE_ISSUE->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payment' => ['nullable', 'array'],
            'payment.payment_method_id' => ['nullable', 'uuid'],
            'payment.amount' => ['nullable', 'numeric', 'min:0'],
            'payment.payment_reference' => ['nullable', 'string', 'max:255'],
            'payment.payment_date' => ['nullable', 'date'],
            'payment.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
