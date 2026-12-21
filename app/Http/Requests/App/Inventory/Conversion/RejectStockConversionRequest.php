<?php

namespace App\Http\Requests\App\Inventory\Conversion;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Services\App\Inventory\InterOutletWorkflowPolicy;
use App\Services\App\Inventory\InventorySodService;

class RejectStockConversionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $sodEnabled = app(InventorySodService::class)->isSupervisionEnabledFor($user->business, 'stock_conversion');

        return app(InterOutletWorkflowPolicy::class)->hasValidationPermission(
            $user,
            $sodEnabled,
            PermissionEnum::INVENTORY_CONVERSION_VALIDATE,
            PermissionEnum::INVENTORY_CONVERSION_UPDATE,
        );
    }

    public function rules(): array
    {
        return [
            'notes' => ['required', 'string', 'max:1000'],
        ];
    }
}
