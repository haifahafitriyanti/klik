<?php

use App\Enums\ModerationReason;
use App\Models\Appeal;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Inquiry;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\ModerationAction;
use App\Models\Notification;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ModerationService;
use App\Services\NotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');

    $this->service = app(ModerationService::class);
    $this->admin = User::factory()->admin()->verified()->create([
        'nim' => '2101091951',
        'is_suspended' => false,
    ]);
    $this->seller = User::factory()->verified()->create([
        'nim' => '2101091952',
        'role' => 'user',
        'is_suspended' => false,
    ]);
    $this->buyer = User::factory()->verified()->create([
        'nim' => '2101091953',
        'role' => 'user',
        'is_suspended' => false,
    ]);
    $this->category = Category::create([
        'nama' => 'Laptop Standar',
        'prioritas' => 5,
        'kriteria' => 'Standar',
    ]);
    $this->brand = Brand::create([
        'nama' => 'Lenovo',
    ]);
    $this->plan = Plan::create([
        'nama' => '3 Bulan',
        'harga' => 40000,
        'durasi_hari' => 90,
        'is_custom' => false,
        'is_active' => true,
    ]);
});

// ---------------------------------------------------------------------------
// Skenario 1-14 & 31-35: Successful Hide & Full Data Preservation
// ---------------------------------------------------------------------------

test('1-14 & 31-35. admin berhasil melakukan hide listing aktif, membekukan lapak jeda, mencatat ModerationAction, dan menjaga data historis', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    $startedAt = $now->copy()->subDays(10);
    $expiresAt = $now->copy()->addDays(80);
    $reminderSentAt = $now->copy()->subDay();

    $lapak = Lapak::create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'status' => 'aktif',
        'harga_saat_beli' => 40000,
        'durasi_hari' => 90,
        'tc_accepted_at' => $startedAt,
        'started_at' => $startedAt,
        'expires_at' => $expiresAt,
        'paused_at' => null,
        'reminder_sent_at' => $reminderSentAt,
    ]);

    $tx = new Transaction([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'lapak_id' => $lapak->id,
        'order_id' => 'KLIK-261205-HIDE01',
        'jumlah' => 40000,
        'durasi_hari' => 90,
        'expires_at' => $startedAt->copy()->addMinutes(30),
        'tc_accepted_at' => $startedAt,
        'paid_at' => $startedAt,
    ]);
    $tx->status = 'paid';
    $tx->save();

    $listing = Listing::create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'judul' => 'ThinkPad T480 Harga Placeholder',
        'model' => 'T480',
        'prosesor' => 'Core i5-8250U',
        'ram_gb' => 8,
        'penyimpanan' => '256GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'harga' => 100000,
        'kondisi' => 'bekas_mulus',
        'deskripsi' => 'Deskripsi laptop asli sebelum moderasi.',
        'no_wa' => '081234567890',
        'status' => 'aktif',
    ]);

    $photoPath = (string) UploadedFile::fake()->image('thinkpad.jpg')->store("listing_photos/{$listing->id}", 'public');
    $photo = ListingPhoto::create([
        'listing_id' => $listing->id,
        'path' => $photoPath,
    ]);

    $inquiry = Inquiry::create([
        'listing_id' => $listing->id,
        'buyer_id' => $this->buyer->id,
        'clicked_at' => $now->copy()->subHour(),
    ]);

    // 1-10, 12-14: Hide tanpa catatan tambahan (catatan kosong menggunakan label standar)
    $action = $this->service->hide($this->admin, $listing, ModerationReason::UnreasonableOrPlaceholderPrice, '   ');

    $listing->refresh();
    $lapak->refresh();
    $tx->refresh();

    expect($listing->status)->toBe('tersembunyi')
        ->and($listing->judul)->toBe('ThinkPad T480 Harga Placeholder')
        ->and($listing->harga)->toBe(100000)
        ->and($listing->sold_at)->toBeNull()
        ->and($listing->lapak_id)->toBe($lapak->id)
        ->and($lapak->status)->toBe('jeda')
        ->and($lapak->paused_at)->not->toBeNull()
        ->and($lapak->paused_at->equalTo($now))->toBeTrue()
        ->and($lapak->paused_at->equalTo($action->hidden_at))->toBeTrue()
        ->and($lapak->paused_at->lessThan($lapak->expires_at))->toBeTrue()
        ->and($lapak->expires_at->equalTo($expiresAt))->toBeTrue()
        ->and($lapak->started_at->equalTo($startedAt))->toBeTrue()
        ->and($lapak->harga_saat_beli)->toBe(40000)
        ->and($lapak->durasi_hari)->toBe(90)
        ->and($lapak->reminder_sent_at->equalTo($reminderSentAt))->toBeTrue()
        ->and(ModerationAction::where('listing_id', $listing->id)->count())->toBe(1)
        ->and($action->admin_id)->toBe($this->admin->id)
        ->and($action->kode_alasan)->toBe('M5')
        ->and($action->alasan)->toBe('Harga tidak wajar atau placeholder.')
        ->and($action->response_deadline->equalTo($now->copy()->addHours(72)))->toBeTrue()
        ->and($action->status)->toBe('menunggu')
        ->and($action->resolved_at)->toBeNull()
        ->and(Appeal::count())->toBe(0)
        ->and(Notification::count())->toBe(1)
        ->and($tx->status)->toBe('paid');

    $firstNotif = Notification::sole();
    expect($firstNotif->user_id)->toBe($this->seller->id)
        ->and($firstNotif->tipe)->toBe(NotificationService::TYPE_LISTING_HIDDEN)
        ->and($firstNotif->ref_id)->toBe($listing->id)
        ->and($firstNotif->dibaca)->toBeFalse();

    // 31-32: Inquiry dan foto tetap tersedia
    $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'listing_id' => $listing->id]);
    $this->assertDatabaseHas('listing_photos', ['id' => $photo->id, 'path' => $photoPath]);
    Storage::disk('public')->assertExists($photoPath);

    // 11: Hide menggunakan ID integer + catatan tambahan tersimpan bersama label resmi
    $secondLapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $now->copy()->addDays(40),
        'paused_at' => null,
    ]);
    $secondListing = Listing::factory()->aktif()->create([
        'lapak_id' => $secondLapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    $actionWithNote = $this->service->hide(
        $this->admin,
        $secondListing->id,
        'M2',
        'Kapasitas RAM pada deskripsi tidak sesuai dengan foto spesifikasi.'
    );

    expect($actionWithNote->kode_alasan)->toBe('M2')
        ->and($actionWithNote->alasan)->toBe('Spesifikasi atau kondisi menyesatkan. Catatan: Kapasitas RAM pada deskripsi tidak sesuai dengan foto spesifikasi.');
});

