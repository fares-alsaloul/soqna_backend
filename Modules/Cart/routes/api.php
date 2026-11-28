<?php

use Illuminate\Support\Facades\Route;
use Modules\Cart\Http\Controllers\CartController;

/*
| Cart module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. Own cart only.
*/
Route::prefix('v1')->name('v1.')->middleware(['auth:sanctum', 'role:customer,reseller'])->group(function () {
    Route::get('cart', [CartController::class, 'show'])->name('cart.show');
    Route::patch('cart', [CartController::class, 'update'])->name('cart.update');
    Route::put('cart/items/{productId}', [CartController::class, 'setItem'])->name('cart.items.set');
    Route::delete('cart/items/{productId}', [CartController::class, 'removeItem'])->name('cart.items.remove');
    Route::post('checkout/quote', [CartController::class, 'quote'])->name('checkout.quote');
    Route::post('cart/merge', [CartController::class, 'merge'])->name('cart.merge');
});

// Guest device cart (D-166): no sign-in, the X-Cart-Token header names the cart.
Route::prefix('v1/guest')->name('v1.guest.')->middleware('throttle:guest-cart')->group(function () {
    Route::get('cart', [CartController::class, 'show'])->name('cart.show');
    Route::patch('cart', [CartController::class, 'update'])->name('cart.update');
    Route::put('cart/items/{productId}', [CartController::class, 'setItem'])->name('cart.items.set');
    Route::delete('cart/items/{productId}', [CartController::class, 'removeItem'])->name('cart.items.remove');
});
