<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockTransfer;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePosStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'actor_id' => ['required', 'uuid'],
            'from_outlet_id' => ['nullable', 'uuid', 'exists:outlets,id'],
            'to_outlet_id' => ['nullable', 'uuid', 'exists:outlets,id'],
            'submit_action' => ['nullable', 'string', Rule::in(['draft', 'submit'])],
            'is_draft' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id', 'distinct'],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
        ];
    }
}
