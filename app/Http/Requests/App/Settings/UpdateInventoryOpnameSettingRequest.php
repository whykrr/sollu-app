<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Settings;

use App\Enums\PermissionEnum;
use App\Enums\StockOpnameMode;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Validation\Rule;

class UpdateInventoryOpnameSettingRequest extends BaseInertiaFormRequest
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
            'mode' => ['required', 'string', Rule::enum(StockOpnameMode::class)],
            'default_blind_count' => ['nullable', 'boolean'],
            'default_auto_freeze' => ['nullable', 'boolean'],
            'show_hpp' => ['nullable', 'boolean'],
        ];
    }
}
