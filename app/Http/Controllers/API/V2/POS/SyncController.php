<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V2\POS;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\V2\POS\PullSyncV2Request;
use App\Http\Requests\API\V2\POS\PushSyncV2Request;
use App\Services\Pos\SyncV2\PosSyncPullService;
use App\Services\Pos\SyncV2\PosSyncPushService;
use Illuminate\Http\JsonResponse;

class SyncController extends Controller
{
    public function __construct(
        private readonly PosSyncPushService $pushService,
        private readonly PosSyncPullService $pullService,
    ) {}

    public function push(PushSyncV2Request $request): JsonResponse
    {
        $device = $request->user();
        $validated = $request->validated();

        $result = $this->pushService->processBatch(
            device: $device,
            operations: $validated['operations'],
            batchId: $validated['batch_id'] ?? null,
            appVersion: $validated['app_version'] ?? null,
        );

        return $this->successResponse($result, 'Sinkronisasi push V2 selesai diproses.');
    }

    public function pull(PullSyncV2Request $request): JsonResponse
    {
        $device = $request->user();
        $validated = $request->validated();

        $entities = null;
        if (! empty($validated['entities'])) {
            $entities = array_values(array_filter(array_map(
                static fn (string $e): string => trim($e),
                explode(',', (string) $validated['entities'])
            )));
        }

        $result = $this->pullService->pull(
            device: $device,
            cursor: $validated['cursor'] ?? null,
            full: (bool) ($validated['full'] ?? false),
            entities: $entities,
            hasActiveShift: array_key_exists('has_active_shift', $validated)
                ? ($validated['has_active_shift'] === null ? null : (bool) $validated['has_active_shift'])
                : null,
        );

        return $this->successResponse($result, 'Sinkronisasi pull V2 berhasil diambil.');
    }
}
