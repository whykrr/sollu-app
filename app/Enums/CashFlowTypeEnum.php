<?php

declare(strict_types=1);

namespace App\Enums;

enum CashFlowTypeEnum: string
{
    case CashIn = 'cash_in';
    case CashOut = 'cash_out';

    public function label(): string
    {
        return match ($this) {
            self::CashIn => 'Kas Masuk',
            self::CashOut => 'Kas Keluar',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::CashIn => 'badge-success',
            self::CashOut => 'badge-danger',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function options(): array
    {
        return array_map(fn (self $case) => [
            'value' => $case->value,
            'label' => $case->label(),
        ], self::cases());
    }
}
