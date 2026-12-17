<?php

use App\Http\Controllers\Admin\AdminAppealController;
use App\Http\Controllers\Admin\AdminManagementController;
use App\Http\Controllers\Admin\AdminModerationController;
use App\Http\Controllers\Admin\AdminReportController;
use App\Http\Controllers\Admin\VerificationController;
use App\Http\Controllers\AppealController;
use App\Http\Controllers\Auth\VerificationStatusController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ListingReportController;
use App\Http\Controllers\MidtransWebhookController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\RentalCheckoutController;
use App\Http\Controllers\SellerDashboardController;
use Illuminate\Support\Facades\Route;

Route::post('webhook/midtrans', MidtransWebhookController::class)->name('webhook.midtrans');

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('katalog', [CatalogController::class, 'index'])->name('catalog.index');
Route::get('katalog/{listing}', [CatalogController::class, 'show'])->name('catalog.show')->whereNumber('listing');

Route::middleware(['auth', 'approved'])->group(function () {
    Route::post('katalog/{listing}/kontak-wa', [CatalogController::class, 'contactWhatsApp'])
        ->name('catalog.contact')
        ->whereNumber('listing');
    Route::post('katalog/{listing}/lapor', [ListingReportController::class, 'store'])
        ->name('catalog.report')
        ->whereNumber('listing');

    Route::get('dashboard', [SellerDashboardController::class, 'index'])
        ->middleware('process_time_events')
        ->name('dashboard');
    Route::put('listings/{listing}', [SellerDashboardController::class, 'updateListing'])->name('seller.listings.update');
    Route::post('listings/{listing}/terjual', [SellerDashboardController::class, 'markAsSold'])->name('seller.listings.sold');
    Route::post('listings/{listing}/ganti-laptop', [SellerDashboardController::class, 'replaceLaptop'])->name('seller.listings.replace');
    Route::post('listings/{listing}/banding', [AppealController::class, 'store'])
        ->name('seller.listings.appeals.store')
        ->whereNumber('listing');

    Route::get('sewa-lapak', [RentalCheckoutController::class, 'create'])->name('rental.create');
    Route::post('sewa-lapak/checkout', [RentalCheckoutController::class, 'store'])->name('rental.checkout');
    Route::get('sewa-lapak/transaksi/{order_id}', [RentalCheckoutController::class, 'show'])->name('rental.transaction.show');
    Route::post('sewa-lapak/transaksi/{order_id}/batal', [RentalCheckoutController::class, 'cancel'])->name('rental.transaction.cancel');
    Route::post('sewa-lapak/transaksi/{order_id}/simulasi-bayar', [RentalCheckoutController::class, 'simulatePayment'])->name('rental.transaction.simulate');
});

Route::middleware(['auth'])->group(function () {
    Route::get('notifikasi', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifikasi/{notification}/baca', [NotificationController::class, 'markAsRead'])->name('notifications.markAsRead')->whereNumber('notification');
    Route::post('notifikasi/baca-semua', [NotificationController::class, 'markAllAsRead'])->name('notifications.markAllAsRead');

    Route::get('verifikasi/status', [VerificationStatusController::class, 'show'])->name('verification.status');
    Route::post('verifikasi/ktm', [VerificationStatusController::class, 'uploadKtm'])->name('verification.ktm.upload');
    Route::get('banding/{appeal}/bukti', [AppealController::class, 'evidence'])
        ->name('appeals.evidence')
        ->whereNumber('appeal');
});

Route::prefix('admin')->middleware(['auth', 'admin'])->group(function () {
    Route::get('/', [VerificationController::class, 'index'])->name('admin.dashboard');
    Route::get('moderasi', [AdminModerationController::class, 'index'])->name('admin.moderation.index');
    Route::get('moderasi/{listing}', [AdminModerationController::class, 'show'])
        ->name('admin.moderation.show')
        ->whereNumber('listing');
    Route::post('moderasi/{listing}/hide', [AdminModerationController::class, 'hide'])
        ->name('admin.moderation.hide')
        ->whereNumber('listing');
    Route::post('moderasi/{listing}/restore', [AdminModerationController::class, 'restore'])
        ->name('admin.moderation.restore')
        ->whereNumber('listing');
    Route::get('banding', [AdminAppealController::class, 'index'])->name('admin.appeals.index');
    Route::get('banding/{appeal}', [AdminAppealController::class, 'show'])
        ->name('admin.appeals.show')
        ->whereNumber('appeal');
    Route::post('banding/{appeal}/keputusan', [AdminAppealController::class, 'decide'])
        ->name('admin.appeals.decide')
        ->whereNumber('appeal');
    Route::get('laporan', [AdminReportController::class, 'index'])->name('admin.reports.index');
    Route::patch('laporan/{report}/status', [AdminReportController::class, 'updateStatus'])
        ->name('admin.reports.updateStatus')
        ->whereNumber('report');
    Route::get('verifikasi/{user}/ktm', [VerificationController::class, 'ktm'])->name('admin.verifikasi.ktm');
    Route::post('verifikasi/{user}/setujui', [VerificationController::class, 'approve'])->name('admin.verifikasi.approve');
    Route::post('verifikasi/{user}/tolak', [VerificationController::class, 'reject'])->name('admin.verifikasi.reject');

    // FR-64: Daftar Transaksi & Review
    Route::get('transaksi', [AdminManagementController::class, 'transactions'])->name('admin.transactions.index');

    // FR-63: Kelola Paket Sewa
    Route::get('paket', [AdminManagementController::class, 'plans'])->name('admin.plans.index');
    Route::put('paket/{plan}', [AdminManagementController::class, 'updatePlan'])->name('admin.plans.update');

    // FR-65: Kategori & Merek
    Route::get('kategori-merek', [AdminManagementController::class, 'categoriesAndBrands'])->name('admin.categories_brands.index');
    Route::post('kategori', [AdminManagementController::class, 'storeCategory'])->name('admin.categories.store');
    Route::put('kategori/{category}', [AdminManagementController::class, 'updateCategory'])->name('admin.categories.update');
    Route::delete('kategori/{category}', [AdminManagementController::class, 'destroyCategory'])->name('admin.categories.destroy');

    Route::post('merek', [AdminManagementController::class, 'storeBrand'])->name('admin.brands.store');
    Route::put('merek/{brand}', [AdminManagementController::class, 'updateBrand'])->name('admin.brands.update');
    Route::delete('merek/{brand}', [AdminManagementController::class, 'destroyBrand'])->name('admin.brands.destroy');
});

require __DIR__.'/settings.php';
