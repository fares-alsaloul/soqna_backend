<?php

use Illuminate\Support\Facades\Route;
use Modules\Currency\Http\Controllers\Admin\BaseExchangeRateController;
use Modules\Currency\Http\Controllers\Admin\CurrencyController;
use Modules\Currency\Http\Controllers\Admin\ExchangeRateController;

/*
| Currency module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml; permissions follow docs/security/permissions-matrix.md.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:exchange_rates.manage'])->group(function () {
        Route::get('exchange-rates', [ExchangeRateController::class, 'index'])->name('exchange-rates.index');
        Route::get('exchange-rates/current', [ExchangeRateController::class, 'current'])->name('exchange-rates.current');
        // D-163: pairs are computed from one base rate per currency against YER; manual pair entry is stopped.
        Route::get('base-exchange-rates', [BaseExchangeRateController::class, 'index'])->name('base-exchange-rates.index');
        Route::get('base-exchange-rates/current', [BaseExchangeRateController::class, 'current'])->name('base-exchange-rates.current');
        Route::post('base-exchange-rates/preview', [BaseExchangeRateController::class, 'preview'])->name('base-exchange-rates.preview');
        Route::post('base-exchange-rates', [BaseExchangeRateController::class, 'store'])->middleware('throttle:30,1')->name('base-exchange-rates.store');
    });

    // Currency activation (D-155). YER stays active.
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:settings.manage'])->group(function () {
        Route::get('currencies', [CurrencyController::class, 'index'])->name('currencies.index');
        Route::patch('currencies/{code}', [CurrencyController::class, 'update'])->name('currencies.update');
    });
});
