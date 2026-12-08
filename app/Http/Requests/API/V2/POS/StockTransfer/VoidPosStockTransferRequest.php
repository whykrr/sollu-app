<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockTransfer;

use Illuminate\Foundation\Http\FormRequest;

class VoidPosStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'actor_id' => ['required', 'uuid'],
            'reason' => ['required_without:void_reason', 'nullable', 'string', 'max:500'],
            'void_reason' => ['required_without:reason', 'nullable', 'string', 'max:500'],
            'supervisor_id' => ['nullable', 'uuid'],
            'supervisor_pin' => ['nullable', 'string', 'max:12'],
        ];
    }
}
