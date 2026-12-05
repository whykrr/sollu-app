<?php

declare(strict_types=1);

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
});
