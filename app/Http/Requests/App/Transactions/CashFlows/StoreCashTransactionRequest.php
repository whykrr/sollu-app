<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\CashFlows;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class StoreCashTransactionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::CASH_FLOW_CREATE->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'draft_id' => ['nullable', 'uuid'],
            'outlet_id' => ['required', 'uuid'],
            'cash_category_id' => ['required', 'uuid'],
            'payment_method_id' => ['nullable', 'uuid'],
            'shift_id' => ['nullable', 'uuid'],
            'link_to_active_shift' => ['nullable', 'boolean'],
            'transaction_date' => ['nullable', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'counterparty_name' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1500'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'action' => ['nullable', 'string', 'in:draft,submit_approval,post'],
        ];
    }
}
