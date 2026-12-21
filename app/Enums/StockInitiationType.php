<?php

declare(strict_types=1);

namespace App\Enums;

enum StockInitiationType: string
{
    case PUSH = 'push';
    case PULL = 'pull';

    public function label(): string
    {
        return match ($this) {
            self::PUSH => 'Kirim Stok',
            self::PULL => 'Permintaan Stok',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::PUSH => 'Kirim',
            self::PULL => 'Request',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::PUSH => 'badge-warning',
            self::PULL => 'badge-info',
        };
    }
}
