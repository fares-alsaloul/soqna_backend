<?php

use Illuminate\Support\Facades\Route;
use Modules\Promotions\Http\Controllers\Admin\PromoAdAdminController;
use Modules\Promotions\Http\Controllers\PromoAdController;

/*
| Promotions module API routes (D-162).
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. Ads are images only: no discount is created here (D-33, D-97).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // App and web store: public; a bearer token, if present, selects the "signed in" audience.
    Route::get('promo-ads', [PromoAdController::class, 'index'])->middleware('throttle:60,1')->name('promo-ads.index');
    Route::get('promo-banners', [PromoAdController::class, 'banners'])->middleware('throttle:60,1')->name('promo-banners.index');

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41).
    Route::prefix('admin/promo-ads')->name('admin.promo-ads.')->middleware(['auth:sanctum', 'staff', 'permission:promotions.manage'])->group(function () {
        Route::get('/', [PromoAdAdminController::class, 'index'])->name('index');
        Route::post('/', [PromoAdAdminController::class, 'store'])->middleware('throttle:30,1')->name('store');
        Route::get('{promoAdId}', [PromoAdAdminController::class, 'show'])->name('show');
        Route::patch('{promoAdId}', [PromoAdAdminController::class, 'update'])->name('update');
        Route::post('{promoAdId}/image', [PromoAdAdminController::class, 'image'])->middleware('throttle:30,1')->name('image');
        Route::delete('{promoAdId}', [PromoAdAdminController::class, 'destroy'])->name('destroy');
    });
});
