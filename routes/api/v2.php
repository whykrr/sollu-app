<?php

declare(strict_types=1);

use App\Http\Controllers\API\V2\POS\DocumentDraftController;
use App\Http\Controllers\API\V2\POS\InventoryItemController;
use App\Http\Controllers\API\V2\POS\StockAdjustmentController;
use App\Http\Controllers\API\V2\POS\StockConversionController;
use App\Http\Controllers\API\V2\POS\StockConversionTemplateController;
use App\Http\Controllers\API\V2\POS\StockTransferController;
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

    Route::prefix('inventory/items')->name('inventory.items.')->group(function () {
        Route::get('/', [InventoryItemController::class, 'index'])->name('index');
        Route::get('/{id}', [InventoryItemController::class, 'show'])->whereUuid('id')->name('show');
        Route::get('/{id}/movements', [InventoryItemController::class, 'movements'])->whereUuid('id')->name('movements');
        Route::patch('/{id}/minimum-stock', [InventoryItemController::class, 'updateMinimumStock'])->whereUuid('id')->name('minimum-stock.update');
        Route::patch('/{id}/toggle-tracking', [InventoryItemController::class, 'toggleTracking'])->whereUuid('id')->name('toggle-tracking');
    });

    Route::prefix('drafts')->name('drafts.')->group(function () {
        Route::get('/', [DocumentDraftController::class, 'index'])->name('index');
        Route::get('/counts', [DocumentDraftController::class, 'counts'])->name('counts');
        Route::post('/', [DocumentDraftController::class, 'store'])->name('store');
        Route::get('/{id}', [DocumentDraftController::class, 'show'])->whereUuid('id')->name('show');
        Route::put('/{id}', [DocumentDraftController::class, 'update'])->whereUuid('id')->name('update');
        Route::delete('/{id}', [DocumentDraftController::class, 'destroy'])->whereUuid('id')->name('destroy');
        Route::get('/{id}/assignable-users', [DocumentDraftController::class, 'assignableUsers'])->whereUuid('id')->name('assignable-users');
        Route::post('/{id}/assign', [DocumentDraftController::class, 'assign'])->whereUuid('id')->name('assign');
        Route::post('/{id}/reclaim', [DocumentDraftController::class, 'reclaim'])->whereUuid('id')->name('reclaim');
    });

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

    Route::prefix('stock-conversions')->name('stock-conversions.')->group(function () {
        Route::get('/', [StockConversionController::class, 'index'])->name('index');
        Route::get('/outlets', [StockConversionController::class, 'outlets'])->name('outlets');
        Route::get('/search-items', [StockConversionController::class, 'searchItems'])->name('search-items');
        Route::get('/resolve-factors', [StockConversionController::class, 'resolveFactors'])->name('resolve-factors');
        Route::post('/', [StockConversionController::class, 'store'])->name('store');
        Route::get('/{id}', [StockConversionController::class, 'show'])->name('show');
        Route::put('/{id}', [StockConversionController::class, 'update'])->name('update');
        Route::delete('/{id}', [StockConversionController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/approve', [StockConversionController::class, 'approve'])->name('approve');
        Route::post('/{id}/reject', [StockConversionController::class, 'reject'])->name('reject');
        Route::post('/{id}/receive', [StockConversionController::class, 'receive'])->name('receive');
        Route::post('/{id}/void', [StockConversionController::class, 'void'])->name('void');
    });

    Route::prefix('stock-conversion-templates')->name('stock-conversion-templates.')->group(function () {
        Route::get('/', [StockConversionTemplateController::class, 'index'])->name('index');
        Route::post('/', [StockConversionTemplateController::class, 'store'])->name('store');
        Route::put('/{id}', [StockConversionTemplateController::class, 'update'])->name('update');
        Route::delete('/{id}', [StockConversionTemplateController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('stock-transfers')->name('stock-transfers.')->group(function () {
        Route::get('/', [StockTransferController::class, 'index'])->name('index');
        Route::get('/outlets', [StockTransferController::class, 'outlets'])->name('outlets');
        Route::get('/search-items', [StockTransferController::class, 'searchItems'])->name('search-items');
        Route::post('/', [StockTransferController::class, 'store'])->name('store');
        Route::get('/{id}', [StockTransferController::class, 'show'])->name('show');
        Route::put('/{id}', [StockTransferController::class, 'update'])->name('update');
        Route::delete('/{id}', [StockTransferController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/approve', [StockTransferController::class, 'approve'])->name('approve');
        Route::post('/{id}/reject', [StockTransferController::class, 'reject'])->name('reject');
        Route::post('/{id}/receive', [StockTransferController::class, 'receive'])->name('receive');
        Route::post('/{id}/void', [StockTransferController::class, 'void'])->name('void');
    });
});
