<?php

declare(strict_types=1);

namespace App\Services\App\SalesInvoice;

use App\Enums\SalesInvoiceTaxModeEnum;
use App\Models\Outlet;

class SalesInvoiceSettingResolver
{
    /**
     * Request-level memoized cache keyed by outlet UUID.
     *
     * @var array<string, array<string, mixed>>
     */
    protected static array $cache = [];

    public static function clearCache(?string $outletId = null): void
    {
        if ($outletId !== null) {
            unset(static::$cache[$outletId]);

            return;
        }

        static::$cache = [];
    }

    /**
     * Resolve effective Sales Invoice settings for an outlet in a single query.
     *
     * @return array{
     *   invoice_prefix: string,
     *   invoice_number_format: string,
     *   invoice_reset_period: string,
     *   default_due_days: int,
     *   require_customer: bool,
     *   allow_negative_stock: bool,
     *   allow_custom_price: bool,
     *   allow_below_cogs_with_approval: bool,
     *   default_tax_mode: string,
     *   auto_apply_outlet_tax: bool,
     *   default_tax_rate: float,
     *   require_approval: bool,
     *   approval_threshold_amount: float,
     *   default_terms_and_conditions: string,
     *   default_bank_info: string,
     *   show_signature_block: bool,
     *   enable_delivery_note: bool
     * }
     */
    public function resolve(Outlet $outlet): array
    {
        if (isset(static::$cache[$outlet->id])) {
            $cached = static::$cache[$outlet->id];
            $cached['allow_negative_stock'] = $outlet->isNegativeStockAllowed();

            return $cached;
        }

        $defaults = [
            'invoice_prefix' => 'INV',
            'invoice_number_format' => '{PREFIX}/{YYYY}/{MM}/{OUTLET}/{SEQ:4}',
            'invoice_reset_period' => 'monthly',
            'default_due_days' => 14,
            'require_customer' => true,
            'allow_negative_stock' => $outlet->isNegativeStockAllowed(),
            'allow_custom_price' => true,
            'allow_below_cogs_with_approval' => true,
            'default_tax_mode' => SalesInvoiceTaxModeEnum::Exclusive->value,
            'auto_apply_outlet_tax' => true,
            'default_tax_rate' => 0.0,
            'require_approval' => false,
            'approval_threshold_amount' => 0.0,
            'default_terms_and_conditions' => "1. Pembayaran dilakukan sesuai tanggal jatuh tempo yang tertera pada faktur.\n2. Pembayaran via transfer ditujukan ke rekening resmi yang tertera.\n3. Barang yang sudah diterima dalam kondisi baik tidak dapat dikembalikan tanpa persetujuan tertulis.",
            'default_bank_info' => '',
            'show_signature_block' => true,
            'enable_delivery_note' => true,
        ];

        $settings = $outlet->relationLoaded('settings')
            ? $outlet->settings->whereIn('category', ['sales_invoice', 'financial'])
            : $outlet->settings()
                ->whereIn('category', ['sales_invoice', 'financial'])
                ->get(['category', 'key', 'value']);

        $booleanKeys = [
            'require_customer',
            'allow_custom_price',
            'allow_below_cogs_with_approval',
            'auto_apply_outlet_tax',
            'require_approval',
            'show_signature_block',
            'enable_delivery_note',
        ];

        foreach ($settings as $setting) {
            if ($setting->category === 'financial' && $setting->key === 'tax') {
                $defaults['default_tax_rate'] = max(0.0, (float) $setting->value);

                continue;
            }

            if ($setting->category !== 'sales_invoice' || $setting->key === 'allow_negative_stock') {
                continue;
            }

            if (in_array($setting->key, $booleanKeys, true)) {
                $defaults[$setting->key] = filter_var($setting->value, FILTER_VALIDATE_BOOLEAN);
            } elseif ($setting->key === 'default_due_days') {
                $defaults['default_due_days'] = max(0, (int) $setting->value);
            } elseif ($setting->key === 'approval_threshold_amount') {
                $defaults['approval_threshold_amount'] = max(0.0, (float) $setting->value);
            } elseif ($setting->key === 'default_tax_mode') {
                $val = (string) $setting->value;
                $defaults['default_tax_mode'] = in_array($val, SalesInvoiceTaxModeEnum::values(), true)
                    ? $val
                    : SalesInvoiceTaxModeEnum::Exclusive->value;
            } elseif ($setting->key === 'invoice_reset_period') {
                $val = (string) $setting->value;
                $defaults['invoice_reset_period'] = in_array($val, ['monthly', 'yearly', 'never'], true)
                    ? $val
                    : 'monthly';
            } elseif (array_key_exists($setting->key, $defaults)) {
                $defaults[$setting->key] = (string) ($setting->value ?? $defaults[$setting->key]);
            }
        }

        return static::$cache[$outlet->id] = $defaults;
    }
}
