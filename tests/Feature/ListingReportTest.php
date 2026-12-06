<?php

use App\Enums\ReportReason;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\Notification;
use App\Models\Report;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ListingReportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-06 10:00:00'));

    $this->seller = User::factory()->verified()->create([
        'nim' => '2101095001',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->buyerA = User::factory()->verified()->create([
        'nim' => '2101095002',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->buyerB = User::factory()->verified()->create([
        'nim' => '2101095003',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->admin = User::factory()->admin()->verified()->create([
        'nim' => '2101095004',
        'is_suspended' => false,
    ]);
});

/**
 * Buat lapak aktif dan listing aktif milik penjual untuk skenario pelaporan.
 *
 * @param  array<string, mixed>  $lapakOverrides
 * @param  array<string, mixed>  $listingOverrides
 * @return array{lapak: Lapak, listing: Listing}
 */
function createReportableListingFixture(
    User $seller,
    array $lapakOverrides = [],
    array $listingOverrides = [],
): array {
    $lapak = Lapak::factory()->aktif()->create(array_merge([
        'user_id' => $seller->id,
        'expires_at' => now()->addDays(30),
        'paused_at' => null,
    ], $lapakOverrides));

    $listing = Listing::factory()->aktif()->create(array_merge([
        'lapak_id' => $lapak->id,
        'judul' => 'ThinkPad T480 Core i5 Siap COD',
    ], $listingOverrides));

    return compact('lapak', 'listing');
}

test('pembeli disetujui berhasil mengirim laporan valid untuk ketiga alasan resmi tanpa auto-hide, notifikasi, atau manipulasi atribut payload', function (ReportReason $reason) {
    ['lapak' => $lapak, 'listing' => $listing] = createReportableListingFixture($this->seller);
    ['listing' => $otherListing] = createReportableListingFixture($this->seller, [], ['judul' => 'Listing Lain']);

    $response = $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), [
            'alasan' => $reason->value,
            'catatan' => "  Laptop terlihat <b>janggal</b>\ndan perlu dicek <script>alert(1)</script>  ",
            // Percobaan manipulasi atribut sensitif oleh client:
            'reporter_id' => $this->buyerB->id,
            'listing_id' => $otherListing->id,
            'status' => 'selesai',
            'active_reporter_id' => 999999,
        ]);

    $response->assertRedirect(route('catalog.show', $listing));
    $response->assertSessionHas('success', 'Laporan listing berhasil dikirim dan akan ditinjau oleh admin.');
    $response->assertSessionHasNoErrors();

    $report = Report::sole();

    expect($report->listing_id)->toBe($listing->id)
        ->and($report->reporter_id)->toBe($this->buyerA->id)
        ->and($report->alasan)->toBe($reason->value)
        ->and($report->catatan)->toBe('Laptop terlihat janggal dan perlu dicek alert(1)')
        ->and($report->status)->toBe('menunggu')
        ->and($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->status)->toBe('aktif')
        ->and(ModerationAction::count())->toBe(0)
        ->and(Notification::count())->toBe(0)
        ->and(Transaction::count())->toBe(0);
})->with([
    'tidak tersedia' => [ReportReason::UnavailableOrSold],
    'tidak sesuai' => [ReportReason::DescriptionMismatch],
    'mencurigakan' => [ReportReason::Suspicious],
]);

test('catatan opsional yang kosong atau hanya berisi spasi disimpan sebagai null', function (?string $blankNote) {
    ['listing' => $listing] = createReportableListingFixture($this->seller);

    $payload = ['alasan' => ReportReason::UnavailableOrSold->value];
    if ($blankNote !== null) {
        $payload['catatan'] = $blankNote;
    }

    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), $payload)
        ->assertRedirect(route('catalog.show', $listing))
        ->assertSessionHas('success');

    expect(Report::sole()->catatan)->toBeNull();
})->with([
    'tanpa field catatan' => [null],
    'string kosong' => [''],
    'hanya whitespace' => ["   \n\t  "],
]);

