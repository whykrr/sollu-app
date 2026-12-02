<?php

declare(strict_types=1);

namespace App\Enums;

enum SalesChannelEnum: string
{
    case POS = 'pos';
    case Wholesale = 'wholesale';
    case Online = 'online';
    case Marketplace = 'marketplace';

    public function label(): string
    {
        return match ($this) {
            self::POS => 'Kasir POS',
            self::Wholesale => 'Wholesale (Penjualan B2B)',
            self::Online => 'Toko Online',
            self::Marketplace => 'Marketplace Integration',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::POS => 'primary',
            self::Wholesale => 'purple',
            self::Online => 'info',
            self::Marketplace => 'amber',
        };
    }

    public function initial(): string
    {
        return match ($this) {
            self::POS => 'POS',
            self::Wholesale => 'WS',
            self::Online => 'ONL',
            self::Marketplace => 'MKT',
        };
    }
}
