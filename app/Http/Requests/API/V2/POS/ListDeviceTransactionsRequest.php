<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS;

use Illuminate\Foundation\Http\FormRequest;

class ListDeviceTransactionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'channel' => ['nullable', 'string', 'in:pos,direct,invoice,wholesale'],
            'payment_method_id' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'in:all,paid,void'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
