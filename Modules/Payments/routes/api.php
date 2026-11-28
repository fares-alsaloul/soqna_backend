<?php

use Illuminate\Support\Facades\Route;
use Modules\Payments\Http\Controllers\Admin\CodCollectionController;
use Modules\Payments\Http\Controllers\Admin\ReceivingWalletController;
use Modules\Payments\Http\Controllers\Admin\RefundController;
use Modules\Payments\Http\Controllers\Admin\TransferReviewController;
use Modules\Payments\Http\Controllers\PaymentController;
use Modules\Payments\Http\Controllers\TransferAttemptController;

/*
| Payments module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. First release: COD and wallet transfer only, no gateway (D-87).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Public (D-166): a guest checkout needs the methods, and a guest order the store's wallets to transfer to.
    // Neither holds personal data.
    Route::get('payment-methods', [PaymentController::class, 'methods'])->name('payment-methods');
    Route::get('payment-receiving-wallets', [PaymentController::class, 'wallets'])->name('payment-receiving-wallets');

    Route::middleware(['auth:sanctum', 'role:customer,reseller'])->group(function () {
        Route::get('orders/{orderId}/payment', [PaymentController::class, 'showForOrder'])->name('orders.payment');
        Route::post('orders/{orderId}/payment/transfer-attempts', [TransferAttemptController::class, 'store'])
            ->middleware('throttle:10,1')->name('orders.payment.transfer-attempts');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::post('orders/{orderId}/cod-collection', CodCollectionController::class)
            ->middleware('permission:payments.collect_cod')->name('orders.cod-collection');

        Route::middleware('permission:payment_wallets.manage')->group(function () {
            Route::get('payment-receiving-wallets', [ReceivingWalletController::class, 'index'])->name('payment-receiving-wallets.index');
            Route::post('payment-receiving-wallets', [ReceivingWalletController::class, 'store'])->name('payment-receiving-wallets.store');
            Route::patch('payment-receiving-wallets/{walletId}', [ReceivingWalletController::class, 'update'])->whereNumber('walletId')->name('payment-receiving-wallets.update');
            Route::delete('payment-receiving-wallets/{walletId}', [ReceivingWalletController::class, 'destroy'])->whereNumber('walletId')->name('payment-receiving-wallets.destroy');
            // D-170: the wallet logo.
            Route::post('payment-receiving-wallets/{walletId}/logo', [ReceivingWalletController::class, 'storeLogo'])->whereNumber('walletId')->name('payment-receiving-wallets.logo.store');
            Route::delete('payment-receiving-wallets/{walletId}/logo', [ReceivingWalletController::class, 'destroyLogo'])->whereNumber('walletId')->name('payment-receiving-wallets.logo.destroy');
        });

        // D-104: view for finance and the orders officer; verify and reject for finance only.
        Route::middleware('permission:payment_transfers.view')->group(function () {
            Route::get('payment-transfers', [TransferReviewController::class, 'index'])->name('payment-transfers.index');
            Route::get('payment-transfers/{attemptId}', [TransferReviewController::class, 'show'])->name('payment-transfers.show');
            Route::get('payment-transfers/{attemptId}/proof', [TransferReviewController::class, 'proof'])->name('payment-transfers.proof');
        });
        Route::middleware('permission:payment_transfers.verify')->group(function () {
            Route::post('payment-transfers/{attemptId}/verify', [TransferReviewController::class, 'verify'])->name('payment-transfers.verify');
            Route::post('payment-transfers/{attemptId}/reject', [TransferReviewController::class, 'reject'])->name('payment-transfers.reject');
        });

        // Refunds are paid by hand (D-87): cash for COD, a manual transfer for wallet-transfer orders.
        Route::middleware('permission:refunds.manage')->group(function () {
            Route::get('refunds', [RefundController::class, 'index'])->name('refunds.index');
            Route::post('refunds', [RefundController::class, 'store'])->name('refunds.store');
            Route::post('refunds/{refundId}/complete', [RefundController::class, 'complete'])->name('refunds.complete');
        });
    });
});
