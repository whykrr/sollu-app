<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Telescope\Telescope;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Horizon snapshot every 5 minutes for Redis queue metrics
Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Pulse metrics ingest & retention (flush Redis stream per minute without resident daemon, 14 days auto-pruning)
if (config('pulse.enabled') && config('pulse.ingest.driver') === 'redis') {
    Schedule::command('pulse:work --stop-when-empty')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground();
}

if (config('pulse.enabled')) {
    Schedule::call(fn () => Pulse::trim())->daily();
}

// Telescope pruning (strictly non-production / development)
if (! app()->isProduction() && class_exists(Telescope::class)) {
    Schedule::command('telescope:prune --hours='.(int) env('TELESCOPE_PRUNE_HOURS', 24))->daily();
}

// Prune expired export & orphaned import files (hourly execution on production)
Schedule::command('exports:prune --hours=24')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

Schedule::command('subscription:renewal-notification')->dailyAt('08:00');
Schedule::command('audit:manage-partitions --prune-days=365')->dailyAt('02:00');
Schedule::command('notifications:prune --days=365')->dailyAt('02:30');
Schedule::command('drafts:prune --days=90')->dailyAt('02:45')->withoutOverlapping()->onOneServer()->runInBackground();
Schedule::command('promotions:expire')->dailyAt('00:05')->withoutOverlapping()->onOneServer()->runInBackground();
Schedule::command('pos:prune-sync-logs --days=30 --idempotency-days=90')->dailyAt('03:15')->withoutOverlapping()->onOneServer()->runInBackground();

// Prune stale multi-device remember tokens
Schedule::command('auth:prune-remember-tokens')->dailyAt('03:45')->withoutOverlapping()->onOneServer()->runInBackground();

// Prune stale queue metadata
Schedule::command('queue:prune-failed --hours=168')->dailyAt('03:30');
