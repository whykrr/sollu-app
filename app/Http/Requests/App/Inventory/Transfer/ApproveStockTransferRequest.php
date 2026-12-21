<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\Transfer;

use App\Enums\PermissionEnum;
use App\Http\Requests\App\Inventory\Concerns\ValidatesStockRequestFulfillment;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Services\App\Inventory\InterOutletWorkflowPolicy;
use App\Services\App\Inventory\InventorySodService;

class ApproveStockTransferRequest extends BaseInertiaFormRequest
{
    use ValidatesStockRequestFulfillment;

    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $business = $user->relationLoaded('business') ? $user->business : $user->business;
        $sodEnabled = app(InventorySodService::class)->isSupervisionEnabledFor($business, 'stock_transfer_approval');

        return app(InterOutletWorkflowPolicy::class)->hasValidationPermission(
            $user,
            $sodEnabled,
            PermissionEnum::INVENTORY_TRANSFER_VALIDATE,
            PermissionEnum::INVENTORY_TRANSFER_UPDATE,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->transferFulfillmentRules();
    }
}
