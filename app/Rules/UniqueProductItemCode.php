<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\DB;

class UniqueProductItemCode implements ValidationRule
{
    /**
     * @param  string  $field  'sku' or 'barcode'
     * @param  array<string>|string|null  $ignoreItemIds
     */
    public function __construct(
        protected string $businessId,
        protected string $field = 'sku',
        protected array|string|null $ignoreItemIds = null,
        protected ?string $ignoreProductId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return;
        }

        $otherField = $this->field === 'sku' ? 'barcode' : 'sku';
        $ignoreIds = array_filter((array) ($this->ignoreItemIds ?? []));

        // 1. Check same field uniqueness in product_items
        $sameFieldQuery = DB::table('product_items')
            ->where('business_id', $this->businessId)
            ->whereNull('deleted_at')
            ->where($this->field, $value);

        if (! empty($ignoreIds)) {
            $sameFieldQuery->whereNotIn('id', $ignoreIds);
        }
        if ($this->ignoreProductId) {
            $sameFieldQuery->where(function ($q) {
                $q->whereNull('product_id')->orWhere('product_id', '!=', $this->ignoreProductId);
            });
        }

        if ($sameFieldQuery->exists()) {
            $label = $this->field === 'sku' ? 'Kode SKU' : 'Barcode';
            $fail("{$label} '{$value}' sudah digunakan oleh produk lain.");

            return;
        }

        // 2. Cross-field uniqueness in product_items (SKU cannot equal any Barcode and vice versa)
        $crossFieldQuery = DB::table('product_items')
            ->where('business_id', $this->businessId)
            ->whereNull('deleted_at')
            ->where($otherField, $value);

        if (! empty($ignoreIds)) {
            $crossFieldQuery->whereNotIn('id', $ignoreIds);
        }
        if ($this->ignoreProductId) {
            $crossFieldQuery->where(function ($q) {
                $q->whereNull('product_id')->orWhere('product_id', '!=', $this->ignoreProductId);
            });
        }

        if ($crossFieldQuery->exists()) {
            $currentLabel = $this->field === 'sku' ? 'Kode SKU' : 'Barcode';
            $oppLabel = $otherField === 'sku' ? 'Kode SKU' : 'Barcode';
            $fail("{$currentLabel} '{$value}' tidak boleh sama dengan {$oppLabel} produk lain.");

            return;
        }

        // 3. Also check products.code
        $prodQuery = DB::table('products')
            ->where('business_id', $this->businessId)
            ->whereNull('deleted_at')
            ->where('code', $value);

        if ($this->ignoreProductId) {
            $prodQuery->where('id', '!=', $this->ignoreProductId);
        }

