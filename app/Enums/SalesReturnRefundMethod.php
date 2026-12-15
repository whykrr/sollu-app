<?php

declare(strict_types=1);

namespace App\Enums;

enum SalesReturnRefundMethod: string
{
    case CreditNote = 'credit_note';
    case Cash = 'cash';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CreditNote => 'Potong Piutang / Nota Kredit',
            self::Cash => 'Refund Tunai',
            self::BankTransfer => 'Refund Transfer Bank',
            self::Other => 'Lainnya',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::CreditNote => 'badge-info',
            self::Cash => 'badge-warning',
            self::BankTransfer => 'badge-primary',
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
