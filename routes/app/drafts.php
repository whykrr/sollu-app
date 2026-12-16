<?php

declare(strict_types=1);

use App\Http\Controllers\App\Draft\DocumentDraftController;
use Illuminate\Support\Facades\Route;

Route::get('/drafts', [DocumentDraftController::class, 'index'])->name('drafts.index');

Route::prefix('api/internal/drafts')->name('api.internal.drafts.')->group(function () {
    Route::get('/counts', [DocumentDraftController::class, 'counts'])->name('counts');
    Route::get('/module/{documentType}', [DocumentDraftController::class, 'byModule'])->name('by-module');
    Route::post('/', [DocumentDraftController::class, 'store'])->name('store');
    Route::get('/{draft}', [DocumentDraftController::class, 'show'])->whereUuid('draft')->name('show');
    Route::put('/{draft}', [DocumentDraftController::class, 'update'])->whereUuid('draft')->name('update');
    Route::delete('/{draft}', [DocumentDraftController::class, 'destroy'])->whereUuid('draft')->name('destroy');
    Route::post('/{draft}/prepare-resume', [DocumentDraftController::class, 'prepareResume'])->whereUuid('draft')->name('prepare-resume');
    Route::get('/{draft}/assignable-users', [DocumentDraftController::class, 'assignableUsers'])->whereUuid('draft')->name('assignable-users');
    Route::post('/{draft}/assign', [DocumentDraftController::class, 'assign'])->whereUuid('draft')->name('assign');
    Route::post('/{draft}/reclaim', [DocumentDraftController::class, 'reclaim'])->whereUuid('draft')->name('reclaim');
});
