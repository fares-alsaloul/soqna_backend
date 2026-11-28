<?php

use Illuminate\Support\Facades\Route;
use Modules\Payouts\Http\Controllers\Admin\AdminPayoutController;
use Modules\Payouts\Http\Controllers\Admin\FeeRuleController;
use Modules\Payouts\Http\Controllers\PayoutAccountController;
use Modules\Payouts\Http\Controllers\PayoutController;

/*
| Payouts module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. Payouts are manual (no automatic transfer); commissions only.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::middleware(['auth:sanctum', 'reseller.active'])->group(function () {
        Route::get('payout-accounts', [PayoutAccountController::class, 'index'])->name('payout-accounts.index');
        Route::post('payout-accounts/request-otp', [PayoutAccountController::class, 'requestOtp'])->middleware('throttle:5,1')->name('payout-accounts.request-otp');
        Route::post('payout-accounts', [PayoutAccountController::class, 'store'])->middleware('throttle:10,1')->name('payout-accounts.store');
        Route::patch('payout-accounts/{accountId}', [PayoutAccountController::class, 'update'])->whereNumber('accountId')->middleware('throttle:10,1')->name('payout-accounts.update');

        Route::post('payouts/preview', [PayoutController::class, 'preview'])->middleware('throttle:30,1')->name('payouts.preview');
        Route::post('payouts', [PayoutController::class, 'store'])->middleware('throttle:10,1')->name('payouts.store');
        Route::get('payouts', [PayoutController::class, 'index'])->name('payouts.index');
        Route::get('payouts/{payoutId}', [PayoutController::class, 'show'])->name('payouts.show');
        Route::post('payouts/{payoutId}/cancel', [PayoutController::class, 'cancel'])->name('payouts.cancel');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:payout_fees.manage'])->group(function () {
        Route::get('payout-fee-rules', [FeeRuleController::class, 'payoutIndex'])->name('payout-fee-rules.index');
        Route::post('payout-fee-rules', [FeeRuleController::class, 'payoutStore'])->name('payout-fee-rules.store');
        Route::get('currency-conversion-fee-rules', [FeeRuleController::class, 'conversionIndex'])->name('conversion-fee-rules.index');
        Route::post('currency-conversion-fee-rules', [FeeRuleController::class, 'conversionStore'])->name('conversion-fee-rules.store');
    });

    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::middleware('permission:payouts.view')->group(function () {
            Route::get('payouts', [AdminPayoutController::class, 'index'])->name('payouts.index');
            Route::get('payouts/{payoutId}', [AdminPayoutController::class, 'show'])->name('payouts.show');
        });
        Route::middleware('permission:payouts.approve')->group(function () {
            Route::post('payouts/{payoutId}/approve', [AdminPayoutController::class, 'approve'])->name('payouts.approve');
            Route::post('payouts/{payoutId}/reject', [AdminPayoutController::class, 'reject'])->name('payouts.reject');
        });
        Route::get('payouts/{payoutId}/proof', [AdminPayoutController::class, 'proof'])->middleware('permission:payouts.view')->name('payouts.proof');
        Route::middleware('permission:payouts.pay')->group(function () {
            Route::post('payouts/{payoutId}/mark-paid', [AdminPayoutController::class, 'markPaid'])->name('payouts.mark-paid');
            Route::post('payouts/{payoutId}/mark-failed', [AdminPayoutController::class, 'markFailed'])->name('payouts.mark-failed');
        });
    });
});
