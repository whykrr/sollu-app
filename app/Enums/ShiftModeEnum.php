<?php

declare(strict_types=1);

namespace App\Enums;

enum ShiftModeEnum: string
{
    case SharedDrawer = 'shared_drawer';
    case Dedicated = 'dedicated';

    public function label(): string
    {
        return match ($this) {
            self::SharedDrawer => 'Shared Drawer (1 Laci, Banyak Kasir)',
            self::Dedicated => 'Dedicated Shift (1 Shift = 1 Kasir)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SharedDrawer => 'Satu sesi laci aktif dapat dipakai bergantian oleh beberapa kasir dengan PIN pribadi masing-masing.',
            self::Dedicated => 'Satu shift hanya boleh digunakan satu kasir. Kasir lain wajib menunggu shift ditutup sebelum membuka shift baru.',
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
