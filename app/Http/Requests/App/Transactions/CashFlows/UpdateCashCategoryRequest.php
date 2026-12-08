<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Transactions\CashFlows;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class UpdateCashCategoryRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::CASH_FLOW_CATEGORY_MANAGE->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
