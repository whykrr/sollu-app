<?php

declare(strict_types=1);

namespace App\Http\Requests\API\V2\POS\StockConversion;

use App\Http\Requests\App\Inventory\Concerns\ValidatesStockRequestFulfillment;
use Illuminate\Foundation\Http\FormRequest;

class ApprovePosStockConversionRequest extends FormRequest
{
    use ValidatesStockRequestFulfillment;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return array_merge([
            'actor_id' => ['required', 'uuid'],
            'supervisor_id' => ['nullable', 'uuid'],
            'supervisor_pin' => ['nullable', 'string', 'max:12'],
        ], $this->conversionFulfillmentRules());
    }
}
