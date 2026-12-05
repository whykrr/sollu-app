<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Server Resource Monitoring
    |--------------------------------------------------------------------------
    |
    | Lightweight OS-level resource monitoring (CPU, RAM, Disk) that runs on
    | a schedule without querying the primary database and sends Discord
    | notifications when thresholds are exceeded or recovered.
    |
    */

    'enabled' => (bool) env('SERVER_MONITOR_ENABLED', true),

    'server_name' => env('PULSE_SERVER_NAME', gethostname() ?: 'app-server'),

    'disk_path' => env('SERVER_MONITOR_DISK_PATH', '/'),

    'cooldown_minutes' => (int) env('SERVER_MONITOR_COOLDOWN_MINUTES', 15),

    'sustained_minutes' => (int) env('SERVER_MONITOR_SUSTAINED_MINUTES', 5),

    'discord_channel' => env('SERVER_MONITOR_DISCORD_CHANNEL', 'server_alerts'),

    'thresholds' => [
        'cpu' => [
            'warning' => (float) env('SERVER_MONITOR_CPU_WARNING', env('SERVER_MONITOR_WARNING_THRESHOLD', 80)),
            'critical' => (float) env('SERVER_MONITOR_CPU_CRITICAL', env('SERVER_MONITOR_CRITICAL_THRESHOLD', 90)),
        ],
        'memory' => [
            'warning' => (float) env('SERVER_MONITOR_MEMORY_WARNING', env('SERVER_MONITOR_WARNING_THRESHOLD', 80)),
            'critical' => (float) env('SERVER_MONITOR_MEMORY_CRITICAL', env('SERVER_MONITOR_CRITICAL_THRESHOLD', 90)),
        ],
        'disk' => [
            'warning' => (float) env('SERVER_MONITOR_DISK_WARNING', env('SERVER_MONITOR_WARNING_THRESHOLD', 80)),
            'critical' => (float) env('SERVER_MONITOR_DISK_CRITICAL', env('SERVER_MONITOR_CRITICAL_THRESHOLD', 90)),
        ],
    ],

];
