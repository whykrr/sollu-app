<?php

declare(strict_types=1);

namespace App\Services\App\Master;

use Illuminate\Support\Facades\Cache;

class ProductTransferLockService
{
    public const TTL_SECONDS = 1800;

    /**
     * Atomically acquire a per-business lock for product/service import or export.
     */
    public function acquire(string $businessId, string $type, string $module, string $userId): bool
    {
        if ($businessId === '') {
            return false;
        }

        return Cache::add(
            $this->key($businessId),
            [
                'type' => $type,
                'module' => $module,
                'user_id' => $userId,
                'started_at' => now()->toIso8601String(),
            ],
            now()->addSeconds(self::TTL_SECONDS)
        );
    }

    /**
     * Release the per-business import/export lock.
     */
    public function release(string $businessId): void
    {
        if ($businessId === '') {
            return;
        }

        Cache::forget($this->key($businessId));
    }

    /**
     * Get the currently active import/export lock metadata for a business, if any.
     *
     * @return array{type: string, module: string, user_id: string, started_at: string}|null
     */
    public function getActiveJob(string $businessId): ?array
    {
        if ($businessId === '') {
            return null;
        }

        $value = Cache::get($this->key($businessId));

        return is_array($value) ? $value : null;
    }

    protected function key(string $businessId): string
    {
        return "product_transfer_lock:{$businessId}";
    }
}
