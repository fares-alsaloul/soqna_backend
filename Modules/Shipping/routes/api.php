<?php

use Illuminate\Support\Facades\Route;
use Modules\Shipping\Http\Controllers\Admin\ShipmentController;
use Modules\Shipping\Http\Controllers\DeliveryZoneController;

/*
| Shipping module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml; permissions follow docs/security/permissions-matrix.md.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::get('delivery-zones', [DeliveryZoneController::class, 'publicIndex'])->name('delivery-zones.index');

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:delivery_zones.manage'])->group(function () {
        Route::get('delivery-zones', [DeliveryZoneController::class, 'index'])->name('delivery-zones.index');
        Route::post('delivery-zones', [DeliveryZoneController::class, 'store'])->name('delivery-zones.store');
        Route::patch('delivery-zones/{zone}', [DeliveryZoneController::class, 'update'])->whereNumber('zone')->name('delivery-zones.update');
        Route::post('delivery-zones/{zone}/fees', [DeliveryZoneController::class, 'storeFee'])->whereNumber('zone')->name('delivery-zones.fees.store');
    });

    // Shipments: the store delivers (D-01). No marketer route or permission exists.
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:shipping.manage'])->group(function () {
        Route::get('shipments', [ShipmentController::class, 'index'])->name('shipments.index');
        Route::post('shipments/{shipmentId}/events', [ShipmentController::class, 'addEvent'])->whereNumber('shipmentId')->name('shipments.events.store');
    });
});
