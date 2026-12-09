<?php

use App\Http\Controllers\PosController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\ServiceBoardController;
use App\Http\Controllers\BooksController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\BrandSettingsController;
use App\Http\Controllers\EmiController;
use Illuminate\Support\Facades\Route;

Route::get('manifest.webmanifest', fn () => response()->json([
    'name' => \App\Services\Brand::get('app_name') . ' POS', 'short_name' => 'POS', 'start_url' => '/pos', 'display' => 'standalone',
    'background_color' => \App\Services\Brand::get('body_bg'), 'theme_color' => \App\Services\Brand::get('primary'), 'icons' => [],
], 200, ['Content-Type' => 'application/manifest+json']))->name('manifest');

Route::middleware(['auth'])->group(function () {
    Route::prefix('pos')->name('pos.')->group(function () {
        Route::get('/', [PosController::class, 'screen'])->name('screen');
        Route::get('search', [PosController::class, 'search'])->name('search');
        Route::post('checkout', [PosController::class, 'store'])->name('checkout');
        Route::post('sync', [PosController::class, 'sync'])->name('sync');
    });
    Route::get('sales/{sale}/print', [PosController::class, 'print'])->name('sales.print');
    Route::post('sales/{sale}/cancel', [PosController::class, 'cancel'])->name('sales.cancel');

    Route::get('settings/brand', [BrandSettingsController::class, 'edit'])->name('settings.brand');
    Route::post('settings/brand', [BrandSettingsController::class, 'update'])->name('settings.brand.update');
    Route::post('settings/brand/reset', [BrandSettingsController::class, 'reset'])->name('settings.brand.reset');

    Route::prefix('emi')->name('emi.')->group(function () {
        Route::post('preview', [EmiController::class, 'preview'])->name('preview');
        Route::get('/', [EmiController::class, 'index'])->name('index');
        Route::get('due', [EmiController::class, 'due'])->name('due');
        Route::get('{plan}', [EmiController::class, 'show'])->name('show');
        Route::post('installments/{installment}/pay', [EmiController::class, 'pay'])->name('pay');
    });

    Route::post('products', [CatalogController::class, 'storeProduct'])->name('products.store');
    Route::post('products/{product}/toggle', [CatalogController::class, 'toggleProduct'])->name('products.toggle');
    Route::post('parties/{type}', [CatalogController::class, 'storeParty'])->name('parties.store');
    Route::get('labels', [CatalogController::class, 'labels'])->name('labels');

    Route::post('purchases', [PurchaseController::class, 'store'])->name('purchases.store');
    Route::post('purchases/{purchase}/approve', [PurchaseController::class, 'approve'])->name('purchases.approve');
    Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel'])->name('purchases.cancel');

    Route::get('reports/{name}', [BooksController::class, 'report'])->name('reports.show');
    Route::post('vouchers', [BooksController::class, 'voucher'])->name('vouchers.store');
    Route::post('vouchers/{entry}/reverse', [BooksController::class, 'reverseVoucher'])->name('vouchers.reverse');
    Route::post('advances', [BooksController::class, 'advance'])->name('advances.store');
    Route::post('advances/{advance}/refund', [BooksController::class, 'refundAdvance'])->name('advances.refund');
    Route::post('stock/adjust', [BooksController::class, 'adjustStock'])->name('stock.adjust');
    Route::post('stock/transfer', [BooksController::class, 'transferStock'])->name('stock.transfer');
    Route::post('bank/reconcile', [BooksController::class, 'reconcile'])->name('bank.reconcile');

    Route::prefix('services')->name('services.')->group(function () {
        Route::get('summary', [ServiceBoardController::class, 'summary'])->name('summary');
        Route::get('search', [ServiceBoardController::class, 'search'])->name('search');
    });
});
