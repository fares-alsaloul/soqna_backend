<?php

use Illuminate\Support\Facades\Route;
use Modules\Users\Http\Controllers\Admin\CustomerController;
use Modules\Users\Http\Controllers\Api\AddressController;
use Modules\Users\Http\Controllers\Api\DeviceTokenController;
use Modules\Users\Http\Controllers\Api\ProfileController;

/*
| Users module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml.
*/
Route::prefix('v1')->name('v1.')->middleware('auth:sanctum')->group(function () {
    Route::get('me', [ProfileController::class, 'show'])->name('me.show');
    Route::patch('me', [ProfileController::class, 'update'])->name('me.update');
    Route::post('me/password', [ProfileController::class, 'changePassword'])->middleware('throttle:auth')->name('me.password');

    Route::get('me/addresses', [AddressController::class, 'index'])->name('me.addresses.index');
    Route::post('me/addresses', [AddressController::class, 'store'])->name('me.addresses.store');
    Route::patch('me/addresses/{address}', [AddressController::class, 'update'])->whereNumber('address')->name('me.addresses.update');

    Route::post('me/device-tokens', [DeviceTokenController::class, 'store'])->name('me.device-tokens.store');
    Route::delete('me/device-tokens', [DeviceTokenController::class, 'destroy'])->name('me.device-tokens.destroy');
});

// Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Customers only; staff are managed under /admin/staff (D-157).
Route::prefix('v1/admin/customers')->name('v1.admin.customers.')->middleware(['auth:sanctum', 'staff'])->group(function () {
    Route::middleware('permission:customers.view')->group(function () {
        Route::get('/', [CustomerController::class, 'index'])->name('index');
        Route::get('{customerId}', [CustomerController::class, 'show'])->name('show');
    });
    Route::post('{customerId}/suspend', [CustomerController::class, 'suspend'])->middleware('permission:customers.manage')->name('suspend');
});