// ---------------------------------------------------------------------------
// Skenario 15-26: Authorization & Invalid State Rejection
// ---------------------------------------------------------------------------

test('15-26. hide menolak non-admin, admin suspended, serta seluruh status listing atau lapak yang tidak sah', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    $validLapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $now->copy()->addDays(30),
        'paused_at' => null,
    ]);
    $validListing = Listing::factory()->aktif()->create([
        'lapak_id' => $validLapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    // 15. Guest, pembeli, dan penjual pemilik sendiri ditolak
    expect(fn () => $this->service->hide(null, $validListing, 'M1'))->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->hide($this->buyer, $validListing, 'M1'))->toThrow(AuthorizationException::class);
    expect(fn () => $this->service->hide($this->seller, $validListing, 'M1'))->toThrow(AuthorizationException::class);

    // 16. Admin suspended ditolak
    $suspendedAdmin = User::factory()->admin()->suspended()->create(['nim' => '2101091954']);
    expect(fn () => $this->service->hide($suspendedAdmin, $validListing, 'M1'))->toThrow(AuthorizationException::class);

    // 17-19. Listing terjual, tersembunyi, dan kedaluwarsa ditolak
    foreach (['terjual', 'tersembunyi', 'kedaluwarsa'] as $invalidListingStatus) {
        $lapakCase = Lapak::factory()->aktif()->create([
            'user_id' => $this->seller->id,
            'plan_id' => $this->plan->id,
            'expires_at' => $now->copy()->addDays(20),
            'paused_at' => null,
        ]);
        $listingCase = Listing::factory()->create([
            'lapak_id' => $lapakCase->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'status' => $invalidListingStatus,
            'sold_at' => $invalidListingStatus === 'terjual' ? $now : null,
        ]);

        expect(fn () => $this->service->hide($this->admin, $listingCase, 'M1'))->toThrow(DomainException::class);
        expect($lapakCase->fresh()->status)->toBe('aktif');
    }

    // 20-22. Lapak jeda, habis, dan ditutup ditolak
    foreach (['jeda', 'habis', 'ditutup'] as $invalidLapakStatus) {
        $badLapak = Lapak::factory()->create([
            'user_id' => $this->seller->id,
            'plan_id' => $this->plan->id,
            'status' => $invalidLapakStatus,
            'expires_at' => $now->copy()->addDays(20),
            'paused_at' => $invalidLapakStatus === 'jeda' ? $now : null,
        ]);
        $listingOnBadLapak = Listing::factory()->aktif()->create([
            'lapak_id' => $badLapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
        ]);

        expect(fn () => $this->service->hide($this->admin, $listingOnBadLapak, 'M1'))->toThrow(DomainException::class);
        expect($listingOnBadLapak->fresh()->status)->toBe('aktif');
    }

    // 23 & 24. Lapak expired (< now) maupun tepat pada expires_at (== now) ditolak
    foreach ([$now->copy()->subMinute(), $now->copy()] as $boundaryExpiry) {
        $expiredLapak = Lapak::factory()->aktif()->create([
            'user_id' => $this->seller->id,
            'plan_id' => $this->plan->id,
            'expires_at' => $boundaryExpiry,
            'paused_at' => null,
        ]);
        $listingExpired = Listing::factory()->aktif()->create([
            'lapak_id' => $expiredLapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
        ]);

        expect(fn () => $this->service->hide($this->admin, $listingExpired, 'M1'))->toThrow(DomainException::class);
        expect($listingExpired->fresh()->status)->toBe('aktif');
    }

    // 25. Kondisi paused_at tidak konsisten pada lapak aktif ditolak
    $inconsistentLapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $now->copy()->addDays(15),
        'paused_at' => $now->copy()->subHour(),
    ]);
    $inconsistentListing = Listing::factory()->aktif()->create([
        'lapak_id' => $inconsistentLapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);
    expect(fn () => $this->service->hide($this->admin, $inconsistentListing, 'M1'))->toThrow(DomainException::class);

    // 26. Tindakan moderasi terbuka yang bertentangan ditolak (termasuk bila model stale masih aktif di memori)
    ModerationAction::factory()->create([
        'listing_id' => $validListing->id,
        'admin_id' => $this->admin->id,
        'kode_alasan' => 'M3',
        'status' => 'menunggu',
    ]);
    expect(fn () => $this->service->hide($this->admin, $validListing, 'M3'))->toThrow(DomainException::class);
    expect(ModerationAction::where('listing_id', $validListing->id)->count())->toBe(1)
        ->and(Notification::count())->toBe(0);
});

// ---------------------------------------------------------------------------
// Skenario 27-30: Duplicate Hide Protection & Transaction Rollback Integrity
// ---------------------------------------------------------------------------

