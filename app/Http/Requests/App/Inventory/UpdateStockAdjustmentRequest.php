<?php

namespace App\Http\Requests\App\Inventory;

use App\Enums\AdjustmentReason;
use App\Enums\AdjustmentStatus;
use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Models\Inventory\StockAdjustment;
use App\Services\App\Inventory\InventorySodService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class UpdateStockAdjustmentRequest extends BaseInertiaFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }

        $adjustment = $this->route('stock_adjustment');
        if ($adjustment instanceof StockAdjustment && $adjustment->status === AdjustmentStatus::Rejected) {
            return app(InventorySodService::class)->canEditRejectedDocument(
                $user,
                $adjustment->created_by,
                PermissionEnum::INVENTORY_ADJUST_CREATE,
                PermissionEnum::INVENTORY_ADJUST_UPDATE,
                $user->business,
            );
        }

        return $user->can(PermissionEnum::INVENTORY_ADJUST_UPDATE->value);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'outlet_id' => ['required', 'uuid', 'exists:outlets,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_draft' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id', 'distinct'],
            'items.*.reason' => ['required', 'string', Rule::in(AdjustmentReason::manualValues())],
            'items.*.qty_change' => ['required', 'numeric', 'not_in:0'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.min' => 'Minimal 1 item harus ditambahkan.',
            'items.*.reason.required' => 'Alasan penyesuaian per item wajib dipilih.',
            'items.*.reason.in' => 'Alasan penyesuaian tidak valid.',
            'items.*.qty_change.not_in' => 'Jumlah perubahan tidak boleh nol.',
            'items.*.inventory_item_id.distinct' => 'Item tidak boleh duplikat dalam satu dokumen.',
            'items.*.unit_cost.numeric' => 'Cost harus berupa angka.',
            'items.*.unit_cost.min' => 'Cost tidak boleh bernilai negatif.',
        ];
    }
}
