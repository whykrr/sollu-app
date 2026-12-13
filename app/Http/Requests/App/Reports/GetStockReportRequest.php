<?php

namespace App\Http\Requests\App\Reports;

use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class GetStockReportRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::REPORT_INVENTORY->value)
            || $this->user()?->is_root_user;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'period' => ['nullable', 'string', Rule::enum(DatePresetEnum::class)],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'outlet' => ['nullable', 'string', 'uuid'],
            'sort' => ['nullable', 'string', Rule::in([
                'item_name',
                'item_type',
                'starting_stock',
                'stock_in',
                'stock_out',
                'closing_stock',
                'closing_asset_value',
            ])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'perpage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
