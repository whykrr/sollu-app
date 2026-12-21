<?php

namespace App\Http\Requests\App\Inventory\Conversion;

use App\Enums\PermissionEnum;
use App\Enums\StockConversionMode;
use App\Enums\StockConversionStatus;
use App\Enums\StockConversionType;
use App\Enums\StockInitiationType;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class IndexStockConversionRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::INVENTORY_CONVERSION_VIEW->value) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::enum(StockConversionStatus::class)],
            'conversion_kind' => ['nullable', 'string', Rule::enum(StockConversionType::class)],
            'conversion_mode' => ['nullable', 'string', Rule::enum(StockConversionMode::class)],
            'initiation_type' => ['nullable', 'string', Rule::enum(StockInitiationType::class)],
            'scope' => ['nullable', 'string', Rule::in(['intra', 'cross_outlet'])],
            'conversion_type' => ['nullable', 'string', Rule::in(['all', 'intra', 'incoming', 'outgoing', 'incoming_requests'])],
            'outlet_id' => ['nullable', 'uuid'],
            'preset' => ['nullable', 'string'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'sort' => ['nullable', 'string'],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
