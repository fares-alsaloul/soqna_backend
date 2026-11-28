<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
| Shared API routes. Laravel adds the "api" prefix; this file adds "v1" (NFR-19).
| Business endpoints live in each module's routes/api.php (docs/architecture/02-backend.md §2).
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::get('health', HealthController::class)->name('health');
});
