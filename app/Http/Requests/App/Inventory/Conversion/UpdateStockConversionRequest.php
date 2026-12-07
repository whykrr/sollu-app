<?php

namespace App\Http\Requests\App\Inventory\Conversion;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class UpdateStockConversionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_CONVERSION_UPDATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'from_outlet_id' => ['required', 'uuid', 'exists:outlets,id'],
            'to_outlet_id' => ['nullable', 'uuid', 'exists:outlets,id'],
            'is_draft' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.template_id' => ['nullable', 'uuid', 'exists:stock_conversion_templates,id'],
            'items.*.source_inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'items.*.target_inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'items.*.source_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.target_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.save_as_template' => ['nullable', 'boolean'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
