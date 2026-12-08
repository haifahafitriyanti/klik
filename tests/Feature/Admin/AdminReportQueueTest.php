<?php

use App\Enums\ReportReason;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\ModerationAction;
use App\Models\Notification;
use App\Models\Plan;
use App\Models\Report;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ListingReportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('public');
    $this->travelTo(Carbon::parse('2026-12-08 14:00:00'));

    $this->admin = User::factory()->admin()->verified()->create([
        'name' => 'Admin Antrean Laporan',
        'nim' => '2101098001',
        'is_suspended' => false,
    ]);

    $this->suspendedAdmin = User::factory()->admin()->verified()->suspended()->create([
        'nim' => '2101098002',
    ]);

    $this->seller = User::factory()->verified()->create([
        'name' => 'Rizky Penjual',
        'nim' => '2101098003',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->buyerA = User::factory()->verified()->create([
        'name' => 'Nadya Pelapor',
        'nim' => '2101098004',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->buyerB = User::factory()->verified()->create([
        'name' => 'Fajar Pelapor',
        'nim' => '2101098005',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->unapprovedUser = User::factory()->unverified()->create([
        'nim' => '2101098006',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->category = Category::create([
        'nama' => 'Laptop Standar',
        'prioritas' => 1,
        'kriteria' => 'RAM min 8GB',
    ]);

    $this->brand = Brand::create(['nama' => 'Lenovo']);

    $this->plan = Plan::create([
        'nama' => '3 Bulan',
        'harga' => 40000,
        'durasi_hari' => 90,
        'is_custom' => false,
        'is_active' => true,
    ]);
});

/**
 * Buat pasangan lapak dan listing untuk pengujian antrean laporan admin.
 *
 * @param  array<string, mixed>  $lapakOverrides
 * @param  array<string, mixed>  $listingOverrides
 * @return array{lapak: Lapak, listing: Listing}
 */
function createAdminReportQueueFixture(
    User $seller,
    Plan $plan,
    Category $category,
    Brand $brand,
    array $lapakOverrides = [],
    array $listingOverrides = [],
): array {
    $lapak = Lapak::factory()->aktif()->create(array_merge([
        'user_id' => $seller->id,
        'plan_id' => $plan->id,
        'expires_at' => now()->addDays(30),
        'paused_at' => null,
    ], $lapakOverrides));

    $listing = Listing::factory()->aktif()->create(array_merge([
        'lapak_id' => $lapak->id,
        'category_id' => $category->id,
        'brand_id' => $brand->id,
        'judul' => 'ThinkPad T490 Siap Pakai Kuliah',
    ], $listingOverrides));

    return compact('lapak', 'listing');
}

test('otorisasi halaman antrean dan mutasi status laporan hanya mengizinkan administrator aktif serta menolak metode HTTP tidak sah', function () {
    ['listing' => $listing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
    );

    $report = Report::factory()->menunggu()->create([
        'listing_id' => $listing->id,
        'reporter_id' => $this->buyerA->id,
        'alasan' => ReportReason::UnavailableOrSold->value,
        'catatan' => 'Penjual bilang sudah laku di WA.',
    ]);

    // 1. Guest diarahkan ke login
    $this->get(route('admin.reports.index'))->assertRedirect(route('login'));
    $this->patch(route('admin.reports.updateStatus', $report), ['status' => 'ditinjau'])
        ->assertRedirect(route('login'));

    // 2. Akun belum disetujui, pembeli biasa, dan penjual pemilik ditolak 403
    foreach ([$this->unapprovedUser, $this->buyerA, $this->seller] as $forbiddenActor) {
        $this->actingAs($forbiddenActor)
            ->get(route('admin.reports.index'))
            ->assertForbidden();

        $this->actingAs($forbiddenActor)
            ->patch(route('admin.reports.updateStatus', $report), ['status' => 'ditinjau'])
            ->assertForbidden();
    }

    // 3. Admin suspended diputus sesi dan diarahkan ke login oleh EnsureNotSuspended
    $this->actingAs($this->suspendedAdmin)
        ->get(route('admin.reports.index'))
        ->assertRedirect(route('login'));
    $this->assertGuest();

    $this->actingAs($this->suspendedAdmin)
        ->patch(route('admin.reports.updateStatus', $report), ['status' => 'ditinjau'])
        ->assertRedirect(route('login'));
    $this->assertGuest();

    // 4. Tidak ada endpoint delete atau edit laporan (metode HTTP tidak diizinkan)
    $this->actingAs($this->admin)
        ->delete('/admin/laporan/'.$report->id.'/status')
        ->assertStatus(405);
    $this->actingAs($this->admin)
        ->delete('/admin/laporan/'.$report->id)
        ->assertNotFound();

    expect($report->fresh()->status)->toBe('menunggu');

    // 5. Admin aktif diizinkan membuka antrean laporan
    $this->actingAs($this->admin)
        ->get(route('admin.reports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Reports')
            ->has('reports.data', 1)
            ->where('permissions.can_manage', true)
            ->where('reasonOptions', ReportReason::options())
        );
});

test('daftar laporan menampilkan urutan deterministik, ringkasan global, target historis hidden/sold/expired, serta menjaga privasi props', function () {
    ['listing' => $activeListing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
        [],
        ['judul' => 'Laptop Aktif Tayang'],
    );

    ['listing' => $hiddenListing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
        ['status' => 'jeda', 'paused_at' => now()->subHour()],
        ['judul' => 'Laptop Tersembunyi Moderasi', 'status' => 'tersembunyi'],
    );

    ['listing' => $soldListing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
        [],
        ['judul' => 'Laptop Sudah Terjual', 'status' => 'terjual', 'sold_at' => now()->subMinutes(30)],
    );

    ['listing' => $expiredListing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
        ['status' => 'habis', 'expires_at' => now()->subDay()],
        ['judul' => 'Laptop Masa Sewa Habis', 'status' => 'kedaluwarsa'],
    );

    Storage::disk('public')->put('listings/sample-report-thumb.jpg', 'fake-image');
    ListingPhoto::create([
        'listing_id' => $activeListing->id,
        'path' => 'listings/sample-report-thumb.jpg',
    ]);

    $finishedReport = Report::factory()->selesai()->create([
        'listing_id' => $soldListing->id,
        'reporter_id' => $this->buyerA->id,
        'alasan' => ReportReason::UnavailableOrSold->value,
        'catatan' => 'Laporan lama pada listing terjual',
        'created_at' => now()->subMinutes(10),
    ]);

    $reviewingReport = Report::factory()->ditinjau()->create([
        'listing_id' => $hiddenListing->id,
        'reporter_id' => $this->buyerA->id,
        'alasan' => ReportReason::DescriptionMismatch->value,
        'catatan' => 'Laporan sedang ditinjau pada listing hidden',
        'created_at' => now()->subMinutes(5),
    ]);

    $olderWaitingReport = Report::factory()->menunggu()->create([
        'listing_id' => $expiredListing->id,
        'reporter_id' => $this->buyerA->id,
        'alasan' => ReportReason::Suspicious->value,
        'catatan' => 'Laporan menunggu lebih lama pada listing expired',
        'created_at' => now()->subHours(2),
    ]);

    $newerWaitingReport = Report::factory()->menunggu()->create([
        'listing_id' => $activeListing->id,
        'reporter_id' => $this->buyerB->id,
        'alasan' => ReportReason::Suspicious->value,
        'catatan' => 'Laporan menunggu terbaru pada listing aktif',
        'created_at' => now()->subHour(),
    ]);

    $response = $this->actingAs($this->admin)
        ->get(route('admin.reports.index'))
        ->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->component('admin/Reports')
        ->where('summary.menunggu', 2)
        ->where('summary.ditinjau', 1)
        ->where('summary.selesai', 1)
        ->has('reports.data', 4)
        // Urutan deterministik: menunggu (terbaru lebih dulu, tie-breaker ID), lalu ditinjau, lalu selesai
        ->where('reports.data.0.id', $newerWaitingReport->id)
        ->where('reports.data.0.allowed_next_status', 'ditinjau')
        ->where('reports.data.0.alasan_label', ReportReason::Suspicious->label())
        ->where('reports.data.0.listing.status', 'aktif')
        ->where('reports.data.1.id', $olderWaitingReport->id)
        ->where('reports.data.1.listing.status', 'kedaluwarsa')
        ->where('reports.data.1.listing.lapak_status', 'habis')
        ->where('reports.data.2.id', $reviewingReport->id)
        ->where('reports.data.2.allowed_next_status', 'selesai')
        ->where('reports.data.2.listing.status', 'tersembunyi')
        ->where('reports.data.2.listing.lapak_status', 'jeda')
        ->where('reports.data.3.id', $finishedReport->id)
        ->where('reports.data.3.allowed_next_status', null)
        ->where('reports.data.3.listing.status', 'terjual')
    );

    // Pastikan tidak ada kebocoran nomor WA, email, ktm_path, password, atau token pada payload laporan
    $firstItem = $response->viewData('page')['props']['reports']['data'][0];
    expect($firstItem['reporter'])->toHaveKeys(['id', 'name', 'nim', 'status_mahasiswa'])
        ->and($firstItem['reporter'])->not->toHaveKey('email')
        ->and($firstItem['reporter'])->not->toHaveKey('ktm_path')
        ->and($firstItem['reporter'])->not->toHaveKey('password')
        ->and($firstItem['listing'])->not->toHaveKey('no_wa')
        ->and($firstItem)->not->toHaveKey('active_reporter_id');
});

test('filter status, filter alasan, pencarian aman terhadap wildcard LIKE, dan paginasi 15 item bekerja akurat', function () {
    ['listing' => $targetListing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
        [],
        ['judul' => 'ASUS ROG Zephyrus Diskon 100% Asli'],
    );

    ['listing' => $otherListing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
        [],
        ['judul' => 'Acer Aspire Biasa'],
    );

    $matchingReport = Report::factory()->ditinjau()->create([
        'listing_id' => $targetListing->id,
        'reporter_id' => $this->buyerA->id,
        'alasan' => ReportReason::DescriptionMismatch->value,
        'catatan' => 'Harga mencantumkan potongan 100% palsu',
    ]);

    for ($i = 1; $i <= 16; $i++) {
        $extraBuyer = User::factory()->verified()->create([
            'nim' => sprintf('2201099%03d', $i),
            'name' => "Pelapor Tambahan {$i}",
        ]);

        Report::factory()->menunggu()->create([
            'listing_id' => $otherListing->id,
            'reporter_id' => $extraBuyer->id,
            'alasan' => ReportReason::UnavailableOrSold->value,
            'catatan' => "Catatan reguler ke-{$i}",
        ]);
    }

    // 1. Paginasi default 15 item per halaman, halaman ke-2 berisi sisa 2 laporan
    $this->actingAs($this->admin)
        ->get(route('admin.reports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('reports.per_page', 15)
            ->where('reports.total', 17)
            ->has('reports.data', 15)
        );

    $this->actingAs($this->admin)
        ->get(route('admin.reports.index', ['page' => 2]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('reports.current_page', 2)
            ->has('reports.data', 2)
        );

    // 2. Filter status & alasan, sementara summary tetap mencerminkan total global
    $this->actingAs($this->admin)
        ->get(route('admin.reports.index', [
            'status' => 'ditinjau',
            'alasan' => ReportReason::DescriptionMismatch->value,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('reports.data', 1)
            ->where('reports.data.0.id', $matchingReport->id)
            ->where('summary.menunggu', 16)
            ->where('summary.ditinjau', 1)
        );

    // 3. Karakter wildcard '%' diperlakukan literal (tidak mencocokkan 16 laporan lain yang tidak memuat '100%')
    $this->actingAs($this->admin)
        ->get(route('admin.reports.index', ['q' => '100%']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('reports.data', 1)
            ->where('reports.data.0.id', $matchingReport->id)
        );

    // 4. Filter tidak valid diabaikan secara aman ke default kosong
    $this->actingAs($this->admin)
        ->get(route('admin.reports.index', ['status' => 'ilegal', 'alasan' => 'palsu']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.status', '')
            ->where('filters.alasan', '')
            ->where('reports.total', 17)
        );
});

test('query antrean laporan bebas N+1 ketika jumlah laporan bertambah banyak', function () {
    for ($i = 1; $i <= 2; $i++) {
        $seller = User::factory()->verified()->create(['nim' => sprintf('2301091%03d', $i)]);
        $buyer = User::factory()->verified()->create(['nim' => sprintf('2301092%03d', $i)]);
        ['listing' => $listing] = createAdminReportQueueFixture($seller, $this->plan, $this->category, $this->brand);
        ListingPhoto::create(['listing_id' => $listing->id, 'path' => "listings/p-{$i}.jpg"]);
        Report::factory()->menunggu()->create([
            'listing_id' => $listing->id,
            'reporter_id' => $buyer->id,
        ]);
    }

    // Warm up autentikasi sebelum menghitung query
    $this->actingAs($this->admin);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get(route('admin.reports.index'))->assertOk();
    $queryCountForTwo = count(DB::getQueryLog());
    DB::disableQueryLog();

    for ($i = 3; $i <= 12; $i++) {
        $seller = User::factory()->verified()->create(['nim' => sprintf('2301091%03d', $i)]);
        $buyer = User::factory()->verified()->create(['nim' => sprintf('2301092%03d', $i)]);
        ['listing' => $listing] = createAdminReportQueueFixture($seller, $this->plan, $this->category, $this->brand);
        ListingPhoto::create(['listing_id' => $listing->id, 'path' => "listings/p-{$i}.jpg"]);
        Report::factory()->menunggu()->create([
            'listing_id' => $listing->id,
            'reporter_id' => $buyer->id,
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get(route('admin.reports.index'))->assertOk();
    $queryCountForTwelve = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCountForTwelve)->toBe($queryCountForTwo);
});

test('T-35: siklus menunggu -> ditinjau -> selesai berjalan atomik tanpa auto-hide, menjaga histori, dan membuka kembali hak lapor pembeli', function () {
    ['lapak' => $lapak, 'listing' => $listing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
    );

    $report = Report::factory()->menunggu()->create([
        'listing_id' => $listing->id,
        'reporter_id' => $this->buyerA->id,
        'alasan' => ReportReason::UnavailableOrSold->value,
        'catatan' => 'Catatan awal pelapor yang wajib utuh.',
    ]);

    // 1. Transisi menunggu -> ditinjau (percobaan manipulasi atribut lain harus diabaikan)
    $this->actingAs($this->admin)
        ->from(route('admin.reports.index'))
        ->patch(route('admin.reports.updateStatus', $report), [
            'status' => 'ditinjau',
            'alasan' => ReportReason::Suspicious->value,
            'catatan' => 'Diubah paksa oleh request',
            'reporter_id' => $this->buyerB->id,
        ])
        ->assertRedirect(route('admin.reports.index'))
        ->assertSessionHas('success', 'Laporan berhasil ditandai sedang ditinjau.')
        ->assertSessionMissing('error');

    $report->refresh();
    expect($report->status)->toBe('ditinjau')
        ->and($report->alasan)->toBe(ReportReason::UnavailableOrSold->value)
        ->and($report->catatan)->toBe('Catatan awal pelapor yang wajib utuh.')
        ->and($report->reporter_id)->toBe($this->buyerA->id)
        ->and($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->status)->toBe('aktif')
        ->and(ModerationAction::count())->toBe(0)
        ->and(Notification::count())->toBe(0)
        ->and(Transaction::count())->toBe(0);

    // Selama berstatus 'ditinjau', laporan masih aktif sehingga pelapor yang sama belum boleh melapor ulang
    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), [
            'alasan' => ReportReason::Suspicious->value,
        ])
        ->assertSessionHasErrors('alasan');

    // 2. Transisi ditinjau -> selesai
    $this->actingAs($this->admin)
        ->from(route('admin.reports.index'))
        ->patch(route('admin.reports.updateStatus', $report), [
            'status' => 'selesai',
        ])
        ->assertRedirect(route('admin.reports.index'))
        ->assertSessionHas('success', 'Laporan berhasil ditandai selesai.')
        ->assertSessionMissing('error');

    $report->refresh();
    expect($report->status)->toBe('selesai')
        ->and($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->status)->toBe('aktif')
        ->and(ModerationAction::count())->toBe(0)
        ->and(Notification::count())->toBe(0);

    // 3. Setelah selesai, pembeli yang sama BOLEH membuat laporan baru pada listing yang sama, dan histori lama tetap tersimpan
    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), [
            'alasan' => ReportReason::DescriptionMismatch->value,
            'catatan' => 'Laporan kedua setelah laporan pertama diselesaikan admin.',
        ])
        ->assertRedirect(route('catalog.show', $listing))
        ->assertSessionHas('success');

    $allReports = Report::query()
        ->where('listing_id', $listing->id)
        ->where('reporter_id', $this->buyerA->id)
        ->orderBy('id')
        ->get();

    expect($allReports)->toHaveCount(2)
        ->and($allReports[0]->id)->toBe($report->id)
        ->and($allReports[0]->status)->toBe('selesai')
        ->and($allReports[0]->catatan)->toBe('Catatan awal pelapor yang wajib utuh.')
        ->and($allReports[1]->status)->toBe('menunggu')
        ->and($allReports[1]->alasan)->toBe(ReportReason::DescriptionMismatch->value);

    // 4. Tindakan hide yang sah tetap terpisah melalui endpoint moderasi dengan kode resmi M1-M8
    $this->actingAs($this->admin)
        ->from(route('admin.moderation.show', $listing))
        ->post(route('admin.moderation.hide', $listing), [
            'kode_alasan' => 'M2',
            'catatan' => 'Disembunyikan setelah verifikasi laporan pembeli.',
        ])
        ->assertSessionHas('success');

    expect($listing->fresh()->status)->toBe('tersembunyi')
        ->and($lapak->fresh()->status)->toBe('jeda')
        ->and(ModerationAction::count())->toBe(1)
        ->and($allReports[1]->fresh()->status)->toBe('menunggu');
});

test('status tidak valid, lompat status menunggu->selesai, transisi mundur, request berulang, dan reaktivasi laporan selesai ditolak', function () {
    ['listing' => $listing] = createAdminReportQueueFixture(
        $this->seller,
        $this->plan,
        $this->category,
        $this->brand,
    );

    $report = Report::factory()->menunggu()->create([
        'listing_id' => $listing->id,
        'reporter_id' => $this->buyerA->id,
    ]);

    // 1. Validasi menolak payload kosong, status palsu, atau status mundur 'menunggu'
    $this->actingAs($this->admin)
        ->from(route('admin.reports.index'))
        ->patch(route('admin.reports.updateStatus', $report), [])
        ->assertSessionHasErrors(['status' => 'Status laporan wajib dipilih.']);

    $this->actingAs($this->admin)
        ->from(route('admin.reports.index'))
        ->patch(route('admin.reports.updateStatus', $report), ['status' => 'dihapus'])
        ->assertSessionHasErrors(['status' => 'Status tujuan laporan tidak valid.']);

    $this->actingAs($this->admin)
        ->from(route('admin.reports.index'))
        ->patch(route('admin.reports.updateStatus', $report), ['status' => 'menunggu'])
        ->assertSessionHasErrors(['status' => 'Status tujuan laporan tidak valid.']);

    // 2. Lompat langsung menunggu -> selesai ditolak dengan flash error
    $this->actingAs($this->admin)
        ->from(route('admin.reports.index'))
        ->patch(route('admin.reports.updateStatus', $report), ['status' => 'selesai'])
        ->assertRedirect(route('admin.reports.index'))
        ->assertSessionHas('error', ListingReportService::SKIP_REVIEW_STATUS_MESSAGE);

    expect($report->fresh()->status)->toBe('menunggu');

    // Maju sah ke ditinjau
    $report->update(['status' => 'ditinjau']);

    // 3. Repeated request (ditinjau -> ditinjau) & reverse (ditinjau -> menunggu) ditolak
    $this->actingAs($this->admin)
        ->from(route('admin.reports.index'))
        ->patch(route('admin.reports.updateStatus', $report), ['status' => 'ditinjau'])
        ->assertRedirect(route('admin.reports.index'))
        ->assertSessionHas('error', ListingReportService::STALE_REPORT_STATUS_MESSAGE);

    $this->actingAs($this->admin)
        ->from(route('admin.reports.index'))
        ->patch(route('admin.reports.updateStatus', $report), ['status' => 'menunggu'])
        ->assertSessionHasErrors(['status' => 'Status tujuan laporan tidak valid.']);

    expect($report->fresh()->status)->toBe('ditinjau');

    // Maju sah ke selesai
    $report->update(['status' => 'selesai']);

    // 4. Selesai bersifat final: tidak dapat diaktifkan kembali ke ditinjau maupun diulang ke selesai
    foreach (['ditinjau', 'selesai'] as $attemptedStatus) {
        $this->actingAs($this->admin)
            ->from(route('admin.reports.index'))
            ->patch(route('admin.reports.updateStatus', $report), ['status' => $attemptedStatus])
            ->assertRedirect(route('admin.reports.index'))
            ->assertSessionHas('error', ListingReportService::FINAL_REPORT_STATUS_MESSAGE);
    }

    expect($report->fresh()->status)->toBe('selesai')
        ->and(Report::count())->toBe(1);

    // 5. Service level: menolak aktor non-admin / admin yang baru dicabut haknya di database
    $service = app(ListingReportService::class);
    $secondReport = Report::factory()->menunggu()->create([
        'listing_id' => $listing->id,
        'reporter_id' => $this->buyerB->id,
    ]);

    User::query()->whereKey($this->admin->id)->update(['is_suspended' => true]);

    expect(fn () => $service->updateStatus($this->admin, $secondReport, 'ditinjau'))
        ->toThrow(AuthorizationException::class);

    expect($secondReport->fresh()->status)->toBe('menunggu');
});
