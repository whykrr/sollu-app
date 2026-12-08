<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\CashFlows;

use App\Enums\CashFlowSourceEnum;
use App\Enums\CashFlowStatusEnum;
use App\Enums\CashFlowTypeEnum;
use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class GetCashTransactionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::CASH_FLOW_VIEW->value);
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
            'type' => ['nullable', 'string', Rule::in(CashFlowTypeEnum::values())],
            'source' => ['nullable', 'string', Rule::in(CashFlowSourceEnum::values())],
            'status' => ['nullable', 'string', Rule::in(CashFlowStatusEnum::values())],
            'cash_category_id' => ['nullable', 'uuid'],
            'payment_method_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string'],
            'direction' => ['nullable', 'in:asc,desc'],
            'perpage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
