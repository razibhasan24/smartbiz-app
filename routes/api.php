<?php

use App\Http\Controllers\Api\V1Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('login', [V1Controller::class, 'login'])->middleware('throttle:6,1');

    Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
        Route::post('logout', [V1Controller::class, 'logout']);
        Route::get('products', [V1Controller::class, 'products']);
        Route::get('customers', [V1Controller::class, 'customers']);
        Route::get('suppliers', [V1Controller::class, 'suppliers']);
        Route::get('sales', [V1Controller::class, 'sales']);
        Route::post('sales', [V1Controller::class, 'createSale'])->middleware('throttle:60,1');
        Route::get('purchases', [V1Controller::class, 'purchases']);
        Route::get('stock', [V1Controller::class, 'stock']);
        Route::get('payments', [V1Controller::class, 'payments']);
        Route::get('services', [V1Controller::class, 'serviceHistory']);
        Route::get('emi', [\App\Http\Controllers\EmiController::class, 'index']);
        Route::get('emi/due', [\App\Http\Controllers\EmiController::class, 'due']);
        Route::post('emi/installments/{installment}/pay', [\App\Http\Controllers\EmiController::class, 'pay']);
        Route::get('reports/{name}', [V1Controller::class, 'report']);
    });
});