test('27-30. hide berulang dicegah tanpa menimpa paused_at dan kegagalan pencatatan ModerationAction me-rollback status listing serta lapak', function () {
    $firstNow = now()->startOfSecond();
    $this->travelTo($firstNow);

    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $firstNow->copy()->addDays(45),
        'paused_at' => null,
    ]);
    $staleListing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    // Panggilan pertama berhasil
    $firstAction = $this->service->hide($this->admin, $staleListing, 'M4', 'Foto terindikasi stok internet.');

    // 27 & 28: Panggilan kedua (bahkan dengan instance model $staleListing yang belum di-refresh dan waktu maju 1 jam) wajib ditolak
    $this->travelTo($firstNow->copy()->addHour());
    expect(fn () => $this->service->hide($this->admin, $staleListing, 'M8', 'Percobaan duplikat'))
        ->toThrow(DomainException::class);

    $lapak->refresh();
    $firstAction->refresh();

    expect(ModerationAction::where('listing_id', $staleListing->id)->count())->toBe(1)
        ->and(Notification::where('ref_id', $staleListing->id)->count())->toBe(1)
        ->and($lapak->paused_at->equalTo($firstNow))->toBeTrue()
        ->and($firstAction->hidden_at->equalTo($firstNow))->toBeTrue()
        ->and($firstAction->kode_alasan)->toBe('M4');

    // 29 & 30: Simulasi kegagalan saat insert ModerationAction me-rollback status listing & lapak kembali aktif
    $rollbackLapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $firstNow->copy()->addDays(30),
        'paused_at' => null,
    ]);
    $rollbackListing = Listing::factory()->aktif()->create([
        'lapak_id' => $rollbackLapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    Event::listen('eloquent.creating: '.ModerationAction::class, function (): void {
        throw new RuntimeException('Simulasi kegagalan DB saat membuat ModerationAction');
    });

    try {
        expect(fn () => $this->service->hide($this->admin, $rollbackListing, 'M1'))
            ->toThrow(RuntimeException::class);
    } finally {
        Event::forget('eloquent.creating: '.ModerationAction::class);
    }

    $rollbackLapak->refresh();
    $rollbackListing->refresh();

    expect($rollbackListing->status)->toBe('aktif')
        ->and($rollbackLapak->status)->toBe('aktif')
        ->and($rollbackLapak->paused_at)->toBeNull()
        ->and(ModerationAction::where('listing_id', $rollbackListing->id)->count())->toBe(0)
        ->and(Notification::where('ref_id', $rollbackListing->id)->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// Skenario 36-43: Public Catalog & Seller Lifecycle Regression
// ---------------------------------------------------------------------------

test('36-43. setelah hide listing hilang dari beranda/katalog/kontak WA namun penjual masih dapat memperbaiki spesifikasi tanpa self-restore', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    $originalExpiresAt = $now->copy()->addDays(25);
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $originalExpiresAt,
        'paused_at' => null,
    ]);
    $listing = Listing::create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'judul' => 'ThinkPad Unik Moderasi X99',
        'model' => 'X99',
        'prosesor' => 'Core i5',
        'ram_gb' => 8,
        'penyimpanan' => '256GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'harga' => 4300000,
        'kondisi' => 'bekas_mulus',
        'deskripsi' => 'Deskripsi awal sebelum di-hide.',
        'no_wa' => '081277776666',
        'status' => 'aktif',
    ]);

    // Pastikan awalnya tampil di katalog
    $this->get(route('catalog.index'))->assertOk()->assertSee('ThinkPad Unik Moderasi X99');

    $action = $this->service->hide($this->admin, $listing, 'M2', 'Perbaiki deskripsi spesifikasi.');

    // 36: Hilang dari beranda, katalog publik, dan pencarian katalog
    $this->get(route('home'))->assertOk()->assertDontSee('ThinkPad Unik Moderasi X99');
    $this->get(route('catalog.index'))->assertOk()->assertDontSee('ThinkPad Unik Moderasi X99');
    $this->get(route('catalog.index', ['q' => 'Unik Moderasi X99']))->assertOk()->assertDontSee('ThinkPad Unik Moderasi X99');

    // 37-39: Detail publik 404, kontak WA 404 tanpa membuat inquiry & tanpa membocorkan no_wa
    $detailResp = $this->get(route('catalog.show', ['listing' => $listing->id]));
    $detailResp->assertNotFound();
    $detailResp->assertDontSee('081277776666');

    $contactResp = $this->actingAs($this->buyer)->post(route('catalog.contact', ['listing' => $listing->id]));
    $contactResp->assertNotFound();
    expect(Inquiry::where('listing_id', $listing->id)->count())->toBe(0);

    // 40 & 41: Penjual memperbaiki spesifikasi listing tersembunyi tanpa self-restore
    $this->actingAs($this->seller)
        ->put(route('seller.listings.update', ['listing' => $listing->id]), [
            'judul' => 'ThinkPad X99 Deskripsi Sudah Diperbaiki',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'X99',
            'prosesor' => 'Core i5-8350U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Spesifikasi telah disesuaikan akurat dengan foto.',
            'no_wa' => '081277776666',
            'status' => 'aktif',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $listing->refresh();
    $lapak->refresh();
    $action->refresh();

    expect($listing->judul)->toBe('ThinkPad X99 Deskripsi Sudah Diperbaiki')
        ->and($listing->status)->toBe('tersembunyi')
        ->and($lapak->status)->toBe('jeda')
        ->and($lapak->paused_at->equalTo($now))->toBeTrue()
        ->and($lapak->expires_at->equalTo($originalExpiresAt))->toBeTrue()
        ->and($action->status)->toBe('menunggu');

    // 42 & 43: Tandai terjual & penggantian laptop ditolak selama jeda, serta admin ditolak mengedit listing penjual
    $this->actingAs($this->seller)
        ->post(route('seller.listings.sold', ['listing' => $listing->id]))
        ->assertStatus(403);

    $this->actingAs($this->seller)
        ->post(route('seller.listings.replace', ['listing' => $listing->id]), [
            'judul' => 'Coba Ganti Saat Jeda',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'T490',
            'prosesor' => 'Core i5',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Tidak boleh lolos.',
            'no_wa' => '081277776666',
            'photos' => [UploadedFile::fake()->image('blocked.jpg')],
        ])
        ->assertStatus(403);

    $this->actingAs($this->admin)
        ->put(route('seller.listings.update', ['listing' => $listing->id]), [
            'judul' => 'Coba Diedit Admin',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'X99',
            'prosesor' => 'Core i5',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Admin tidak boleh edit.',
            'no_wa' => '081277776666',
        ])
        ->assertStatus(403);
});

// ---------------------------------------------------------------------------
// Skenario 44-48: Scheduler Compatibility & Isolation During Rental Pause
// ---------------------------------------------------------------------------

