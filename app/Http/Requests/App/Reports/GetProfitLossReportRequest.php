<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Reports;

use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Enums\SalesChannelEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class GetProfitLossReportRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::REPORT_PROFIT_LOSS->value)
            || ($this->user()?->is_root_user ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'period' => ['nullable', 'string', Rule::enum(DatePresetEnum::class)],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'outlet' => ['nullable', 'string', 'uuid'],
            'channel' => ['nullable', 'string', Rule::in([
                SalesChannelEnum::POS->value,
                SalesChannelEnum::Wholesale->value,
            ])],
            'include_cash_flow' => ['nullable', Rule::in([true, false, 0, 1, '0', '1', 'true', 'false'])],
            'tab' => ['nullable', 'string', Rule::in(['statement', 'daily', 'category'])],
            'sort' => ['nullable', 'string', Rule::in([
                'date',
                'net_sales',
                'total_operating_revenue',
                'cogs_amount',
                'gross_profit',
                'operating_expenses',
                'net_profit',
                'category_name',
                'total_qty',
                'total_sales',
                'total_cogs',
                'gross_profit_margin_pct',
            ])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'perpage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
