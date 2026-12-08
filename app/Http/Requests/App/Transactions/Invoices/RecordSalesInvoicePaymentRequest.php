<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\Invoices;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class RecordSalesInvoicePaymentRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::SALES_INVOICE_RECORD_PAYMENT->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $businessId = $this->user()?->business_id;

        return [
            'payment_method_id' => [
                'required',
                'uuid',
                Rule::exists('payment_methods', 'id')->where('business_id', $businessId),
            ],
            'amount' => ['required', 'numeric', 'gt:0'],
            'change_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_reference' => ['nullable', 'string', 'max:255'],
            'payment_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
