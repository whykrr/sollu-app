<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\Invoices;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class VoidSalesInvoiceRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::SALES_INVOICE_VOID->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
