<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V2\POS;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\V2\POS\StockTransfer\ApprovePosStockTransferRequest;
use App\Http\Requests\API\V2\POS\StockTransfer\ListPosStockTransfersRequest;
use App\Http\Requests\API\V2\POS\StockTransfer\ReceivePosStockTransferRequest;
use App\Http\Requests\API\V2\POS\StockTransfer\RejectPosStockTransferRequest;
use App\Http\Requests\API\V2\POS\StockTransfer\StorePosStockTransferRequest;
use App\Http\Requests\API\V2\POS\StockTransfer\UpdatePosStockTransferRequest;
use App\Http\Requests\API\V2\POS\StockTransfer\VoidPosStockTransferRequest;
use App\Services\Pos\SyncV2\PosStockTransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockTransferController extends Controller
{
    public function __construct(
        private readonly PosStockTransferService $service,
    ) {}

    public function index(ListPosStockTransfersRequest $request): JsonResponse
    {
        $result = $this->service->paginateForDevice(
            device: $request->user(),
            filters: $request->validated(),
        );

        return $this->successResponse($result, 'Daftar mutasi stok berhasil diambil.');
    }

    public function outlets(Request $request): JsonResponse
    {
        $actorId = $request->query('actor_id');
        $result = $this->service->listDestinationOutletsForDevice(
            device: $request->user(),
            actorId: is_string($actorId) ? $actorId : null,
        );

        return $this->successResponse($result, 'Daftar outlet tujuan berhasil diambil.');
    }

    public function searchItems(Request $request): JsonResponse
    {
        $result = $this->service->searchItemsForDevice(
            device: $request->user(),
            filters: $request->only(['actor_id', 'outlet_id', 'initiation_type', 'query', 'search', 'limit']),
        );

        return $this->successResponse($result, 'Daftar barang berhasil diambil.');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $actorId = $request->query('actor_id');
        $result = $this->service->showForDevice(
            device: $request->user(),
            id: $id,
            actorId: is_string($actorId) ? $actorId : null,
        );

        return $this->successResponse($result, 'Detail mutasi stok berhasil diambil.');
    }

    public function store(StorePosStockTransferRequest $request): JsonResponse
    {
        $result = $this->service->createForDevice(
            device: $request->user(),
            data: $request->validated(),
        );

        $status = $result['transfer']['status'] ?? 'draft';
        $message = match ($status) {
            'requested' => 'Permintaan mutasi stok berhasil dikirim ke outlet penyedia.',
            'completed' => 'Mutasi stok 1-langkah berhasil diselesaikan.',
            'in_transit' => 'Mutasi stok berhasil dibuat dan barang dalam perjalanan.',
            'pending' => 'Pengajuan mutasi stok berhasil dikirim.',
            default => 'Draf mutasi stok berhasil disimpan.',
        };

        return $this->successResponse($result, $message, 201);
    }

    public function update(UpdatePosStockTransferRequest $request, string $id): JsonResponse
    {
        $result = $this->service->updateForDevice(
            device: $request->user(),
            id: $id,
            data: $request->validated(),
        );

        $status = $result['transfer']['status'] ?? 'draft';
        $message = match ($status) {
            'requested' => 'Permintaan mutasi stok berhasil diperbarui dan diajukan ulang.',
            'completed' => 'Mutasi stok berhasil diperbarui dan diselesaikan.',
            'in_transit' => 'Mutasi stok berhasil diperbarui dan barang dalam perjalanan.',
            'pending' => 'Pengajuan mutasi stok berhasil diperbarui.',
            default => 'Draf mutasi stok berhasil diperbarui.',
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

        return $this->successResponse($result, 'Draf mutasi stok berhasil dihapus.');
    }

    public function approve(ApprovePosStockTransferRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->approveForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            $status = $result['transfer']['status'] ?? 'completed';
            $message = $status === 'in_transit'
                ? 'Mutasi stok disetujui dan barang langsung dikirim (Dalam Perjalanan).'
                : 'Mutasi stok berhasil disetujui dan selesai.';

            return $this->successResponse($result, $message);
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }

    public function reject(RejectPosStockTransferRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->rejectForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Mutasi stok berhasil ditolak.');
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }

    public function receive(ReceivePosStockTransferRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->receiveForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Barang mutasi stok berhasil diterima.');
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }

    public function void(VoidPosStockTransferRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->voidForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Mutasi stok berhasil dibatalkan.');
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }
}
