<?php

namespace App\Http\Requests\App\Inventory\Purchase;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Support\Facades\Auth;

class StorePurchaseOrderRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return Auth::user()?->can(PermissionEnum::PURCHASE_CREATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'draft_id' => ['nullable', 'uuid'],
            'supplier_id' => ['nullable', 'uuid', 'exists:suppliers,id'],
            'outlet_id' => ['required', 'uuid', 'exists:outlets,id'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'notes' => ['nullable', 'string'],
            'submit_action' => ['nullable', 'string', 'in:draft,submit'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'items.*.uom_id' => ['required', 'uuid', 'exists:uoms,id'],
            'items.*.qty_ordered' => ['required', 'numeric', 'min:0.01'],
            'items.*.purchase_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.conversion_factor' => ['nullable', 'numeric', 'min:0.0001'],
        ];
    }
}
