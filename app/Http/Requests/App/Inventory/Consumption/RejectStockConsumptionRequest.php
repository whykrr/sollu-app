<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\Consumption;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class RejectStockConsumptionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_CONSUMPTION_VALIDATE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
