<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Settings\Subscription;

use App\Enums\PermissionEnum;
use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class SubscribePlanRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(PermissionEnum::BUSINESS_SUBSCRIPTION->value) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'string', 'exists:subscription_plans,id'],
            'use_trial' => ['nullable', 'boolean'],
            'billing_cycle' => [
                Rule::requiredIf(fn () => ! $this->boolean('use_trial')),
                'nullable',
                'in:monthly,yearly',
            ],
            'payment_method' => [
                Rule::requiredIf(fn () => ! $this->boolean('use_trial')),
                'nullable',
                'in:midtrans,manual',
            ],
            'selected_outlet_ids' => ['nullable', 'array'],
            'selected_outlet_ids.*' => ['exists:outlets,id'],
        ];
    }
}
