<?php

use App\Enums\FeatureEnum;
use App\Http\Controllers\App\Sales\InvoiceController;
use App\Http\Controllers\App\Sales\PosTransactionController;
use App\Http\Controllers\App\Sales\SalesInvoiceController;
use App\Http\Controllers\App\Sales\ShiftController;
use Illuminate\Support\Facades\Route;

Route::prefix('sales')->name('sales.')->group(function () {
    Route::prefix('pos')
        ->name('pos.')
        ->middleware(['plan.feature:'.FeatureEnum::POS->value])
        ->group(function () {
            Route::get('/', [PosTransactionController::class, 'index'])
                ->middleware('permission:transaction.view')
                ->name('index');

            Route::get('/{transaction}', [PosTransactionController::class, 'show'])
                ->middleware('permission:transaction.view')
                ->name('show');
        });

    Route::prefix('invoices')
        ->name('invoices.')
        ->middleware(['plan.feature:'.FeatureEnum::INVOICE_DEBT->value])
        ->group(function () {
            Route::get('/', [SalesInvoiceController::class, 'index'])
                ->middleware('permission:transaction.view')
                ->name('index');

            Route::post('/', [SalesInvoiceController::class, 'store'])
                ->middleware('permission:transaction.create')
                ->name('store');

            Route::get('/{transaction}', [SalesInvoiceController::class, 'show'])
                ->middleware('permission:transaction.view')
                ->name('show');

            Route::put('/{transaction}', [SalesInvoiceController::class, 'update'])
                ->name('update');

            Route::delete('/{transaction}', [SalesInvoiceController::class, 'destroy'])
                ->name('destroy');

            Route::post('/{transaction}/approve', [SalesInvoiceController::class, 'approve'])
                ->middleware('permission:transaction.validation_supervision')
                ->name('approve');

            Route::post('/{transaction}/reject', [SalesInvoiceController::class, 'reject'])
                ->middleware('permission:transaction.validation_supervision')
                ->name('reject');

            Route::post('/{transaction}/issue', [SalesInvoiceController::class, 'issue'])
                ->middleware('permission:transaction.issue_invoice')
                ->name('issue');

            Route::post('/{transaction}/payment', [SalesInvoiceController::class, 'recordPayment'])
                ->middleware('permission:transaction.record_payment')
                ->name('record-payment');

            Route::put('/{transaction}/due-date', [SalesInvoiceController::class, 'updateDueDate'])
                ->middleware('permission:transaction.edit_due_date')
                ->name('update-due-date');

            Route::post('/{transaction}/cancel', [SalesInvoiceController::class, 'cancel'])
                ->middleware('permission:transaction.void')
                ->name('cancel');

            // Download PDF
            Route::get('/{transaction}/pdf', [InvoiceController::class, 'downloadPdf'])
                ->middleware('permission:transaction.view')
                ->name('pdf');
        });

    Route::middleware('plan.feature:'.FeatureEnum::SHIFT_CASHIER->value)->group(function () {
        Route::resource('shifts', ShiftController::class)->only(['index', 'show']);
        Route::post('shifts/{shift}/force-close', [ShiftController::class, 'forceClose'])
            ->middleware('permission:transaction.validation_supervision')
            ->name('shifts.force-close');
    });
});
