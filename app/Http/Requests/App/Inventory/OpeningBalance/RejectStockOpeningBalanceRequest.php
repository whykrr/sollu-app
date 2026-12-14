<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\OpeningBalance;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class RejectStockOpeningBalanceRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_VALIDATE->value));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