test('otorisasi endpoint menolak guest, akun belum disetujui, akun ditangguhkan, pemilik sendiri, admin, listing tidak ada, dan metode GET', function () {
    ['listing' => $listing] = createReportableListingFixture($this->seller);
    $validPayload = ['alasan' => ReportReason::Suspicious->value];

    // 1. Guest diarahkan ke halaman login
    $this->post(route('catalog.report', $listing), $validPayload)
        ->assertRedirect(route('login'));

    // 2. Akun menunggu / ditolak diarahkan ke halaman verifikasi
    foreach (['menunggu', 'ditolak'] as $index => $unapprovedStatus) {
        $unapprovedUser = User::factory()->create([
            'nim' => '210109510'.$index,
            'status_verifikasi' => $unapprovedStatus,
            'is_suspended' => false,
        ]);

        $this->actingAs($unapprovedUser)
            ->post(route('catalog.report', $listing), $validPayload)
            ->assertRedirect(route('verification.status'));
    }

    // 3. Akun pembeli ditangguhkan di-logout & diarahkan ke login
    $suspendedBuyer = User::factory()->verified()->suspended()->create(['nim' => '2101095109']);
    $this->actingAs($suspendedBuyer)
        ->post(route('catalog.report', $listing), $validPayload)
        ->assertRedirect(route('login'));
    $this->assertGuest();

    // 4. Pemilik listing sendiri ditolak (403 Forbidden)
    $this->actingAs($this->seller)
        ->post(route('catalog.report', $listing), $validPayload)
        ->assertForbidden();

    // 5. Admin ditolak membuat laporan pembeli (403 Forbidden; admin menggunakan antrean moderasi)
    $this->actingAs($this->admin)
        ->post(route('catalog.report', $listing), $validPayload)
        ->assertForbidden();

    // 6. Listing tidak ditemukan -> 404 Not Found
    $this->actingAs($this->buyerA)
        ->post('/katalog/999999/lapor', $validPayload)
        ->assertNotFound();

    // 7. Metode GET tidak diizinkan -> 405 Method Not Allowed
    $this->actingAs($this->buyerA)
        ->get('/katalog/'.$listing->id.'/lapor')
        ->assertStatus(405);

    expect(Report::count())->toBe(0);
});

test('laporan ditolak apabila listing atau lapak tidak aktif, termasuk saat tepat mencapai expires_at atau state berubah menjadi stale sebelum submit', function () {
    $now = now();

    $cases = [
        'listing tersembunyi' => [['status' => 'jeda', 'paused_at' => $now->copy()->subHour()], ['status' => 'tersembunyi']],
        'listing terjual' => [[], ['status' => 'terjual', 'sold_at' => $now->copy()->subMinute()]],
        'listing kedaluwarsa' => [['status' => 'habis', 'expires_at' => $now->copy()->subDay()], ['status' => 'kedaluwarsa']],
        'lapak jeda' => [['status' => 'jeda', 'paused_at' => $now->copy()->subHour()], []],
        'lapak habis' => [['status' => 'habis', 'expires_at' => $now->copy()->subHour()], []],
        'lapak ditutup' => [['status' => 'ditutup'], []],
        'lapak lewat expires_at' => [['expires_at' => $now->copy()->subSecond()], []],
        'lapak tepat pada expires_at' => [['expires_at' => $now->copy()], []],
    ];

    foreach ($cases as $label => [$lapakOverride, $listingOverride]) {
        ['listing' => $ineligibleListing] = createReportableListingFixture(
            $this->seller,
            $lapakOverride,
            $listingOverride
        );

        $this->actingAs($this->buyerA)
            ->from(route('catalog.index'))
            ->post(route('catalog.report', $ineligibleListing), [
                'alasan' => ReportReason::UnavailableOrSold->value,
            ])
            ->assertRedirect(route('catalog.index'))
            ->assertSessionHas('error', ListingReportService::INACTIVE_LISTING_MESSAGE)
            ->assertSessionMissing('success');

        expect(Report::where('listing_id', $ineligibleListing->id)->count())->toBe(0, $label);
    }

    // Penjual pemilik yang ditangguhkan membuat listing tidak lagi tayang sah
    $suspendedSeller = User::factory()->verified()->suspended()->create(['nim' => '2101095201']);
    ['listing' => $suspendedSellerListing] = createReportableListingFixture($suspendedSeller);

    $this->actingAs($this->buyerA)
        ->from(route('catalog.index'))
        ->post(route('catalog.report', $suspendedSellerListing), [
            'alasan' => ReportReason::Suspicious->value,
        ])
        ->assertSessionHas('error', ListingReportService::INACTIVE_LISTING_MESSAGE)
        ->assertSessionMissing('success');

    // Stale model pada pemanggilan service: listing awalnya aktif di memori lalu ditandai terjual di DB sebelum lock diperoleh
    ['listing' => $staleListing] = createReportableListingFixture($this->seller);
    Listing::query()->whereKey($staleListing->id)->update([
        'status' => 'terjual',
        'sold_at' => $now,
    ]);

    $service = app(ListingReportService::class);
    expect(fn () => $service->submit($this->buyerA, $staleListing, ReportReason::UnavailableOrSold))
        ->toThrow(DomainException::class, ListingReportService::INACTIVE_LISTING_MESSAGE);

    // Stale aktor: akun pembeli dicabut/ditangguhkan tepat sebelum transaksi dijalankan
    ['listing' => $validListing] = createReportableListingFixture($this->seller);
    User::query()->whereKey($this->buyerB->id)->update(['is_suspended' => true]);
    expect(fn () => $service->submit($this->buyerB, $validListing, ReportReason::Suspicious))
        ->toThrow(AuthorizationException::class);

    expect(Report::count())->toBe(0);
});

