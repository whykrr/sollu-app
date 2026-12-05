<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Services\Discord\DiscordWebhookService;
use Illuminate\Support\Facades\Cache;

class ServerResourceMonitorService
{
    private const CACHE_KEY_PREFIX = 'server_monitor:alert_state:';

    private const COLOR_WARNING = 16753920; // #FFA500

    private const COLOR_CRITICAL = 15158332; // #E74C3C

    private const COLOR_RECOVERED = 2278750; // #22C55E

    public function __construct(
        protected DiscordWebhookService $discordWebhookService,
    ) {}

    /**
     * Collect current OS-level CPU, memory, and disk usage metrics without DB queries.
     *
     * @return array<string, array{percent: float, detail: string}>
     */
    public function collectMetrics(): array
    {
        return [
            'cpu' => $this->getCpuMetric(),
            'memory' => $this->getMemoryMetric(),
            'disk' => $this->getDiskMetric(),
        ];
    }

    /**
     * Evaluate server metrics against configured thresholds and notify Discord when needed.
     *
     * @param  array<string, array{percent: float, detail: string}>|null  $overrideMetrics
     * @return array{metrics: array<string, array{percent: float, detail: string}>, notifications: array<int, array{metric: string, event: string, level: string, sent: bool}>}
     */
    public function checkAndNotify(?array $overrideMetrics = null, bool $dryRun = false): array
    {
        $metrics = $overrideMetrics ?? $this->collectMetrics();
        $notifications = [];

        if (! config('monitoring.enabled', true)) {
            return [
                'metrics' => $metrics,
                'notifications' => $notifications,
            ];
        }

        $cooldownSeconds = max(1, (int) config('monitoring.cooldown_minutes', 15)) * 60;
        $sustainedSeconds = max(0, (int) config('monitoring.sustained_minutes', 5)) * 60;
        $channel = (string) config('monitoring.discord_channel', 'server_alerts');
        $now = now()->timestamp;

        foreach ($metrics as $metric => $data) {
            $percent = (float) ($data['percent'] ?? 0.0);
            $detail = (string) ($data['detail'] ?? '');
            $level = $this->resolveLevel($metric, $percent);
            $cacheKey = self::CACHE_KEY_PREFIX.$metric;
            $previousState = Cache::get($cacheKey);

            if ($level === 'normal') {
                if (is_array($previousState)) {
                    $wasNotified = ($previousState['notified_at'] ?? null) !== null;
                    if ($wasNotified) {
                        $sent = $dryRun ? false : $this->sendAlert($channel, $metric, 'recovered', $percent, $detail, (string) ($previousState['notified_level'] ?? $previousState['level'] ?? 'warning'));
                        $notifications[] = [
                            'metric' => $metric,
                            'event' => 'recovered',
                            'level' => 'normal',
                            'sent' => $sent,
                        ];
                    }

                    if (! $dryRun) {
                        Cache::forget($cacheKey);
                    }
                }

                continue;
            }

            if (! is_array($previousState)) {
                if ($sustainedSeconds === 0) {
                    $sent = $dryRun ? false : $this->sendAlert($channel, $metric, 'alert', $percent, $detail, $level);
                    if (! $dryRun) {
                        Cache::put($cacheKey, [
                            'level' => $level,
                            'started_at' => $now,
                            'notified_at' => $now,
                            'notified_level' => $level,
                        ], now()->addDays(7));
                    }
                    $notifications[] = [
                        'metric' => $metric,
                        'event' => 'alert',
                        'level' => $level,
                        'sent' => $sent,
                    ];
                } elseif (! $dryRun) {
                    Cache::put($cacheKey, [
                        'level' => $level,
                        'started_at' => $now,
                        'notified_at' => null,
                        'notified_level' => null,
                    ], now()->addDays(7));
                }

                continue;
            }

            $startedAt = (int) ($previousState['started_at'] ?? $now);
            $notifiedAt = $previousState['notified_at'] ?? null;
            $notifiedLevel = $previousState['notified_level'] ?? null;

            if ($notifiedAt === null) {
                if (($now - $startedAt) < $sustainedSeconds) {
                    if (! $dryRun) {
                        Cache::put($cacheKey, [
                            'level' => $level,
                            'started_at' => $startedAt,
                            'notified_at' => null,
                            'notified_level' => null,
                        ], now()->addDays(7));
                    }

                    continue;
                }

                $sent = $dryRun ? false : $this->sendAlert($channel, $metric, 'alert', $percent, $detail, $level);

                if (! $dryRun) {
                    Cache::put($cacheKey, [
                        'level' => $level,
                        'started_at' => $startedAt,
                        'notified_at' => $now,
                        'notified_level' => $level,
                    ], now()->addDays(7));
                }

                $notifications[] = [
                    'metric' => $metric,
                    'event' => 'alert',
                    'level' => $level,
                    'sent' => $sent,
                ];

                continue;
            }

            $isEscalated = $notifiedLevel === 'warning' && $level === 'critical';
            $isCooldownElapsed = ($now - (int) $notifiedAt) >= $cooldownSeconds;

            if (! $isEscalated && ! $isCooldownElapsed) {
                continue;
            }

            $event = $isEscalated ? 'escalated' : 'alert';
            $sent = $dryRun ? false : $this->sendAlert($channel, $metric, $event, $percent, $detail, $level);

            if (! $dryRun) {
                Cache::put($cacheKey, [
                    'level' => $level,
                    'started_at' => $startedAt,
                    'notified_at' => $now,
                    'notified_level' => $level,
                ], now()->addDays(7));
            }

            $notifications[] = [
                'metric' => $metric,
                'event' => $event,
                'level' => $level,
                'sent' => $sent,
            ];
        }

        return [
            'metrics' => $metrics,
            'notifications' => $notifications,
        ];
    }

