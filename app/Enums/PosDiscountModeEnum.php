<?php

declare(strict_types=1);

namespace App\Enums;

enum PosDiscountModeEnum: string
{
    case Both = 'both';
    case Percentage = 'percentage';
    case Fixed = 'fixed';

    public function label(): string
    {
        return match ($this) {
            self::Both => 'Persen (%) & Rupiah (Rp)',
            self::Percentage => 'Hanya Persen (%)',
            self::Fixed => 'Hanya Rupiah (Rp)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Both => 'Kasir dapat memberikan diskon manual dalam bentuk persentase maupun nominal rupiah.',
            self::Percentage => 'Kasir hanya diperbolehkan memberikan diskon manual dalam bentuk persentase (%).',
            self::Fixed => 'Kasir hanya diperbolehkan memberikan diskon manual dalam bentuk nominal rupiah (Rp).',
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
