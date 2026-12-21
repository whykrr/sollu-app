<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V2\POS;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\V2\POS\StockConversion\ApprovePosStockConversionRequest;
use App\Http\Requests\API\V2\POS\StockConversion\ListPosStockConversionsRequest;
use App\Http\Requests\API\V2\POS\StockConversion\ReceivePosStockConversionRequest;
use App\Http\Requests\API\V2\POS\StockConversion\RejectPosStockConversionRequest;
use App\Http\Requests\API\V2\POS\StockConversion\StorePosStockConversionRequest;
use App\Http\Requests\API\V2\POS\StockConversion\UpdatePosStockConversionRequest;
use App\Http\Requests\API\V2\POS\StockConversion\VoidPosStockConversionRequest;
use App\Services\Pos\SyncV2\PosStockConversionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StockConversionController extends Controller
{
    public function __construct(
        private readonly PosStockConversionService $service,
    ) {}

    public function index(ListPosStockConversionsRequest $request): JsonResponse
    {
        $result = $this->service->paginateForDevice(
            device: $request->user(),
            filters: $request->validated(),
        );

        return $this->successResponse($result, 'Daftar konversi stok berhasil diambil.');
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
            filters: $request->only(['actor_id', 'outlet_id', 'role', 'initiation_type', 'query', 'search', 'limit', 'exclude_id']),
        );

        return $this->successResponse($result, 'Daftar barang berhasil diambil.');
    }

    public function resolveFactors(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => ['nullable', 'uuid'],
            'source_inventory_item_id' => ['required', 'uuid'],
            'target_inventory_item_ids' => ['required', 'array', 'min:1'],
            'target_inventory_item_ids.*' => ['required', 'uuid'],
        ]);

        $result = $this->service->resolveConversionFactorsForDevice(
            device: $request->user(),
            sourceId: (string) $validated['source_inventory_item_id'],
            targetIds: $validated['target_inventory_item_ids'],
            actorId: isset($validated['actor_id']) ? (string) $validated['actor_id'] : null,
        );

        return $this->successResponse($result, 'Faktor rasio konversi berhasil diambil.');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $actorId = $request->query('actor_id');
        $result = $this->service->showForDevice(
            device: $request->user(),
            id: $id,
            actorId: is_string($actorId) ? $actorId : null,
        );

        return $this->successResponse($result, 'Detail konversi stok berhasil diambil.');
    }

    public function store(StorePosStockConversionRequest $request): JsonResponse
    {
        $result = $this->service->createForDevice(
            device: $request->user(),
            data: $request->validated(),
        );

        $status = $result['conversion']['status'] ?? 'draft';
        $message = match ($status) {
            'requested' => 'Permintaan konversi stok berhasil dikirim ke outlet penyedia.',
            'completed' => 'Konversi stok berhasil disimpan dan selesai.',
            'waiting_receipt' => 'Konversi stok berhasil diterapkan. Menunggu konfirmasi penerimaan barang.',
            'pending_approval' => 'Konversi stok berhasil diajukan dan menunggu persetujuan.',
            default => 'Konversi stok berhasil disimpan sebagai draf.',
        };

        return $this->successResponse($result, $message, 201);
    }

    public function update(UpdatePosStockConversionRequest $request, string $id): JsonResponse
    {
        $result = $this->service->updateForDevice(
            device: $request->user(),
            id: $id,
            data: $request->validated(),
        );

        $status = $result['conversion']['status'] ?? 'draft';
        $message = match ($status) {
            'requested' => 'Permintaan konversi stok berhasil diperbarui dan diajukan ulang.',
            'completed' => 'Konversi stok berhasil diperbarui dan selesai.',
            'waiting_receipt' => 'Konversi stok berhasil diperbarui. Menunggu konfirmasi penerimaan barang.',
            'pending_approval' => 'Konversi stok berhasil diajukan dan menunggu persetujuan.',
            default => 'Draf konversi stok berhasil diperbarui.',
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

        return $this->successResponse($result, 'Draf konversi stok berhasil dihapus.');
    }

    public function approve(ApprovePosStockConversionRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->approveForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            $status = $result['conversion']['status'] ?? 'completed';
            $message = $status === 'waiting_receipt'
                ? 'Konversi stok disetujui. Stok sumber telah dipotong dan menunggu konfirmasi penerimaan.'
                : 'Konversi stok berhasil disetujui dan selesai.';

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

    public function reject(RejectPosStockConversionRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->rejectForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Konversi stok berhasil ditolak.');
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }

    public function receive(ReceivePosStockConversionRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->receiveForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Penerimaan barang hasil konversi berhasil dikonfirmasi.');
        } catch (\DomainException|\InvalidArgumentException|\Exception $e) {
            if ($e instanceof AuthorizationException
                || $e instanceof ValidationException
                || $e instanceof HttpExceptionInterface) {
                throw $e;
            }

            return $this->errorResponse($e->getMessage(), [], 422);
        }
    }

    public function void(VoidPosStockConversionRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->voidForDevice(
                device: $request->user(),
                id: $id,
                data: $request->validated(),
            );

            return $this->successResponse($result, 'Konversi stok berhasil dibatalkan.');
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