test('44-48. klik:proses-waktu mengabaikan lapak jeda dan response_deadline selama 10 hari namun tetap memproses lapak aktif lain', function () {
    $hideMoment = now()->startOfSecond();
    $this->travelTo($hideMoment);

    // 1. Lapak aktif milik seller dengan sisa sewa hanya 1 hari
    $originalExpiry = $hideMoment->copy()->addDay();
    $pausedLapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $originalExpiry,
        'paused_at' => null,
        'reminder_sent_at' => null,
    ]);
    $hiddenListing = Listing::factory()->aktif()->create([
        'lapak_id' => $pausedLapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    // Lapak aktif lain #1 (akan expired setelah +10 hari -> harus berubah jadi habis + kedaluwarsa)
    $otherExpiredLapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->buyer->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $hideMoment->copy()->addDays(5),
        'paused_at' => null,
    ]);
    $otherExpiredListing = Listing::factory()->aktif()->create([
        'lapak_id' => $otherExpiredLapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    // Lapak aktif lain #2 (setelah +10 hari sisa sewa 3 hari -> harus menerima pengingat H-5)
    $otherRemindedLapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->buyer->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $hideMoment->copy()->addDays(13),
        'paused_at' => null,
        'reminder_sent_at' => null,
    ]);

    // 2. Admin melakukan hide sebelum masa sewa berakhir
    $action = $this->service->hide($this->admin, $hiddenListing, 'M6');

    // 3. Majukan waktu 10 hari ke depan (melewati expires_at asli H+1 DAN response_deadline H+3!)
    $this->travelTo($hideMoment->copy()->addDays(10));

    // 4. Jalankan klik:proses-waktu
    $this->artisan('klik:proses-waktu')->assertSuccessful();

    $pausedLapak->refresh();
    $hiddenListing->refresh();
    $action->refresh();
    $otherExpiredLapak->refresh();
    $otherExpiredListing->refresh();
    $otherRemindedLapak->refresh();

    // 5-8 & 44-48: Lapak jeda tetap jeda, listing tetap tersembunyi, expires_at tidak berubah,
    // tidak menerima pengingat H-5 atau penutupan otomatis dari scheduler, hanya menyimpan 1 notifikasi hide awal
    expect($pausedLapak->status)->toBe('jeda')
        ->and($pausedLapak->paused_at->equalTo($hideMoment))->toBeTrue()
        ->and($pausedLapak->expires_at->equalTo($originalExpiry))->toBeTrue()
        ->and($pausedLapak->reminder_sent_at)->toBeNull()
        ->and($hiddenListing->status)->toBe('tersembunyi')
        ->and($action->status)->toBe('menunggu')
        ->and($action->resolved_at)->toBeNull()
        ->and(Notification::where('user_id', $this->seller->id)->where('tipe', NotificationService::TYPE_LISTING_HIDDEN)->count())->toBe(1)
        ->and(Notification::where('user_id', $this->seller->id)->where('tipe', NotificationService::TYPE_LAPAK_EXPIRING)->count())->toBe(0)
        ->and(Notification::where('user_id', $this->seller->id)->where('tipe', NotificationService::TYPE_LAPAK_CLOSED)->count())->toBe(0);

    // 47: Lapak aktif lain tetap diproses normal oleh scheduler
    expect($otherExpiredLapak->status)->toBe('habis')
        ->and($otherExpiredListing->status)->toBe('kedaluwarsa')
        ->and($otherRemindedLapak->reminder_sent_at)->not->toBeNull()
        ->and(Notification::where('user_id', $this->buyer->id)
            ->where('tipe', NotificationService::TYPE_LAPAK_EXPIRING)
            ->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Skenario 49-60 (Phase 2.3): Restore Listing, Separate Actor Audit & Exact Rental Shift
// ---------------------------------------------------------------------------

test('49-60. admin berbeda berhasil melakukan restore, menggeser expires_at presisi detik, menjaga audit admin_id vs resolved_by, dan memulihkan siklus katalog & COD', function () {
    $hideMoment = now()->startOfSecond();
    $this->travelTo($hideMoment);

    $adminPemulih = User::factory()->admin()->verified()->create([
        'nim' => '2101091959',
        'is_suspended' => false,
    ]);

    $startedAt = $hideMoment->copy()->subDays(26);
    $originalExpiresAt = $hideMoment->copy()->addDays(4); // Sisa 4 hari (dalam jendela H-5)
    $originalReminderSentAt = $hideMoment->copy()->subDay();

    $lapak = Lapak::create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'status' => 'aktif',
        'harga_saat_beli' => 40000,
        'durasi_hari' => 30,
        'tc_accepted_at' => $startedAt,
        'started_at' => $startedAt,
        'expires_at' => $originalExpiresAt,
        'paused_at' => null,
        'reminder_sent_at' => $originalReminderSentAt,
    ]);

    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'judul' => 'ThinkPad T14 Siap Dipulihkan',
        'no_wa' => '081277889900',
    ]);

    // 1. Admin A menyembunyikan listing dengan catatan spesifik
    $action = $this->service->hide(
        $this->admin,
        $listing,
        ModerationReason::MisleadingSpecOrCondition,
        'RAM pada foto tertulis 8GB, deskripsi menyebut 16GB.'
    );
    $originalAlasan = $action->alasan;

    // 2. Penjual memperbaiki data listing selama jeda (FR-52)
    $this->from(route('dashboard'))
        ->actingAs($this->seller)
        ->put(route('seller.listings.update', ['listing' => $listing->id]), [
            'judul' => 'ThinkPad T14 RAM 8GB Valid',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => $listing->model,
            'prosesor' => $listing->prosesor,
            'ram_gb' => 8,
            'penyimpanan' => $listing->penyimpanan,
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => $listing->harga,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Spesifikasi RAM sudah diperbaiki menjadi 8GB sesuai foto.',
            'no_wa' => '081277889900',
        ])
        ->assertRedirect(route('dashboard'));

    // 3. Majukan waktu tepat 3 hari + 4 jam + 15 menit + 27 detik (274.527 detik)
    $pausedSeconds = (3 * 86400) + (4 * 3600) + (15 * 60) + 27;
    $restoreMoment = $hideMoment->copy()->addSeconds($pausedSeconds);
    $this->travelTo($restoreMoment);

    // 4. Admin B (berbeda dari Admin A pelaku hide) memulihkan listing
    $restoredAction = $this->service->restore($adminPemulih, $listing, $action->id);

    $listing->refresh();
    $lapak->refresh();

    // 5. Verifikasi status listing, lapak, presisi pergeseran expires_at dalam detik, & reminder_sent_at tetap utuh
    expect($listing->status)->toBe('aktif')
        ->and($listing->judul)->toBe('ThinkPad T14 RAM 8GB Valid')
        ->and($lapak->status)->toBe('aktif')
        ->and($lapak->paused_at)->toBeNull()
        ->and($lapak->expires_at->equalTo($originalExpiresAt->copy()->addSeconds($pausedSeconds)))->toBeTrue()
        ->and($lapak->reminder_sent_at->equalTo($originalReminderSentAt))->toBeTrue();

    // 6. Verifikasi jejak audit terpisah: admin_id tetap Admin A, resolved_by mencatat Admin B, alasan murni tidak tercemar
    expect($restoredAction->id)->toBe($action->id)
        ->and($restoredAction->status)->toBe('pulih')
        ->and($restoredAction->isPulih())->toBeTrue()
        ->and($restoredAction->resolved_at->equalTo($restoreMoment))->toBeTrue()
        ->and($restoredAction->admin_id)->toBe($this->admin->id)
        ->and($restoredAction->admin->is($this->admin))->toBeTrue()
        ->and($restoredAction->resolved_by)->toBe($adminPemulih->id)
        ->and($restoredAction->resolvedBy->is($adminPemulih))->toBeTrue()
        ->and($adminPemulih->resolvedModerationActions()->whereKey($restoredAction->id)->exists())->toBeTrue()
        ->and($restoredAction->alasan)->toBe($originalAlasan)
        ->and($restoredAction->alasan)->not->toContain($adminPemulih->name)
        ->and(ModerationAction::where('listing_id', $listing->id)->count())->toBe(1);

    // Phase 4.1: Tepat 1 notifikasi hide dan 1 notifikasi restore diterima pemilik lapak (bukan admin)
    expect(Notification::count())->toBe(2)
        ->and(Notification::where('user_id', $this->seller->id)->where('tipe', NotificationService::TYPE_LISTING_HIDDEN)->count())->toBe(1)
        ->and(Notification::where('user_id', $this->seller->id)->where('tipe', NotificationService::TYPE_LISTING_RESTORED)->count())->toBe(1)
        ->and(Notification::whereIn('user_id', [$this->admin->id, $adminPemulih->id])->count())->toBe(0);

    // 7. Scheduler tidak mengirim duplikat notifikasi H-5 karena reminder_sent_at dipertahankan
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect(Notification::where('user_id', $this->seller->id)
        ->where('tipe', NotificationService::TYPE_LAPAK_EXPIRING)
        ->count())->toBe(0);

    // 8. Listing kembali tampil di publik, kontak WA kembali berfungsi, dan penjual dapat menandai terjual
    $this->get(route('home'))->assertOk();
    $this->get(route('catalog.index'))->assertOk();
    $this->get(route('catalog.show', ['listing' => $listing->id]))->assertOk();

    $contactResponse = $this->actingAs($this->buyer)
        ->post(route('catalog.contact', ['listing' => $listing->id]));
    $contactResponse->assertStatus(302);
    expect((string) $contactResponse->headers->get('Location'))->toStartWith('https://wa.me/6281277889900')
        ->and(Inquiry::where('listing_id', $listing->id)->where('buyer_id', $this->buyer->id)->count())->toBe(1);

    $this->from(route('dashboard'))
        ->actingAs($this->seller)
        ->post(route('seller.listings.sold', ['listing' => $listing->id]))
        ->assertRedirect(route('dashboard'));
    expect($listing->fresh()->status)->toBe('terjual');
});

