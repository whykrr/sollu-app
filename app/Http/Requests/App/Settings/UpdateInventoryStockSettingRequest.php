<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Settings;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;

class UpdateInventoryStockSettingRequest extends BaseInertiaFormRequest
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

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'allow_negative_stock' => ['required', 'boolean'],
        ];
    }
}
