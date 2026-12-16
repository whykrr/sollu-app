<?php

namespace App\Services\Pos;

use App\Models\Outlet;
use App\Models\OutletDevice;
use Illuminate\Support\Facades\Cache;

class PosDeviceAuthCacheService
{
    public const CACHE_PREFIX = 'pos_device_';

    public const OUTLET_SNAPSHOT_PREFIX = 'pos:outlet:';

    public const TTL_DAYS = 7;

    public const OUTLET_SNAPSHOT_TTL_SECONDS = 3600;

    public function putDevice(OutletDevice $device, array $metadata = []): void
    {
        $payload = [
            'device_id' => $device->id,
            'outlet_id' => $device->outlet_id,
            'client_device_uuid' => $metadata['client_device_uuid'] ?? $device->client_device_uuid,
            'hardware_fingerprint' => $metadata['hardware_fingerprint'] ?? $device->hardware_fingerprint,
            'app_version' => $metadata['app_version'] ?? $device->app_version,
            'platform_type' => $metadata['platform_type'] ?? $device->platform_type,
            'is_active' => (bool) $device->is_active,
        ];

        Cache::put(self::CACHE_PREFIX.$device->id, $payload, now()->addDays(self::TTL_DAYS));
    }

    public function getDevice(string $deviceId): ?array
    {
        return Cache::get(self::CACHE_PREFIX.$deviceId);
    }

    public function invalidate(string $deviceId): void
    {
        Cache::forget(self::CACHE_PREFIX.$deviceId);
    }

    public function isDeviceActive(string $deviceId): bool
    {
        $cached = $this->getDevice($deviceId);

        return (bool) ($cached['is_active'] ?? false);
    }

    /**
     * Retrieve lightweight outlet metadata for POS middleware without hitting PostgreSQL every request.
     *
     * @return array{id: string, business_id: string, name: string, is_active: bool}|null
     */
    public function getOutletSnapshot(string $outletId): ?array
    {
        if ($outletId === '') {
            return null;
        }

        $key = self::outletSnapshotKey($outletId);

        return Cache::remember($key, self::OUTLET_SNAPSHOT_TTL_SECONDS, function () use ($outletId): ?array {
            $outlet = Outlet::query()
                ->select(['id', 'business_id', 'name', 'is_active'])
                ->find($outletId);

            if (! $outlet) {
                return null;
            }

            return [
                'id' => (string) $outlet->id,
                'business_id' => (string) $outlet->business_id,
                'name' => (string) $outlet->name,
                'is_active' => (bool) $outlet->is_active,
            ];
        });
    }

    public function invalidateOutletSnapshot(string $outletId): void
    {
        if ($outletId !== '') {
            Cache::forget(self::outletSnapshotKey($outletId));
        }
    }

    protected static function outletSnapshotKey(string $outletId): string
    {
        return self::OUTLET_SNAPSHOT_PREFIX.$outletId.':auth_snapshot';
    }
}
