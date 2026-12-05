<?php

declare(strict_types=1);

use App\Http\Controllers\API\V2\POS\StockAdjustmentController;
use App\Http\Controllers\API\V2\POS\SyncController;
use App\Http\Controllers\API\V2\POS\TransactionHistoryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| POS Synchronization API V2 Routes (Hermetic)
|--------------------------------------------------------------------------
|
| Unified outbox push (per-item isolation + idempotency + authoritative balances)
| and unified full/delta pull with server-only cursor.
|
*/
Route::prefix('pos')->name('pos.')->middleware(['auth:sanctum', 'pos.device'])->group(function () {
    Route::prefix('sync')->name('sync.')->group(function () {
        Route::post('/push', [SyncController::class, 'push'])->name('push');
        Route::get('/pull', [SyncController::class, 'pull'])->name('pull');
    });

    Route::get('/transactions', [TransactionHistoryController::class, 'index'])->name('transactions.index');

    Route::prefix('stock-adjustments')->name('stock-adjustments.')->group(function () {
        Route::get('/', [StockAdjustmentController::class, 'index'])->name('index');
        Route::post('/', [StockAdjustmentController::class, 'store'])->name('store');
        Route::get('/{id}', [StockAdjustmentController::class, 'show'])->name('show');
        Route::put('/{id}', [StockAdjustmentController::class, 'update'])->name('update');
        Route::delete('/{id}', [StockAdjustmentController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/approve', [StockAdjustmentController::class, 'approve'])->name('approve');
        Route::post('/{id}/reject', [StockAdjustmentController::class, 'reject'])->name('reject');
        Route::post('/{id}/void', [StockAdjustmentController::class, 'void'])->name('void');
    });

    Route::post('/stock/freeze', [StockAdjustmentController::class, 'freeze'])->name('stock.freeze');
    Route::post('/stock/unfreeze', [StockAdjustmentController::class, 'unfreeze'])->name('stock.unfreeze');
});
