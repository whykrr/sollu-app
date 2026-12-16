<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\LandedCost;

use App\Enums\LandedCostAllocationMethod;
use App\Enums\LandedCostChargeType;
use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class StoreLandedCostRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::PURCHASE_LANDED_COST_CREATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'draft_id' => ['nullable', 'uuid'],
            'outlet_id' => ['required', 'uuid'],
            'effective_date' => ['nullable', 'date'],
            'allocation_method' => ['required', Rule::in(LandedCostAllocationMethod::values())],
            'vendor_name' => ['nullable', 'string', 'max:150'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_draft' => ['nullable', 'boolean'],
            'goods_receipt_ids' => ['required', 'array', 'min:1'],
            'goods_receipt_ids.*' => ['required', 'uuid'],
            'charges' => ['required', 'array', 'min:1'],
            'charges.*.charge_type' => ['required', Rule::in(LandedCostChargeType::values())],
            'charges.*.description' => ['required', 'string', 'max:200'],
            'charges.*.amount' => ['required', 'numeric', 'min:0.01'],
            'manual_allocations' => ['nullable', 'array'],
        ];
    }
}
