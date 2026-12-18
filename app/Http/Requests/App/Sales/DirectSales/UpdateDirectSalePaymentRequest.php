<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Sales\DirectSales;

use App\Enums\PermissionEnum;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDirectSalePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        return (bool) ($user->is_root_user
            || $user->can(PermissionEnum::TRANSACTION_VALIDATION_SUPERVISION->value)
            || $user->can(PermissionEnum::TRANSACTION_VOID->value));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.payment_method_id' => ['required', 'uuid'],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.change_amount' => ['nullable', 'numeric', 'min:0'],
            'payments.*.payment_reference' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan koreksi metode pembayaran wajib diisi.',
            'reason.min' => 'Alasan koreksi minimal 3 karakter.',
            'payments.required' => 'Minimal satu metode pembayaran harus dipilih.',
            'payments.*.payment_method_id.required' => 'Metode pembayaran wajib dipilih.',
            'payments.*.amount.gt' => 'Nominal pembayaran harus lebih besar dari 0.',
        ];
    }
}
