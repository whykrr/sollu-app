<?php

namespace App\Enums;

enum StockConversionAllocationMethod: string
{
    case CONVERSION_FACTOR = 'conversion_factor';
    case SALES_VALUE = 'sales_value';

    public function label(): string
    {
        return match ($this) {
            self::CONVERSION_FACTOR => 'Faktor Rasio (1 : X)',
            self::SALES_VALUE => 'Rasio Nilai Jual (PSAK 14)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::CONVERSION_FACTOR => 'Faktor Rasio',
            self::SALES_VALUE => 'Nilai Jual',
        };
    }
}
