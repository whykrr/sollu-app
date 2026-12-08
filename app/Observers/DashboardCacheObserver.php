<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Outlet;
use App\Services\App\Reports\DashboardService;
use Illuminate\Database\Eloquent\Model;

class DashboardCacheObserver
{
    public function saved(Model $model): void
    {
        $this->invalidate($model);
    }

    public function deleted(Model $model): void
    {
        $this->invalidate($model);
    }

    private function invalidate(Model $model): void
    {
        $businessId = $model->getAttribute('business_id');

        if (empty($businessId) && $model->getAttribute('outlet_id')) {
            $businessId = $model->relationLoaded('outlet')
                ? $model->getRelation('outlet')?->getAttribute('business_id')
                : Outlet::whereKey($model->getAttribute('outlet_id'))->value('business_id');
        }

        DashboardService::invalidateForBusiness($businessId ? (string) $businessId : null);
    }
}
