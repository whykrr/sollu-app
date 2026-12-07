<?php

namespace App\Http\Requests\App\Inventory\Conversion;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class ReceiveStockConversionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_CONVERSION_RECEIVE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'uuid', 'exists:stock_conversion_items,id'],
            'items.*.qty_received' => ['required', 'numeric', 'min:0'],
            'items.*.difference_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
