<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\StockOpname;

use Illuminate\Foundation\Http\FormRequest;

class SaveOpnameItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array'],
            'items.*.inventory_item_id' => ['required', 'uuid'],
            'items.*.actual_qty' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.inventory_item_id.uuid' => 'ID barang inventori tidak valid.',
            'items.*.actual_qty.min' => 'Stok fisik tidak boleh negatif.',
        ];
    }
}
