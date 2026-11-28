<?php

use Illuminate\Support\Facades\Route;
use Modules\Settings\Http\Controllers\Admin\LanguageController;
use Modules\Settings\Http\Controllers\Admin\SettingsController;
use Modules\Settings\Http\Controllers\AppConfigController;
use Modules\Settings\Http\Controllers\SupportController;

/*
| Settings module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml. The general settings screen comes in P20.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::get('support', [SupportController::class, 'show'])->middleware('throttle:60,1')->name('support.show');
    Route::get('app-config', [AppConfigController::class, 'show'])->middleware('throttle:60,1')->name('app-config');

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff', 'permission:settings.manage'])->group(function () {
        Route::get('support', [SupportController::class, 'adminShow'])->name('support.show');
        Route::put('support', [SupportController::class, 'update'])->name('support.update');
        Route::get('settings', [SettingsController::class, 'show'])->name('settings.show');
        Route::patch('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::get('languages', [LanguageController::class, 'index'])->name('languages.index');
        Route::patch('languages/{code}', [LanguageController::class, 'update'])->name('languages.update');
    });
});
