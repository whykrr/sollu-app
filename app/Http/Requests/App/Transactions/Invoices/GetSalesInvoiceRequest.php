<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\Invoices;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class GetSalesInvoiceRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::SALES_INVOICE_VIEW->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'outlet_id' => ['nullable', 'string'],
            'outlet' => ['nullable', 'string'],
            'preset' => ['nullable', 'string'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'status' => ['nullable', 'string'],
            'payment_status' => ['nullable', 'string'],
            'aging' => ['nullable', 'string', 'in:all,overdue,due_soon'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string'],
            'direction' => ['nullable', 'in:asc,desc'],
            'perpage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
