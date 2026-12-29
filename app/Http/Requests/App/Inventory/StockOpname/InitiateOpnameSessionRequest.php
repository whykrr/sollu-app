<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\StockOpname;

use App\Enums\StockOpnameScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InitiateOpnameSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'outlet_id' => ['required', 'uuid'],
            'scope_type' => ['required', 'string', Rule::enum(StockOpnameScope::class)],
            'scope_category_id' => ['nullable', 'uuid', 'required_if:scope_type,category'],
            'is_blind_count' => ['nullable', 'boolean'],
            'auto_freeze_outlet' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array'],
            'items.*.inventory_item_id' => ['required', 'uuid'],
            'items.*.actual_qty' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'outlet_id.required' => 'Outlet wajib dipilih.',
            'scope_type.required' => 'Cakupan barang sesi opname wajib dipilih.',
            'scope_category_id.required_if' => 'Kategori produk wajib dipilih untuk cakupan Per Kategori.',
            'items.*.actual_qty.min' => 'Stok fisik tidak boleh negatif.',
        ];
    }
}
