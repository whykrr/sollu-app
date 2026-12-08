<?php

namespace App\Http\Requests\App\Inventory\Conversion;

use App\Enums\PermissionEnum;
use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionType;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class UpdateStockConversionTemplateRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_CONVERSION_UPDATE->value) ?? false;
    }

    public function rules(): array
    {
        $routeTpl = $this->route('template');
        $defaultType = $routeTpl?->template_type?->value ?? $routeTpl?->template_type ?? StockConversionType::ONE_TO_ONE->value;
        $type = $this->input('template_type', $defaultType);

        if ($type === StockConversionType::ONE_TO_ONE->value) {
            return [
                'name' => ['nullable', 'string', 'max:255'],
                'template_type' => ['sometimes', 'required', 'string', Rule::enum(StockConversionType::class)],
                'source_inventory_item_id' => ['sometimes', 'required', 'uuid', 'exists:inventory_items,id'],
                'target_inventory_item_id' => ['sometimes', 'required', 'uuid', 'exists:inventory_items,id', 'different:source_inventory_item_id'],
                'source_qty' => ['sometimes', 'required', 'numeric', 'gt:0'],
                'target_qty' => ['sometimes', 'required', 'numeric', 'gt:0'],
                'is_bidirectional' => ['nullable', 'boolean'],
                'is_active' => ['nullable', 'boolean'],
            ];
        }

        return [
            'name' => ['nullable', 'string', 'max:255'],
            'template_type' => ['sometimes', 'required', 'string', Rule::enum(StockConversionType::class)],
            'allocation_method' => ['nullable', 'string', Rule::enum(StockConversionAllocationMethod::class)],
            'is_active' => ['nullable', 'boolean'],

            'sources' => ['required', 'array', 'min:1'],
            'sources.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'sources.*.qty' => ['required', 'numeric', 'gt:0'],

            'targets' => ['required', 'array', 'min:1'],
            'targets.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'targets.*.qty' => ['required', 'numeric', 'gt:0'],
            'targets.*.conversion_factor' => ['nullable', 'numeric', 'gt:0'],
        ];
    }
}
