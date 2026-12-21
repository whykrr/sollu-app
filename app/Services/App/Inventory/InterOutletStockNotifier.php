<?php

declare(strict_types=1);

namespace App\Services\App\Inventory;

use App\Enums\NotificationTypeEnum;
use App\Events\Pos\PosCatalogNudgeEvent;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockTransfer;
use App\Models\Outlet;
use App\Models\User;
use App\Notifications\InterOutletStockNotification;
use App\Services\App\Notification\NotificationDispatcherService;
use Illuminate\Support\Facades\DB;

/**
 * Unified DRY notifier for inter-outlet Stock Transfer & Stock Conversion lifecycle events.
 * Sends database + Reverb Web notifications and triggers POS catalog nudges after DB commit.
 */
class InterOutletStockNotifier
{
    public function __construct(
        protected NotificationDispatcherService $dispatcher,
    ) {}

    /**
     * @param  array<string, mixed>  $extra
     */
    public function notifyTransferEvent(
        StockTransfer $transfer,
        string $event,
        User $actor,
        array $extra = [],
    ): void {
        $transfer->loadMissing(['fromOutlet:id,business_id,name', 'toOutlet:id,business_id,name']);
        $fromOutlet = $transfer->fromOutlet;
        $toOutlet = $transfer->toOutlet;
        if (! $fromOutlet || ! $toOutlet) {
            return;
        }

        $this->dispatchEvent(
            module: 'stock_transfer',
            moduleLabel: 'Mutasi Stok',
            documentId: (string) $transfer->id,
            documentNumber: (string) $transfer->transfer_number,
            fromOutlet: $fromOutlet,
            toOutlet: $toOutlet,
            event: $event,
            actorName: (string) ($actor->name ?? 'Pengguna'),
            actionUrl: route('inventory.transfers.index', ['open' => $transfer->id]),
            extra: $extra,
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function notifyConversionEvent(
        StockConversion $conversion,
        string $event,
        User $actor,
        array $extra = [],
    ): void {
        if (! $conversion->isCrossOutletConversion()) {
            return;
        }

        $conversion->loadMissing(['fromOutlet:id,business_id,name', 'toOutlet:id,business_id,name']);
        $fromOutlet = $conversion->fromOutlet;
        $toOutlet = $conversion->toOutlet;
        if (! $fromOutlet || ! $toOutlet) {
            return;
        }

        $this->dispatchEvent(
            module: 'stock_conversion',
            moduleLabel: 'Konversi Stok',
            documentId: (string) $conversion->id,
            documentNumber: (string) $conversion->conversion_number,
            fromOutlet: $fromOutlet,
            toOutlet: $toOutlet,
            event: $event,
            actorName: (string) ($actor->name ?? 'Pengguna'),
            actionUrl: route('inventory.conversions.index', ['open' => $conversion->id]),
            extra: $extra,
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function dispatchEvent(
        string $module,
        string $moduleLabel,
        string $documentId,
        string $documentNumber,
        Outlet $fromOutlet,
        Outlet $toOutlet,
        string $event,
        string $actorName,
        string $actionUrl,
        array $extra = [],
    ): void {
        $reason = trim((string) ($extra['reason'] ?? ''));
        $isAdjusted = (bool) ($extra['is_adjusted'] ?? false);
        $hasDiscrepancy = (bool) ($extra['has_discrepancy'] ?? false);
        $isCompletedDirect = (bool) ($extra['is_completed_direct'] ?? false);

        [$targetOutlet, $title, $message, $type, $actionText] = match ($event) {
            'requested' => [
                $fromOutlet,
                "Permintaan {$moduleLabel} Baru",
                "{$toOutlet->name} ({$actorName}) meminta stok {$moduleLabel} ({$documentNumber}) dari {$fromOutlet->name}. Cetak Picking List dan segera proses ya!",
                NotificationTypeEnum::INFO,
                'Proses Permintaan',
            ],
            'fulfilled' => [
                $toOutlet,
                $isCompletedDirect
                    ? "Permintaan {$moduleLabel} Selesai"
                    : "Permintaan {$moduleLabel} Dikirim",
                $isCompletedDirect
                    ? "{$fromOutlet->name} ({$actorName}) telah memvalidasi dan menyelesaikan permintaan {$moduleLabel} ({$documentNumber})".($isAdjusted ? ' dengan penyesuaian kuantitas.' : '.')
                    : "{$fromOutlet->name} ({$actorName}) telah memvalidasi dan mengirim barang {$moduleLabel} ({$documentNumber})".($isAdjusted ? ' dengan penyesuaian kuantitas.' : '.').' Segera konfirmasi saat barang tiba.',
                $isAdjusted ? NotificationTypeEnum::WARNING : NotificationTypeEnum::SUCCESS,
                $isCompletedDirect ? 'Lihat Detail' : 'Konfirmasi Terima',
            ],
            'rejected' => [
                $toOutlet,
                "Permintaan {$moduleLabel} Ditolak",
                "{$fromOutlet->name} ({$actorName}) menolak permintaan {$moduleLabel} ({$documentNumber})".($reason !== '' ? ": \"{$reason}\"." : '.').' Anda dapat merevisi dan mengajukan ulang.',
                NotificationTypeEnum::DANGER,
                'Revisi Permintaan',
            ],
            'received' => [
                $fromOutlet,
                "Barang {$moduleLabel} Diterima",
                "{$toOutlet->name} ({$actorName}) telah menerima barang {$moduleLabel} ({$documentNumber})".($hasDiscrepancy ? ' dengan catatan selisih transit.' : ' dengan lengkap.'),
                $hasDiscrepancy ? NotificationTypeEnum::WARNING : NotificationTypeEnum::SUCCESS,
                'Lihat Detail',
            ],
            default => [null, '', '', NotificationTypeEnum::INFO, 'Lihat Detail'],
        };

        if (! $targetOutlet) {
            return;
        }

        $notification = new InterOutletStockNotification(
            title: $title,
            message: $message,
            type: $type,
            actionUrl: $actionUrl,
            actionText: $actionText,
            businessId: (string) $targetOutlet->business_id,
            outletId: (string) $targetOutlet->id,
            meta: array_merge([
                'event' => "{$module}.{$event}",
                'module' => $module,
                'document_id' => $documentId,
                'document_number' => $documentNumber,
                'from_outlet_id' => (string) $fromOutlet->id,
                'from_outlet_name' => (string) $fromOutlet->name,
                'to_outlet_id' => (string) $toOutlet->id,
                'to_outlet_name' => (string) $toOutlet->name,
                'actor_name' => $actorName,
            ], $extra),
        );

        $this->dispatcher->sendToOutlet($targetOutlet, $notification);

        $targetOutletId = (string) $targetOutlet->id;
        DB::afterCommit(static function () use ($targetOutletId, $module): void {
            PosCatalogNudgeEvent::dispatch($targetOutletId, $module);
        });
    }
}