    private function resolveLevel(string $metric, float $percent): string
    {
        $warning = (float) config("monitoring.thresholds.{$metric}.warning", 80);
        $critical = (float) config("monitoring.thresholds.{$metric}.critical", 90);

        if ($percent >= $critical) {
            return 'critical';
        }

        if ($percent >= $warning) {
            return 'warning';
        }

        return 'normal';
    }

    private function sendAlert(
        string $channel,
        string $metric,
        string $event,
        float $percent,
        string $detail,
        string $level,
    ): bool {
        $serverName = (string) config('monitoring.server_name', gethostname() ?: 'app-server');
        $metricLabel = match ($metric) {
            'cpu' => 'CPU Usage',
            'memory' => 'RAM / Memory Usage',
            'disk' => 'Disk Storage Usage',
            default => strtoupper($metric),
        };

        if ($event === 'recovered') {
            $title = "✅ [RECOVERED] {$metricLabel} Kembali Normal";
            $color = self::COLOR_RECOVERED;
            $statusText = 'Normal';
        } elseif ($level === 'critical') {
            $prefix = $event === 'escalated' ? '🚨 [ESCALATED - CRITICAL]' : '🚨 [CRITICAL]';
            $title = "{$prefix} {$metricLabel} Hampir Penuh";
            $color = self::COLOR_CRITICAL;
            $statusText = 'Critical';
        } else {
            $title = "⚠️ [WARNING] {$metricLabel} Tinggi";
            $color = self::COLOR_WARNING;
            $statusText = 'Warning';
        }

        $warning = (float) config("monitoring.thresholds.{$metric}.warning", 80);
        $critical = (float) config("monitoring.thresholds.{$metric}.critical", 90);

        $embed = [
            'title' => $title,
            'color' => $color,
            'fields' => [
                ['name' => 'Server', 'value' => "`{$serverName}`", 'inline' => true],
                ['name' => 'Status', 'value' => $statusText, 'inline' => true],
                ['name' => 'Penggunaan', 'value' => sprintf('**%.1f%%', $percent).'**', 'inline' => true],
                ['name' => 'Detail', 'value' => $detail !== '' ? $detail : '-', 'inline' => false],
                ['name' => 'Threshold', 'value' => sprintf('Warning: %.0f%% | Critical: %.0f%%', $warning, $critical), 'inline' => false],
            ],
            'timestamp' => now()->toIso8601String(),
            'footer' => [
                'text' => 'Sollu Server Monitor • '.config('app.env'),
            ],
        ];

        return $this->discordWebhookService->send($channel, $embed);
    }

    /**
     * @return array{percent: float, detail: string}
     */
    private function getCpuMetric(): array
    {
        $loadAvg = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $load1m = is_array($loadAvg) && isset($loadAvg[0]) ? (float) $loadAvg[0] : 0.0;
        $cores = $this->getCpuCoreCount();

        $percent = min(100.0, round(($load1m / max(1, $cores)) * 100, 1));

        return [
            'percent' => $percent,
            'detail' => sprintf('Load 1m: %.2f / %d core(s)', $load1m, $cores),
        ];
    }

    private function getCpuCoreCount(): int
    {
        if (is_readable('/proc/cpuinfo')) {
            $cpuinfo = @file_get_contents('/proc/cpuinfo');
            if ($cpuinfo !== false) {
                $matches = [];
                preg_match_all('/^processor\s*:/m', $cpuinfo, $matches);
                if (! empty($matches[0])) {
                    return count($matches[0]);
                }
            }
        }

        if (PHP_OS_FAMILY === 'Darwin') {
            $cores = @shell_exec('sysctl -n hw.ncpu 2>/dev/null');
            if (is_string($cores) && (int) trim($cores) > 0) {
                return (int) trim($cores);
            }
        }

        return 1;
    }

    /**
     * @return array{percent: float, detail: string}
     */
    private function getMemoryMetric(): array
    {
        if (is_readable('/proc/meminfo')) {
            $meminfo = @file_get_contents('/proc/meminfo');
            if ($meminfo !== false) {
                $totalKb = $this->extractMeminfoKb($meminfo, 'MemTotal');
                $availableKb = $this->extractMeminfoKb($meminfo, 'MemAvailable');

                if ($totalKb > 0) {
                    $usedKb = max(0, $totalKb - $availableKb);
                    $percent = round(($usedKb / $totalKb) * 100, 1);

                    return [
                        'percent' => $percent,
                        'detail' => sprintf('%s / %s', $this->formatBytes($usedKb * 1024), $this->formatBytes($totalKb * 1024)),
                    ];
                }
            }
        }

        return [
            'percent' => 0.0,
            'detail' => 'N/A (/proc/meminfo tidak tersedia pada OS ini)',
        ];
    }

    private function extractMeminfoKb(string $meminfo, string $key): int
    {
        if (preg_match('/^'.preg_quote($key, '/').':\s+(\d+)\s+kB/m', $meminfo, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * @return array{percent: float, detail: string}
     */
    private function getDiskMetric(): array
    {
        $path = (string) config('monitoring.disk_path', '/');
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            return [
                'percent' => 0.0,
                'detail' => "N/A (path: {$path})",
            ];
        }

        $used = max(0.0, $total - $free);
        $percent = round(($used / $total) * 100, 1);

        return [
            'percent' => $percent,
            'detail' => sprintf('%s / %s (%s)', $this->formatBytes((int) $used), $this->formatBytes((int) $total), $path),
        ];
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) max(0, $bytes);
        $index = 0;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        return sprintf('%.2f %s', $value, $units[$index]);
    }
}
