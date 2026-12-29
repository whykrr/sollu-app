<?php

declare(strict_types=1);

namespace App\Enums;

enum StockOpnameMode: string
{
    case QUICK = 'quick';
    case MANAGED = 'managed';

    public function label(): string
    {
        return match ($this) {
            self::QUICK => 'Opname Cepat (1-Langkah)',
            self::MANAGED => 'Opname Terkelola (Bertahap)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::QUICK => 'Cepat',
            self::MANAGED => 'Terkelola',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::QUICK => 'Cocok untuk UMKM dan hitung harian: pilih barang, catat fisik, langsung posting atau ajukan persetujuan.',
            self::MANAGED => 'Standar audit ERP: pilih cakupan (kategori/bahan baku/seluruh outlet), lembar hitung berpaginasi, Excel, dan pratinjau rekonsiliasi live.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::QUICK => 'badge-info',
            self::MANAGED => 'badge-purple',
        };
    }
}
