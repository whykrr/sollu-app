<?php

namespace App\Http\Requests\App\Inventory\Conversion;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class StoreStockConversionTemplateRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_CONVERSION_CREATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'source_inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'target_inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id', 'different:source_inventory_item_id'],
            'source_qty' => ['required', 'numeric', 'gt:0'],
            'target_qty' => ['required', 'numeric', 'gt:0'],
            'is_bidirectional' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
