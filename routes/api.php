<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Middleware\EnsurePasswordChangedApi;
use Illuminate\Support\Facades\Route;

/*
| API v1 untuk APK Flutter (kasir). Awalan /api otomatis dari Laravel.
| Perubahan yang merusak klien lama harus masuk /api/v2, jangan mengubah v1.
|
| Akun dengan must_change_password hanya boleh memakai /auth/*; sisanya 403 (code: password_change_required).
*/
Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:10,1');
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::middleware(EnsurePasswordChangedApi::class)->group(function () {
            Route::get('branches', [\App\Http\Controllers\Api\V1\BranchController::class, 'index']);
            Route::get('recap', [\App\Http\Controllers\Api\V1\RecapController::class, 'index']);
            Route::get('catalog', [CatalogController::class, 'index']);
            Route::get('payment-accounts', [\App\Http\Controllers\Api\V1\PaymentAccountController::class, 'index']);
            Route::get('tables', [\App\Http\Controllers\Api\V1\TableController::class, 'index']);
            Route::post('tables/{id}/release', [\App\Http\Controllers\Api\V1\TableController::class, 'release']);

            Route::get('orders', [OrderController::class, 'index']);
            Route::post('orders', [OrderController::class, 'store']);
            Route::get('orders/{uuid}', [OrderController::class, 'show']);
            Route::put('orders/{uuid}', [OrderController::class, 'update']);
            Route::post('orders/{uuid}/pay', [OrderController::class, 'pay']);
            Route::post('orders/{uuid}/void', [OrderController::class, 'void']);
            Route::post('orders/{uuid}/returns', [OrderController::class, 'refund']);
            Route::get('orders/{uuid}/receipt', [OrderController::class, 'receipt']);
            Route::post('orders/{uuid}/print-kitchen', [OrderController::class, 'printKitchen']);
            Route::post('orders/{uuid}/delete', [OrderController::class, 'destroy']);
            Route::post('menus/{id}/delete', [\App\Http\Controllers\Api\V1\MenuController::class, 'destroy']);
            Route::get('kitchen/tickets', [\App\Http\Controllers\Api\V1\KitchenController::class, 'index']);
            Route::post('kitchen/tickets/{id}/print', [\App\Http\Controllers\Api\V1\KitchenController::class, 'print'])->whereNumber('id');
            Route::post('kitchen/tickets/{id}/{action}', [\App\Http\Controllers\Api\V1\KitchenController::class, 'transition'])
                ->whereNumber('id')->whereIn('action', \App\Services\KitchenBoardService::ACTIONS);
            Route::get('orders/{uuid}/returns/{returnUuid}/receipt', [OrderController::class, 'returnReceipt']);
        });
    });
});
