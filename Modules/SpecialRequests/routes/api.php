<?php

use Illuminate\Support\Facades\Route;
use Modules\SpecialRequests\Http\Controllers\Admin\SpecialRequestAdminController;
use Modules\SpecialRequests\Http\Controllers\SpecialRequestController;

/*
| SpecialRequests module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml.
|
| No stock, money, commission or attribution (BR-196, BR-205). Buying is a normal order at the catalog price (BR-203).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::middleware(['auth:sanctum', 'role:customer,reseller'])->prefix('special-requests')->name('special-requests.')->group(function () {
        Route::post('/', [SpecialRequestController::class, 'store'])->middleware('throttle:5,60')->name('store');
        Route::get('/', [SpecialRequestController::class, 'index'])->middleware('throttle:60,1')->name('index');
        Route::get('{specialRequestId}', [SpecialRequestController::class, 'show'])->middleware('throttle:60,1')->name('show');
        Route::post('{specialRequestId}/cancel', [SpecialRequestController::class, 'cancel'])->middleware('throttle:20,1')->name('cancel');
        Route::post('{specialRequestId}/offer/accept', [SpecialRequestController::class, 'accept'])->middleware('throttle:20,1')->name('offer.accept');
        Route::post('{specialRequestId}/offer/decline', [SpecialRequestController::class, 'decline'])->middleware('throttle:20,1')->name('offer.decline');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Customer images and descriptions only with the permission (BR-197).
    Route::prefix('admin/special-requests')->name('admin.special-requests.')
        ->middleware(['auth:sanctum', 'staff', 'permission:special_requests.manage'])->group(function () {
            Route::get('/', [SpecialRequestAdminController::class, 'index'])->name('index');
            Route::get('{specialRequestId}', [SpecialRequestAdminController::class, 'show'])->name('show');
            Route::get('{specialRequestId}/images/{imageId}', [SpecialRequestAdminController::class, 'image'])->whereNumber('imageId')->name('image');
            Route::post('{specialRequestId}/assign', [SpecialRequestAdminController::class, 'assign'])->name('assign');
            Route::post('{specialRequestId}/offers', [SpecialRequestAdminController::class, 'offer'])->name('offers');
            Route::post('{specialRequestId}/status', [SpecialRequestAdminController::class, 'status'])->name('status');
        });
});
