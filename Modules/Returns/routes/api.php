<?php

use Illuminate\Support\Facades\Route;
use Modules\Returns\Http\Controllers\Admin\DisputeController;
use Modules\Returns\Http\Controllers\Admin\ReturnController;

/*
| Returns module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. Returns are registered by customer service (D-68).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:returns.manage'])->group(function () {
        Route::get('returns', [ReturnController::class, 'index'])->name('returns.index');
        Route::post('returns', [ReturnController::class, 'store'])->name('returns.store');
        Route::post('returns/{returnId}/decision', [ReturnController::class, 'decide'])->name('returns.decision');
        Route::post('returns/{returnId}/receive', [ReturnController::class, 'receive'])->name('returns.receive');
    });

    // Simple dispute log (D-57).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:disputes.manage'])->group(function () {
        Route::get('disputes', [DisputeController::class, 'index'])->name('disputes.index');
        Route::post('disputes', [DisputeController::class, 'store'])->name('disputes.store');
        Route::post('disputes/{disputeId}/close', [DisputeController::class, 'close'])->whereNumber('disputeId')->name('disputes.close');
    });
});
