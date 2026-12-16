<?php

declare(strict_types=1);

namespace App\Observers\POS;

use App\Models\OutletDevice;
use App\Models\Sanctum\PersonalAccessToken;
use App\Services\Pos\PosDeviceAuthCacheService;

class OutletDeviceObserver
{
    public function saved(OutletDevice $device): void
    {
        if ($device->wasChanged(['is_active', 'unpaired_at', 'client_device_uuid', 'hardware_fingerprint', 'outlet_id'])) {
            app(PosDeviceAuthCacheService::class)->invalidate((string) $device->id);
        }

        if (! $device->is_active || $device->unpaired_at !== null || $device->wasChanged(['outlet_id'])) {
            PersonalAccessToken::invalidateForTokenable($device);
        }
    }

    public function deleted(OutletDevice $device): void
    {
        app(PosDeviceAuthCacheService::class)->invalidate((string) $device->id);
        PersonalAccessToken::invalidateForTokenable($device);
    }
}
