<?php

namespace App\Observers;

use App\Helpers\SummaryUser;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Feature;
use App\Models\Outlet;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Auth\UserPermissionCacheService;
use App\Services\Pos\PosDeviceAuthCacheService;
use App\Services\Pos\PosNudgeQueueService;
use App\Support\Enums\FrontendEnumProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class UserCacheObserver
{
    protected function clearUserCache(Model $model, bool $isDelete = false): void
    {
        $permissionCacheService = app(UserPermissionCacheService::class);

        if ($model instanceof User) {
            SummaryUser::cacheDelete($model->id);
            Cache::forgetPattern('pos:outlet:*:employees');

            // Only clear permission cache if auth-structural fields changed or record was deleted
            if ($isDelete || $model->wasChanged(['business_id', 'is_root_user', 'deleted_at'])) {
                $permissionCacheService->clearUserPermissions($model->id, $model->business_id);
            }

            if ($isDelete || $model->wasChanged(['name', 'email', 'pin', 'photo', 'is_root_user', 'deleted_at'])) {
                $outletIds = $model->business_id
                    ? Outlet::where('business_id', $model->business_id)->pluck('id')->all()
                    : [];
                if (! empty($outletIds)) {
                    app(PosNudgeQueueService::class)->queueSignalsForOutlets($outletIds, 'employee');
                }
            }

            return;
        }

        if ($model instanceof Role) {
            Cache::forgetPattern('pos:outlet:*:employees');

            if ($model->business_id) {
                $permissionCacheService->clearBusinessPermissions($model->business_id);
            } else {
                $permissionCacheService->clearRuntimeCache();
            }

            if (method_exists($model, 'users')) {
                foreach ($model->users as $user) {
                    SummaryUser::cacheDelete($user->id);
                    $permissionCacheService->clearUserPermissions($user->id, $user->business_id);
                    $user->touchQuietly();
                }
            }

            if ($model->business_id) {
                $outletIds = Outlet::where('business_id', $model->business_id)->pluck('id')->all();
                if (! empty($outletIds)) {
                    app(PosNudgeQueueService::class)->queueSignalsForOutlets($outletIds, 'employee');
                }
            }

            return;
        }

        if ($model instanceof Permission) {
            $permissionCacheService->clearRuntimeCache();

            return;
        }

        if ($model instanceof SubscriptionPlan) {
            SubscriptionPlan::clearCache();
            if ($model->relationLoaded('subscriptions') || $model->subscriptions()->exists()) {
                $businessIds = $model->subscriptions()->pluck('business_id')->unique();
                foreach ($businessIds as $businessId) {
                    Business::clearCache($businessId);
                }
                $userIds = User::whereIn('business_id', $businessIds)->pluck('id');
                foreach ($userIds as $userId) {
                    SummaryUser::cacheDelete($userId);
                    $permissionCacheService->clearUserPermissions($userId);
                }
                $outletIds = Outlet::whereIn('business_id', $businessIds)->pluck('id')->all();
                if (! empty($outletIds)) {
                    app(PosNudgeQueueService::class)->queueSignalsForOutlets($outletIds, 'setting');
                }
            }

            return;
        }

        if ($model instanceof Subscription) {
            if ($model->business_id) {
                Business::clearCache($model->business_id);
                $userIds = User::where('business_id', $model->business_id)->pluck('id');
                foreach ($userIds as $userId) {
                    SummaryUser::cacheDelete($userId);
                }

                $outletIds = Outlet::where('business_id', $model->business_id)->pluck('id')->all();
                if (! empty($outletIds)) {
                    app(PosNudgeQueueService::class)->queueSignalsForOutlets($outletIds, 'setting');
                }
            }

            return;
        }

        if ($model instanceof Feature) {
            Feature::clearCache();
            SubscriptionPlan::clearCache();
            FrontendEnumProvider::clearCache();

            return;
        }

        if ($model instanceof BusinessType) {
            BusinessType::clearCache();

            return;
        }

        if ($model instanceof Outlet) {
            Cache::forget("pos:outlet:{$model->id}:employees");
            app(PosDeviceAuthCacheService::class)->invalidateOutletSnapshot((string) $model->id);

            if ($model->business_id) {
                $userIds = User::where('business_id', $model->business_id)->pluck('id');
                foreach ($userIds as $userId) {
                    SummaryUser::cacheDelete($userId);
                }
            }

            if ($model->wasChanged(['name', 'address', 'phone', 'email', 'logo_url', 'is_stock_frozen'])) {
                app(PosNudgeQueueService::class)->queueSignal($model->id, 'setting');
            }

            return;
        }

        if ($model instanceof Business) {
            Business::clearCache($model->id);
            if ($isDelete || $model->wasRecentlyCreated || $model->wasChanged(['status', 'deleted_at'])) {
                $permissionCacheService->clearBusinessPermissions($model->id);
            }

            $userIds = User::where('business_id', $model->id)->pluck('id');
            foreach ($userIds as $userId) {
                SummaryUser::cacheDelete($userId);
            }

            if ($model->wasChanged(['settings', 'logo', 'status'])) {
                $outletIds = Outlet::where('business_id', $model->id)->pluck('id')->all();
                if (! empty($outletIds)) {
                    app(PosNudgeQueueService::class)->queueSignalsForOutlets($outletIds, 'setting');
                }
            }

            return;
        }

        if (method_exists($model, 'users')) {
            foreach ($model->users as $user) {
                SummaryUser::cacheDelete($user->id);
            }
        } elseif (method_exists($model, 'business') && $model->business) {
            foreach ($model->business->users as $user) {
                SummaryUser::cacheDelete($user->id);
            }
        }
    }

    public function saved(Model $model): void
    {
        $this->clearUserCache($model, false);
    }

    public function deleted(Model $model): void
    {
        $this->clearUserCache($model, true);
    }
}
