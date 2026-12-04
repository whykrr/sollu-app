<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Sales\Shifts;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class ForceCloseShiftRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'closing_cash' => ['required', 'numeric', 'min:0'],
            'retained_cash' => ['nullable', 'numeric', 'min:0'],
            'deposited_cash' => ['nullable', 'numeric', 'min:0'],
            'closing_note' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
