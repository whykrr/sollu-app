<?php

namespace App\Jobs;

use App\Support\Logging\SensitiveDataScrubber;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SendDiscordErrorAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 10;

    /**
     * Create a new job instance.
     *
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $title,
        public readonly string $message,
        public readonly array $context = [],
    ) {
        $this->onQueue('notifications');
    }

    /**
     * Dispatch an error alert only if an identical fingerprint has not been sent recently.
     *
     * @param  array<string, mixed>  $context
     */
    public static function dispatchDeduplicated(
        string $fingerprint,
        string $title,
        string $message,
        array $context = [],
        int $cooldownSeconds = 300,
    ): bool {
        if (config('app.env') !== 'production' && ! config('services.discord.allow_non_prod', false)) {
            return false;
        }

        $lockKey = 'discord_error_alert:'.md5($fingerprint);

        if (! Cache::add($lockKey, true, $cooldownSeconds)) {
            return false;
        }

        static::dispatch($title, $message, SensitiveDataScrubber::scrubArray($context));

        return true;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (config('app.env') !== 'production' && ! config('services.discord.allow_non_prod', false)) {
            return;
        }

        $webhookUrl = config('services.discord.webhook_url');
        if (! $webhookUrl) {
            return;
        }

        $cleanWebhookUrl = Str::before((string) $webhookUrl, '/slack');
        $context = SensitiveDataScrubber::scrubArray($this->context);

        $fields = [];
        foreach ([
            'trace_id' => 'Trace ID',
            'environment' => 'Environment',
            'route' => 'Route / URL',
            'user_id' => 'User ID',
            'business_id' => 'Business ID',
            'outlet_id' => 'Outlet ID',
            'device' => 'Device',
            'app_version' => 'App Version',
        ] as $key => $label) {
            if (! empty($context[$key])) {
                $fields[] = [
                    'name' => $label,
                    'value' => Str::limit((string) $context[$key], 256),
                    'inline' => true,
                ];
            }
        }

        $fields[] = [
            'name' => 'Error Message',
            'value' => Str::limit($this->message, 1024),
        ];

        if (! empty($context['location'])) {
            $fields[] = [
                'name' => 'Location',
                'value' => '`'.Str::limit((string) $context['location'], 512).'`',
            ];
        }

        if (! empty($context['stack_trace'])) {
            $fields[] = [
                'name' => 'Stack Trace',
                'value' => '```'.Str::limit((string) $context['stack_trace'], 1000).'```',
            ];
        }

        if (! empty($context['device_info']) && is_array($context['device_info'])) {
            $json = json_encode($context['device_info'], JSON_PRETTY_PRINT);
            if ($json !== false) {
                $fields[] = [
                    'name' => 'Device Info',
                    'value' => "```json\n".Str::limit($json, 1000)."\n```",
                ];
            }
        }

        try {
            $response = Http::timeout(8)->asJson()->post($cleanWebhookUrl, [
                'embeds' => [[
                    'title' => Str::limit($this->title, 256),
                    'color' => hexdec('dc2626'),
                    'fields' => $fields,
                    'timestamp' => now()->toIso8601String(),
                ]],
            ]);

            if (! $response->successful()) {
                Log::warning("Discord error alert webhook returned status {$response->status()}");
            }
        } catch (Throwable $e) {
            Log::warning('Failed to deliver Discord error alert: '.$e->getMessage());
        }
    }
}
