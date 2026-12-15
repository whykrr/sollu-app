<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\OpeningBalance;

use App\Enums\OpeningBalanceMode;
use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class UpdateStockOpeningBalanceRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE->value));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'outlet_id' => ['required', 'uuid', 'exists:outlets,id'],
            'mode' => ['required', 'string', Rule::in(OpeningBalanceMode::values())],
            'effective_date' => ['nullable', 'date', 'before_or_equal:'.now()->addMinute()->toDateTimeString()],
            'is_draft' => ['nullable', 'boolean'],
            'recalculate_retroactive_cogs' => ['nullable', 'boolean'],
            'retroactive_from_date' => ['nullable', 'required_if:recalculate_retroactive_cogs,true', 'date'],
            'retroactive_to_date' => ['nullable', 'required_if:recalculate_retroactive_cogs,true', 'date', 'after_or_equal:retroactive_from_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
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
