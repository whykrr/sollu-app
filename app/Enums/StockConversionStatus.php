<?php

namespace App\Enums;

enum StockConversionStatus: string
{
    case Draft = 'draft';
    case Requested = 'requested';
    case PendingApproval = 'pending_approval';
    case WaitingReceipt = 'waiting_receipt';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::Requested => 'Diminta',
            self::PendingApproval => 'Pengajuan',
            self::WaitingReceipt => 'Menunggu Penerimaan',
            self::Completed => 'Selesai',
            self::Rejected => 'Ditolak',
            self::Voided => 'Dibatalkan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'badge-gray',
            self::Requested => 'badge-info',
            self::PendingApproval => 'badge-warning',
            self::WaitingReceipt => 'badge-purple',
            self::Completed => 'badge-success',
            self::Rejected => 'badge-danger',
            self::Voided => 'badge-danger',
        };
    }
}
