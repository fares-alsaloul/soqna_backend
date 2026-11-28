<?php

use Illuminate\Support\Facades\Route;
use Modules\Reviews\Http\Controllers\Admin\ModerationController;
use Modules\Reviews\Http\Controllers\ReviewController;

/*
| Reviews module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. Buyers review what they received (D-51).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::get('products/{productSlug}/reviews', [ReviewController::class, 'index'])->middleware('throttle:60,1')->name('products.reviews');

    Route::middleware(['auth:sanctum', 'role:customer,reseller'])->group(function () {
        Route::post('order-items/{orderItemId}/review', [ReviewController::class, 'upsert'])->whereNumber('orderItemId')->middleware('throttle:20,1')->name('order-items.review');
        Route::post('reviews/{reviewId}/reports', [ReviewController::class, 'report'])->whereNumber('reviewId')->middleware('throttle:10,1')->name('reviews.reports');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:reviews.moderate'])->group(function () {
        Route::get('review-reports', [ModerationController::class, 'reports'])->name('review-reports.index');
        Route::post('review-reports/{reportId}/resolve', [ModerationController::class, 'resolve'])->whereNumber('reportId')->name('review-reports.resolve');
        Route::post('reviews/{reviewId}/hide', [ModerationController::class, 'hide'])->whereNumber('reviewId')->name('reviews.hide');
    });
});
