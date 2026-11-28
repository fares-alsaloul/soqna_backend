<?php

use Illuminate\Support\Facades\Route;
use Modules\Commissions\Http\Controllers\Admin\AdminCommissionController;
use Modules\Commissions\Http\Controllers\MarketerCommissionController;

/*
| Commissions module API routes (commission wallets included: the Wallet module has the ledger only).
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. Marketers read their own data only; nothing changes a commission
| from the app (D-08).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::middleware(['auth:sanctum', 'reseller.active'])->group(function () {
        Route::get('commissions', [MarketerCommissionController::class, 'index'])->name('commissions.index');
        Route::get('commissions/{commissionId}', [MarketerCommissionController::class, 'show'])->name('commissions.show');
        Route::get('wallets', [MarketerCommissionController::class, 'wallets'])->name('wallets.index');
        Route::get('wallets/{currency}/transactions', [MarketerCommissionController::class, 'transactions'])->where('currency', '[A-Za-z]{3}')->name('wallets.transactions');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::middleware('permission:commissions.view')->group(function () {
            Route::get('commissions', [AdminCommissionController::class, 'index'])->name('commissions.index');
            Route::get('commissions/{commissionId}', [AdminCommissionController::class, 'show'])->name('commissions.show');
            Route::get('wallets', [AdminCommissionController::class, 'wallets'])->name('wallets.index');
            Route::get('wallets/{walletId}/transactions', [AdminCommissionController::class, 'transactions'])->whereNumber('walletId')->name('wallets.transactions');
        });
        Route::middleware('permission:commissions.review')->group(function () {
            Route::post('commissions/{commissionId}/review-hold', [AdminCommissionController::class, 'hold'])->name('commissions.review-hold');
            Route::post('commissions/{commissionId}/release-hold', [AdminCommissionController::class, 'releaseHold'])->name('commissions.release-hold');
            Route::post('wallets/{walletId}/adjustments', [AdminCommissionController::class, 'adjust'])->whereNumber('walletId')->name('wallets.adjustments');
        });
    });
});
