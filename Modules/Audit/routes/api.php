<?php

use Illuminate\Support\Facades\Route;
use Modules\Audit\Http\Controllers\Admin\AuditLogController;

/*
| Audit module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. Read only: no route changes or deletes an audit row.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:audit.view'])->group(function () {
        Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
    });
});