// ---------------------------------------------------------------------------
// Skenario 61-65 (Phase 2.3): Restore After Original Expiry & Accurate Post-Restore Expiry
// ---------------------------------------------------------------------------

test('61-65. restore berhasil walaupun expires_at asli dan response_deadline telah lewat selama jeda serta kedaluwarsa akurat sesuai sisa waktu sewa', function () {
    $hideMoment = now()->startOfSecond();
    $this->travelTo($hideMoment);

    // Sisa masa sewa sebelum di-hide tepat 1 hari (86.400 detik)
    $originalExpiresAt = $hideMoment->copy()->addDay();
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $originalExpiresAt,
        'paused_at' => null,
        'reminder_sent_at' => null,
    ]);
    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    $this->service->hide($this->admin, $listing, 'M1');

    // Majukan waktu 10 hari (melewati expires_at asli H+1 dan response_deadline H+3)
    $restoreMoment = $hideMoment->copy()->addDays(10);
    $this->travelTo($restoreMoment);

    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($lapak->fresh()->status)->toBe('jeda');

    // Restore menggunakan ID integer listing
    $restoredAction = $this->service->restore($this->admin, $listing->id);

    $lapak->refresh();
    $listing->refresh();

    // expires_at bergeser +10 hari menjadi H+11 (penjual tetap memperoleh sisa 1 hari penuh)
    $expectedAdjustedExpiry = $hideMoment->copy()->addDays(11);
    expect($restoredAction->status)->toBe('pulih')
        ->and($lapak->status)->toBe('aktif')
        ->and($lapak->paused_at)->toBeNull()
        ->and($lapak->expires_at->equalTo($expectedAdjustedExpiry))->toBeTrue()
        ->and($listing->status)->toBe('aktif');

    // Sesaat setelah restore (H+10), scheduler TIDAK langsung mengkedaluwarsakan lapak (masih sisa 1 hari),
    // melainkan mengirim pengingat H-5 karena sisa <= 5 hari dan reminder_sent_at masih null
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($lapak->fresh()->status)->toBe('aktif')
        ->and($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->reminder_sent_at)->not->toBeNull();

    // Majukan 1 hari lagi ke H+11 -> masa sewa benar-benar habis dan scheduler mengubah ke habis + kedaluwarsa
    $this->travelTo($expectedAdjustedExpiry);
    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect($lapak->fresh()->status)->toBe('habis')
        ->and($listing->fresh()->status)->toBe('kedaluwarsa');
});

// ---------------------------------------------------------------------------
// Skenario 66-70 (Phase 2.3): Duplicate Restore & Cross-Cycle Stale Action Protection
// ---------------------------------------------------------------------------

