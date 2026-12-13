<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Reports;

use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Enums\SalesChannelEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class ExportProfitLossReportRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user?->is_root_user) {
            return true;
        }

        return ($user?->can(PermissionEnum::REPORT_PROFIT_LOSS->value) ?? false)
            && ($user?->can(PermissionEnum::REPORT_EXPORT->value) ?? false);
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
        ];
    }
}
