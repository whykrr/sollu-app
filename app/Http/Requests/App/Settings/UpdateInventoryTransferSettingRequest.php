<?php

namespace App\Http\Requests\App\Settings;

use App\Enums\PermissionEnum;
use App\Enums\StockTransferMode;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class UpdateInventoryTransferSettingRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        return (bool) $user->is_root_user
            || $user->can(PermissionEnum::BUSINESS_VIEW->value)
            || $user->can('business.update')
            || $user->can('business.*')
            || $user->can(PermissionEnum::SETTING_AUDIT->value);
    }

    public function rules(): array
    {
        return [
            'transfer_mode' => ['required', 'string', Rule::enum(StockTransferMode::class)],
            'show_hpp' => ['nullable', 'boolean'],
            'allow_stock_request' => ['nullable', 'boolean'],
            'allow_partial_fulfillment' => ['nullable', 'boolean'],
        ];
    }
}
