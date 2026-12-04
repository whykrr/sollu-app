<?php

declare(strict_types=1);

namespace App\Enums;

enum RetainedCashPolicyEnum: string
{
    case Zero = 'zero';
    case FollowOpening = 'follow_opening';
    case Fixed = 'fixed';

    public function label(): string
    {
        return match ($this) {
            self::Zero => 'Kosongkan Laci (Rp 0)',
            self::FollowOpening => 'Ikuti Modal Awal Shift',
            self::Fixed => 'Nominal Tetap per Outlet',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Zero => 'Seluruh kas aktual disetor saat tutup shift; modal shift berikutnya diinput manual.',
            self::FollowOpening => 'Sarankan saldo ditahan sama dengan modal awal shift yang sedang ditutup.',
            self::Fixed => 'Sarankan nominal tetap yang ditentukan outlet sebagai saldo kas ditahan.',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function options(): array
    {
        return array_map(fn ($case) => [
            'value' => $case->value,
            'label' => $case->label(),
            'description' => $case->description(),
        ], self::cases());
    }
}