        if ($prodQuery->exists()) {
            $currentLabel = $this->field === 'sku' ? 'Kode SKU' : 'Barcode';
            $fail("{$currentLabel} '{$value}' sudah digunakan oleh produk lain.");
        }
    }

    /**
     * Validate intra-payload duplicates and batch DB uniqueness for Product CRUD requests
     * using at most 2 database queries regardless of variant count.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function validateRequestPayload(
        Validator $validator,
        array $payload,
        string $businessId,
        ?string $ignoreProductId = null
    ): void {
        $entries = [];

        if (isset($payload['code']) && is_scalar($payload['code'])) {
            $entries[] = ['attribute' => 'code', 'field' => 'sku', 'value' => (string) $payload['code']];
        }
        if (isset($payload['barcode']) && is_scalar($payload['barcode'])) {
            $entries[] = ['attribute' => 'barcode', 'field' => 'barcode', 'value' => (string) $payload['barcode']];
        }

        if (! empty($payload['has_variant']) && is_array($payload['variant_combinations'] ?? null)) {
            $skus = [];
            $barcodes = [];

            foreach ($payload['variant_combinations'] as $index => $combo) {
                $sku = isset($combo['sku']) && is_scalar($combo['sku']) && trim((string) $combo['sku']) !== ''
                    ? trim((string) $combo['sku'])
                    : null;
                $barcode = isset($combo['barcode']) && is_scalar($combo['barcode']) && trim((string) $combo['barcode']) !== ''
                    ? trim((string) $combo['barcode'])
                    : null;

                if ($sku !== null) {
                    $entries[] = ['attribute' => "variant_combinations.{$index}.sku", 'field' => 'sku', 'value' => $sku];
                }
                if ($barcode !== null) {
                    $entries[] = ['attribute' => "variant_combinations.{$index}.barcode", 'field' => 'barcode', 'value' => $barcode];
                }

                if ($sku && $barcode && $sku === $barcode) {
                    $validator->errors()->add("variant_combinations.{$index}.barcode", 'Barcode tidak boleh sama dengan Kode SKU pada varian ini.');
                }

                if ($sku) {
                    if (in_array($sku, $skus, true)) {
                        $validator->errors()->add("variant_combinations.{$index}.sku", "Kode SKU '{$sku}' duplikat di antara pilihan varian.");
                    } else {
                        $skus[] = $sku;
                    }
                }

                if ($barcode) {
                    if (in_array($barcode, $barcodes, true)) {
                        $validator->errors()->add("variant_combinations.{$index}.barcode", "Barcode '{$barcode}' duplikat di antara pilihan varian.");
                    } else {
                        $barcodes[] = $barcode;
                    }
                }
            }

            foreach ($payload['variant_combinations'] as $index => $combo) {
                $barcode = isset($combo['barcode']) && is_scalar($combo['barcode']) && trim((string) $combo['barcode']) !== ''
                    ? trim((string) $combo['barcode'])
                    : null;
                if ($barcode && in_array($barcode, $skus, true)) {
                    $validator->errors()->add("variant_combinations.{$index}.barcode", "Barcode '{$barcode}' tidak boleh sama dengan Kode SKU varian lain.");
                }
            }
        }

        static::validateBatch($validator, $businessId, $entries, $ignoreProductId);
    }

    /**
     * Batch-validate SKU and Barcode uniqueness against product_items and products tables.
     *
     * @param  array<int, array{attribute: string, field: 'sku'|'barcode', value: string}>  $entries
     */
    public static function validateBatch(
        Validator $validator,
        string $businessId,
        array $entries,
        ?string $ignoreProductId = null
    ): void {
        $normalizedEntries = [];
        $uniqueValues = [];

        foreach ($entries as $entry) {
            $value = trim($entry['value']);
            if ($value === '') {
                continue;
            }
            $entry['value'] = $value;
            $normalizedEntries[] = $entry;
            $uniqueValues[$value] = true;
        }

        if (empty($normalizedEntries) || $businessId === '') {
            return;
        }

        $lookupValues = array_keys($uniqueValues);

        $itemRows = DB::table('product_items')
            ->where('business_id', $businessId)
            ->whereNull('deleted_at')
            ->when($ignoreProductId, function ($q) use ($ignoreProductId) {
                $q->where(function ($sub) use ($ignoreProductId) {
                    $sub->whereNull('product_id')->orWhere('product_id', '!=', $ignoreProductId);
                });
            })
            ->where(function ($q) use ($lookupValues) {
                $q->whereIn('sku', $lookupValues)->orWhereIn('barcode', $lookupValues);
            })
            ->select(['sku', 'barcode'])
            ->get();

        $existingSkus = [];
        $existingBarcodes = [];
        foreach ($itemRows as $row) {
            if ($row->sku !== null && $row->sku !== '') {
                $existingSkus[$row->sku] = true;
            }
            if ($row->barcode !== null && $row->barcode !== '') {
                $existingBarcodes[$row->barcode] = true;
            }
        }

        $productCodes = DB::table('products')
            ->where('business_id', $businessId)
            ->whereNull('deleted_at')
            ->when($ignoreProductId, fn ($q) => $q->where('id', '!=', $ignoreProductId))
            ->whereIn('code', $lookupValues)
            ->pluck('code')
            ->all();

        $existingProductCodes = array_flip(array_filter($productCodes, fn ($c) => $c !== null && $c !== ''));

        foreach ($normalizedEntries as $entry) {
            $value = $entry['value'];
            $field = $entry['field'];
            $otherField = $field === 'sku' ? 'barcode' : 'sku';
            $currentLabel = $field === 'sku' ? 'Kode SKU' : 'Barcode';
            $oppLabel = $otherField === 'sku' ? 'Kode SKU' : 'Barcode';

            if (($field === 'sku' && isset($existingSkus[$value])) || ($field === 'barcode' && isset($existingBarcodes[$value]))) {
                $validator->errors()->add($entry['attribute'], "{$currentLabel} '{$value}' sudah digunakan oleh produk lain.");

                continue;
            }

            if (($otherField === 'sku' && isset($existingSkus[$value])) || ($otherField === 'barcode' && isset($existingBarcodes[$value]))) {
                $validator->errors()->add($entry['attribute'], "{$currentLabel} '{$value}' tidak boleh sama dengan {$oppLabel} produk lain.");

                continue;
            }

            if (isset($existingProductCodes[$value])) {
                $validator->errors()->add($entry['attribute'], "{$currentLabel} '{$value}' sudah digunakan oleh produk lain.");
            }
        }
    }
}
