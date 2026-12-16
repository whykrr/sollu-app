<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationCategoryEnum;
use App\Enums\NotificationScopeEnum;
use App\Enums\NotificationTypeEnum;

class DraftAssignedNotification extends BaseNotification
{
    public function __construct(
        string $draftId,
        string $documentType,
        string $documentTypeLabel,
        string $draftTitle,
        string $assignerName,
        ?string $handoverNote = null,
        ?string $outletId = null,
        ?string $businessId = null,
        ?string $actionUrl = null,
    ) {
        $this->afterCommit = true;
        $this->category = NotificationCategoryEnum::SYSTEM;
        $this->type = NotificationTypeEnum::INFO;
        $this->scope = NotificationScopeEnum::USER;
        $this->businessId = $businessId;
        $this->outletId = $outletId;
        $this->title = 'Draf Dokumen Diserahkan';

        $noteSuffix = $handoverNote !== null && trim($handoverNote) !== ''
            ? ' Catatan: "'.trim($handoverNote).'"'
            : '';

        $this->message = "{$assignerName} menyerahkan draf {$documentTypeLabel} \"{$draftTitle}\" kepada Anda.{$noteSuffix}";
        $this->actionUrl = $actionUrl ?? route('drafts.index', ['highlight' => $draftId]);
        $this->actionText = 'Buka Pusat Draf';
        $this->meta = [
            'event' => 'draft_assigned',
            'draft_id' => $draftId,
            'document_type' => $documentType,
            'draft_title' => $draftTitle,
            'assigner_name' => $assignerName,
            'handover_note' => $handoverNote,
        ];
    }
}