test('66-70. restore bersifat idempoten terhadap percobaan ganda dan menolak expectedAction basi dari siklus moderasi sebelumnya', function () {
    $t0 = now()->startOfSecond();
    $this->travelTo($t0);

    $adminB = User::factory()->admin()->verified()->create([
        'nim' => '2101091960',
        'is_suspended' => false,
    ]);

    $originalExpiresAt = $t0->copy()->addDays(30);
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $originalExpiresAt,
        'paused_at' => null,
    ]);
    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    // Siklus 1: Hide oleh Admin A, lalu Restore oleh Admin B setelah 2 jam (7.200 detik)
    $cycle1Action = $this->service->hide($this->admin, $listing, 'M4');
    $t1Restore = $t0->copy()->addHours(2);
    $this->travelTo($t1Restore);

    $this->service->restore($adminB, $listing, $cycle1Action->id);
    $expiryAfterCycle1 = $originalExpiresAt->copy()->addHours(2);

    expect($lapak->fresh()->expires_at->equalTo($expiryAfterCycle1))->toBeTrue();

    // Percobaan restore duplikat 30 menit kemudian -> WAJIB ditolak & expires_at tidak boleh bergeser kedua kalinya
    $this->travelTo($t1Restore->copy()->addMinutes(30));

    expect(fn () => $this->service->restore($adminB, $listing))
        ->toThrow(DomainException::class);
    expect(fn () => $this->service->restore($this->admin, $listing, $cycle1Action->id))
        ->toThrow(DomainException::class);

    $cycle1Action->refresh();
    expect($lapak->fresh()->expires_at->equalTo($expiryAfterCycle1))->toBeTrue()
        ->and($cycle1Action->resolved_at->equalTo($t1Restore))->toBeTrue()
        ->and($cycle1Action->resolved_by)->toBe($adminB->id);

    // Siklus 2: Listing di-hide kembali dengan alasan baru (M5)
    $t2Hide = $t1Restore->copy()->addHour();
    $this->travelTo($t2Hide);
    $cycle2Action = $this->service->hide($this->admin, $listing->fresh(), 'M5', 'Foto buram setelah diunggah ulang.');

    // 1 jam dalam Siklus 2: Request basi yang mengirim ID tindakan Siklus 1 WAJIB ditolak walaupun listing sedang tersembunyi!
    $t2Restore = $t2Hide->copy()->addHour();
    $this->travelTo($t2Restore);

    expect(fn () => $this->service->restore($adminB, $listing, $cycle1Action->id))
        ->toThrow(DomainException::class, 'siklus moderasi berbeda');
    expect(fn () => $this->service->restore($adminB, $listing, $cycle1Action))
        ->toThrow(DomainException::class, 'siklus moderasi berbeda');

    // Pastikan state Siklus 2 sama sekali tidak berubah akibat request basi
    expect($listing->fresh()->status)->toBe('tersembunyi')
        ->and($lapak->fresh()->status)->toBe('jeda')
        ->and($cycle2Action->fresh()->status)->toBe('menunggu');

    // Restore Siklus 2 dengan ID tindakan yang sah -> berhasil dan menggeser expires_at tepat +1 jam lagi
    $restoredCycle2 = $this->service->restore($adminB, $listing, $cycle2Action->id);

    expect($restoredCycle2->status)->toBe('pulih')
        ->and($restoredCycle2->resolved_by)->toBe($adminB->id)
        ->and($lapak->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->expires_at->equalTo($expiryAfterCycle1->copy()->addHour()))->toBeTrue()
        ->and(ModerationAction::where('listing_id', $listing->id)->count())->toBe(2);
});

// ---------------------------------------------------------------------------
// Skenario 71-79 (Phase 2.3): Authorization & Invalid State Rejections on restore()
// ---------------------------------------------------------------------------

test('71-79. restore menolak aktor non-admin/admin ditangguhkan, anomali status lapak/listing/tindakan, serta konflik listing aktif lain', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    $suspendedAdmin = User::factory()->admin()->verified()->create([
        'nim' => '2101091961',
        'is_suspended' => true,
    ]);

    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $now->copy()->addDays(20),
        'paused_at' => null,
    ]);
    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    $action = $this->service->hide($this->admin, $listing, 'M2');
    $lapak->refresh();
    $listing->refresh();
    $this->travelTo($now->copy()->addHour());

    // 71-74: Guest, buyer, seller pemilik, dan admin yang ditangguhkan ditolak oleh AuthorizationException
    foreach ([null, $this->buyer, $this->seller, $suspendedAdmin] as $unauthorizedActor) {
        expect(fn () => $this->service->restore($unauthorizedActor, $listing, $action->id))
            ->toThrow(AuthorizationException::class);
    }

    // 75: Listing tidak ditemukan ditolak
    expect(fn () => $this->service->restore($this->admin, 999999))
        ->toThrow(DomainException::class, 'tidak ditemukan');

    // 76: Anomali paused_at (null, di masa depan, atau >= expires_at asli) ditolak
    $lapak->update(['paused_at' => null]);
    expect(fn () => $this->service->restore($this->admin, $listing->fresh()))
        ->toThrow(DomainException::class, 'paused_at');

    $lapak->update(['paused_at' => now()->addHour()]);
    expect(fn () => $this->service->restore($this->admin, $listing->fresh()))
        ->toThrow(DomainException::class, 'masa depan');

    $pastExpiry = now()->subMinutes(10);
    $lapak->update([
        'expires_at' => $pastExpiry,
        'paused_at' => $pastExpiry,
    ]);
    expect(fn () => $this->service->restore($this->admin, $listing->fresh()))
        ->toThrow(DomainException::class, 'melewati expires_at');

    // Kembalikan paused_at & expires_at valid
    $lapak->update([
        'paused_at' => $now,
        'expires_at' => $now->copy()->addDays(20),
    ]);

    // 77: Status lapak tidak valid (habis, ditutup, aktif) & status listing tidak valid (aktif, terjual, kedaluwarsa) ditolak
    foreach (['habis', 'ditutup', 'aktif'] as $badLapakStatus) {
        $lapak->update(['status' => $badLapakStatus]);
        expect(fn () => $this->service->restore($this->admin, $listing->fresh()))
            ->toThrow(DomainException::class);
    }
    $lapak->update(['status' => 'jeda']);

    foreach (['aktif', 'terjual', 'kedaluwarsa'] as $badListingStatus) {
        $listing->update([
            'status' => $badListingStatus,
            'sold_at' => $badListingStatus === 'terjual' ? now() : null,
        ]);
        expect(fn () => $this->service->restore($this->admin, $listing->fresh()))
            ->toThrow(DomainException::class);
    }
    $listing->update(['status' => 'tersembunyi', 'sold_at' => null]);

    // 78: Status tindakan moderasi 'banding' (cakupan Minggu 9) atau ambigu (> 1 open action) ditolak
    $action->update(['status' => 'banding']);
    expect(fn () => $this->service->restore($this->admin, $listing->fresh()))
        ->toThrow(DomainException::class, 'Minggu 8');
    $action->update(['status' => 'menunggu']);

    $ambiguousAction = ModerationAction::factory()->create([
        'listing_id' => $listing->id,
        'admin_id' => $this->admin->id,
        'kode_alasan' => 'M3',
        'status' => 'menunggu',
        'resolved_at' => null,
    ]);
    expect(fn () => $this->service->restore($this->admin, $listing->fresh()))
        ->toThrow(DomainException::class, 'lebih dari satu');
    $ambiguousAction->delete();

    // 79: Konflik apabila lapak sudah memiliki listing aktif lain -> wajib ditolak tanpa mengubah listing tersembunyi
    $conflictingActive = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    expect(fn () => $this->service->restore($this->admin, $listing->fresh(), $action->id))
        ->toThrow(DomainException::class, 'memiliki listing aktif');

    expect($listing->fresh()->status)->toBe('tersembunyi')
        ->and($lapak->fresh()->status)->toBe('jeda')
        ->and($action->fresh()->status)->toBe('menunggu');

    $conflictingActive->delete();
});

