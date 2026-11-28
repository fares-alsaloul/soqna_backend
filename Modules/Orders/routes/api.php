<?php

use Illuminate\Support\Facades\Route;
use Modules\Orders\Http\Controllers\Admin\AdminOrderController;
use Modules\Orders\Http\Controllers\CheckoutController;
use Modules\Orders\Http\Controllers\GuestCheckoutController;
use Modules\Orders\Http\Controllers\OrderActionController;
use Modules\Orders\Http\Controllers\OrderQueryController;

/*
| Orders module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. The store is the only seller; marketers never change an order.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Buying without signing in (D-166). Registered before orders/{orderId} so "track" is never read as an id.
    Route::get('orders/track', [GuestCheckoutController::class, 'track'])->middleware('throttle:order-tracking')->name('orders.track');
    Route::prefix('guest')->name('guest.')->middleware('throttle:guest-checkout')->group(function () {
        Route::post('checkout/request-otp', [GuestCheckoutController::class, 'requestOtp'])->name('checkout.request-otp');
        Route::post('checkout/quote', [GuestCheckoutController::class, 'quote'])->name('checkout.quote');
        Route::post('orders', [GuestCheckoutController::class, 'store'])->name('orders.store');
    });

    Route::middleware(['auth:sanctum', 'role:customer,reseller'])->group(function () {
        Route::post('orders', [CheckoutController::class, 'store'])->middleware('throttle:checkout')->name('orders.store');
        Route::post('orders/{orderId}/cancel', [OrderActionController::class, 'cancelOwn'])->name('orders.cancel');
        Route::get('orders', [OrderQueryController::class, 'index'])->name('orders.index');
        Route::get('orders/{orderId}', [OrderQueryController::class, 'show'])->name('orders.show');
    });

    // Marketer: lines attributed to own links, read-only, no customer data (D-35, D-61).
    Route::middleware(['auth:sanctum', 'reseller.active'])->get('referrals/attributed-orders', [OrderQueryController::class, 'attributed'])->name('referrals.attributed-orders');

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::middleware('permission:orders.view')->group(function () {
            Route::get('orders', [AdminOrderController::class, 'index'])->name('orders.index');
            Route::get('orders/{orderId}', [AdminOrderController::class, 'show'])->name('orders.show');
        });
        Route::middleware('permission:orders.update_status')->group(function () {
            Route::post('orders/{orderId}/status', [OrderActionController::class, 'setStatus'])->name('orders.status');
            Route::post('orders/{orderId}/customer-confirmation', [OrderActionController::class, 'customerConfirmation'])->name('orders.customer-confirmation');
            Route::post('orders/{orderId}/delivery-refused', [OrderActionController::class, 'deliveryRefused'])->name('orders.delivery-refused');
        });
        Route::middleware('permission:orders.cancel')->group(function () {
            Route::post('orders/{orderId}/cancel', [OrderActionController::class, 'cancel'])->name('orders.cancel');
        });
    });
});
