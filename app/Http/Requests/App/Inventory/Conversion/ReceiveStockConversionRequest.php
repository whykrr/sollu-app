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
            'items' => ['required_without:lines', 'nullable', 'array', 'min:1'],
            'items.*.id' => ['required', 'uuid', 'exists:stock_conversion_items,id'],
            'items.*.qty_received' => ['required', 'numeric', 'min:0'],
            'items.*.difference_reason' => ['nullable', 'string', 'max:500'],

            'lines' => ['required_without:items', 'nullable', 'array', 'min:1'],
            'lines.*.id' => ['required', 'uuid', 'exists:stock_conversion_lines,id'],
            'lines.*.qty_received' => ['required', 'numeric', 'min:0'],
            'lines.*.difference_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
