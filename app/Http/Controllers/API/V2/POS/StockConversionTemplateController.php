<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V2\POS;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\V2\POS\StockConversion\StorePosStockConversionTemplateRequest;
use App\Http\Requests\API\V2\POS\StockConversion\UpdatePosStockConversionTemplateRequest;
use App\Services\Pos\SyncV2\PosStockConversionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockConversionTemplateController extends Controller
{
    public function __construct(
        private readonly PosStockConversionService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $result = $this->service->listTemplatesForDevice(
            device: $request->user(),
            filters: $request->only(['actor_id', 'search', 'query', 'is_active', 'template_type', 'filter_by_outlet', 'from_outlet_id', 'to_outlet_id', 'limit']),
        );

        return $this->successResponse($result, 'Daftar template konversi stok berhasil diambil.');
    }

    public function store(StorePosStockConversionTemplateRequest $request): JsonResponse
    {
        $result = $this->service->createTemplateForDevice(
            device: $request->user(),
            data: $request->validated(),
        );

        return $this->successResponse($result, 'Template rasio konversi berhasil ditambahkan.', 201);
    }

    public function update(UpdatePosStockConversionTemplateRequest $request, string $id): JsonResponse
    {
        $result = $this->service->updateTemplateForDevice(
            device: $request->user(),
            id: $id,
            data: $request->validated(),
        );

        return $this->successResponse($result, 'Template rasio konversi berhasil diperbarui.');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'actor_id' => ['required', 'uuid'],
        ]);

        $result = $this->service->deleteTemplateForDevice(
            device: $request->user(),
            id: $id,
            actorId: (string) $validated['actor_id'],
        );

        return $this->successResponse($result, 'Template rasio konversi berhasil dihapus.');
    }
}
