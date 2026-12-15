<?php

declare(strict_types=1);

namespace App\Enums;

enum CashFlowSourceEnum: string
{
    case Manual = 'manual';
    case ShiftCashLog = 'shift_cash_log';
    case ShiftDeposit = 'shift_deposit';
    case SalesReturn = 'sales_return';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Input Manual',
            self::ShiftCashLog => 'Mutasi Shift Kasir',
            self::ShiftDeposit => 'Setoran Tutup Shift',
            self::SalesReturn => 'Refund Retur Penjualan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Manual => 'badge-neutral',
            self::ShiftCashLog => 'badge-info',
            self::ShiftDeposit => 'badge-primary',
            self::SalesReturn => 'badge-warning',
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
