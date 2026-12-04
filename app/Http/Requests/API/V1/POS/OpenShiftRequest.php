<?php

namespace App\Http\Requests\API\V1\POS;

use Illuminate\Foundation\Http\FormRequest;

class OpenShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'shift_id' => ['nullable', 'string', 'uuid'],
            'user_id' => ['required', 'string', 'uuid'],
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'previous_shift_id' => ['nullable', 'string', 'uuid'],
            'expected_opening_cash' => ['nullable', 'numeric', 'min:0'],
            'opening_note' => ['nullable', 'string', 'max:500'],
            'opened_at' => ['nullable', 'date'],
        ];
    }
}
