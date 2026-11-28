<?php

use Illuminate\Support\Facades\Route;
use Modules\Resellers\Http\Controllers\Admin\ApplicationReviewController;
use Modules\Resellers\Http\Controllers\Admin\ResellerController;
use Modules\Resellers\Http\Controllers\Api\ApplicationController;
use Modules\Resellers\Http\Controllers\Api\ProfileController;

/*
| Resellers module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml.
|
| Marketing by commission only: no reseller store, product lists, pricing or selling routes exist (D-A, D-82).
| Marketer-only areas use the "reseller.active" middleware (ResellerEligibility).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::middleware(['auth:sanctum', 'role:customer,reseller'])->group(function () {
        Route::post('reseller-applications', [ApplicationController::class, 'store'])->name('reseller-applications.store');
        Route::get('reseller-applications/current', [ApplicationController::class, 'current'])->name('reseller-applications.current');
        Route::patch('reseller-applications/current', [ApplicationController::class, 'resubmit'])->name('reseller-applications.resubmit');
    });

    // Marketer area: approved and not suspended (ResellerEligibility). Own data only.
    Route::prefix('reseller')->name('reseller.')->middleware(['auth:sanctum', 'reseller.active'])->group(function () {
        Route::get('profile', [ProfileController::class, 'show'])->name('profile');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::middleware('permission:resellers.view')->group(function () {
            Route::get('resellers', [ResellerController::class, 'index'])->name('resellers.index');
            Route::get('resellers/{resellerId}', [ResellerController::class, 'show'])->name('resellers.show');
        });

        Route::middleware('permission:resellers.manage')->group(function () {
            Route::post('resellers/{resellerId}/suspend', [ResellerController::class, 'suspend'])->name('resellers.suspend');
            Route::post('resellers/{resellerId}/reactivate', [ResellerController::class, 'reactivate'])->name('resellers.reactivate');
        });

        Route::middleware('permission:reseller_applications.review')->group(function () {
            Route::get('reseller-applications', [ApplicationReviewController::class, 'index'])->name('reseller-applications.index');
            Route::get('reseller-applications/{application:public_id}', [ApplicationReviewController::class, 'show'])->name('reseller-applications.show');
            Route::get('reseller-applications/{application:public_id}/id-proof', [ApplicationReviewController::class, 'idProof'])->name('reseller-applications.id-proof');
            Route::post('reseller-applications/{application:public_id}/decision', [ApplicationReviewController::class, 'decide'])->name('reseller-applications.decision');
            Route::post('reseller-applications/{application:public_id}/allow-reapply', [ApplicationReviewController::class, 'allowReapply'])->name('reseller-applications.allow-reapply');
        });
    });
});