test('T-34 sekuensial & T-35: duplikasi laporan aktif saat menunggu maupun ditinjau ditolak, pelapor/listing berbeda diizinkan, dan laporan ulang setelah selesai diperbolehkan tanpa menghapus histori', function () {
    ['listing' => $listingOne] = createReportableListingFixture($this->seller, [], ['judul' => 'Laptop Target Satu']);
    ['listing' => $listingTwo] = createReportableListingFixture($this->seller, [], ['judul' => 'Laptop Target Dua']);

    // 1. Laporan pertama Buyer A pada Listing 1 -> berhasil (status 'menunggu')
    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listingOne))
        ->post(route('catalog.report', $listingOne), [
            'alasan' => ReportReason::DescriptionMismatch->value,
            'catatan' => 'Laporan pertama saat menunggu.',
        ])
        ->assertSessionHas('success');

    $firstReport = Report::where('listing_id', $listingOne->id)
        ->where('reporter_id', $this->buyerA->id)
        ->sole();

    // 2. Duplicate saat status masih 'menunggu' -> ditolak dengan pesan Bahasa Indonesia jelas
    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listingOne))
        ->post(route('catalog.report', $listingOne), [
            'alasan' => ReportReason::Suspicious->value,
            'catatan' => 'Percobaan duplikat saat menunggu.',
        ])
        ->assertRedirect(route('catalog.show', $listingOne))
        ->assertSessionHasErrors([
            'alasan' => ListingReportService::DUPLICATE_ACTIVE_REPORT_MESSAGE,
        ])
        ->assertSessionMissing('success');

    // 3. Duplicate saat status sudah berubah ke 'ditinjau' -> tetap aktif dan WAJIB ditolak (baik via HTTP maupun Service)
    $firstReport->update(['status' => 'ditinjau']);

    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listingOne))
        ->post(route('catalog.report', $listingOne), [
            'alasan' => ReportReason::UnavailableOrSold->value,
        ])
        ->assertSessionHasErrors([
            'alasan' => ListingReportService::DUPLICATE_ACTIVE_REPORT_MESSAGE,
        ])
        ->assertSessionMissing('success');

    expect(fn () => app(ListingReportService::class)->submit($this->buyerA, $listingOne, ReportReason::Suspicious))
        ->toThrow(DomainException::class, ListingReportService::DUPLICATE_ACTIVE_REPORT_MESSAGE);

    // 4. Pelapor berbeda (Buyer B) pada Listing 1 yang sama -> BOLEH
    $this->actingAs($this->buyerB)
        ->from(route('catalog.show', $listingOne))
        ->post(route('catalog.report', $listingOne), [
            'alasan' => ReportReason::UnavailableOrSold->value,
            'catatan' => 'Laporan independen dari pembeli kedua.',
        ])
        ->assertSessionHas('success');

    // 5. Pelapor yang sama (Buyer A) pada Listing 2 yang berbeda -> BOLEH
    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listingTwo))
        ->post(route('catalog.report', $listingTwo), [
            'alasan' => ReportReason::Suspicious->value,
        ])
        ->assertSessionHas('success');

    // 6. T-35: Setelah laporan pertama Buyer A pada Listing 1 diselesaikan ('selesai'), Buyer A BOLEH melapor lagi dan histori lama tetap utuh
    $firstReport->update(['status' => 'selesai']);

    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listingOne))
        ->post(route('catalog.report', $listingOne), [
            'alasan' => ReportReason::UnavailableOrSold->value,
            'catatan' => 'Penjual baru mengabarkan laptop ternyata sudah laku.',
        ])
        ->assertSessionHas('success');

    $buyerAReportsOnListingOne = Report::query()
        ->where('listing_id', $listingOne->id)
        ->where('reporter_id', $this->buyerA->id)
        ->orderBy('id')
        ->get();

    expect($buyerAReportsOnListingOne)->toHaveCount(2)
        ->and($buyerAReportsOnListingOne[0]->id)->toBe($firstReport->id)
        ->and($buyerAReportsOnListingOne[0]->status)->toBe('selesai')
        ->and($buyerAReportsOnListingOne[0]->catatan)->toBe('Laporan pertama saat menunggu.')
        ->and($buyerAReportsOnListingOne[1]->status)->toBe('menunggu')
        ->and($buyerAReportsOnListingOne[1]->alasan)->toBe('tidak_tersedia')
        ->and($listingOne->fresh()->status)->toBe('aktif');
});

