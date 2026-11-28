<?php

use Illuminate\Support\Facades\Route;
use Modules\Referrals\Http\Controllers\Admin\CommissionRuleController;
use Modules\Referrals\Http\Controllers\Admin\ReferralLinkController;
use Modules\Referrals\Http\Controllers\Api\MarketerController;
use Modules\Referrals\Http\Controllers\Api\ReferralTrackingController;

/*
| Referrals module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml; permissions follow docs/security/permissions-matrix.md.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Public referral tracking (no authentication; a bearer token is used when the app sends one).
    Route::prefix('referrals')->name('referrals.')->group(function () {
        Route::post('visitors', [ReferralTrackingController::class, 'visitor'])->middleware('throttle:referral-visitors')->name('visitors.store');
        Route::post('visits', [ReferralTrackingController::class, 'visit'])->middleware('throttle:referral-visits')->name('visits.store');
        Route::post('redeem-code', [ReferralTrackingController::class, 'redeem'])->middleware('throttle:referral-visits')->name('redeem-code');
        Route::post('install-referrer', [ReferralTrackingController::class, 'installReferrer'])->middleware('throttle:referral-install')->name('install-referrer');
    });

    // Marketer area: approved and not suspended (ResellerEligibility). Own data only.
    Route::prefix('referrals')->name('referrals.')->middleware(['auth:sanctum', 'reseller.active'])->group(function () {
        Route::get('products', [MarketerController::class, 'products'])->name('products.index');
        Route::get('products/{productId}', [MarketerController::class, 'product'])->name('products.show');
        Route::get('links', [MarketerController::class, 'links'])->name('links.index');
        Route::post('links', [MarketerController::class, 'storeLink'])->name('links.store');
        Route::get('links/{linkId}', [MarketerController::class, 'link'])->name('links.show');
        Route::post('links/{linkId}/disable', [MarketerController::class, 'disable'])->name('links.disable');
        Route::post('links/{linkId}/enable', [MarketerController::class, 'enable'])->name('links.enable');
        Route::get('links/{linkId}/stats', [MarketerController::class, 'stats'])->name('links.stats');
        Route::get('links/{linkId}/share', [MarketerController::class, 'share'])->name('links.share');
        Route::get('linked-customers', [MarketerController::class, 'linkedCustomers'])->name('linked-customers');
        Route::post('commission-estimate', [MarketerController::class, 'commissionEstimate'])->name('commission-estimate');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::middleware('permission:referral_links.view')->group(function () {
            Route::get('referral-links', [ReferralLinkController::class, 'index'])->name('referral-links.index');
            Route::get('referral-links/{linkId}/stats', [ReferralLinkController::class, 'stats'])->name('referral-links.stats');
        });

        Route::middleware('permission:referral_links.disable')->group(function () {
            Route::post('referral-links/{linkId}/disable', [ReferralLinkController::class, 'disable'])->name('referral-links.disable');
            Route::post('referral-links/{linkId}/enable', [ReferralLinkController::class, 'enable'])->name('referral-links.enable');
        });

        Route::middleware('permission:commission_rules.view')->group(function () {
            Route::get('commission-rules', [CommissionRuleController::class, 'index'])->name('commission-rules.index');
        });

        Route::middleware('permission:commission_rules.manage')->group(function () {
            Route::post('commission-rules', [CommissionRuleController::class, 'store'])->name('commission-rules.store');
            Route::post('commission-rules/preview', [CommissionRuleController::class, 'preview'])->name('commission-rules.preview');
            Route::post('commission-rules/{rule}/pause', [CommissionRuleController::class, 'pause'])->whereNumber('rule')->name('commission-rules.pause');
            Route::post('commission-rules/{rule}/resume', [CommissionRuleController::class, 'resume'])->whereNumber('rule')->name('commission-rules.resume');
        });
    });
});
