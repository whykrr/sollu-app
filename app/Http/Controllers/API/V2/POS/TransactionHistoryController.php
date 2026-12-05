<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V2\POS;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\V2\POS\ListDeviceTransactionsRequest;
use App\Services\Pos\SyncV2\PosDeviceTransactionHistoryService;
use Illuminate\Http\JsonResponse;

class TransactionHistoryController extends Controller
{
    public function __construct(
        private readonly PosDeviceTransactionHistoryService $historyService,
    ) {}

    public function index(ListDeviceTransactionsRequest $request): JsonResponse
    {
        $device = $request->user();
        $result = $this->historyService->paginateForDevice(
            device: $device,
            filters: $request->validated(),
        );

        return $this->successResponse($result, 'Riwayat transaksi perangkat berhasil diambil.');
    }
}
