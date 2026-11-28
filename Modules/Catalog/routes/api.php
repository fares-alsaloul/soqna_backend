<?php

use Illuminate\Support\Facades\Route;
use Modules\Catalog\Http\Controllers\Admin\CategoryController;
use Modules\Catalog\Http\Controllers\Admin\ProductController;
use Modules\Catalog\Http\Controllers\Admin\ProductDiscountController;
use Modules\Catalog\Http\Controllers\Admin\ProductImageController;
use Modules\Catalog\Http\Controllers\Admin\ProductImportController;
use Modules\Catalog\Http\Controllers\Api\CatalogController;
use Modules\Catalog\Http\Controllers\Api\FavoriteController;

/*
| Catalog module API routes.
| The module route provider adds the "api" prefix and middleware; this file adds "v1" (NFR-19).
| Endpoints follow docs/api/openapi-v1.yaml; permissions follow docs/security/permissions-matrix.md.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    // Public catalog (no authentication).
    Route::get('categories', [CatalogController::class, 'categories'])->name('categories.index');
    Route::get('products', [CatalogController::class, 'products'])->name('products.index');
    Route::get('products/{slug}', [CatalogController::class, 'show'])->name('products.show');

    // Favorites of the signed-in user (app token).
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me/favorites', [FavoriteController::class, 'index'])->name('me.favorites.index');
        Route::put('me/favorites/{productId}', [FavoriteController::class, 'store'])->name('me.favorites.store');
        Route::delete('me/favorites/{productId}', [FavoriteController::class, 'destroy'])->name('me.favorites.destroy');
    });

    // Admin panel: session cookie + CSRF (Sanctum SPA, D-41). Every route checks a permission (BR-015).
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff'])->group(function () {
        Route::middleware('permission:products.view')->group(function () {
            Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
            Route::get('categories/{category}', [CategoryController::class, 'show'])->whereNumber('category')->name('categories.show');

            Route::get('products', [ProductController::class, 'index'])->name('products.index');
            Route::get('products/{product:public_id}', [ProductController::class, 'show'])->name('products.show');
            Route::get('products/{product:public_id}/prices', [ProductController::class, 'prices'])->name('products.prices.index');
            Route::get('products/{product:public_id}/discounts', [ProductDiscountController::class, 'index'])->name('products.discounts.index');
            Route::get('products/{product:public_id}/images', [ProductImageController::class, 'index'])->name('products.images.index');
        });

        Route::middleware('permission:categories.manage')->group(function () {
            Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
            Route::patch('categories/{category}', [CategoryController::class, 'update'])->whereNumber('category')->name('categories.update');
            Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->whereNumber('category')->name('categories.destroy');
            Route::post('categories/{category}/image', [CategoryController::class, 'storeImage'])->whereNumber('category')->name('categories.image.store');
            Route::delete('categories/{category}/image', [CategoryController::class, 'destroyImage'])->whereNumber('category')->name('categories.image.destroy');
        });

        Route::middleware('permission:products.manage')->group(function () {
            Route::post('products', [ProductController::class, 'store'])->name('products.store');
            Route::patch('products/{product:public_id}', [ProductController::class, 'update'])->name('products.update');
            Route::post('products/{product:public_id}/archive', [ProductController::class, 'archive'])->name('products.archive');
            Route::post('products/{product:public_id}/restore', [ProductController::class, 'restore'])->name('products.restore');

            Route::post('products/{product:public_id}/images', [ProductImageController::class, 'store'])->name('products.images.store');
            Route::put('products/{product:public_id}/images/order', [ProductImageController::class, 'reorder'])->name('products.images.reorder');
            // scopeBindings: an image id from another product returns 404.
            Route::scopeBindings()->group(function () {
                Route::patch('products/{product:public_id}/images/{productImage}', [ProductImageController::class, 'update'])->whereNumber('productImage')->name('products.images.update');
                Route::delete('products/{product:public_id}/images/{productImage}', [ProductImageController::class, 'destroy'])->whereNumber('productImage')->name('products.images.destroy');
            });
        });

        Route::middleware('permission:prices.manage')->group(function () {
            Route::post('products/{product:public_id}/prices', [ProductController::class, 'storePrice'])->name('products.prices.store');
            // D-165. scopeBindings: a discount id from another product returns 404.
            Route::post('products/{product:public_id}/discounts', [ProductDiscountController::class, 'store'])->name('products.discounts.store');
            Route::scopeBindings()->group(function () {
                Route::post('products/{product:public_id}/discounts/{discount}/stop', [ProductDiscountController::class, 'stop'])->whereNumber('discount')->name('products.discounts.stop');
            });
        });

        Route::middleware('permission:product_imports.manage')->group(function () {
            Route::get('product-imports', [ProductImportController::class, 'index'])->name('product-imports.index');
            Route::post('product-imports', [ProductImportController::class, 'store'])->name('product-imports.store');
            Route::get('product-imports/{productImport:public_id}', [ProductImportController::class, 'show'])->name('product-imports.show');
        });
    });
});