test('validasi alasan dan catatan ditegakkan dengan pesan Indonesia jelas, rollback bersih, dan QueryException non-unique tidak disembunyikan', function () {
    ['listing' => $listing] = createReportableListingFixture($this->seller);

    // 1. Alasan kosong, bukan string, atau di luar enum resmi
    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), [])
        ->assertSessionHasErrors(['alasan' => 'Alasan laporan wajib dipilih.']);

    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), ['alasan' => ['tidak_sesuai']])
        ->assertSessionHasErrors(['alasan' => 'Alasan laporan tidak valid.']);

    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), ['alasan' => 'alasan_palsu'])
        ->assertSessionHasErrors(['alasan' => 'Alasan laporan yang dipilih tidak valid.']);

    // 2. Catatan bukan string atau melebihi batas 1.000 karakter
    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), [
            'alasan' => ReportReason::Suspicious->value,
            'catatan' => ['bukan-teks'],
        ])
        ->assertSessionHasErrors(['catatan' => 'Catatan laporan harus berupa teks.']);

    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->post(route('catalog.report', $listing), [
            'alasan' => ReportReason::Suspicious->value,
            'catatan' => str_repeat('x', Report::MAX_NOTE_LENGTH + 1),
        ])
        ->assertSessionHasErrors(['catatan' => 'Catatan laporan maksimal 1000 karakter.']);

    expect(Report::count())->toBe(0);

    // 3. Kegagalan saat menyimpan Report me-rollback transaksi penuh dan error non-unique tetap dilempar apa adanya
    $service = app(ListingReportService::class);

    $unrelatedSqlException = new QueryException(
        'sqlite',
        'insert into reports (unknown_col) values (?)',
        ['x'],
        new PDOException('SQLSTATE[42S22]: Column not found: 1054 Unknown column', 42)
    );
    expect($service->isUniqueActiveReportViolation($unrelatedSqlException))->toBeFalse();

    Event::listen('eloquent.creating: '.Report::class, function () use ($unrelatedSqlException): void {
        throw $unrelatedSqlException;
    });

    try {
        expect(fn () => $service->submit($this->buyerA, $listing, ReportReason::Suspicious, 'Uji error SQL lain'))
            ->toThrow(QueryException::class);
    } finally {
        Event::forget('eloquent.creating: '.Report::class);
    }

    expect(Report::count())->toBe(0)
        ->and($listing->fresh()->status)->toBe('aktif');
});

