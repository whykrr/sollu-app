<?php

namespace App\Http\Requests\App\Inventory\Transfer;

use App\Enums\PermissionEnum;
use App\Enums\StockTransferStatus;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Models\Inventory\StockTransfer;
use App\Services\App\Inventory\InventorySodService;
use Illuminate\Validation\Rule;

class UpdateStockTransferRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $transfer = $this->route('transfer');
        if ($transfer instanceof StockTransfer && $transfer->status === StockTransferStatus::Rejected) {
            return app(InventorySodService::class)->canEditRejectedDocument(
                $user,
                $transfer->requested_by,
                PermissionEnum::INVENTORY_TRANSFER_CREATE,
                PermissionEnum::INVENTORY_TRANSFER_UPDATE,
                $transfer->business ?? $user->business,
            );
        }

        return $user->can(PermissionEnum::INVENTORY_TRANSFER_UPDATE->value);
    }

    public function rules(): array
    {
        return [
            'from_outlet_id' => ['required', 'uuid', 'exists:outlets,id'],
            'to_outlet_id' => ['required', 'uuid', 'exists:outlets,id', 'different:from_outlet_id'],
            'submit_action' => ['nullable', 'string', Rule::in(['draft', 'submit'])],
            'is_draft' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id', 'distinct'],
            'items.*.qty' => ['required', 'numeric', 'min:0.01'],
        ];
    }
}
