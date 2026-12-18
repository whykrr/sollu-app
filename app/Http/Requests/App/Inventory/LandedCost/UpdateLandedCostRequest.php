<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\LandedCost;

use App\Enums\LandedCostAllocationMethod;
use App\Enums\LandedCostChargeType;
use App\Enums\LandedCostStatus;
use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Models\Business;
use App\Models\Inventory\LandedCost;
use App\Services\App\Inventory\InventorySodService;
use Illuminate\Validation\Rule;

class UpdateLandedCostRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $routeVal = $this->route('landedCost');
        $model = $routeVal instanceof LandedCost
            ? $routeVal
            : ($routeVal ? LandedCost::query()->where('business_id', $user->business_id)->find($routeVal) : null);

        if ($model && $model->status === LandedCostStatus::Rejected) {
            return app(InventorySodService::class)->canEditRejectedDocument(
                $user,
                $model->created_by,
                PermissionEnum::PURCHASE_LANDED_COST_CREATE,
                PermissionEnum::PURCHASE_LANDED_COST_UPDATE,
                Business::findCached((string) $user->business_id) ?? $user->business,
            );
        }

        return $user->can(PermissionEnum::PURCHASE_LANDED_COST_UPDATE->value);
    }

    public function rules(): array
    {
        return [
            'outlet_id' => ['nullable', 'uuid'],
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
