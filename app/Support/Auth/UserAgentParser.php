<?php

declare(strict_types=1);

namespace App\Support\Auth;

class UserAgentParser
{
    /**
     * Parse a raw User-Agent header into device metadata for display.
     *
     * @return array{browser: string, platform: string, device_type: string, device_name: string, user_agent: ?string}
     */
    public static function parse(?string $userAgent): array
    {
        $ua = trim((string) ($userAgent ?? ''));

        if ($ua === '') {
            return [
                'browser' => 'Browser',
                'platform' => 'Perangkat',
                'device_type' => 'desktop',
                'device_name' => 'Perangkat tidak dikenal',
                'user_agent' => null,
            ];
        }

        $browser = self::detectBrowser($ua);
        $platform = self::detectPlatform($ua);
        $deviceType = self::detectDeviceType($ua, $platform);

        $deviceName = mb_substr("{$browser} di {$platform}", 0, 120);

        return [
            'browser' => $browser,
            'platform' => $platform,
            'device_type' => $deviceType,
            'device_name' => $deviceName,
            'user_agent' => mb_substr($ua, 0, 512),
        ];
    }

    private static function detectBrowser(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/Edg(?:A|iOS)?\//i', $ua) => 'Edge',
            (bool) preg_match('/OPR\/|Opera/i', $ua) => 'Opera',
            (bool) preg_match('/SamsungBrowser\//i', $ua) => 'Samsung Internet',
            (bool) preg_match('/Brave/i', $ua) => 'Brave',
            (bool) preg_match('/Firefox\/|FxiOS\//i', $ua) => 'Firefox',
            (bool) preg_match('/Chrome\/|CriOS\//i', $ua) => 'Chrome',
            (bool) preg_match('/Safari\//i', $ua) => 'Safari',
            default => 'Browser',
        };
    }

    private static function detectPlatform(string $ua): string
    {
        return match (true) {
            (bool) preg_match('/iPad/i', $ua) => 'iPad',
            (bool) preg_match('/iPhone/i', $ua) => 'iPhone',
            (bool) preg_match('/iPod/i', $ua) => 'iPod',
            (bool) preg_match('/Android/i', $ua) => 'Android',
            (bool) preg_match('/Windows NT 10\.0/i', $ua) => 'Windows',
            (bool) preg_match('/Windows/i', $ua) => 'Windows',
            (bool) preg_match('/CrOS/i', $ua) => 'ChromeOS',
            (bool) preg_match('/Macintosh|Mac OS X/i', $ua) => 'macOS',
            (bool) preg_match('/Linux/i', $ua) => 'Linux',
            default => 'Perangkat',
        };
    }

    private static function detectDeviceType(string $ua, string $platform): string
    {
        if ($platform === 'iPad' || preg_match('/Tablet/i', $ua) || ($platform === 'Android' && ! preg_match('/Mobile/i', $ua))) {
            return 'tablet';
        }

        if (in_array($platform, ['iPhone', 'iPod'], true) || preg_match('/Mobile|iPhone|iPod/i', $ua)) {
            return 'mobile';
        }

        return 'desktop';
    }
}
