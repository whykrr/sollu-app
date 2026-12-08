<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockConversion;

use Illuminate\Foundation\Http\FormRequest;

class ReceivePosStockConversionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'actor_id' => ['required', 'uuid'],
            'supervisor_id' => ['nullable', 'uuid'],
            'supervisor_pin' => ['nullable', 'string', 'max:12'],

            'items' => ['required_without:lines', 'nullable', 'array', 'min:1'],
            'items.*.id' => ['required', 'uuid', 'exists:stock_conversion_items,id'],
            'items.*.qty_received' => ['required', 'numeric', 'min:0'],
            'items.*.difference_reason' => ['nullable', 'string', 'max:500'],

            'lines' => ['required_without:items', 'nullable', 'array', 'min:1'],
            'lines.*.id' => ['required', 'uuid', 'exists:stock_conversion_lines,id'],
            'lines.*.qty_received' => ['required', 'numeric', 'min:0'],
            'lines.*.difference_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
