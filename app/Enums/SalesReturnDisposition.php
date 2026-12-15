<?php

declare(strict_types=1);

namespace App\Enums;

enum SalesReturnDisposition: string
{
    case Restock = 'restock';
    case Scrap = 'scrap';
    case NoStock = 'no_stock';

    public function label(): string
    {
        return match ($this) {
            self::Restock => 'Kembalikan ke Stok',
            self::Scrap => 'Rusak / Scrap (OPEX)',
            self::NoStock => 'Non-Stok / Layanan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Restock => 'badge-success',
            self::Scrap => 'badge-danger',
            self::NoStock => 'badge-gray',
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
