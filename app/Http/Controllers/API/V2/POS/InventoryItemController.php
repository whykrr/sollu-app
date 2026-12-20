<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V2\POS;

use App\Http\Controllers\Controller;
use App\Services\Pos\SyncV2\PosInventoryItemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryItemController extends Controller
{
    public function __construct(
        private readonly PosInventoryItemService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'item_type' => ['nullable', 'string', Rule::in(['variant_sku', 'raw_material'])],
            'category_id' => ['nullable', 'uuid'],
            'stock_status' => ['nullable', 'string', Rule::in(['aman', 'menipis', 'habis'])],
            'tracking_status' => ['nullable', 'string', Rule::in(['', 'active', 'untracked'])],
            'sort' => ['nullable', 'string', 'max:40'],
            'direction' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->service->paginateForDevice(
            device: $request->user(),
            filters: $validated,
        );

        return $this->successResponse($result, 'Daftar barang inventori berhasil diambil.');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $result = $this->service->showForDevice(
            device: $request->user(),
            id: $id,
            actorId: (string) $validated['actor_id'],
            perPage: (int) ($validated['per_page'] ?? 15),
        );

        return $this->successResponse($result, 'Detail barang inventori berhasil diambil.');
    }

    public function movements(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $result = $this->service->movementsForDevice(
            device: $request->user(),
            id: $id,
            actorId: (string) $validated['actor_id'],
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? 15),
        );

        return $this->successResponse($result, 'Riwayat mutasi stok berhasil diambil.');
    }

    public function updateMinimumStock(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'minimum_stock' => ['required', 'numeric', 'min:0'],
        ]);

        $result = $this->service->updateMinimumStockForDevice(
            device: $request->user(),
            id: $id,
            actorId: (string) $validated['actor_id'],
            minimumStock: (float) $validated['minimum_stock'],
        );

        return $this->successResponse($result, 'Minimum stok berhasil diperbarui.');
    }

    public function toggleTracking(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $result = $this->service->toggleTrackingForDevice(
            device: $request->user(),
            id: $id,
            actorId: (string) $validated['actor_id'],
            isActive: array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
        );

        return $this->successResponse($result, 'Status pelacakan stok berhasil diperbarui.');
    }
}
