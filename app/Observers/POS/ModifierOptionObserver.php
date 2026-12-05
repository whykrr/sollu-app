<?php

declare(strict_types=1);

namespace App\Observers\POS;

use App\Models\Master\ModifierOption;
use App\Services\Pos\PosNudgeQueueService;

class ModifierOptionObserver
{
    public function __construct(
        protected PosNudgeQueueService $nudgeQueue
    ) {}

    public function saved(ModifierOption $modifierOption): void
    {
        if ($modifierOption->modifier_group_id) {
            ModifierGroupObserver::queueNudgeForGroupId($this->nudgeQueue, $modifierOption->modifier_group_id);
        }
    }

    public function deleted(ModifierOption $modifierOption): void
    {
        if ($modifierOption->modifier_group_id) {
            ModifierGroupObserver::queueNudgeForGroupId($this->nudgeQueue, $modifierOption->modifier_group_id);
        }
    }
}
