<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\OpeningBalance\Concerns;

use App\Enums\OpeningBalanceMode;
use Illuminate\Validation\Rule;

trait HasOpeningBalanceRules
{
    /**
     * @return array<string, mixed>
     */
    protected function baseHeaderRules(): array
    {
        return [
            'draft_id' => ['nullable', 'uuid'],
            'outlet_id' => ['required', 'uuid', 'exists:outlets,id'],
            'mode' => ['required', 'string', Rule::in(OpeningBalanceMode::values())],
            'effective_date' => ['nullable', 'date', 'before_or_equal:'.now()->addMinute()->toDateTimeString()],
            'is_draft' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function documentPayloadRules(): array
    {
        return [
            ...$this->baseHeaderRules(),
            'recalculate_retroactive_cogs' => ['nullable', 'boolean'],
            'retroactive_from_date' => ['nullable', 'required_if:recalculate_retroactive_cogs,true', 'date'],
            'retroactive_to_date' => ['nullable', 'required_if:recalculate_retroactive_cogs,true', 'date', 'after_or_equal:retroactive_from_date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'items.*.input_mode' => ['required', 'string', Rule::in(['target', 'delta', 'cost_only'])],
            'items.*.target_qty' => ['nullable', 'numeric', 'min:0'],
            'items.*.qty_delta' => ['nullable', 'numeric'],
            'items.*.new_average_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
