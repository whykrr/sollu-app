<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockConversion;

use Illuminate\Foundation\Http\FormRequest;

class RejectPosStockConversionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'actor_id' => ['required', 'uuid'],
            'notes' => ['required', 'string', 'max:500'],
            'supervisor_id' => ['nullable', 'uuid'],
            'supervisor_pin' => ['nullable', 'string', 'max:12'],
        ];
    }
}
