<?php

declare(strict_types=1);

namespace App\Enums;

enum StockConsumptionCategory: string
{
    case Sample = 'sample';
    case Promotion = 'promotion';
    case StaffConsumption = 'staff_consumption';
    case Operational = 'operational';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Sample => 'Sampel / Tester',
            self::Promotion => 'Promosi / Marketing',
            self::StaffConsumption => 'Konsumsi Staf / Karyawan',
            self::Operational => 'Keperluan Operasional',
            self::Other => 'Lainnya',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Sample => 'badge-info',
            self::Promotion => 'badge-primary',
            self::StaffConsumption => 'badge-warning',
            self::Operational => 'badge-gray',
            self::Other => 'badge-gray',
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
