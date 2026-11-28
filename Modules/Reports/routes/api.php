<?php

use Illuminate\Support\Facades\Route;
use Modules\Reports\Http\Controllers\DashboardController;
use Modules\Reports\Http\Controllers\ReportController;
use Modules\Reports\Http\Controllers\ReportExportController;

/*
| Reports module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. Money is always per currency (D-M14, D-151).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Marketer area: active marketer, own data only (D-157).
    Route::get('reseller/dashboard', [DashboardController::class, 'marketer'])
        ->middleware(['auth:sanctum', 'reseller.active', 'throttle:60,1'])->name('reseller.dashboard');

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::get('dashboard', [DashboardController::class, 'admin'])->middleware('permission:reports.view')->name('dashboard');

        // D-153: one permission per report. The warehouse sees the inventory report only.
        foreach (ReportController::PERMISSIONS as $report => $permission) {
            Route::middleware("permission:{$permission}")->group(function () use ($report): void {
                if ($report === 'affiliate-stats') {
                    Route::get('affiliate-stats', [ReportController::class, 'affiliate'])->name('affiliate-stats');
                    Route::post('affiliate-stats/exports', [ReportExportController::class, 'storeAffiliate'])->middleware('throttle:10,1')->name('affiliate-stats.exports');

                    return;
                }
                Route::get("reports/{$report}", [ReportController::class, 'show'])->defaults('report', $report)->name("reports.{$report}");
                Route::post("reports/{$report}/exports", [ReportExportController::class, 'store'])->defaults('report', $report)
                    ->middleware('throttle:10,1')->name("reports.{$report}.exports");
            });
        }

        // The requester's own exports only.
        Route::get('report-exports/{exportId}', [ReportExportController::class, 'show'])->name('report-exports.show');
    });
});
