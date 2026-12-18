<?php

use App\Enums\FeatureEnum;
use App\Http\Controllers\App\Sales\DirectSaleController;
use App\Http\Controllers\App\Sales\ShiftController;
use App\Http\Controllers\App\Transactions\CashCategoryController;
use App\Http\Controllers\App\Transactions\CashFlowController;
use App\Http\Controllers\App\Transactions\SalesInvoiceController;
use App\Http\Controllers\App\Transactions\SalesReturnController;
use Illuminate\Support\Facades\Route;

Route::prefix('transactions')->name('transactions.')->group(function () {
    // 1. Penjualan Langsung
    Route::prefix('direct-sales')
        ->name('direct-sales.')
        ->middleware(['plan.feature:'.FeatureEnum::POS->value])
        ->group(function () {
            Route::get('/', [DirectSaleController::class, 'index'])
                ->middleware('permission:transaction.view')
                ->name('index');

            Route::get('/{transaction}', [DirectSaleController::class, 'show'])
                ->middleware('permission:transaction.view')
                ->name('show');

            Route::put('/{transaction}/payment-method', [DirectSaleController::class, 'updatePaymentMethod'])
                ->middleware('permission:transaction.view')
                ->name('payment-method.update');
        });

    // 2. Faktur Penjualan (Sales Invoice)
    Route::prefix('invoices')
        ->name('invoices.')
        ->middleware(['plan.feature:'.FeatureEnum::SALES_INVOICE->value])
        ->group(function () {
            Route::get('/', [SalesInvoiceController::class, 'index'])
                ->middleware('permission:sales_invoice.view')
                ->name('index');

            Route::get('/export', [SalesInvoiceController::class, 'export'])
                ->middleware('permission:sales_invoice.view')
                ->name('export');

            Route::get('/form-options', [SalesInvoiceController::class, 'formOptions'])
                ->middleware('permission:sales_invoice.view')
                ->name('form-options');

            Route::post('/', [SalesInvoiceController::class, 'store'])
                ->middleware('permission:sales_invoice.create')
                ->name('store');

            Route::get('/{transaction}', [SalesInvoiceController::class, 'show'])
                ->middleware('permission:sales_invoice.view')
                ->name('show');

            Route::put('/{transaction}', [SalesInvoiceController::class, 'update'])
                ->middleware('permission:sales_invoice.update')
                ->name('update');

            Route::delete('/{transaction}', [SalesInvoiceController::class, 'destroy'])
                ->middleware('permission:sales_invoice.delete')
                ->name('destroy');

            Route::post('/{transaction}/issue', [SalesInvoiceController::class, 'issue'])
                ->middleware('permission:sales_invoice.issue')
                ->name('issue');

            Route::post('/{transaction}/approve', [SalesInvoiceController::class, 'approve'])
                ->middleware('permission:sales_invoice.approve')
                ->name('approve');

            Route::post('/{transaction}/reject', [SalesInvoiceController::class, 'reject'])
                ->middleware('permission:sales_invoice.approve')
                ->name('reject');

            Route::post('/{transaction}/payments', [SalesInvoiceController::class, 'recordPayment'])
                ->middleware('permission:sales_invoice.record_payment')
                ->name('payments.store');

            Route::put('/{transaction}/due-date', [SalesInvoiceController::class, 'updateDueDate'])
                ->middleware('permission:sales_invoice.edit_due_date')
                ->name('due-date.update');

            Route::post('/{transaction}/void', [SalesInvoiceController::class, 'void'])
                ->middleware('permission:sales_invoice.void')
                ->name('void');

            Route::get('/{transaction}/pdf/invoice', [SalesInvoiceController::class, 'downloadInvoicePdf'])
                ->middleware('permission:sales_invoice.view')
                ->name('pdf.invoice');

            Route::get('/{transaction}/pdf/delivery-note', [SalesInvoiceController::class, 'downloadDeliveryNotePdf'])
                ->middleware('permission:sales_invoice.view')
                ->name('pdf.delivery-note');

            Route::get('/{transaction}/payments/{payment}/pdf/receipt', [SalesInvoiceController::class, 'downloadPaymentReceiptPdf'])
                ->middleware('permission:sales_invoice.view')
                ->name('pdf.receipt');
        });

    // 2b. Retur Penjualan & Nota Kredit (Sales Return / Credit Note)
    Route::prefix('sales-returns')
        ->name('sales-returns.')
        ->middleware(['plan.feature:'.FeatureEnum::SALES_RETURN->value])
        ->group(function () {
            Route::get('/', [SalesReturnController::class, 'index'])
                ->middleware('permission:sales_return.view')
                ->name('index');

            Route::get('/search-transactions', [SalesReturnController::class, 'searchTransactions'])
                ->middleware('permission:sales_return.create')
                ->name('search-transactions');

            Route::get('/transactions/{transaction}/preview', [SalesReturnController::class, 'transactionDetail'])
                ->middleware('permission:sales_return.create')
                ->name('transactions.preview');

            Route::post('/', [SalesReturnController::class, 'store'])
                ->middleware('permission:sales_return.create')
                ->name('store');

            Route::get('/{salesReturn}/pdf', [SalesReturnController::class, 'exportPdf'])
                ->middleware('permission:sales_return.view')
                ->name('export.pdf');

            Route::get('/{salesReturn}', [SalesReturnController::class, 'show'])
                ->middleware('permission:sales_return.view')
                ->name('show');

            Route::put('/{salesReturn}', [SalesReturnController::class, 'update'])
                ->middleware('permission:sales_return.update')
                ->name('update');

            Route::delete('/{salesReturn}', [SalesReturnController::class, 'destroy'])
                ->middleware('permission:sales_return.delete')
                ->name('destroy');

            Route::post('/{salesReturn}/approve', [SalesReturnController::class, 'approve'])
                ->middleware('permission:sales_return.validate')
                ->name('approve');

            Route::post('/{salesReturn}/reject', [SalesReturnController::class, 'reject'])
                ->middleware('permission:sales_return.validate')
                ->name('reject');

            Route::post('/{salesReturn}/void', [SalesReturnController::class, 'void'])
                ->middleware('permission:sales_return.void')
                ->name('void');
        });

    // 3. Shift Kasir
    Route::middleware('plan.feature:'.FeatureEnum::SHIFT_CASHIER->value)->group(function () {
        Route::resource('shifts', ShiftController::class)->only(['index', 'show']);
        Route::post('shifts/{shift}/force-close', [ShiftController::class, 'forceClose'])
            ->middleware('permission:transaction.validation_supervision')
            ->name('shifts.force-close');
    });

    // 4. Kas & Arus Kas (Cash Flow)
    Route::prefix('cash-flows')
        ->name('cash-flows.')
        ->middleware(['plan.feature:'.FeatureEnum::CASH_FLOW->value])
        ->group(function () {
            Route::get('/', [CashFlowController::class, 'index'])
                ->middleware('permission:cash_flow.view')
                ->name('index');

            Route::get('/export', [CashFlowController::class, 'export'])
                ->middleware('permission:cash_flow.view')
                ->name('export');

            Route::get('/form-options', [CashFlowController::class, 'formOptions'])
                ->middleware('permission:cash_flow.view')
                ->name('form-options');

            Route::prefix('categories')
                ->name('categories.')
                ->group(function () {
                    Route::get('/', [CashCategoryController::class, 'index'])
                        ->middleware('permission:cash_flow.view')
                        ->name('index');

                    Route::post('/', [CashCategoryController::class, 'store'])
                        ->middleware('permission:cash_flow.category.manage')
                        ->name('store');

                    Route::put('/{cashCategory}', [CashCategoryController::class, 'update'])
                        ->middleware('permission:cash_flow.category.manage')
                        ->name('update');

                    Route::delete('/{cashCategory}', [CashCategoryController::class, 'destroy'])
                        ->middleware('permission:cash_flow.category.manage')
                        ->name('destroy');
                });

            Route::post('/', [CashFlowController::class, 'store'])
                ->middleware('permission:cash_flow.create')
                ->name('store');

            Route::get('/{cashTransaction}', [CashFlowController::class, 'show'])
                ->middleware('permission:cash_flow.view')
                ->name('show');

            Route::put('/{cashTransaction}', [CashFlowController::class, 'update'])
                ->middleware('permission:cash_flow.update')
                ->name('update');

            Route::delete('/{cashTransaction}', [CashFlowController::class, 'destroy'])
                ->middleware('permission:cash_flow.delete')
                ->name('destroy');

            Route::post('/{cashTransaction}/approve', [CashFlowController::class, 'approve'])
                ->middleware('permission:cash_flow.approve')
                ->name('approve');

            Route::post('/{cashTransaction}/reject', [CashFlowController::class, 'reject'])
                ->middleware('permission:cash_flow.approve')
                ->name('reject');

            Route::post('/{cashTransaction}/void', [CashFlowController::class, 'void'])
                ->middleware('permission:cash_flow.void')
                ->name('void');

            Route::get('/{cashTransaction}/pdf', [CashFlowController::class, 'downloadVoucherPdf'])
                ->middleware('permission:cash_flow.view')
                ->name('pdf');
        });
});
