<?php

declare(strict_types=1);

namespace App\Enums;

enum ReceiptLogoSourceEnum: string
{
    case Outlet = 'outlet';
    case Business = 'business';

    public function label(): string
    {
        return match ($this) {
            self::Outlet => 'Logo Outlet (Menimpa Logo Usaha)',
            self::Business => 'Logo Usaha',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Outlet => 'Gunakan logo outlet jika sudah diatur; otomatis memakai logo usaha jika logo outlet belum diunggah.',
            self::Business => 'Selalu gunakan logo usaha pada struk kasir meskipun outlet ini memiliki logo sendiri.',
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
