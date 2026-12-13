<?php

namespace App\Http\Requests\App\Reports;

use App\Enums\DatePresetEnum;
use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class GetSalesReportRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::REPORT_SALES->value)
            || $this->user()?->is_root_user;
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
            'tab' => ['nullable', 'string', Rule::in(['daily', 'payment'])],
            'sort' => ['nullable', 'string', Rule::in([
                'date',
                'gross_sales',
                'total_discount',
                'total_tax',
                'net_sales',
                'transaction_count',
                'payment_name',
                'total_transactions',
                'total_revenue',
            ])],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'perpage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
