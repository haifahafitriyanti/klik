<?php

use App\Http\Controllers\Admin\VerificationController;
use App\Http\Controllers\Auth\VerificationStatusController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MidtransWebhookController;
use App\Http\Controllers\RentalCheckoutController;
use App\Http\Controllers\SellerDashboardController;
use Illuminate\Support\Facades\Route;

Route::post('webhook/midtrans', MidtransWebhookController::class)->name('webhook.midtrans');

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('katalog', [CatalogController::class, 'index'])->name('catalog.index');
Route::get('katalog/{listing}', [CatalogController::class, 'show'])->name('catalog.show')->whereNumber('listing');

Route::middleware(['auth', 'approved'])->group(function () {
    Route::get('dashboard', [SellerDashboardController::class, 'index'])
        ->middleware('process_time_events')
        ->name('dashboard');
    Route::put('listings/{listing}', [SellerDashboardController::class, 'updateListing'])->name('seller.listings.update');
    Route::post('listings/{listing}/terjual', [SellerDashboardController::class, 'markAsSold'])->name('seller.listings.sold');
    Route::post('listings/{listing}/ganti-laptop', [SellerDashboardController::class, 'replaceLaptop'])->name('seller.listings.replace');

    Route::get('sewa-lapak', [RentalCheckoutController::class, 'create'])->name('rental.create');
    Route::post('sewa-lapak/checkout', [RentalCheckoutController::class, 'store'])->name('rental.checkout');
    Route::get('sewa-lapak/transaksi/{order_id}', [RentalCheckoutController::class, 'show'])->name('rental.transaction.show');
    Route::post('sewa-lapak/transaksi/{order_id}/simulasi-bayar', [RentalCheckoutController::class, 'simulatePayment'])->name('rental.transaction.simulate');
});

Route::middleware(['auth'])->group(function () {
    Route::get('verifikasi/status', [VerificationStatusController::class, 'show'])->name('verification.status');
    Route::post('verifikasi/ktm', [VerificationStatusController::class, 'uploadKtm'])->name('verification.ktm.upload');
});

Route::prefix('admin')->middleware(['auth', 'admin'])->group(function () {
    Route::get('/', [VerificationController::class, 'index'])->name('admin.dashboard');
    Route::get('verifikasi/{user}/ktm', [VerificationController::class, 'ktm'])->name('admin.verifikasi.ktm');
    Route::post('verifikasi/{user}/setujui', [VerificationController::class, 'approve'])->name('admin.verifikasi.approve');
    Route::post('verifikasi/{user}/tolak', [VerificationController::class, 'reject'])->name('admin.verifikasi.reject');
});

require __DIR__.'/settings.php';
