<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Sales\DirectSales;

use App\Enums\PermissionEnum;
use App\Enums\TransactionStatus;
use App\Enums\TransactionTypeEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class GetDirectSaleRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return Auth::user()?->can(PermissionEnum::TRANSACTION_VIEW->value) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', 'string', Rule::in([
                TransactionTypeEnum::WalkIn->value,
                TransactionTypeEnum::DineIn->value,
                TransactionTypeEnum::TakeAway->value,
            ])],
            'status' => ['nullable', 'string', Rule::in([
                TransactionStatus::Completed->value,
                TransactionStatus::Void->value,
                TransactionStatus::Cancelled->value,
            ])],
            'outlet' => ['nullable', 'string'],
            'outlet_id' => ['nullable', 'uuid', 'exists:outlets,id'],
            'preset' => ['nullable', 'string'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'sort' => ['nullable', 'string'],
            'direction' => ['nullable', 'in:asc,desc'],
            'perpage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
