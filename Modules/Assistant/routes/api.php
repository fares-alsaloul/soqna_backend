<?php

use Illuminate\Support\Facades\Route;

/*
| Assistant module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    //
});
