<?php

use Illuminate\Support\Facades\Route;
use Modules\Reels\Http\Controllers\Admin\ReelAdminController;
use Modules\Reels\Http\Controllers\ReelController;

/*
| Reels module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml.
|
| Only staff upload (D-73, BR-200). No comments route exists (D-74, BR-201).
| Browsing reels never records a referral click (BR-199).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // App: browsing is public (guests use a visitor token for views); liking needs an account.
    Route::prefix('reels')->name('reels.')->group(function () {
        Route::get('/', [ReelController::class, 'index'])->middleware('throttle:60,1')->name('index');
        Route::get('{reelId}', [ReelController::class, 'show'])->middleware('throttle:60,1')->name('show');
        Route::post('{reelId}/views', [ReelController::class, 'view'])->middleware('throttle:120,1')->name('views');
        Route::post('{reelId}/shares', [ReelController::class, 'share'])->middleware('throttle:30,1')->name('shares');
        Route::middleware('auth:sanctum')->group(function () {
            Route::put('{reelId}/like', [ReelController::class, 'like'])->middleware('throttle:60,1')->name('like');
            Route::delete('{reelId}/like', [ReelController::class, 'unlike'])->middleware('throttle:60,1')->name('unlike');
        });
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin/reels')->name('admin.reels.')->middleware(['auth:sanctum', 'staff', 'permission:reels.manage'])->group(function () {
        Route::get('/', [ReelAdminController::class, 'index'])->name('index');
        Route::post('/', [ReelAdminController::class, 'store'])->middleware('throttle:30,1')->name('store');
        Route::get('{reelId}', [ReelAdminController::class, 'show'])->name('show');
        Route::patch('{reelId}', [ReelAdminController::class, 'update'])->name('update');
    });
});
