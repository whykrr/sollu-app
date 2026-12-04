<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS;

use Illuminate\Foundation\Http\FormRequest;

class PullSyncV2Request extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cursor' => ['nullable', 'date'],
            'full' => ['nullable', 'boolean'],
            'entities' => ['nullable', 'string', 'max:500'],
            'has_active_shift' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        if ($this->has('full')) {
            $merged['full'] = filter_var($this->input('full'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        if ($this->has('has_active_shift')) {
            $merged['has_active_shift'] = filter_var($this->input('has_active_shift'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        if (! empty($merged)) {
            $this->merge($merged);
        }
    }
}
