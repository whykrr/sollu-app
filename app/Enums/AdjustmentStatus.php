<?php

namespace App\Enums;

enum AdjustmentStatus: string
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
            self::Voided => 'badge-warning',
        };
    }
}
