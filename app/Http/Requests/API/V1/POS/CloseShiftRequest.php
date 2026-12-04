<?php

namespace App\Http\Requests\API\V1\POS;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CloseShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'shift_id' => ['nullable', 'string', 'uuid'],
            'user_id' => ['nullable', 'string', 'uuid'],
            'previous_shift_id' => ['nullable', 'string', 'uuid'],
            'opening_cash' => ['nullable', 'numeric', 'min:0'],
            'expected_opening_cash' => ['nullable', 'numeric', 'min:0'],
            'opening_note' => ['nullable', 'string', 'max:500'],
            'opened_at' => ['nullable', 'date'],
            'closing_cash' => ['required_without:actual_cash', 'nullable', 'numeric', 'min:0'],
            'actual_cash' => ['required_without:closing_cash', 'nullable', 'numeric', 'min:0'],
            'expected_cash' => ['nullable', 'numeric'],
            'total_sales' => ['nullable', 'numeric', 'min:0'],
            'retained_cash' => ['nullable', 'numeric', 'min:0'],
            'deposited_cash' => ['nullable', 'numeric', 'min:0'],
            'closing_note' => ['nullable', 'string', 'max:500'],
            'closed_at' => ['nullable', 'date'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $closingCash = $this->input('closing_cash', $this->input('actual_cash'));
                $retainedCash = $this->input('retained_cash');

                if ($closingCash !== null && $retainedCash !== null) {
                    if ((float) $retainedCash > ((float) $closingCash + 0.0001)) {
                        $validator->errors()->add(
                            'retained_cash',
                            'Saldo kas ditahan tidak boleh melebihi kas aktual di laci.'
                        );
                    }
                }
            },
        ];
    }
}
