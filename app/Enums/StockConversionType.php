<?php

namespace App\Enums;

enum StockConversionType: string
{
    case ONE_TO_ONE = 'one_to_one';
    case MANY_TO_ONE = 'many_to_one';
    case ONE_TO_MANY = 'one_to_many';

    public function label(): string
    {
        return match ($this) {
            self::ONE_TO_ONE => '1-ke-1 (Pecah / Gabung)',
            self::MANY_TO_ONE => 'Banyak-ke-1 (Perakitan)',
            self::ONE_TO_MANY => '1-ke-Banyak (Pemecahan)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::ONE_TO_ONE => '1-ke-1',
            self::MANY_TO_ONE => 'Banyak-ke-1',
            self::ONE_TO_MANY => '1-ke-Banyak',
        };
    }

    public function badgeLabel(): string
    {
        return match ($this) {
            self::ONE_TO_ONE => '1 : 1',
            self::MANY_TO_ONE => 'N → 1',
            self::ONE_TO_MANY => '1 → M',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::ONE_TO_ONE => 'badge-gray',
            self::MANY_TO_ONE => 'badge-info',
            self::ONE_TO_MANY => 'badge-purple',
        };
    }
}
