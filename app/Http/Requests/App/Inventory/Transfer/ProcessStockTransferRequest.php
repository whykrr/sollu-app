<?php

namespace App\Http\Requests\App\Inventory\Transfer;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Models\Inventory\StockTransfer;

class ProcessStockTransferRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_TRANSFER_RECEIVE->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'uuid', 'exists:stock_transfer_items,id'],
            'items.*.qty_received' => ['required', 'numeric', 'min:0'],
            'items.*.difference_reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $itemsData = $this->input('items', []);
            $transfer = $this->route('transfer');
            if (is_string($transfer)) {
                $transfer = StockTransfer::find($transfer);
            }

            if (! ($transfer instanceof StockTransfer) || empty($itemsData) || ! is_array($itemsData)) {
                return;
            }

            $transferItems = $transfer->items()->pluck('qty', 'id');

            foreach ($itemsData as $index => $item) {
                $transferItemId = $item['id'] ?? null;
                $qtyReceived = (float) ($item['qty_received'] ?? 0);

                if ($transferItemId && isset($transferItems[$transferItemId])) {
                    $maxQty = (float) $transferItems[$transferItemId];
                    if ($qtyReceived > $maxQty) {
                        $validator->errors()->add(
                            "items.{$index}.qty_received",
                            "Jumlah diterima tidak boleh melebihi jumlah yang dikirim ({$maxQty})."
                        );
                    }
                }
            }
        });
    }
}
