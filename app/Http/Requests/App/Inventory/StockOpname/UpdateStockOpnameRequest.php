<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\StockOpname;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_final' => ['nullable', 'boolean'],
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required_with:items', 'uuid'],
            'items.*.system_qty' => ['nullable', 'numeric'],
            'items.*.actual_qty' => ['required_with:items', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.min' => 'Minimal 1 barang harus dimuat untuk opname.',
            'items.*.inventory_item_id.uuid' => 'ID barang inventori tidak valid.',
            'items.*.actual_qty.required_with' => 'Stok fisik wajib diisi untuk semua item.',
            'items.*.actual_qty.min' => 'Stok fisik tidak boleh negatif.',
        ];
    }
}
