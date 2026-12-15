<?php

declare(strict_types=1);

namespace App\Enums;

enum LandedCostChargeType: string
{
    case Shipping = 'shipping';
    case Customs = 'customs';
    case Insurance = 'insurance';
    case Handling = 'handling';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Shipping => 'Ongkos Kirim / Ekspedisi',
            self::Customs => 'Bea Cukai & Pajak Impor',
            self::Insurance => 'Asuransi Pengiriman',
            self::Handling => 'Bongkar Muat / Handling',
            self::Other => 'Biaya Lainnya',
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
