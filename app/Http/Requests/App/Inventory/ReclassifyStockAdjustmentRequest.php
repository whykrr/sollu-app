<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class ReclassifyStockAdjustmentRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_LOCK->value));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'adjustment_ids' => ['required', 'array', 'min:1', 'max:200'],
            'adjustment_ids.*' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
