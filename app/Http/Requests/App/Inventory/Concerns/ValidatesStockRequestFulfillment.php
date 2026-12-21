<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Inventory\Concerns;

/**
 * Shared validation rules for optional warehouse partial/adjusted fulfillment payloads
 * on both Web and POS API V2 approval endpoints.
 */
trait ValidatesStockRequestFulfillment
{
    /**
     * @return array<string, mixed>
     */
    protected function transferFulfillmentRules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required_with:items', 'uuid'],
            'items.*.qty' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.fulfillment_note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function conversionFulfillmentRules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required_with:items', 'uuid'],
            'items.*.source_qty' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.target_qty' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.fulfillment_note' => ['nullable', 'string', 'max:500'],
            'lines' => ['nullable', 'array'],
            'lines.*.id' => ['required_with:lines', 'uuid'],
            'lines.*.qty' => ['required_with:lines', 'numeric', 'gt:0'],
            'lines.*.fulfillment_note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
