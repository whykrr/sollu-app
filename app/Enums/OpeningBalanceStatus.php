<?php

declare(strict_types=1);

namespace App\Enums;

enum OpeningBalanceStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::PendingApproval => 'Pengajuan',
            self::Approved => 'Selesai',
            self::Rejected => 'Ditolak',
            self::Voided => 'Dibatalkan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'badge-gray',
            self::PendingApproval => 'badge-info',
            self::Approved => 'badge-success',
            self::Rejected => 'badge-danger',
            self::Voided => 'badge-danger',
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
