<?php

declare(strict_types=1);

namespace App\Enums;

enum CashFlowStatusEnum: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Posted = 'posted';
    case Rejected = 'rejected';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::PendingApproval => 'Menunggu Persetujuan',
            self::Posted => 'Tercatat',
            self::Rejected => 'Ditolak',
            self::Void => 'Dibatalkan (Void)',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'badge-neutral',
            self::PendingApproval => 'badge-warning',
            self::Posted => 'badge-success',
            self::Rejected, self::Void => 'badge-danger',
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