// ---------------------------------------------------------------------------
// Skenario 80-82 (Phase 2.3): Transaction Rollback Integrity on restore()
// ---------------------------------------------------------------------------

test('80-82. kegagalan di tengah transaksi restore melakukan rollback penuh pada Lapak, Listing, dan ModerationAction', function () {
    $hideMoment = now()->startOfSecond();
    $this->travelTo($hideMoment);

    $originalExpiresAt = $hideMoment->copy()->addDays(25);
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $originalExpiresAt,
        'paused_at' => null,
    ]);
    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    $action = $this->service->hide($this->admin, $listing, 'M7');
    $this->travelTo($hideMoment->copy()->addHours(5));

    Event::listen('eloquent.updating: '.ModerationAction::class, function () {
        throw new RuntimeException('Simulasi kegagalan DB saat memperbarui ModerationAction pada restore');
    });

    try {
        expect(fn () => $this->service->restore($this->admin, $listing, $action->id))
            ->toThrow(RuntimeException::class, 'Simulasi kegagalan DB saat memperbarui ModerationAction pada restore');
    } finally {
        Event::forget('eloquent.updating: '.ModerationAction::class);
    }

    $lapak->refresh();
    $listing->refresh();
    $action->refresh();

    expect($lapak->status)->toBe('jeda')
        ->and($lapak->paused_at->equalTo($hideMoment))->toBeTrue()
        ->and($lapak->expires_at->equalTo($originalExpiresAt))->toBeTrue()
        ->and($listing->status)->toBe('tersembunyi')
        ->and($action->status)->toBe('menunggu')
        ->and($action->resolved_at)->toBeNull()
        ->and($action->resolved_by)->toBeNull()
        ->and(Notification::where('tipe', NotificationService::TYPE_LISTING_RESTORED)->count())->toBe(0)
        ->and(Notification::where('tipe', NotificationService::TYPE_LISTING_HIDDEN)->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Phase 4.1: Moderation Notification Integration (FR-51 & FR-70)
// ---------------------------------------------------------------------------

test('83-88. notifikasi hide dan restore memuat isi lengkap sesuai aturan Bahasa Indonesia, tanggal akhir sewa akurat dari backend, tanpa countdown/banding atau bocoran data internal', function () {
    $hideMoment = Carbon::parse('2026-12-01 08:00:00');
    $this->travelTo($hideMoment);

    $adminRestorer = User::factory()->admin()->verified()->create([
        'name' => 'Rahasia Admin Pemulih',
        'nim' => '2101091980',
        'is_suspended' => false,
    ]);

    // Masa sewa awal berakhir tepat 10 Desember 2026 pukul 08:00
    $originalExpiresAt = Carbon::parse('2026-12-10 08:00:00');
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'started_at' => Carbon::parse('2026-11-10 08:00:00'),
        'expires_at' => $originalExpiresAt,
        'paused_at' => null,
    ]);

    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'judul' => 'ASUS Vivobook Pro 14 OLED',
    ]);

    // 1. Hide tanpa catatan tambahan
    $firstAction = $this->service->hide($this->admin, $listing, ModerationReason::UnauthenticPhoto, '   ');

    $hideNotifWithoutNote = Notification::where('tipe', NotificationService::TYPE_LISTING_HIDDEN)->sole();
    expect($hideNotifWithoutNote->user_id)->toBe($this->seller->id)
        ->and($hideNotifWithoutNote->ref_id)->toBe($listing->id)
        ->and($hideNotifWithoutNote->dibaca)->toBeFalse()
        ->and($hideNotifWithoutNote->pesan)->toContain('ASUS Vivobook Pro 14 OLED')
        ->and($hideNotifWithoutNote->pesan)->toContain('disembunyikan')
        ->and($hideNotifWithoutNote->pesan)->toContain('M4')
        ->and($hideNotifWithoutNote->pesan)->toContain('Foto bukan barang sebenarnya')
        ->and($hideNotifWithoutNote->pesan)->toContain('dijeda')
        ->and($hideNotifWithoutNote->pesan)->toContain('memperbaiki')
        ->and($hideNotifWithoutNote->pesan)->toContain('/dashboard')
        ->and($hideNotifWithoutNote->pesan)->not->toContain('Catatan tambahan:')
        ->and(mb_strtolower($hideNotifWithoutNote->pesan))->not->toContain('banding')
        ->and(mb_strtolower($hideNotifWithoutNote->pesan))->not->toContain('72 jam')
        ->and(mb_strtolower($hideNotifWithoutNote->pesan))->not->toContain('3 hari')
        ->and(mb_strtolower($hideNotifWithoutNote->pesan))->not->toContain('tenggat')
        ->and($hideNotifWithoutNote->pesan)->not->toContain($this->admin->name)
        ->and($hideNotifWithoutNote->pesan)->not->toContain($this->admin->nim);

    // 2. Majukan waktu tepat 3 hari + 4 jam + 30 menit -> 2026-12-04 12:30:00
    // Tanggal berakhir sewa tergeser menjadi 13 Desember 2026, 12:30 WIB
    $this->travelTo(Carbon::parse('2026-12-04 12:30:00'));
    $this->service->restore($adminRestorer, $listing, $firstAction->id);

    $lapak->refresh();
    expect($lapak->expires_at->format('Y-m-d H:i:s'))->toBe('2026-12-13 12:30:00');

    $restoreNotif = Notification::where('tipe', NotificationService::TYPE_LISTING_RESTORED)->sole();
    expect($restoreNotif->user_id)->toBe($this->seller->id)
        ->and($restoreNotif->ref_id)->toBe($listing->id)
        ->and($restoreNotif->dibaca)->toBeFalse()
        ->and($restoreNotif->pesan)->toContain('ASUS Vivobook Pro 14 OLED')
        ->and($restoreNotif->pesan)->toContain('dipulihkan')
        ->and($restoreNotif->pesan)->toContain('dilanjutkan')
        ->and($restoreNotif->pesan)->toContain('13 Desember 2026, 12:30 WIB')
        ->and($restoreNotif->pesan)->not->toContain('10 Desember 2026, 08:00 WIB')
        ->and($restoreNotif->pesan)->toContain('/dashboard')
        ->and($restoreNotif->pesan)->not->toContain($adminRestorer->name)
        ->and($restoreNotif->pesan)->not->toContain($adminRestorer->nim);

    // 3. Siklus berikutnya dengan catatan tambahan berisi tag HTML disanitasi menjadi teks biasa
    $this->travelTo(Carbon::parse('2026-12-05 09:00:00'));
    $secondAction = $this->service->hide(
        $this->admin,
        $listing->fresh(),
        ModerationReason::MisleadingSpecOrCondition,
        '  <b>Perbaiki</b> kapasitas SSD <script>alert("xss")</script> sesuai foto asli  '
    );

    $secondHideNotif = Notification::where('tipe', NotificationService::TYPE_LISTING_HIDDEN)
        ->orderByDesc('id')
        ->firstOrFail();

    expect($secondHideNotif->id)->not->toBe($hideNotifWithoutNote->id)
        ->and($secondHideNotif->pesan)->toContain('M2')
        ->and($secondHideNotif->pesan)->toContain('Spesifikasi atau kondisi menyesatkan')
        ->and($secondHideNotif->pesan)->toContain('Catatan tambahan: Perbaiki kapasitas SSD alert("xss") sesuai foto asli.')
        ->and($secondHideNotif->pesan)->not->toContain('<script>')
        ->and($secondHideNotif->pesan)->not->toContain('<b>');

    // 4. Restore siklus kedua menghasilkan notifikasi baru dengan tanggal akhir baru (13 Des 12:30 + 2 jam jeda = 13 Des 14:30)
    $this->travelTo(Carbon::parse('2026-12-05 11:00:00'));
    $this->service->restore($adminRestorer, $listing->fresh(), $secondAction->id);

    expect(Notification::where('user_id', $this->seller->id)->count())->toBe(4)
        ->and(Notification::where('user_id', $this->buyer->id)->count())->toBe(0)
        ->and(Notification::whereIn('user_id', [$this->admin->id, $adminRestorer->id])->count())->toBe(0);

    $secondRestoreNotif = Notification::where('tipe', NotificationService::TYPE_LISTING_RESTORED)
        ->orderByDesc('id')
        ->firstOrFail();
    expect($secondRestoreNotif->id)->not->toBe($restoreNotif->id)
        ->and($secondRestoreNotif->pesan)->toContain('13 Desember 2026, 14:30 WIB');
});

