<?php

use Illuminate\Support\Facades\Route;
use Modules\Auth\Http\Controllers\Admin\AdminAuthController;
use Modules\Auth\Http\Controllers\Admin\RoleController;
use Modules\Auth\Http\Controllers\Admin\StaffController;
use Modules\Auth\Http\Controllers\Api\AuthController;

/*
| Auth module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Mobile app (customers and resellers): Sanctum personal access tokens.
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::middleware('throttle:auth')->group(function () {
            Route::post('register/request-otp', [AuthController::class, 'requestRegistrationOtp'])->name('register.request-otp');
            Route::post('register', [AuthController::class, 'register'])->name('register');
            Route::post('login', [AuthController::class, 'login'])->name('login');
            Route::post('password/request-otp', [AuthController::class, 'requestPasswordResetOtp'])->name('password.request-otp');
            Route::post('password/reset', [AuthController::class, 'resetPassword'])->name('password.reset');
        });

        Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum')->name('logout');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::post('auth/login', [AdminAuthController::class, 'login'])->middleware('throttle:auth')->name('auth.login');

        Route::middleware(['auth:sanctum', 'staff'])->group(function () {
            Route::post('auth/logout', [AdminAuthController::class, 'logout'])->name('auth.logout');
            Route::get('me', [AdminAuthController::class, 'me'])->name('me');

            Route::middleware('permission:roles.manage')->group(function () {
                Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
                Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
                Route::patch('roles/{role}', [RoleController::class, 'update'])->whereNumber('role')->name('roles.update');
                Route::get('permissions', [RoleController::class, 'permissions'])->name('permissions.index');

                Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
                Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
                Route::put('staff/{user:public_id}/roles', [StaffController::class, 'updateRoles'])->name('staff.roles');
            });
        });
    });
});
