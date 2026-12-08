<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockConversion;

use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePosStockConversionTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('template_type')) {
            $this->merge(['template_type' => StockConversionType::ONE_TO_ONE->value]);
        }
    }

    public function rules(): array
    {
        return [
            'actor_id' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:255'],
            'template_type' => ['required', 'string', Rule::enum(StockConversionType::class)],
            'allocation_method' => ['nullable', 'string', Rule::enum(StockConversionAllocationMethod::class)],

            'source_inventory_item_id' => ['required_if:template_type,one_to_one', 'nullable', 'uuid', 'exists:inventory_items,id'],
            'target_inventory_item_id' => ['required_if:template_type,one_to_one', 'nullable', 'uuid', 'exists:inventory_items,id', 'different:source_inventory_item_id'],
            'source_qty' => ['required_if:template_type,one_to_one', 'nullable', 'numeric', 'gt:0'],
            'target_qty' => ['required_if:template_type,one_to_one', 'nullable', 'numeric', 'gt:0'],
            'is_bidirectional' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],

            'sources' => ['required_unless:template_type,one_to_one', 'nullable', 'array', 'min:1'],
            'sources.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'sources.*.qty' => ['required', 'numeric', 'gt:0'],

            'targets' => ['required_unless:template_type,one_to_one', 'nullable', 'array', 'min:1'],
            'targets.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'targets.*.qty' => ['required', 'numeric', 'gt:0'],
            'targets.*.conversion_factor' => ['nullable', 'numeric', 'gt:0'],
        ];
    }
}
