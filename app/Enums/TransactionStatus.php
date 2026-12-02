<?php

declare(strict_types=1);

namespace App\Enums;

enum TransactionStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval'; // Antrean SoD Maker-Checker
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::PendingApproval => 'Menunggu Persetujuan',
            self::Completed => 'Selesai',
            self::Cancelled => 'Dibatalkan',
            self::Void => 'Void',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::PendingApproval => 'warning',
            self::Completed => 'success',
            self::Cancelled, self::Void => 'danger',
        };
    }
}
