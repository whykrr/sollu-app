<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationCategoryEnum;
use App\Enums\NotificationScopeEnum;
use App\Enums\NotificationTypeEnum;

class InterOutletStockNotification extends BaseNotification
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $title,
        string $message,
        NotificationTypeEnum $type,
        string $actionUrl,
        string $actionText,
        ?string $businessId = null,
        ?string $outletId = null,
        array $meta = [],
    ) {
        $this->afterCommit = true;
        $this->category = NotificationCategoryEnum::INVENTORY;
        $this->type = $type;
        $this->scope = NotificationScopeEnum::OUTLET;
        $this->businessId = $businessId;
        $this->outletId = $outletId;
        $this->title = $title;
        $this->message = $message;
        $this->actionUrl = $actionUrl;
        $this->actionText = $actionText;
        $this->meta = $meta;
    }
}
