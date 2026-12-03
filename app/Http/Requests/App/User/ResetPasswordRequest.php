<?php

declare(strict_types=1);

namespace App\Http\Requests\App\User;

use App\Http\Requests\BaseInertiaFormRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * @property string $token
 * @property string $email
 * @property string $password
 * @property string $password_confirmation
 */
class ResetPasswordRequest extends BaseInertiaFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'email' => [
                'required',
                'email',
                Rule::exists('users', 'email')->whereNull('deleted_at'),
            ],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }
}
