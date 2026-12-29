<?php

use App\Enums\FeatureEnum;
use App\Enums\PermissionEnum;
use App\Http\Controllers\App\Inventory\InventoryMovementController;
use App\Http\Controllers\App\Inventory\LandedCostController;
use App\Http\Controllers\App\Inventory\OutletFreezeController;
use App\Http\Controllers\App\Inventory\RawMaterialController;
use App\Http\Controllers\App\Inventory\StockAdjustmentController;
use App\Http\Controllers\App\Inventory\StockConsumptionController;
use App\Http\Controllers\App\Inventory\StockController;
use App\Http\Controllers\App\Inventory\StockConversionController;
use App\Http\Controllers\App\Inventory\StockConversionTemplateController;
use App\Http\Controllers\App\Inventory\StockOpeningBalanceController;
use App\Http\Controllers\App\Inventory\StockOpnameController;
use App\Http\Controllers\App\Inventory\StockPurchasesController;
use App\Http\Controllers\App\Inventory\StockTransferController;
use App\Http\Controllers\App\Inventory\SupplierController;
use Illuminate\Support\Facades\Route;

Route::prefix('inventories')->group(function () {
    // inventories.* group
    Route::middleware('plan.feature:'.FeatureEnum::INVENTORY_MANAGEMENT->value)
        ->name('inventories.')
        ->group(function () {
            Route::redirect('stocks', '/inventories/items', 301);
            Route::get('items', [StockController::class, 'index'])->name('items.index');
            Route::get('items/export-csv', [StockController::class, 'exportCsv'])->name('items.export-csv');
            Route::get('items/export-pdf-list', [StockController::class, 'exportPdfList'])->name('items.export-pdf-list');
            Route::get('items/{id}', [StockController::class, 'show'])->name('items.show');
            Route::get('items/{id}/movements', [StockController::class, 'movements'])->name('items.movements');
            Route::patch('items/{id}/minimum-stock', [StockController::class, 'updateMinimumStock'])->name('items.minimum-stock.update');
            Route::patch('items/{id}/toggle-tracking', [StockController::class, 'toggleTracking'])
                ->name('items.toggle-tracking')
                ->middleware('can:'.PermissionEnum::INVENTORY_UPDATE->value);
            Route::get('items/{id}/export-pdf', [StockController::class, 'exportPdf'])->name('items.export.pdf');

            Route::middleware('plan.feature:'.FeatureEnum::STOCK_MOVEMENTS->value)->group(function () {
                Route::get('movements', [InventoryMovementController::class, 'index'])->name('movements.index');
            });
        });

    // inventory.* group
    Route::middleware('plan.feature:'.FeatureEnum::INVENTORY_MANAGEMENT->value)
        ->name('inventory.')->group(function () {
            // Raw Materials
            Route::middleware([])->group(function () {
                Route::get('raw-materials/export', [RawMaterialController::class, 'export'])->name('raw-materials.export');
                Route::get('raw-materials/import/template', [RawMaterialController::class, 'importTemplate'])->name('raw-materials.importTemplate');
                Route::post('raw-materials/import', [RawMaterialController::class, 'import'])->name('raw-materials.import');
                Route::get('raw-materials', [RawMaterialController::class, 'index'])->name('raw-materials.index');
                Route::post('raw-materials', [RawMaterialController::class, 'store'])->name('raw-materials.store');
                Route::put('raw-materials/{id}', [RawMaterialController::class, 'update'])->name('raw-materials.update');
                Route::delete('raw-materials/{id}', [RawMaterialController::class, 'destroy'])->name('raw-materials.destroy');
            });

            // Suppliers
            Route::middleware('plan.feature:'.FeatureEnum::PURCHASE_SUPPLIER->value)->group(function () {
                Route::get('suppliers/search-items', [SupplierController::class, 'searchItems'])->name('suppliers.search-items');
                Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
                Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
                Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->name('suppliers.show');
                Route::put('suppliers/{id}', [SupplierController::class, 'update'])->name('suppliers.update');
                Route::delete('suppliers/{id}', [SupplierController::class, 'destroy'])->name('suppliers.destroy');
            });

            // Purchases
            Route::middleware('plan.feature:'.FeatureEnum::PURCHASE_ORDER->value)->group(function () {
                Route::get('purchases/search-items', [StockPurchasesController::class, 'searchItems'])->name('purchases.search-items');
                Route::get('purchases/last-prices', [StockPurchasesController::class, 'lastPrices'])->name('purchases.last-prices');
                Route::get('purchases/export-csv', [StockPurchasesController::class, 'exportCsv'])->name('purchases.export-csv');
                Route::get('purchases', [StockPurchasesController::class, 'index'])->name('purchases.index');
                Route::post('purchases', [StockPurchasesController::class, 'store'])->name('purchases.store');
                Route::get('purchases/{id}', [StockPurchasesController::class, 'show'])->name('purchases.show');
                Route::put('purchases/{id}', [StockPurchasesController::class, 'update'])->name('purchases.update');
                Route::delete('purchases/{id}', [StockPurchasesController::class, 'destroy'])->name('purchases.destroy');
                Route::post('purchases/{id}/submit', [StockPurchasesController::class, 'submit'])->name('purchases.submit');
                Route::post('purchases/{id}/approve', [StockPurchasesController::class, 'approve'])->name('purchases.approve');
                Route::post('purchases/{id}/reject', [StockPurchasesController::class, 'reject'])->name('purchases.reject');
                Route::post('purchases/{id}/order', [StockPurchasesController::class, 'order'])->name('purchases.order');
                Route::post('purchases/{id}/cancel', [StockPurchasesController::class, 'cancel'])->name('purchases.cancel');
                Route::get('purchases/{id}/pdf', [StockPurchasesController::class, 'pdf'])->name('purchases.pdf');

                // Stock-mutating Purchase endpoints (Stock Freeze Guard)
                Route::middleware(['stock.not.frozen'])->group(function () {
                    Route::post('purchases/direct', [StockPurchasesController::class, 'directStore'])->name('purchases.direct');
                    Route::post('purchases/{id}/receive', [StockPurchasesController::class, 'receive'])->name('purchases.receive');
                    Route::post('purchases/{id}/void', [StockPurchasesController::class, 'void'])->name('purchases.void');
                    Route::post('purchases/receipts/{id}/void', [StockPurchasesController::class, 'voidReceipt'])->name('purchases.receipts.void');
                    Route::post('purchases/returns', [StockPurchasesController::class, 'returnStore'])->name('purchases.returns.store');
                    Route::post('purchases/returns/{id}/void', [StockPurchasesController::class, 'voidReturn'])->name('purchases.returns.void');
                });

                // Goods Receipts & Returns PDF
                Route::get('purchases/receipts/{id}/pdf', [StockPurchasesController::class, 'receiptPdf'])->name('purchases.receipts.pdf');
                Route::get('purchases/returns/{id}/pdf', [StockPurchasesController::class, 'returnPdf'])->name('purchases.returns.pdf');
            });

            // Landed Costs (Biaya Tambahan Pembelian)
            Route::prefix('landed-costs')
                ->name('landed-costs.')
                ->middleware('plan.feature:'.FeatureEnum::LANDED_COST->value)
                ->group(function () {
                    Route::get('/', [LandedCostController::class, 'index'])->name('index');
                    Route::get('search-receipts', [LandedCostController::class, 'searchReceipts'])->name('search-receipts');
                    Route::post('preview', [LandedCostController::class, 'previewAllocation'])->name('preview');
                    Route::get('{landedCost}/pdf', [LandedCostController::class, 'exportPdf'])->name('export.pdf');
                    Route::get('{landedCost}', [LandedCostController::class, 'show'])->name('show');
                    Route::delete('{landedCost}', [LandedCostController::class, 'destroy'])->name('destroy');
                    Route::post('{landedCost}/reject', [LandedCostController::class, 'reject'])->name('reject');

                    Route::middleware(['stock.not.frozen'])->group(function () {
                        Route::post('/', [LandedCostController::class, 'store'])->name('store');
                        Route::put('{landedCost}', [LandedCostController::class, 'update'])->name('update');
                        Route::post('{landedCost}/approve', [LandedCostController::class, 'approve'])->name('approve');
                        Route::post('{landedCost}/void', [LandedCostController::class, 'void'])->name('void');
                    });
                });

            // Internal Consumptions (Pemakaian Internal)
            Route::prefix('consumptions')
                ->name('consumptions.')
                ->middleware('plan.feature:'.FeatureEnum::INTERNAL_CONSUMPTION->value)
                ->group(function () {
                    Route::get('/', [StockConsumptionController::class, 'index'])->name('index');
                    Route::get('search-items', [StockConsumptionController::class, 'searchItems'])->name('search-items');
                    Route::get('{consumption}/pdf', [StockConsumptionController::class, 'exportPdf'])->name('export.pdf');
                    Route::get('{consumption}', [StockConsumptionController::class, 'show'])->name('show');
                    Route::delete('{consumption}', [StockConsumptionController::class, 'destroy'])->name('destroy');
                    Route::post('{consumption}/reject', [StockConsumptionController::class, 'reject'])->name('reject');

                    Route::middleware(['stock.not.frozen'])->group(function () {
                        Route::post('/', [StockConsumptionController::class, 'store'])->name('store');
                        Route::put('{consumption}', [StockConsumptionController::class, 'update'])->name('update');
                        Route::post('{consumption}/approve', [StockConsumptionController::class, 'approve'])->name('approve');
                        Route::post('{consumption}/void', [StockConsumptionController::class, 'void'])->name('void');
                    });
                });

            // Stock Opnames
            Route::middleware('plan.feature:'.FeatureEnum::STOCK_OPNAME->value)->group(function () {
                Route::get('stock-opnames', [StockOpnameController::class, 'index'])->name('opnames.index');
                Route::get('stock-opnames/search-items', [StockOpnameController::class, 'searchItems'])->name('opnames.search-items');
                Route::get('stock-opnames/categories', [StockOpnameController::class, 'categories'])->name('opnames.categories');
                Route::post('stock-opnames/sessions', [StockOpnameController::class, 'initiateSession'])->name('opnames.sessions.store');
                Route::post('stock-opnames', [StockOpnameController::class, 'store'])->name('opnames.store');
                Route::get('stock-opnames/{id}/items', [StockOpnameController::class, 'items'])->name('opnames.items.index');
                Route::patch('stock-opnames/{id}/items', [StockOpnameController::class, 'saveItems'])->name('opnames.items.save');
                Route::post('stock-opnames/{id}/items', [StockOpnameController::class, 'addItems'])->name('opnames.items.add');
                Route::delete('stock-opnames/{id}/items/{inventoryItemId}', [StockOpnameController::class, 'removeItem'])->name('opnames.items.destroy');
                Route::get('stock-opnames/{id}/reconciliation-preview', [StockOpnameController::class, 'reconciliationPreview'])->name('opnames.reconciliation-preview');
                Route::post('stock-opnames/{id}/finalize', [StockOpnameController::class, 'finalize'])->name('opnames.finalize');
                Route::get('stock-opnames/{id}/export-template', [StockOpnameController::class, 'exportTemplate'])->name('opnames.export-template');
                Route::post('stock-opnames/{id}/import-excel', [StockOpnameController::class, 'importExcel'])->name('opnames.import-excel');
                Route::put('stock-opnames/{id}', [StockOpnameController::class, 'update'])->name('opnames.update');
                Route::delete('stock-opnames/{id}', [StockOpnameController::class, 'destroy'])->name('opnames.destroy');
                Route::post('stock-opnames/{id}/approve', [StockOpnameController::class, 'approve'])->name('opnames.approve');
                Route::post('stock-opnames/{id}/reject', [StockOpnameController::class, 'reject'])->name('opnames.reject');
                Route::post('stock-opnames/{id}/reopen', [StockOpnameController::class, 'reopen'])->name('opnames.reopen');
                Route::post('stock-opnames/{id}/void', [StockOpnameController::class, 'void'])->name('opnames.void');
                Route::get('stock-opnames/{id}/pdf', [StockOpnameController::class, 'exportPdf'])->name('opnames.export.pdf');
                Route::get('stock-opnames/{id}', [StockOpnameController::class, 'show'])->name('opnames.show');
            });

            // Opening Balances & Migration Corrections (Non-P&L)
            Route::prefix('opening-balances')->name('opening-balances.')->group(function () {
                Route::get('/', [StockOpeningBalanceController::class, 'index'])->name('index');
                Route::get('search-items', [StockOpeningBalanceController::class, 'searchItems'])->name('search-items');
                Route::post('preview-affected-sales', [StockOpeningBalanceController::class, 'previewAffectedSales'])->name('preview-affected-sales');
                Route::get('template', [StockOpeningBalanceController::class, 'downloadTemplate'])->name('template');
                Route::post('import', [StockOpeningBalanceController::class, 'import'])->name('import');
                Route::post('outlets/{outlet}/lock', [StockOpeningBalanceController::class, 'lockOutlet'])->name('outlets.lock');
                Route::post('outlets/{outlet}/unlock', [StockOpeningBalanceController::class, 'unlockOutlet'])->name('outlets.unlock');
                Route::post('/', [StockOpeningBalanceController::class, 'store'])->name('store');
                Route::get('{openingBalance}/pdf', [StockOpeningBalanceController::class, 'exportPdf'])->name('export.pdf');
                Route::get('{openingBalance}', [StockOpeningBalanceController::class, 'show'])->name('show');
                Route::put('{openingBalance}', [StockOpeningBalanceController::class, 'update'])->name('update');
                Route::delete('{openingBalance}', [StockOpeningBalanceController::class, 'destroy'])->name('destroy');
                Route::post('{openingBalance}/approve', [StockOpeningBalanceController::class, 'approve'])->name('approve');
                Route::post('{openingBalance}/reject', [StockOpeningBalanceController::class, 'reject'])->name('reject');
                Route::post('{openingBalance}/void', [StockOpeningBalanceController::class, 'void'])->name('void');
            });

            // Adjustments
            Route::middleware('plan.feature:'.FeatureEnum::STOCK_ADJUSTMENTS->value)->group(function () {
                Route::get('adjustments', [StockAdjustmentController::class, 'index'])->name('adjustments.index');
                Route::post('adjustments/reclassify', [StockAdjustmentController::class, 'reclassify'])->name('adjustments.reclassify');
                Route::get('adjustments/{id}/pdf', [StockAdjustmentController::class, 'exportPdf'])->name('adjustments.export.pdf');
                Route::get('adjustments/{id}', [StockAdjustmentController::class, 'show'])->name('adjustments.show');
                Route::delete('adjustments/{stock_adjustment}', [StockAdjustmentController::class, 'destroy'])->name('adjustments.destroy');
                Route::post('adjustments/{stock_adjustment}/reject', [StockAdjustmentController::class, 'reject'])->name('adjustments.reject');
                Route::post('adjustments/{stock_adjustment}/revert-reclassification', [StockAdjustmentController::class, 'revertReclassification'])->name('adjustments.revert-reclassification');

                Route::middleware(['stock.not.frozen'])->group(function () {
                    Route::post('adjustments', [StockAdjustmentController::class, 'store'])->name('adjustments.store');
                    Route::put('adjustments/{stock_adjustment}', [StockAdjustmentController::class, 'update'])->name('adjustments.update');
                    Route::post('adjustments/{stock_adjustment}/approve', [StockAdjustmentController::class, 'approve'])->name('adjustments.approve');
                    Route::post('adjustments/{stock_adjustment}/void', [StockAdjustmentController::class, 'void'])->name('adjustments.void');
                });
            });

            // Outlets (Generic Inventory Outlet Actions)
            Route::middleware([])->group(function () {
                Route::post('outlets/freeze', [OutletFreezeController::class, 'freeze'])->name('outlets.freeze');
                Route::post('outlets/unfreeze', [OutletFreezeController::class, 'unfreeze'])->name('outlets.unfreeze');
            });

            // Transfers
            Route::middleware('plan.feature:'.FeatureEnum::STOCK_TRANSFERS->value)->group(function () {
                Route::get('transfers', [StockTransferController::class, 'index'])->name('transfers.index');
                Route::get('transfers/search-items', [StockTransferController::class, 'searchItems'])->name('transfers.search-items');
                Route::post('transfers', [StockTransferController::class, 'store'])->name('transfers.store');
                Route::get('transfers/{transfer}', [StockTransferController::class, 'show'])->name('transfers.show');
                Route::get('transfers/{transfer}/pdf', [StockTransferController::class, 'exportPdf'])->name('transfers.export.pdf');
                Route::put('transfers/{transfer}', [StockTransferController::class, 'update'])->name('transfers.update');
                Route::delete('transfers/{transfer}', [StockTransferController::class, 'destroy'])->name('transfers.destroy');
                Route::post('transfers/{transfer}/approve', [StockTransferController::class, 'approve'])->name('transfers.approve');
                Route::post('transfers/{transfer}/reject', [StockTransferController::class, 'reject'])->name('transfers.reject');
                Route::post('transfers/{transfer}/ship', [StockTransferController::class, 'ship'])->name('transfers.ship');
                Route::post('transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->name('transfers.receive');
                Route::post('transfers/{transfer}/void', [StockTransferController::class, 'void'])->name('transfers.void');
            });

            // Stock Conversions
            Route::middleware('plan.feature:'.FeatureEnum::STOCK_CONVERSIONS->value)->group(function () {
                Route::get('conversions', [StockConversionController::class, 'index'])->name('conversions.index');
                Route::get('conversions/search-items', [StockConversionController::class, 'searchItems'])->name('conversions.search-items');
                Route::get('conversions/resolve-factors', [StockConversionController::class, 'resolveFactors'])->name('conversions.resolve-factors');

                Route::get('conversions/templates', [StockConversionTemplateController::class, 'index'])->name('conversions.templates.index');
                Route::post('conversions/templates', [StockConversionTemplateController::class, 'store'])->name('conversions.templates.store');
                Route::put('conversions/templates/{template}', [StockConversionTemplateController::class, 'update'])->name('conversions.templates.update');
                Route::delete('conversions/templates/{template}', [StockConversionTemplateController::class, 'destroy'])->name('conversions.templates.destroy');

                Route::post('conversions', [StockConversionController::class, 'store'])->name('conversions.store');
                Route::get('conversions/{conversion}', [StockConversionController::class, 'show'])->name('conversions.show');
                Route::get('conversions/{conversion}/pdf', [StockConversionController::class, 'exportPdf'])->name('conversions.export.pdf');
                Route::put('conversions/{conversion}', [StockConversionController::class, 'update'])->name('conversions.update');
                Route::delete('conversions/{conversion}', [StockConversionController::class, 'destroy'])->name('conversions.destroy');
                Route::post('conversions/{conversion}/approve', [StockConversionController::class, 'approve'])->name('conversions.approve');
                Route::post('conversions/{conversion}/reject', [StockConversionController::class, 'reject'])->name('conversions.reject');
                Route::post('conversions/{conversion}/receive', [StockConversionController::class, 'receive'])->name('conversions.receive');
                Route::post('conversions/{conversion}/void', [StockConversionController::class, 'void'])->name('conversions.void');
            });
        });
});
