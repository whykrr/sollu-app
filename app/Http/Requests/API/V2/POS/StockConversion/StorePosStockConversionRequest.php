<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockConversion;

use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionType;
use App\Enums\StockInitiationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePosStockConversionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('conversion_type')) {
            $this->merge(['conversion_type' => StockConversionType::ONE_TO_ONE->value]);
        }
    }

    public function rules(): array
    {
        return [
            'id' => ['nullable', 'uuid'],
            'draft_id' => ['nullable', 'uuid'],
            'actor_id' => ['required', 'uuid'],
            'initiation_type' => ['nullable', 'string', Rule::enum(StockInitiationType::class)],
            'from_outlet_id' => ['nullable', 'uuid', 'exists:outlets,id'],
            'to_outlet_id' => ['nullable', 'uuid', 'exists:outlets,id'],
            'conversion_type' => ['required', 'string', Rule::enum(StockConversionType::class)],
            'allocation_method' => ['nullable', 'string', Rule::enum(StockConversionAllocationMethod::class)],
            'template_id' => ['nullable', 'uuid', 'exists:stock_conversion_templates,id'],
            'save_as_template' => ['nullable', 'boolean'],
            'template_name' => ['nullable', 'string', 'max:255'],
            'occurred_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_draft' => ['nullable', 'boolean'],

            'items' => ['required_if:conversion_type,one_to_one', 'nullable', 'array', 'min:1'],
            'items.*.template_id' => ['nullable', 'uuid', 'exists:stock_conversion_templates,id'],
            'items.*.source_inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'items.*.target_inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'items.*.source_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.target_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.save_as_template' => ['nullable', 'boolean'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],

            'sources' => ['required_unless:conversion_type,one_to_one', 'nullable', 'array', 'min:1'],
            'sources.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'sources.*.qty' => ['required', 'numeric', 'gt:0'],
            'sources.*.notes' => ['nullable', 'string', 'max:500'],

            'targets' => ['required_unless:conversion_type,one_to_one', 'nullable', 'array', 'min:1'],
            'targets.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'targets.*.qty' => ['required', 'numeric', 'gt:0'],
            'targets.*.conversion_factor' => ['nullable', 'numeric', 'gt:0'],
            'targets.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
