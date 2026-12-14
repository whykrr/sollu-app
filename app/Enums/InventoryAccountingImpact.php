<?php

declare(strict_types=1);

namespace App\Enums;

enum InventoryAccountingImpact: string
{
    case OperatingPnl = 'operating_pnl';
    case OpeningEquity = 'opening_equity';
    case Neutral = 'neutral';

    public function label(): string
    {
        return match ($this) {
            self::OperatingPnl => 'Operasional (Laba Rugi)',
            self::OpeningEquity => 'Saldo Awal / Migrasi (Non-P&L)',
            self::Neutral => 'Netral Neraca',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::OperatingPnl => 'Operasional (P&L)',
            self::OpeningEquity => 'Non-P&L (Migrasi)',
            self::Neutral => 'Netral',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::OperatingPnl => 'badge-warning',
            self::OpeningEquity => 'badge-info',
            self::Neutral => 'badge-gray',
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
