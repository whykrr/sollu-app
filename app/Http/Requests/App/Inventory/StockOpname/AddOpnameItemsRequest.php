<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\StockOpname;

use Illuminate\Foundation\Http\FormRequest;

class AddOpnameItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'inventory_item_ids' => ['required', 'array', 'min:1', 'max:500'],
            'inventory_item_ids.*' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'inventory_item_ids.required' => 'Pilih minimal 1 barang untuk ditambahkan.',
            'inventory_item_ids.min' => 'Pilih minimal 1 barang untuk ditambahkan.',
        ];
    }
}
