<?php

namespace App\Enums;

enum StockOpnameStatus: string
{
    case InProgress = 'in_progress';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::InProgress => 'Sedang Dihitung',
            self::PendingApproval => 'Menunggu Persetujuan',
            self::Approved => 'Selesai',
            self::Rejected => 'Ditolak',
            self::Voided => 'Dibatalkan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::InProgress => 'badge-warning',
            self::PendingApproval => 'badge-info',
            self::Approved => 'badge-success',
            self::Rejected => 'badge-danger',
            self::Voided => 'badge-danger',
        };
    }

    public function isActive(): bool
    {
        return in_array($this, [self::InProgress, self::PendingApproval], true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Approved, self::Voided], true);
    }

    /**
     * @return array<int, string>
     */
    public static function activeValues(): array
    {
        return [
            self::InProgress->value,
            self::PendingApproval->value,
        ];
    }
}
