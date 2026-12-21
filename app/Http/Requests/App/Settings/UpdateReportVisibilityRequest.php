<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Settings;

use App\Enums\ReportVisibilityKeyEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateReportVisibilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'visibility' => ['required', 'array'],
            'visibility.*' => ['required', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $visibility = $this->input('visibility');
            if (! is_array($visibility)) {
                return;
            }

            $allowedKeys = ReportVisibilityKeyEnum::values();
            foreach (array_keys($visibility) as $key) {
                if (! is_string($key) || ! in_array($key, $allowedKeys, true)) {
                    $validator->errors()->add(
                        "visibility.{$key}",
                        "Kunci tampilan laporan '{$key}' tidak dikenali."
                    );
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'visibility.required' => 'Data pengaturan tampilan laporan wajib diisi.',
            'visibility.array' => 'Format pengaturan tampilan laporan tidak valid.',
            'visibility.*.boolean' => 'Nilai tampilan laporan harus berupa benar atau salah.',
        ];
    }
}
