<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockAdjustment;

use App\Enums\AdjustmentReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePosStockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'id' => ['nullable', 'uuid'],
            'draft_id' => ['nullable', 'uuid'],
            'actor_id' => ['required', 'uuid'],
            'occurred_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_draft' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id', 'distinct'],
            'items.*.reason' => ['required', 'string', Rule::in(AdjustmentReason::manualValues())],
            'items.*.qty_change' => ['required', 'numeric', 'not_in:0'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
        ];
    }
}