test('89-90. kegagalan penyimpanan notifikasi me-rollback seluruh mutasi moderasi pada hide maupun restore', function () {
    $hideMoment = Carbon::parse('2026-12-02 10:00:00');
    $this->travelTo($hideMoment);

    $originalExpiresAt = Carbon::parse('2026-12-22 10:00:00');
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'expires_at' => $originalExpiresAt,
        'paused_at' => null,
    ]);
    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
    ]);

    // 1. Kegagalan penyimpanan notifikasi saat hide -> rollback Listing, Lapak, dan ModerationAction
    $failingNotificationService = Mockery::mock(NotificationService::class);
    $failingNotificationService->shouldReceive('create')
        ->once()
        ->andThrow(new RuntimeException('Simulasi kegagalan simpan notifikasi hide'));
    $serviceWithFailingNotif = new ModerationService($failingNotificationService);

    expect(fn () => $serviceWithFailingNotif->hide($this->admin, $listing, 'M1', 'Catatan uji rollback'))
        ->toThrow(RuntimeException::class, 'Simulasi kegagalan simpan notifikasi hide');

    $lapak->refresh();
    $listing->refresh();

    expect($listing->status)->toBe('aktif')
        ->and($lapak->status)->toBe('aktif')
        ->and($lapak->paused_at)->toBeNull()
        ->and($lapak->expires_at->equalTo($originalExpiresAt))->toBeTrue()
        ->and(ModerationAction::count())->toBe(0)
        ->and(Notification::count())->toBe(0);

    // 2. Lakukan hide normal, lalu simulasikan kegagalan penyimpanan notifikasi saat restore -> rollback penuh
    $openAction = $this->service->hide($this->admin, $listing, 'M3');
    expect(Notification::count())->toBe(1);

    $this->travelTo($hideMoment->copy()->addHours(6));

    $failingRestoreNotifService = Mockery::mock(NotificationService::class);
    $failingRestoreNotifService->shouldReceive('create')
        ->once()
        ->andThrow(new RuntimeException('Simulasi kegagalan simpan notifikasi restore'));
    $restoreServiceWithFailingNotif = new ModerationService($failingRestoreNotifService);

    expect(fn () => $restoreServiceWithFailingNotif->restore($this->admin, $listing->fresh(), $openAction->id))
        ->toThrow(RuntimeException::class, 'Simulasi kegagalan simpan notifikasi restore');

    $lapak->refresh();
    $listing->refresh();
    $openAction->refresh();

    expect($listing->status)->toBe('tersembunyi')
        ->and($lapak->status)->toBe('jeda')
        ->and($lapak->paused_at->equalTo($hideMoment))->toBeTrue()
        ->and($lapak->expires_at->equalTo($originalExpiresAt))->toBeTrue()
        ->and($openAction->status)->toBe('menunggu')
        ->and($openAction->resolved_at)->toBeNull()
        ->and($openAction->resolved_by)->toBeNull()
        ->and(Notification::count())->toBe(1)
        ->and(Notification::where('tipe', NotificationService::TYPE_LISTING_RESTORED)->count())->toBe(0);
});
