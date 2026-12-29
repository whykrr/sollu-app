<?php

declare(strict_types=1);

namespace App\Enums;

enum StockOpnameScope: string
{
    case ALL_OUTLET = 'all_outlet';
    case CATEGORY = 'category';
    case RAW_MATERIALS = 'raw_materials';
    case CUSTOM = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::ALL_OUTLET => 'Seluruh Barang Outlet',
            self::CATEGORY => 'Per Kategori Produk',
            self::RAW_MATERIALS => 'Semua Bahan Baku',
            self::CUSTOM => 'Pilih Barang Manual',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ALL_OUTLET => 'Muat otomatis semua produk dan bahan baku aktif yang dilacak stoknya di outlet.',
            self::CATEGORY => 'Cycle count fokus pada satu kategori produk tertentu.',
            self::RAW_MATERIALS => 'Hitung seluruh bahan baku (raw material) yang tidak terikat kategori produk.',
            self::CUSTOM => 'Tambahkan daftar barang secara manual di lembar hitung atau lewat impor Excel.',
        };
    }
}
