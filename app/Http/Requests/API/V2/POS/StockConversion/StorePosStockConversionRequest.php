<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockConversion;

use Illuminate\Foundation\Http\FormRequest;

class StorePosStockConversionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'id' => ['nullable', 'uuid'],
            'actor_id' => ['required', 'uuid'],
            'to_outlet_id' => ['nullable', 'uuid', 'exists:outlets,id'],
            'occurred_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_draft' => ['nullable', 'boolean'],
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
