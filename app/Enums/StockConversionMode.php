<?php

namespace App\Enums;

enum StockConversionMode: string
{
    case DIRECT = 'direct';
    case WITH_RECEIPT = 'with_receipt';

    public function label(): string
    {
        return match ($this) {
            self::DIRECT => 'Langsung Selesai',
            self::WITH_RECEIPT => 'Dengan Konfirmasi Terima',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::DIRECT => 'Langsung',
            self::WITH_RECEIPT => 'Konfirmasi Terima',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::DIRECT => 'badge-info',
            self::WITH_RECEIPT => 'badge-purple',
        };
    }
}
