<?php

declare(strict_types=1);

namespace App\Enums;

enum PosIdleLockPolicyEnum: string
{
    case Off = 'off';
    case AfterIdle = 'after_idle';
    case AfterTransaction = 'after_transaction';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Tidak Aktif (Manual)',
            self::AfterIdle => 'Setelah Tidak Aktif (Idle)',
            self::AfterTransaction => 'Setelah Setiap Transaksi',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Off => 'Kasir mengunci layar atau berganti akun secara manual melalui header POS.',
            self::AfterIdle => 'Layar POS otomatis terkunci dan meminta PIN pribadi setelah durasi tanpa aktivitas.',
            self::AfterTransaction => 'Layar POS otomatis terkunci setiap transaksi selesai (keamanan tinggi).',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case) => [
            'value' => $case->value,
            'label' => $case->label(),
            'description' => $case->description(),
        ], self::cases());
    }
}
