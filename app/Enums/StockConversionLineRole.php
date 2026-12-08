<?php

namespace App\Enums;

enum StockConversionLineRole: string
{
    case SOURCE = 'source';
    case TARGET = 'target';

    public function label(): string
    {
        return match ($this) {
            self::SOURCE => 'Barang Sumber',
            self::TARGET => 'Barang Tujuan',
        };
    }
}
