<?php

namespace App\Http\Requests\App\Inventory\Conversion;

use App\Enums\PermissionEnum;
use App\Enums\StockConversionAllocationMethod;
use App\Enums\StockConversionStatus;
use App\Enums\StockConversionType;
use App\Http\Requests\BaseInertiaFormRequest;
use App\Models\Inventory\StockConversion;
use App\Services\App\Inventory\InventorySodService;
use Illuminate\Validation\Rule;

class UpdateStockConversionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        $conversion = $this->route('conversion');
        if ($conversion instanceof StockConversion && $conversion->status === StockConversionStatus::Rejected) {
            return app(InventorySodService::class)->canEditRejectedDocument(
                $user,
                $conversion->created_by,
                PermissionEnum::INVENTORY_CONVERSION_CREATE,
                PermissionEnum::INVENTORY_CONVERSION_UPDATE,
                $conversion->business ?? $user->business,
            );
        }

        return $user->can(PermissionEnum::INVENTORY_CONVERSION_UPDATE->value);
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('conversion_type')) {
            $this->merge(['conversion_type' => StockConversionType::ONE_TO_ONE->value]);
        }
    }

    public function rules(): array
    {
        return [
            'from_outlet_id' => ['required', 'uuid', 'exists:outlets,id'],
            'to_outlet_id' => ['nullable', 'uuid', 'exists:outlets,id'],
            'conversion_type' => ['required', 'string', Rule::enum(StockConversionType::class)],
            'allocation_method' => ['nullable', 'string', Rule::enum(StockConversionAllocationMethod::class)],
            'template_id' => ['nullable', 'uuid', 'exists:stock_conversion_templates,id'],
            'save_as_template' => ['nullable', 'boolean'],
            'template_name' => ['nullable', 'string', 'max:255'],
            'is_draft' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],

            'items' => ['required_if:conversion_type,one_to_one', 'nullable', 'array', 'min:1'],
            'items.*.template_id' => ['nullable', 'uuid', 'exists:stock_conversion_templates,id'],
            'items.*.source_inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'items.*.target_inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'items.*.source_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.target_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.save_as_template' => ['nullable', 'boolean'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],

            'sources' => ['required_unless:conversion_type,one_to_one', 'nullable', 'array', 'min:1'],
            'sources.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'sources.*.qty' => ['required', 'numeric', 'gt:0'],
            'sources.*.notes' => ['nullable', 'string', 'max:500'],

            'targets' => ['required_unless:conversion_type,one_to_one', 'nullable', 'array', 'min:1'],
            'targets.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'targets.*.qty' => ['required', 'numeric', 'gt:0'],
            'targets.*.conversion_factor' => ['nullable', 'numeric', 'gt:0'],
            'targets.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
