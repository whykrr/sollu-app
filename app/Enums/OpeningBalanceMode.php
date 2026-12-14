<?php

declare(strict_types=1);

namespace App\Enums;

enum OpeningBalanceMode: string
{
    case Initial = 'initial';
    case MigrationCorrection = 'migration_correction';
    case CostRevaluation = 'cost_revaluation';

    public function label(): string
    {
        return match ($this) {
            self::Initial => 'Inisiasi Saldo Awal',
            self::MigrationCorrection => 'Koreksi Saldo Awal / Migrasi',
            self::CostRevaluation => 'Revaluasi HPP (Non-P&L)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Initial => 'Pencatatan stok & HPP awal pertama kali untuk produk atau outlet baru.',
            self::MigrationCorrection => 'Koreksi salah input kuantitas dan/atau HPP saldo awal saat migrasi tanpa memengaruhi Laba Rugi.',
            self::CostRevaluation => 'Koreksi harga modal (HPP Moving Average) tanpa mengubah kuantitas stok fisik.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Initial => 'badge-info',
            self::MigrationCorrection => 'badge-warning',
            self::CostRevaluation => 'badge-primary',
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
