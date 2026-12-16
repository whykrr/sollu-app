<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\Consumption;

use App\Enums\PermissionEnum;
use App\Enums\StockConsumptionCategory;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class StoreStockConsumptionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_CONSUMPTION_CREATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'draft_id' => ['nullable', 'uuid'],
            'outlet_id' => ['required', 'uuid'],
            'consumption_date' => ['nullable', 'date'],
            'category' => ['required', Rule::in(StockConsumptionCategory::values())],
            'recipient_name' => ['nullable', 'string', 'max:150'],
            'department_name' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_draft' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid'],
            'items.*.qty' => ['required', 'numeric', 'min:0.0001'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
