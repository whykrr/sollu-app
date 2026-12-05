<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V2\POS;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\V2\POS\StockAdjustment\ApprovePosStockAdjustmentRequest;
use App\Http\Requests\API\V2\POS\StockAdjustment\ListPosStockAdjustmentsRequest;
use App\Http\Requests\API\V2\POS\StockAdjustment\RejectPosStockAdjustmentRequest;
use App\Http\Requests\API\V2\POS\StockAdjustment\StorePosStockAdjustmentRequest;
use App\Http\Requests\API\V2\POS\StockAdjustment\TogglePosStockFreezeRequest;
use App\Http\Requests\API\V2\POS\StockAdjustment\UpdatePosStockAdjustmentRequest;
use App\Http\Requests\API\V2\POS\StockAdjustment\VoidPosStockAdjustmentRequest;
use App\Services\Pos\SyncV2\PosStockAdjustmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockAdjustmentController extends Controller
{
    public function __construct(
        private readonly PosStockAdjustmentService $service,
    ) {}

    public function index(ListPosStockAdjustmentsRequest $request): JsonResponse
    {
        $result = $this->service->paginateForDevice(
            device: $request->user(),
            filters: $request->validated(),
        );

        return $this->successResponse($result, 'Daftar penyesuaian stok berhasil diambil.');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $actorId = $request->query('actor_id');
        $result = $this->service->showForDevice(
            device: $request->user(),
            id: $id,
            actorId: is_string($actorId) ? $actorId : null,
        );

        return $this->successResponse($result, 'Detail penyesuaian stok berhasil diambil.');
    }

    public function store(StorePosStockAdjustmentRequest $request): JsonResponse
    {
        $result = $this->service->createForDevice(
            device: $request->user(),
            data: $request->validated(),
        );

        $status = $result['adjustment']['status'] ?? 'draft';
        $message = match ($status) {
            'approved' => 'Penyesuaian stok berhasil disimpan dan diterapkan.',
            'pending_approval' => 'Penyesuaian stok berhasil diajukan dan menunggu persetujuan.',
            default => 'Penyesuaian stok berhasil disimpan sebagai draf.',
        };

        return $this->successResponse($result, $message, 201);
    }

    public function update(UpdatePosStockAdjustmentRequest $request, string $id): JsonResponse
    {
        $result = $this->service->updateForDevice(
            device: $request->user(),
            id: $id,
            data: $request->validated(),
        );

        $status = $result['adjustment']['status'] ?? 'draft';
        $message = match ($status) {
            'approved' => 'Penyesuaian stok berhasil diperbarui dan diterapkan.',
            'pending_approval' => 'Penyesuaian stok berhasil diajukan dan menunggu persetujuan.',
            default => 'Draf penyesuaian stok berhasil diperbarui.',
        };

        return $this->successResponse($result, $message);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
        ]);

        $result = $this->service->deleteForDevice(
            device: $request->user(),
            id: $id,
            actorId: (string) $validated['actor_id'],
        );

        return $this->successResponse($result, 'Draf penyesuaian stok berhasil dihapus.');
    }

    public function approve(ApprovePosStockAdjustmentRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->approveForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Penyesuaian stok berhasil disetujui.');
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }

    public function reject(RejectPosStockAdjustmentRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->rejectForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Penyesuaian stok berhasil ditolak.');
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }

    public function void(VoidPosStockAdjustmentRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->voidForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Penyesuaian stok berhasil dibatalkan.');
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }

    public function freeze(TogglePosStockFreezeRequest $request): JsonResponse
    {
        $result = $this->service->toggleFreezeForDevice(
            device: $request->user(),
            freeze: true,
            data: $request->validated(),
        );

        return $this->successResponse($result, 'Stok outlet berhasil dibekukan.');
    }

    public function unfreeze(TogglePosStockFreezeRequest $request): JsonResponse
    {
        $result = $this->service->toggleFreezeForDevice(
            device: $request->user(),
            freeze: false,
            data: $request->validated(),
        );

        return $this->successResponse($result, 'Stok outlet berhasil dicairkan.');
    }
}
