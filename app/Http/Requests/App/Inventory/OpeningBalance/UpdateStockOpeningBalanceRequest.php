<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\OpeningBalance;

use App\Enums\PermissionEnum;
use App\Http\Requests\App\Inventory\OpeningBalance\Concerns\HasOpeningBalanceRules;
use App\Http\Requests\BaseInertiaFormRequest;

class UpdateStockOpeningBalanceRequest extends BaseInertiaFormRequest
{
    use HasOpeningBalanceRules;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE->value));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->documentPayloadRules();
    }
}
