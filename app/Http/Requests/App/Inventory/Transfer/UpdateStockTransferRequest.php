<?php

namespace App\Http\Requests\App\Inventory\Transfer;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class UpdateStockTransferRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_TRANSFER_UPDATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'from_outlet_id' => ['required', 'uuid', 'exists:outlets,id'],
            'to_outlet_id' => ['required', 'uuid', 'exists:outlets,id', 'different:from_outlet_id'],
            'submit_action' => ['nullable', 'string', Rule::in(['draft', 'submit'])],
            'is_draft' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id', 'distinct'],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
        ];
    }
}
