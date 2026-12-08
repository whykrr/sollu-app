<?php

declare(strict_types=1);

namespace App\Enums;

enum SalesInvoiceTaxModeEnum: string
{
    case Exclusive = 'exclusive';
    case Inclusive = 'inclusive';

    public function label(): string
    {
        return match ($this) {
            self::Exclusive => 'Pajak di Luar Harga (Eksklusif)',
            self::Inclusive => 'Pajak Termasuk Harga (Inklusif)',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Exclusive => 'badge-info',
            self::Inclusive => 'badge-primary',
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
