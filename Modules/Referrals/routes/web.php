<?php

use Illuminate\Support\Facades\Route;
use Modules\Referrals\LinkPreview\AppLinkController;
use Modules\Referrals\LinkPreview\LinkPreviewController;

/*
| Referrals module web routes: the shared product link and its landing page (P12b, approved).
| Read-only: no web shop (D-10). The rest of the backend is API-only.
*/
Route::get('p/{slug}', [LinkPreviewController::class, 'show'])
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('link-preview.product');

// App Links / Universal Links verification (P12b task 7): JSON, no redirect, no session needed.
Route::withoutMiddleware(['web'])->group(function () {
    Route::get('.well-known/assetlinks.json', [AppLinkController::class, 'assetLinks'])->name('app-links.android');
    Route::get('.well-known/apple-app-site-association', [AppLinkController::class, 'appleAppSiteAssociation'])->name('app-links.ios');
});
