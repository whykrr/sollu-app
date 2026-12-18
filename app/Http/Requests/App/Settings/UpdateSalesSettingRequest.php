<?php

namespace App\Http\Requests\App\Settings;

use App\Enums\PermissionEnum;
use App\Enums\PosDiscountModeEnum;
use App\Enums\PosIdleLockPolicyEnum;
use App\Enums\RetainedCashPolicyEnum;
use App\Enums\SalesInvoiceTaxModeEnum;
use App\Enums\ShiftModeEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class UpdateSalesSettingRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(PermissionEnum::SETTING_SALES->value);
    }

    public function rules(): array
    {
        $businessId = $this->user()->business_id;

        return [
            'outlet_id' => [
                'required',
                'uuid',
                Rule::exists('outlets', 'id')->where('business_id', $businessId),
            ],
            // POS Settings
            'enable_supervisor_pin' => ['sometimes', 'boolean'],
            'pos_order_types' => ['sometimes', 'array', 'min:1'],
            'pos_order_types.*' => ['string', 'in:walk_in,dine_in,take_away'],
            'retained_cash_policy' => ['sometimes', 'string', Rule::in(RetainedCashPolicyEnum::values())],
            'default_retained_cash_amount' => ['sometimes', 'numeric', 'min:0'],
            'blind_close_shift' => ['sometimes', 'boolean'],
            'pos_discount_mode' => ['sometimes', 'string', Rule::in(PosDiscountModeEnum::values())],
            'enable_split_payment' => ['sometimes', 'boolean'],
            'enable_split_bill' => ['sometimes', 'boolean'],
            'max_split_payments' => ['sometimes', 'nullable', 'integer', 'min:2', 'max:10'],
            'shift_mode' => ['sometimes', 'string', Rule::in(ShiftModeEnum::values())],
            'idle_lock_policy' => ['sometimes', 'string', Rule::in(PosIdleLockPolicyEnum::values())],
            'idle_lock_timeout_minutes' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'require_explicit_payment_method' => ['sometimes', 'boolean'],

            // Sales Invoice Settings (prefix si_* or direct keys inside sales_invoice section)
            'sales_invoice' => ['sometimes', 'array'],
            'sales_invoice.invoice_prefix' => ['sometimes', 'string', 'max:10', 'regex:/^[A-Z0-9\-_]+$/i'],
            'sales_invoice.invoice_number_format' => ['sometimes', 'string', 'max:80'],
            'sales_invoice.invoice_reset_period' => ['sometimes', 'string', 'in:monthly,yearly,never'],
            'sales_invoice.default_due_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'sales_invoice.require_customer' => ['sometimes', 'boolean'],
            'sales_invoice.allow_custom_price' => ['sometimes', 'boolean'],
            'sales_invoice.allow_below_cogs_with_approval' => ['sometimes', 'boolean'],
            'sales_invoice.default_tax_mode' => ['sometimes', 'string', Rule::in(SalesInvoiceTaxModeEnum::values())],
            'sales_invoice.auto_apply_outlet_tax' => ['sometimes', 'boolean'],
            'sales_invoice.require_approval' => ['sometimes', 'boolean'],
            'sales_invoice.approval_threshold_amount' => ['sometimes', 'numeric', 'min:0'],
            'sales_invoice.default_terms_and_conditions' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'sales_invoice.default_bank_info' => ['sometimes', 'nullable', 'string', 'max:1500'],
            'sales_invoice.show_signature_block' => ['sometimes', 'boolean'],
            'sales_invoice.enable_delivery_note' => ['sometimes', 'boolean'],

            // Cash Flow Settings
            'cash_flow' => ['sometimes', 'array'],
            'cash_flow.cash_flow_prefix' => ['sometimes', 'string', 'max:10', 'regex:/^[A-Z0-9\-_]+$/i'],
            'cash_flow.cash_flow_number_format' => ['sometimes', 'string', 'max:80'],
            'cash_flow.sync_shift_cash_logs' => ['sometimes', 'boolean'],
            'cash_flow.sync_shift_deposits' => ['sometimes', 'boolean'],
            'cash_flow.allow_link_to_active_shift' => ['sometimes', 'boolean'],
            'cash_flow.require_attachment' => ['sometimes', 'boolean'],
            'cash_flow.attachment_threshold_amount' => ['sometimes', 'numeric', 'min:0'],
            'cash_flow.require_approval' => ['sometimes', 'boolean'],
            'cash_flow.approval_threshold_amount' => ['sometimes', 'numeric', 'min:0'],
        ];
    }
}
