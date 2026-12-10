<?php

namespace App\Support\Logging;

class SensitiveDataScrubber
{
    /**
     * Sensitive keys that must always be redacted from logs and error payloads.
     *
     * @var array<int, string>
     */
    public const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'pin',
        'current_pin',
        'pin_confirmation',
        'token',
        'access_token',
        'refresh_token',
        'authorization',
        'cookie',
        'set-cookie',
        'x-xsrf-token',
        'server_key',
        'client_key',
        'webhook_secret',
        'signature_key',
        'hardware_fingerprint',
    ];

    /**
     * Recursively redact sensitive keys from an array payload.
     *
     * @param  array<string|int, mixed>  $data
     * @return array<string|int, mixed>
     */
    public static function scrubArray(array $data): array
    {
        $scrubbed = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $scrubbed[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $scrubbed[$key] = self::scrubArray($value);

                continue;
            }

            $scrubbed[$key] = $value;
        }

        return $scrubbed;
    }

    /**
     * Determine whether a key name is considered sensitive.
     */
    public static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(trim($key));

        foreach (self::SENSITIVE_KEYS as $sensitiveKey) {
            if ($normalized === $sensitiveKey || str_contains($normalized, $sensitiveKey)) {
                return true;
            }
        }

        return false;
    }
}
