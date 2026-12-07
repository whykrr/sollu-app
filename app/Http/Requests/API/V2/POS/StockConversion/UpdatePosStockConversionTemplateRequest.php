<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockConversion;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePosStockConversionTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'actor_id' => ['required', 'uuid'],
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
