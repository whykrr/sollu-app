<?php

declare(strict_types=1);

namespace App\Enums;

enum LandedCostAllocationMethod: string
{
    case ByValue = 'by_value';
    case ByQty = 'by_qty';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::ByValue => 'Proporsional Nilai',
            self::ByQty => 'Proporsional Kuantitas',
            self::Manual => 'Alokasi Manual',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
