<?php

namespace App\Http\Requests\App\Inventory\Conversion;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class VoidStockConversionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->can(PermissionEnum::INVENTORY_CONVERSION_DELETE->value) ?? false)
            || ($this->user()?->can(PermissionEnum::INVENTORY_CONVERSION_VALIDATE->value) ?? false);
    }

    public function rules(): array
    {
        return [
            'void_reason' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