test('detail katalog mengirim state formulir laporan sesuai peran tanpa opsi alasan untuk akun yang tidak berhak', function () {
    ['listing' => $listing] = createReportableListingFixture($this->seller);
    $rejectedUser = User::factory()->rejected()->create(['nim' => '2101095301']);

    $this->get(route('catalog.show', $listing))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Catalog/Show')
            ->where('report.can_report', false)
            ->where('report.has_active_report', false)
            ->where('report.requires_login', true)
            ->where('report.reason_options', [])
            ->where('contact.requires_login', true)
        );

    $this->actingAs($this->buyerA)
        ->get(route('catalog.show', $listing))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('report.can_report', true)
            ->where('report.has_active_report', false)
            ->where('report.requires_login', false)
            ->where('report.reason_options', ReportReason::options())
            ->where('report.note_max_length', Report::MAX_NOTE_LENGTH)
            ->where('contact.can_contact', true)
        );

    foreach ([$this->seller, $this->admin, $rejectedUser] as $ineligibleUser) {
        $this->actingAs($ineligibleUser)
            ->get(route('catalog.show', $listing))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.can_report', false)
                ->where('report.has_active_report', false)
                ->where('report.requires_login', false)
                ->where('report.reason_options', [])
            );
    }
});

test('detail katalog menandai laporan aktif milik pelapor sendiri, tidak membocorkan laporan pelapor lain, dan membuka kembali formulir setelah selesai', function (string $activeStatus) {
    ['listing' => $listing] = createReportableListingFixture($this->seller);

    $activeReport = Report::factory()->create([
        'listing_id' => $listing->id,
        'reporter_id' => $this->buyerA->id,
        'status' => $activeStatus,
        'catatan' => 'Catatan pribadi pelapor A',
    ]);

    $this->actingAs($this->buyerA)
        ->get(route('catalog.show', $listing))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('report.can_report', false)
            ->where('report.has_active_report', true)
            ->where('report.reason_options', [])
            ->missing('report.reports')
            ->missing('report.catatan')
            ->missing('report.reporter_id')
        );

    $this->actingAs($this->buyerB)
        ->get(route('catalog.show', $listing))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('report.can_report', true)
            ->where('report.has_active_report', false)
        )
        ->assertDontSee('Catatan pribadi pelapor A');

    $activeReport->update(['status' => 'selesai']);

    $this->actingAs($this->buyerA)
        ->get(route('catalog.show', $listing))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('report.can_report', true)
            ->where('report.has_active_report', false)
            ->where('report.reason_options', ReportReason::options())
        );
})->with(['menunggu', 'ditinjau']);

test('pengiriman formulir laporan dari detail katalog mengembalikan halaman yang sama dengan status laporan sedang diproses dan listing tetap tayang', function () {
    ['lapak' => $lapak, 'listing' => $listing] = createReportableListingFixture($this->seller);

    $this->actingAs($this->buyerA)
        ->from(route('catalog.show', $listing))
        ->followingRedirects()
        ->post(route('catalog.report', $listing), [
            'alasan' => ReportReason::DescriptionMismatch->value,
            'catatan' => 'RAM tidak sesuai deskripsi.',
        ])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Catalog/Show')
            ->where('listing.id', $listing->id)
            ->where('flash.success', 'Laporan listing berhasil dikirim dan akan ditinjau oleh admin.')
            ->where('report.can_report', false)
            ->where('report.has_active_report', true)
            ->where('contact.can_contact', true)
        );

    expect(Report::where('listing_id', $listing->id)->where('reporter_id', $this->buyerA->id)->count())->toBe(1)
        ->and($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->status)->toBe('aktif');
});
