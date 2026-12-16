<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\SalesReturn;

use App\Enums\PermissionEnum;
use App\Enums\SalesReturnDisposition;
use App\Enums\SalesReturnRefundMethod;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class StoreSalesReturnRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::SALES_RETURN_CREATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'draft_id' => ['nullable', 'uuid'],
            'transaction_id' => ['required', 'uuid'],
            'return_date' => ['nullable', 'date'],
            'refund_method' => ['required', Rule::in(SalesReturnRefundMethod::values())],
            'payment_method_id' => ['nullable', 'uuid'],
            'post_to_cash_flow' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_draft' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.transaction_item_id' => ['required', 'uuid'],
            'items.*.qty_returned' => ['required', 'numeric', 'min:0.0001'],
            'items.*.disposition' => ['required', Rule::in(SalesReturnDisposition::values())],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
