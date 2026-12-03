<?php

namespace App\Enums;

enum AdjustmentReason: string
{
    case InitialStock = 'initial_stock';
    case Waste = 'waste';
    case Expired = 'expired';
    case Lost = 'lost';
    case Correction = 'correction';
    case Production = 'production';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::InitialStock => 'Stok Awal',
            self::Waste => 'Rusak / Terbuang',
            self::Expired => 'Kedaluwarsa',
            self::Lost => 'Hilang',
            self::Correction => 'Koreksi',
            self::Production => 'Produksi',
            self::Other => 'Lainnya',
        };
    }

    /**
     * Cases available for manual stock adjustment entries.
     *
     * @return array<int, self>
     */
    public static function manualCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $case) => $case !== self::InitialStock
        ));
    }

    /**
     * Backed values available for manual stock adjustment entries.
     *
     * @return array<int, string>
     */
    public static function manualValues(): array
    {
        return array_map(fn (self $case) => $case->value, self::manualCases());
    }
}
