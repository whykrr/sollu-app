<?php

namespace App\Enums;

enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Ordered = 'ordered';
    case PartialReceived = 'partial_received';
    case Received = 'received';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::PendingApproval => 'Menunggu Persetujuan',
            self::Ordered => 'Dipesan',
            self::PartialReceived => 'Diterima Sebagian',
            self::Received => 'Selesai',
            self::Rejected => 'Ditolak',
            self::Cancelled => 'Dibatalkan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'badge-gray',
            self::PendingApproval => 'badge-info',
            self::Ordered => 'badge-primary',
            self::PartialReceived => 'badge-warning',
            self::Received => 'badge-success',
            self::Rejected => 'badge-danger',
            self::Cancelled => 'badge-danger',
        };
    }
}
