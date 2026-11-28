<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\Admin\InventoryController;
use Modules\Inventory\Http\Controllers\Admin\WarehouseController;

/*
| Inventory module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml; permissions follow docs/security/permissions-matrix.md.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::middleware('permission:inventory.view')->group(function () {
            Route::get('warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
            Route::get('warehouses/{warehouse}', [WarehouseController::class, 'show'])->whereNumber('warehouse')->name('warehouses.show');
            Route::get('inventory', [InventoryController::class, 'index'])->name('inventory.index');
            Route::get('inventory/movements', [InventoryController::class, 'movements'])->name('inventory.movements');
        });

        Route::middleware('permission:inventory.manage')->group(function () {
            Route::post('inventory/adjustments', [InventoryController::class, 'adjust'])->name('inventory.adjustments');
            Route::put('inventory/reorder-levels', [InventoryController::class, 'reorderLevel'])->name('inventory.reorder-levels');
        });

        Route::middleware('permission:warehouses.manage')->group(function () {
            Route::post('warehouses', [WarehouseController::class, 'store'])->name('warehouses.store');
            Route::patch('warehouses/{warehouse}', [WarehouseController::class, 'update'])->whereNumber('warehouse')->name('warehouses.update');
            Route::delete('warehouses/{warehouse}', [WarehouseController::class, 'destroy'])->whereNumber('warehouse')->name('warehouses.destroy');
        });
    });
});
