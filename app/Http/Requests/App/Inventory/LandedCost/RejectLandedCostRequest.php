<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\LandedCost;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class RejectLandedCostRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::PURCHASE_LANDED_COST_VALIDATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
