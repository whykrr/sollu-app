<?php

namespace App\Providers;

use App\Auth\EloquentRedisUserProvider;
use App\Auth\MultiDeviceSessionGuard;
use App\Contracts\Audit\ActivityLoggerInterface;
use App\Contracts\Inventory\InventoryDeductionServiceInterface;
use App\Database\PostgresConnection;
use App\Enums\PermissionEnum;
use App\Logging\Processors\LogTraceContextProcessor;
use App\Models\Business;
use App\Models\BusinessType;
use App\Models\Feature;
use App\Models\Inventory\InventoryBalance;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockConversion;
use App\Models\Inventory\StockOpname;
use App\Models\Inventory\StockTransfer;
use App\Models\Master\ModifierGroup;
use App\Models\Master\ModifierOption;
use App\Models\Master\PaymentMethod;
use App\Models\Master\Product;
use App\Models\Master\ProductItem;
use App\Models\Master\ProductPrice;
use App\Models\Outlet;
use App\Models\OutletDevice;
use App\Models\OutletSetting;
use App\Models\Sales\Shift;
use App\Models\Sales\Transaction;
use App\Models\Sanctum\PersonalAccessToken;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Transactions\CashTransaction;
use App\Models\User;
use App\Observers\DashboardCacheObserver;
use App\Observers\POS\InventoryBalanceObserver;
use App\Observers\POS\ModifierGroupObserver;
use App\Observers\POS\ModifierOptionObserver;
use App\Observers\POS\OutletDeviceObserver;
use App\Observers\POS\OutletSettingObserver;
use App\Observers\POS\PaymentMethodObserver;
use App\Observers\POS\ProductItemObserver;
use App\Observers\POS\ProductObserver;
use App\Observers\POS\ProductPriceObserver;
use App\Observers\POS\TransactionObserver;
use App\Observers\UserCacheObserver;
use App\Services\App\Audit\ActivityLogService;
use App\Services\App\Inventory\InventoryDeductionService;
use App\Services\App\Promotion\Contracts\PromotionEvaluatorInterface;
use App\Services\App\Promotion\PromotionEvaluatorService;
use App\Services\Auth\RememberTokenService;
use App\Services\Auth\UserPermissionCacheService;
use App\Services\Pos\PosNudgeQueueService;
use Barryvdh\LaravelIdeHelper\IdeHelperServiceProvider;
use Cache;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use RateLimiter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Connection::resolverFor('pgsql', function ($connection, $database, $prefix, $config) {
            return new PostgresConnection($connection, $database, $prefix, $config);
        });

        $this->app['auth']->provider('eloquent_redis', function ($app, array $config) {
            return new EloquentRedisUserProvider($app['hash'], $config['model']);
        });

        $this->app['auth']->extend('multi_device_session', function ($app, string $name, array $config) {
            $provider = $app['auth']->createUserProvider($config['provider'] ?? null);

            $guard = new MultiDeviceSessionGuard(
                name: $name,
                provider: $provider,
                session: $app['session.store'],
                rememberTokenService: $app->make(RememberTokenService::class),
                rehashOnLogin: (bool) $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: (int) $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['config']->get('app.key'),
                absoluteMaxDays: (int) ($config['remember_absolute_max_days'] ?? RememberTokenService::DEFAULT_ABSOLUTE_MAX_DAYS),
                maxDevices: (int) ($config['remember_max_devices'] ?? RememberTokenService::DEFAULT_MAX_DEVICES),
                rotationGraceSeconds: (int) ($config['remember_rotation_grace_seconds'] ?? RememberTokenService::DEFAULT_GRACE_SECONDS),
            );

            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            if (isset($config['remember'])) {
                $guard->setRememberDuration((int) $config['remember']);
            }

            return $guard;
        });

        if ($this->app->environment('local', 'development')) {
            $this->app->register(IdeHelperServiceProvider::class);
        }

        // telescope config (strictly local/development only)
        if ($this->app->environment('local', 'development')
            && config('telescope.enabled', env('TELESCOPE_ENABLED', true))
            && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)
        ) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }

        $this->app->bind(
            InventoryDeductionServiceInterface::class,
            InventoryDeductionService::class
        );

        $this->app->bind(
            PromotionEvaluatorInterface::class,
            PromotionEvaluatorService::class
        );

        $this->app->singleton(
            ActivityLoggerInterface::class,
            ActivityLogService::class
        );

        $this->app->singleton(PosNudgeQueueService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        if ($this->app->environment('production') || config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        RateLimiter::for('login', function (HttpRequest $request) {
            return Limit::perMinute(5, 10)->by($request->input('email') ?: $request->ip());
        });

        Cache::macro('forgetPattern', function (string $pattern) {
            try {
                if (config('cache.default') !== 'redis') {
                    return;
                }
                $redis = Redis::connection('cache');
                $keys = $redis->keys('*'.$pattern);

                if (! empty($keys)) {
                    foreach ($keys as $key) {
                        $redis->del($key);
                    }
                }
            } catch (\Throwable) {
                // Ignore if redis is unavailable or during test environment
            }
        });

        if (! $this->app->environment('production')) {
            DB::listen(function ($query) {
                // Log query yang dijalankan pada mode development
                Log::channel('query_log')->info("Query executed: {$query->sql}", [
                    'bindings' => $query->bindings,
                    'time' => $query->time,
                ]);
            });
        }

        User::observe(UserCacheObserver::class);
        Business::observe(UserCacheObserver::class);
        BusinessType::observe(UserCacheObserver::class);
        Outlet::observe(UserCacheObserver::class);
        OutletDevice::observe(OutletDeviceObserver::class);
        Subscription::observe(UserCacheObserver::class);
        SubscriptionPlan::observe(UserCacheObserver::class);
        Feature::observe(UserCacheObserver::class);
        \App\Models\Role::observe(UserCacheObserver::class);
        Role::observe(UserCacheObserver::class);
        \App\Models\Permission::observe(UserCacheObserver::class);
        Permission::observe(UserCacheObserver::class);

        Product::observe(ProductObserver::class);
        ProductItem::observe(ProductItemObserver::class);
        ProductPrice::observe(ProductPriceObserver::class);
        ModifierGroup::observe(ModifierGroupObserver::class);
        ModifierOption::observe(ModifierOptionObserver::class);
        InventoryBalance::observe(InventoryBalanceObserver::class);
        OutletSetting::observe(OutletSettingObserver::class);
        PaymentMethod::observe(PaymentMethodObserver::class);
        Transaction::observe(TransactionObserver::class);
        CashTransaction::observe(DashboardCacheObserver::class);
        Shift::observe(DashboardCacheObserver::class);
        PurchaseOrder::observe(DashboardCacheObserver::class);
        StockOpname::observe(DashboardCacheObserver::class);
        StockAdjustment::observe(DashboardCacheObserver::class);
        StockTransfer::observe(DashboardCacheObserver::class);
        StockConversion::observe(DashboardCacheObserver::class);

        Event::listen(Authenticated::class, function ($event) {
            if (isset($event->user->business_id)) {
                setPermissionsTeamId($event->user->business_id);
            }
        });

        Gate::before(function ($user, string $ability) {
            if (! $user instanceof User) {
                return null;
            }

            if ($user->is_root_user) {
                return true;
            }

            if (PermissionEnum::tryFrom($ability) !== null || str_contains($ability, '.')) {
                return app(UserPermissionCacheService::class)->hasPermission($user, $ability);
            }

            return null;
        });

        // Reset trace_id at job boundaries so long-lived queue workers never leak trace IDs across jobs.
        Queue::before(fn () => LogTraceContextProcessor::resetTraceId());
        Queue::after(fn () => LogTraceContextProcessor::resetTraceId());
        Queue::failing(fn () => LogTraceContextProcessor::resetTraceId());
    }
}
