<?php

declare(strict_types=1);

namespace App\Observers\POS;

use App\Models\Master\ModifierGroup;
use App\Models\Outlet;
use App\Services\Pos\PosNudgeQueueService;
use Illuminate\Support\Facades\DB;

class ModifierGroupObserver
{
    public function __construct(
        protected PosNudgeQueueService $nudgeQueue
    ) {}

    public function saved(ModifierGroup $modifierGroup): void
    {
        static::queueNudgeForGroupId($this->nudgeQueue, $modifierGroup->id, $modifierGroup->business_id);
    }

    public function deleted(ModifierGroup $modifierGroup): void
    {
        static::queueNudgeForGroupId($this->nudgeQueue, $modifierGroup->id, $modifierGroup->business_id);
    }

    public static function queueNudgeForGroupId(
        PosNudgeQueueService $nudgeQueue,
        string $groupId,
        ?string $businessId = null
    ): void {
        $productIds = DB::table('product_modifier_groups')
            ->where('modifier_group_id', $groupId)
            ->pluck('product_id')
            ->all();

        $outletIds = ! empty($productIds)
            ? DB::table('outlet_product')
                ->whereIn('product_id', $productIds)
                ->where('is_enabled', true)
                ->distinct()
                ->pluck('outlet_id')
                ->all()
            : [];

        if (empty($outletIds)) {
            $resolvedBusinessId = $businessId ?? ModifierGroup::where('id', $groupId)->value('business_id');
            if ($resolvedBusinessId) {
                $outletIds = Outlet::where('business_id', $resolvedBusinessId)
                    ->where('is_active', true)
                    ->pluck('id')
                    ->all();
            }
        }

        if (! empty($outletIds)) {
            $nudgeQueue->queueSignalsForOutlets($outletIds, 'modifier');
        }
    }
}
