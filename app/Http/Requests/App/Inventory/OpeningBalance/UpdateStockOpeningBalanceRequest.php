<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\OpeningBalance;

use App\Enums\OpeningBalanceStatus;
use App\Enums\PermissionEnum;
use App\Http\Requests\App\Inventory\OpeningBalance\Concerns\HasOpeningBalanceRules;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Models\Inventory\StockOpeningBalance;
use App\Services\App\Inventory\InventorySodService;

class UpdateStockOpeningBalanceRequest extends BaseInertiaFormRequest
{
    use HasOpeningBalanceRules;

    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $doc = $this->route('openingBalance');
        if ($doc instanceof StockOpeningBalance && $doc->status === OpeningBalanceStatus::Rejected) {
            return app(InventorySodService::class)->canEditRejectedDocument(
                $user,
                $doc->created_by,
                PermissionEnum::INVENTORY_OPENING_BALANCE_CREATE,
                PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE,
                $doc->business ?? $user->business,
            );
        }

        return $user->is_root_user || $user->can(PermissionEnum::INVENTORY_OPENING_BALANCE_UPDATE->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->documentPayloadRules();
    }
}
