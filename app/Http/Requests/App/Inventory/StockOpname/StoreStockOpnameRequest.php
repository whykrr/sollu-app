<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\StockOpname;

use Illuminate\Foundation\Http\FormRequest;

class StoreStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'outlet_id' => ['required', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_blind_count' => ['nullable', 'boolean'],
            'opname_mode' => ['nullable', 'string', 'in:quick,managed'],
            'draft_id' => ['nullable', 'uuid'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_item_id' => ['required', 'uuid'],
            'items.*.system_qty' => ['nullable', 'numeric'],
            'items.*.actual_qty' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'outlet_id.required' => 'Outlet wajib dipilih.',
            'items.required' => 'Minimal 1 barang harus dimasukkan untuk opname.',
            'items.min' => 'Minimal 1 barang harus dimasukkan untuk opname.',
            'items.*.inventory_item_id.uuid' => 'ID barang inventori tidak valid.',
            'items.*.actual_qty.min' => 'Stok fisik tidak boleh negatif.',
        ];
    }
}
