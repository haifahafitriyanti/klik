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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('public');

    $this->admin = User::factory()->admin()->verified()->create([
        'nim' => '2101093001',
        'is_suspended' => false,
    ]);

    $this->suspendedAdmin = User::factory()->admin()->verified()->suspended()->create([
        'nim' => '2101093002',
    ]);

    $this->regularUser = User::factory()->verified()->create([
        'nim' => '2101093003',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->seller = User::factory()->verified()->create([
        'name' => 'Budi Santoso',
        'nim' => '2101093004',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    $this->categoryStandar = Category::create([
        'nama' => 'Laptop Standar',
        'prioritas' => 1,
        'kriteria' => 'RAM min 8GB',
    ]);

    $this->categoryGaming = Category::create([
        'nama' => 'Laptop Gaming',
        'prioritas' => 2,
        'kriteria' => 'GPU Dedicated',
    ]);

    $this->brandLenovo = Brand::create(['nama' => 'Lenovo']);
    $this->brandAsus = Brand::create(['nama' => 'ASUS']);

    $this->plan = Plan::create([
        'nama' => '3 Bulan',
        'harga' => 40000,
        'durasi_hari' => 90,
        'is_custom' => false,
        'is_active' => true,
    ]);
});

function createListingFixture(
    User $seller,
    Plan $plan,
    Category $category,
    Brand $brand,
    array $lapakOverride = [],
    array $listingOverride = [],
): array {
    $lapak = Lapak::factory()->aktif()->create(array_merge([
        'user_id' => $seller->id,
        'plan_id' => $plan->id,
        'expires_at' => now()->addDays(30),
        'paused_at' => null,
    ], $lapakOverride));

    $listing = Listing::factory()->aktif()->create(array_merge([
        'lapak_id' => $lapak->id,
        'category_id' => $category->id,
        'brand_id' => $brand->id,
    ], $listingOverride));

    return compact('lapak', 'listing');
}

// ---------------------------------------------------------------------------
// Skenario 1-6: Authorization
// ---------------------------------------------------------------------------

test('1-6. otorisasi halaman moderasi dan detail administratif hanya mengizinkan admin aktif', function () {
    ['listing' => $listing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
    );

    // 2. Guest diarahkan ke login
    $this->get(route('admin.moderation.index'))->assertRedirect(route('login'));
    $this->get(route('admin.moderation.show', $listing))->assertRedirect(route('login'));

    // 3-6. Pengguna biasa & penjual pemilik ditolak (403); admin ditangguhkan di-logout & diarahkan ke login (EnsureNotSuspended)
    foreach ([$this->regularUser, $this->seller] as $actor) {
        $this->actingAs($actor)->get(route('admin.moderation.index'))->assertForbidden();
        $this->actingAs($actor)->get(route('admin.moderation.show', $listing))->assertForbidden();
    }

    $this->actingAs($this->suspendedAdmin)
        ->get(route('admin.moderation.index'))
        ->assertRedirect(route('login'));
    $this->assertGuest();

    $this->actingAs($this->suspendedAdmin)
        ->get(route('admin.moderation.show', $listing))
        ->assertRedirect(route('login'));
    $this->assertGuest();

    // 1. Admin aktif berhasil mengakses halaman moderasi dan detail administratif
    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Moderation')
            ->has('listings.data', 1)
            ->where('permissions.can_moderate', true)
            ->where('reasonOptions', ModerationReason::options())
        );

    $this->actingAs($this->admin)
        ->get(route('admin.moderation.show', $listing))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/ModerationShow')
            ->where('listing.id', $listing->id)
        );
});

// ---------------------------------------------------------------------------
// Skenario 7-18: Data, Search, Filter, Pagination & Summary
// ---------------------------------------------------------------------------

test('7-14 & 17-18. daftar moderasi mendukung filter status, kategori, pencarian, penanganan filter tidak valid, dan ringkasan global akurat', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    // 1. Listing aktif valid (Standar, Lenovo)
    ['listing' => $activeListing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['expires_at' => $now->copy()->addDays(20)],
        ['judul' => 'ThinkPad T480 Mulus']
    );

    // 2. Listing aktif pada lapak yang sudah lewat expires_at (TIDAK boleh dihitung di summary.listing_aktif)
    createListingFixture(
        $this->regularUser,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['expires_at' => $now->copy()->subHour()],
        ['judul' => 'Laptop Expired Tersembunyi Waktu']
    );

    // 3. Listing tersembunyi (Gaming, ASUS) + ModerationAction menunggu
    ['listing' => $hiddenListing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryGaming,
        $this->brandAsus,
        ['status' => 'jeda', 'paused_at' => $now->copy()->subHour(), 'expires_at' => $now->copy()->addDays(15)],
        ['status' => 'tersembunyi', 'judul' => 'ROG Zephyrus G14']
    );
    ModerationAction::factory()->create([
        'listing_id' => $hiddenListing->id,
        'admin_id' => $this->admin->id,
        'kode_alasan' => 'M2',
        'alasan' => 'Spesifikasi atau kondisi laptop tidak sesuai kenyataan',
        'status' => 'menunggu',
    ]);

    // 4. Listing terjual & kedaluwarsa untuk histori
    createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        [],
        ['status' => 'terjual', 'sold_at' => $now->copy()->subDay(), 'judul' => 'IdeaPad Terjual']
    );
    createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandAsus,
        ['status' => 'habis', 'expires_at' => $now->copy()->subDays(2)],
        ['status' => 'kedaluwarsa', 'judul' => 'VivoBook Kedaluwarsa']
    );

    // 7, 8, 17: Semua tampil dengan tersembunyi diprioritaskan paling atas, summary global akurat
    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Moderation')
            ->has('listings.data', 5)
            ->where('listings.data.0.id', $hiddenListing->id)
            ->where('summary.listing_aktif', 1)
            ->where('summary.listing_tersembunyi', 1)
            ->where('summary.moderasi_terbuka', 1)
        );

    // 9-11: Filter status aktif, tersembunyi, terjual, kedaluwarsa
    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['status' => 'aktif']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('listings.data', 2));

    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['status' => 'tersembunyi']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('listings.data', 1)
            ->where('listings.data.0.id', $hiddenListing->id)
        );

    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['status' => 'terjual']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('listings.data', 1));

    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['status' => 'kedaluwarsa']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('listings.data', 1));

    // 12-13: Search nama laptop, merek, dan nama penjual + filter kategori
    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['q' => 'Zephyrus']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('listings.data', 1)
            ->where('listings.data.0.id', $hiddenListing->id)
        );

    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['q' => 'ASUS', 'category_id' => $this->categoryGaming->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('listings.data', 1)
            ->where('listings.data.0.id', $hiddenListing->id)
        );

    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['q' => 'Budi Santoso']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('listings.data', 4));

    // 14: Invalid filter ditangani aman tanpa error 500/422
    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['status' => 'tidak_valid', 'category_id' => 'bukan_angka']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.status', '')
            ->where('filters.category_id', null)
            ->has('listings.data', 5)
        );

    // 18: Empty state ketika tidak ada hasil
    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['q' => 'MacBook Tidak Ada Sama Sekali']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('listings.data', 0)
            ->where('listings.total', 0)
        );
});

test('15-16. pagination membatasi 15 listing per halaman dan mempertahankan query filter', function () {
    for ($i = 1; $i <= 16; $i++) {
        createListingFixture(
            $this->seller,
            $this->plan,
            $this->categoryStandar,
            $this->brandLenovo,
            [],
            ['judul' => "ThinkPad Batch {$i}"]
        );
    }

    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index', ['status' => 'aktif', 'q' => 'ThinkPad Batch', 'page' => 2]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('listings.current_page', 2)
            ->where('listings.last_page', 2)
            ->where('listings.total', 16)
            ->has('listings.data', 1)
            ->where('filters.status', 'aktif')
            ->where('filters.q', 'ThinkPad Batch')
        );
});

// ---------------------------------------------------------------------------
// Skenario 19-25: Eligibility Consistency with ModerationService
// ---------------------------------------------------------------------------

test('19-25. eligibility hide dan restore pada halaman moderasi konsisten dengan ModerationService', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    // 19: Aktif valid -> can_hide true
    ['listing' => $activeValid, 'lapak' => $activeLapak] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['expires_at' => $now->copy()->addDays(15)]
    );

    // 20: Tersembunyi pada lapak jeda valid -> can_restore true
    ['listing' => $hiddenValid, 'lapak' => $hiddenLapak] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['status' => 'jeda', 'paused_at' => $now->copy()->subHours(2), 'expires_at' => $now->copy()->addDays(10)],
        ['status' => 'tersembunyi']
    );
    ModerationAction::factory()->create([
        'listing_id' => $hiddenValid->id,
        'admin_id' => $this->admin->id,
        'status' => 'menunggu',
        'resolved_at' => null,
    ]);

    // 21: Terjual -> can_hide false
    ['listing' => $soldListing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        [],
        ['status' => 'terjual', 'sold_at' => $now]
    );

    // 22: Kedaluwarsa -> can_hide false
    ['listing' => $expiredListing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['status' => 'habis', 'expires_at' => $now->copy()->subDay()],
        ['status' => 'kedaluwarsa']
    );

    // 23: Lapak ditutup -> can_restore false
    ['listing' => $closedLapakHidden] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['status' => 'ditutup', 'paused_at' => $now->copy()->subDay()],
        ['status' => 'tersembunyi']
    );

    // 24: Tindakan moderasi ambigu (> 1 open action) -> can_restore false
    ['listing' => $ambiguousHidden] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['status' => 'jeda', 'paused_at' => $now->copy()->subHours(3)],
        ['status' => 'tersembunyi']
    );
    ModerationAction::factory()->count(2)->create([
        'listing_id' => $ambiguousHidden->id,
        'admin_id' => $this->admin->id,
        'status' => 'menunggu',
        'resolved_at' => null,
    ]);

    $service = app(ModerationService::class);

    $this->actingAs($this->admin)
        ->get(route('admin.moderation.index'))
        ->assertOk()
        ->assertInertia(function (Assert $page) use (
            $activeValid,
            $activeLapak,
            $hiddenValid,
            $hiddenLapak,
            $soldListing,
            $expiredListing,
            $closedLapakHidden,
            $ambiguousHidden,
            $service,
            $now
        ) {
            $items = collect($page->toArray()['props']['listings']['data'])->keyBy('id');

            expect($items[$activeValid->id]['eligibility']['can_hide'])
                ->toBe($service->canHide($this->admin, $activeValid, $activeLapak, 'M1', $now))
                ->toBeTrue();

            expect($items[$hiddenValid->id]['eligibility']['can_restore'])
                ->toBe($service->canRestore($this->admin, $hiddenValid, $hiddenLapak, $now))
                ->toBeTrue();

            expect($items[$soldListing->id]['eligibility']['can_hide'])->toBeFalse();
            expect($items[$expiredListing->id]['eligibility']['can_hide'])->toBeFalse();
            expect($items[$closedLapakHidden->id]['eligibility']['can_restore'])->toBeFalse();
            expect($items[$ambiguousHidden->id]['eligibility']['can_restore'])->toBeFalse();
        });
});

// ---------------------------------------------------------------------------
// Skenario 26-30: Privacy & N+1 Performance & Public 404 Isolation
// ---------------------------------------------------------------------------

test('26-27 & 29-30. props moderasi tidak membocorkan data sensitif dan listing tersembunyi tetap 404 di katalog publik', function () {
    ['lapak' => $lapak, 'listing' => $hiddenListing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['status' => 'jeda', 'paused_at' => now()->subHour()],
        ['status' => 'tersembunyi', 'no_wa' => '081299998888']
    );

    ListingPhoto::create([
        'listing_id' => $hiddenListing->id,
        'path' => 'listings/test-laptop.jpg',
        'created_at' => now(),
    ]);

    Transaction::create([
        'user_id' => $this->seller->id,
        'plan_id' => $this->plan->id,
        'lapak_id' => $lapak->id,
        'order_id' => 'KLIK-PRIV-001',
        'jumlah' => 40000,
        'durasi_hari' => 90,
        'status' => 'paid',
        'snap_token' => 'secret-snap-token-123',
        'expires_at' => now()->addMinutes(30),
        'tc_accepted_at' => now(),
    ]);

    Inquiry::create([
        'listing_id' => $hiddenListing->id,
        'buyer_id' => $this->regularUser->id,
        'clicked_at' => now(),
    ]);

    // 29: Admin dapat meninjau detail listing tersembunyi melalui endpoint admin
    $detailResponse = $this->actingAs($this->admin)
        ->get(route('admin.moderation.show', $hiddenListing))
        ->assertOk();

    $payloadJson = json_encode($detailResponse->viewData('page')['props']['listing']);

    // 26-27: Pastikan tidak ada ktm_path, password, snap_token, atau email yang bocor pada prop listing
    expect($payloadJson)
        ->not->toContain('ktm_path')
        ->not->toContain('secret-snap-token-123')
        ->not->toContain('two_factor_secret')
        ->not->toContain($this->seller->email);

    // 30: Listing tersembunyi tetap mengembalikan 404 pada halaman detail publik
    $this->get(route('catalog.show', $hiddenListing))->assertNotFound();
    $this->actingAs($this->admin)->get(route('catalog.show', $hiddenListing))->assertNotFound();
});

test('28. halaman moderasi bebas N+1 query saat memuat banyak listing', function () {
    for ($i = 1; $i <= 2; $i++) {
        ['listing' => $l] = createListingFixture(
            $this->seller,
            $this->plan,
            $this->categoryStandar,
            $this->brandLenovo,
            ['status' => 'jeda', 'paused_at' => now()->subHour()],
            ['status' => 'tersembunyi']
        );
        ModerationAction::factory()->create([
            'listing_id' => $l->id,
            'admin_id' => $this->admin->id,
            'status' => 'menunggu',
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($this->admin)->get(route('admin.moderation.index'))->assertOk();
    $queriesWithTwo = count(DB::getQueryLog());
    DB::disableQueryLog();

    for ($i = 3; $i <= 15; $i++) {
        ['listing' => $l] = createListingFixture(
            $this->seller,
            $this->plan,
            $this->categoryStandar,
            $this->brandLenovo,
            ['status' => 'jeda', 'paused_at' => now()->subHour()],
            ['status' => 'tersembunyi']
        );
        ModerationAction::factory()->create([
            'listing_id' => $l->id,
            'admin_id' => $this->admin->id,
            'status' => 'menunggu',
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($this->admin)->get(route('admin.moderation.index'))->assertOk();
    $queriesWithFifteen = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queriesWithFifteen)->toBe($queriesWithTwo);
});

// ---------------------------------------------------------------------------
// Phase 3.2: POST /admin/moderasi/{listing}/hide
// ---------------------------------------------------------------------------

function postHide(object $test, User $actor, Listing $listing, array $payload): TestResponse
{
    return $test->actingAs($actor)
        ->from(route('admin.moderation.index'))
        ->post(route('admin.moderation.hide', $listing), $payload);
}

test('H1-14. admin aktif berhasil hide listing via endpoint dan state database konsisten', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    ['lapak' => $lapak, 'listing' => $listing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['expires_at' => $now->copy()->addDays(20), 'reminder_sent_at' => $now->copy()->subDay()],
        ['judul' => 'ThinkPad Target Hide', 'harga' => 4500000]
    );
    $originalExpiry = $lapak->expires_at->copy();
    $reminder = $lapak->reminder_sent_at->copy();
    ListingPhoto::create(['listing_id' => $listing->id, 'path' => 'listings/a.jpg', 'created_at' => now()]);
    Inquiry::create(['listing_id' => $listing->id, 'buyer_id' => $this->regularUser->id, 'clicked_at' => now()]);

    // Kode M1-M8 seluruhnya diterima oleh validasi (diuji tanpa mutasi pada kode selain M2)
    expect(ModerationReason::values())->toHaveCount(8);

    postHide($this, $this->admin, $listing, [
        'kode_alasan' => 'M2',
        'catatan' => '  RAM di foto 8GB, deskripsi 16GB.  ',
    ])
        ->assertRedirect(route('admin.moderation.index'))
        ->assertSessionHas('success', 'Listing berhasil disembunyikan dan masa sewa lapak dijeda.')
        ->assertSessionHasNoErrors();

    $listing->refresh();
    $lapak->refresh();
    $action = ModerationAction::where('listing_id', $listing->id)->sole();

    expect($listing->status)->toBe('tersembunyi')
        ->and($listing->judul)->toBe('ThinkPad Target Hide')
        ->and($listing->harga)->toBe(4500000)
        ->and($listing->photos()->count())->toBe(1)
        ->and($listing->inquiries()->count())->toBe(1)
        ->and($lapak->status)->toBe('jeda')
        ->and($lapak->paused_at->equalTo($now))->toBeTrue()
        ->and($lapak->expires_at->equalTo($originalExpiry))->toBeTrue()
        ->and($lapak->reminder_sent_at->equalTo($reminder))->toBeTrue()
        ->and($action->admin_id)->toBe($this->admin->id)
        ->and($action->kode_alasan)->toBe('M2')
        ->and($action->alasan)->toContain(ModerationReason::MisleadingSpecOrCondition->label())
        ->and($action->alasan)->toContain('RAM di foto 8GB, deskripsi 16GB.')
        ->and($action->hidden_at->equalTo($lapak->paused_at))->toBeTrue()
        ->and($action->response_deadline->equalTo($action->hidden_at->copy()->addHours(72)))->toBeTrue()
        ->and($action->status)->toBe('menunggu')
        ->and($action->resolved_at)->toBeNull()
        ->and($action->resolved_by)->toBeNull()
        ->and(Appeal::count())->toBe(0)
        ->and(Notification::count())->toBe(1);

    $notif = Notification::sole();
    expect($notif->user_id)->toBe($this->seller->id)
        ->and($notif->tipe)->toBe(NotificationService::TYPE_LISTING_HIDDEN)
        ->and($notif->ref_id)->toBe($listing->id)
        ->and($notif->pesan)->toContain('ThinkPad Target Hide')
        ->and($notif->pesan)->toContain('M2')
        ->and($notif->pesan)->toContain('RAM di foto 8GB, deskripsi 16GB.');
});

test('H2-5. setiap kode M1-M8 valid, catatan kosong atau whitespace diterima dan hanya memakai label resmi', function () {
    foreach (ModerationReason::cases() as $index => $reason) {
        ['listing' => $listing] = createListingFixture(
            $this->seller,
            $this->plan,
            $this->categoryStandar,
            $this->brandLenovo,
        );

        postHide($this, $this->admin, $listing, [
            'kode_alasan' => $reason->value,
            'catatan' => $index % 2 === 0 ? '' : "   \n  ",
        ])->assertSessionHas('success');

        $action = ModerationAction::where('listing_id', $listing->id)->sole();
        expect($action->kode_alasan)->toBe($reason->value)
            ->and($action->alasan)->toStartWith($reason->label());
    }
});

test('H15-23. validasi menolak input tidak sah tanpa mengubah database dan mengabaikan payload berbahaya', function () {
    ['lapak' => $lapak, 'listing' => $listing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
    );

    postHide($this, $this->admin, $listing, [])->assertSessionHasErrors('kode_alasan');
    postHide($this, $this->admin, $listing, ['kode_alasan' => 'M9'])->assertSessionHasErrors('kode_alasan');
    postHide($this, $this->admin, $listing, ['kode_alasan' => ['M1']])->assertSessionHasErrors('kode_alasan');
    postHide($this, $this->admin, $listing, ['kode_alasan' => 'M1', 'catatan' => str_repeat('a', 1001)])
        ->assertSessionHasErrors('catatan');
    postHide($this, $this->admin, $listing, ['kode_alasan' => 'M1', 'catatan' => ['x']])
        ->assertSessionHasErrors('catatan');

    expect(ModerationAction::count())->toBe(0)
        ->and(Notification::count())->toBe(0)
        ->and($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->status)->toBe('aktif');

    $expiry = $lapak->expires_at->copy();
    $otherAdmin = User::factory()->admin()->verified()->create(['nim' => '2101093010']);

    postHide($this, $this->admin, $listing, [
        'kode_alasan' => 'M3',
        'alasan' => 'LABEL PALSU DARI CLIENT',
        'admin_id' => $otherAdmin->id,
        'resolved_by' => $otherAdmin->id,
        'status' => 'terjual',
        'expires_at' => now()->addYears(5)->toDateTimeString(),
        'paused_at' => now()->addYear()->toDateTimeString(),
    ])->assertSessionHas('success');

    $action = ModerationAction::sole();
    expect($action->admin_id)->toBe($this->admin->id)
        ->and($action->resolved_by)->toBeNull()
        ->and($action->alasan)->toStartWith(ModerationReason::CategoryMismatch->label())
        ->and($action->alasan)->not->toContain('LABEL PALSU')
        ->and($listing->fresh()->status)->toBe('tersembunyi')
        ->and($lapak->fresh()->status)->toBe('jeda')
        ->and($lapak->fresh()->expires_at->equalTo($expiry))->toBeTrue();
});

test('H24-29. otorisasi endpoint hide: guest, user, penjual sendiri, admin ditangguhkan, dan GET', function () {
    ['listing' => $listing] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
    );
    $payload = ['kode_alasan' => 'M1'];

    $this->post(route('admin.moderation.hide', $listing), $payload)->assertRedirect(route('login'));

    foreach ([$this->regularUser, $this->seller] as $actor) {
        postHide($this, $actor, $listing, $payload)->assertForbidden();
    }

    postHide($this, $this->suspendedAdmin, $listing, $payload)->assertRedirect(route('login'));
    $this->assertGuest();

    $this->actingAs($this->admin)->get('/admin/moderasi/'.$listing->id.'/hide')->assertStatus(405);

    expect(ModerationAction::count())->toBe(0)
        ->and(Notification::count())->toBe(0)
        ->and($listing->fresh()->status)->toBe('aktif');
});

test('H30-38 & 40. listing/lapak tidak memenuhi syarat ditolak dengan flash error tanpa mutasi dan duplicate hide aman', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    $cases = [
        'terjual' => [[], ['status' => 'terjual', 'sold_at' => $now]],
        'tersembunyi' => [['status' => 'jeda', 'paused_at' => $now->copy()->subHour()], ['status' => 'tersembunyi']],
        'kedaluwarsa' => [['status' => 'habis'], ['status' => 'kedaluwarsa']],
        'lapak expired' => [['expires_at' => $now->copy()->subMinute()], []],
        'lapak jeda' => [['status' => 'jeda', 'paused_at' => $now->copy()->subHour()], []],
        'lapak habis' => [['status' => 'habis'], []],
        'lapak ditutup' => [['status' => 'ditutup'], []],
    ];

    foreach ($cases as $label => [$lapakOverride, $listingOverride]) {
        ['listing' => $listing, 'lapak' => $lapak] = createListingFixture(
            $this->seller,
            $this->plan,
            $this->categoryStandar,
            $this->brandLenovo,
            $lapakOverride,
            $listingOverride,
        );
        $before = [$listing->fresh()->status, $lapak->fresh()->status, $lapak->fresh()->paused_at];

        postHide($this, $this->admin, $listing, ['kode_alasan' => 'M1'])
            ->assertSessionHas('error')
            ->assertSessionMissing('success');

        expect([$listing->fresh()->status, $lapak->fresh()->status, $lapak->fresh()->paused_at])
            ->toEqual($before, $label);
        expect(ModerationAction::where('listing_id', $listing->id)->count())->toBe(0, $label);
    }

    // Duplicate hide: tidak ada histori ganda dan paused_at pertama tidak berubah
    ['listing' => $listing, 'lapak' => $lapak] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
    );
    postHide($this, $this->admin, $listing, ['kode_alasan' => 'M1'])->assertSessionHas('success');
    $firstPausedAt = $lapak->fresh()->paused_at->copy();

    $this->travelTo($now->copy()->addHour());
    $secondAdmin = User::factory()->admin()->verified()->create(['nim' => '2101093011']);
    postHide($this, $secondAdmin, $listing, ['kode_alasan' => 'M2'])->assertSessionHas('error');

    expect(ModerationAction::where('listing_id', $listing->id)->count())->toBe(1)
        ->and(Notification::where('ref_id', $listing->id)->count())->toBe(1)
        ->and($lapak->fresh()->paused_at->equalTo($firstPausedAt))->toBeTrue();
});

test('H38. snapshot eligibility basi ditolak: listing terjual atau admin dicabut setelah halaman dimuat', function () {
    ['listing' => $listing, 'lapak' => $lapak] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
    );

    $this->actingAs($this->admin)->get(route('admin.moderation.index'))
        ->assertInertia(fn ($page) => $page->where('listings.data.0.eligibility.can_hide', true));

    $listing->update(['status' => 'terjual', 'sold_at' => now()]);
    postHide($this, $this->admin, $listing, ['kode_alasan' => 'M1'])->assertSessionHas('error');
    expect($listing->fresh()->status)->toBe('terjual')
        ->and($lapak->fresh()->status)->toBe('aktif');

    $listing->update(['status' => 'aktif', 'sold_at' => null]);
    $this->admin->forceFill(['role' => 'user'])->save();
    postHide($this, $this->admin->fresh(), $listing, ['kode_alasan' => 'M1'])->assertForbidden();
    expect(ModerationAction::count())->toBe(0);
});

test('H39. kegagalan pembuatan ModerationAction me-rollback listing dan lapak', function () {
    ['listing' => $listing, 'lapak' => $lapak] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
    );

    Event::listen('eloquent.creating: '.ModerationAction::class, function () {
        throw new RuntimeException('Simulasi kegagalan DB');
    });

    $this->withoutExceptionHandling();
    expect(fn () => postHide($this, $this->admin, $listing, ['kode_alasan' => 'M1']))
        ->toThrow(RuntimeException::class);

    expect($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->paused_at)->toBeNull()
        ->and(ModerationAction::count())->toBe(0)
        ->and(Notification::count())->toBe(0);
});

test('H41-54. dampak setelah hide: katalog, kontak WA, admin detail, summary, seller, scheduler, tanpa notifikasi/banding', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    ['listing' => $listing, 'lapak' => $lapak] = createListingFixture(
        $this->seller,
        $this->plan,
        $this->categoryStandar,
        $this->brandLenovo,
        ['expires_at' => $now->copy()->addDays(1)],
    );
    Inquiry::create(['listing_id' => $listing->id, 'buyer_id' => $this->regularUser->id, 'clicked_at' => now()]);

    postHide($this, $this->admin, $listing, ['kode_alasan' => 'M4', 'catatan' => 'Foto dari internet.'])
        ->assertSessionHas('success');

    // Publik
    $this->get(route('catalog.show', $listing))->assertNotFound();
    $this->actingAs($this->regularUser)->post(route('catalog.contact', $listing))->assertNotFound();
    $this->get(route('catalog.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 0));

    // Admin: detail, eligibility, aksi terbuka, summary, filter
    $this->actingAs($this->admin)->get(route('admin.moderation.show', $listing))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('listing.status', 'tersembunyi')
            ->where('listing.eligibility.can_hide', false)
            ->where('listing.open_moderation_action.kode_alasan', 'M4')
            ->where('listing.open_moderation_action.admin_name', $this->admin->name));

    $this->actingAs($this->admin)->get(route('admin.moderation.index'))
        ->assertInertia(fn ($page) => $page
            ->where('summary.listing_aktif', 0)
            ->where('summary.listing_tersembunyi', 1)
            ->where('summary.moderasi_terbuka', 1));
    $this->actingAs($this->admin)->get(route('admin.moderation.index', ['status' => 'aktif']))
        ->assertInertia(fn ($page) => $page->has('listings.data', 0));
    $this->actingAs($this->admin)->get(route('admin.moderation.index', ['status' => 'tersembunyi']))
        ->assertInertia(fn ($page) => $page->has('listings.data', 1));

    // Penjual: tidak bisa terjual / ganti laptop, tetap bisa memperbaiki listing
    $this->actingAs($this->seller)->post(route('seller.listings.sold', $listing))->assertForbidden();
    $this->actingAs($this->seller)->post(route('seller.listings.replace', $listing), [])->assertForbidden();
    $this->actingAs($this->seller)
        ->put(route('seller.listings.update', $listing), [
            'judul' => 'ThinkPad Foto Asli Diperbaiki',
            'category_id' => $this->categoryStandar->id,
            'brand_id' => $this->brandLenovo->id,
            'model' => $listing->model,
            'prosesor' => $listing->prosesor,
            'ram_gb' => $listing->ram_gb,
            'penyimpanan' => $listing->penyimpanan,
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => $listing->harga,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Deskripsi diperbaiki oleh penjual sesudah moderasi.',
            'no_wa' => '081277889900',
        ])
        ->assertSessionHasNoErrors();
    expect($listing->fresh()->judul)->toBe('ThinkPad Foto Asli Diperbaiki')
        ->and($listing->inquiries()->count())->toBe(1);

    // Scheduler mengabaikan lapak jeda walau expires_at lewat (hanya 1 notifikasi hide awal, 0 notifikasi scheduler)
    $this->travelTo($now->copy()->addDays(10));
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($lapak->fresh()->status)->toBe('jeda')
        ->and($listing->fresh()->status)->toBe('tersembunyi')
        ->and(Notification::count())->toBe(1)
        ->and(Notification::where('tipe', NotificationService::TYPE_LISTING_HIDDEN)->count())->toBe(1)
        ->and(Appeal::count())->toBe(0);
});

// ---------------------------------------------------------------------------
// Phase 3.3: Restore listing & riwayat moderasi
// ---------------------------------------------------------------------------

function postRestore(object $test, ?User $actor, Listing $listing, array $payload): TestResponse
{
    $request = $actor !== null ? $test->actingAs($actor) : $test;

    return $request
        ->from(route('admin.moderation.show', $listing))
        ->post(route('admin.moderation.restore', $listing), $payload);
}

function hideFixture(object $test, array $lapakOverride = [], string $code = 'M1'): array
{
    $fixture = createListingFixture(
        $test->seller,
        $test->plan,
        $test->categoryStandar,
        $test->brandLenovo,
        $lapakOverride,
    );

    postHide($test, $test->admin, $fixture['listing'], ['kode_alasan' => $code])->assertSessionHas('success');
    $fixture['action'] = ModerationAction::where('listing_id', $fixture['listing']->id)->latest('id')->firstOrFail();

    return $fixture;
}

test('R1. admin sah memulihkan listing, masa sewa bergeser sekali, audit dan reminder utuh', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);
    $restorer = User::factory()->admin()->verified()->create(['nim' => '2101093020']);

    ['lapak' => $lapak, 'listing' => $listing, 'action' => $action] = hideFixture($this, [
        'expires_at' => $now->copy()->addDays(20),
        'reminder_sent_at' => $now->copy()->subDay(),
    ]);
    $originalExpiry = $lapak->fresh()->expires_at->copy();
    $reminder = $lapak->fresh()->reminder_sent_at->copy();

    $this->travelTo($now->copy()->addDays(3));

    postRestore($this, $restorer, $listing, ['moderation_action_id' => $action->id])
        ->assertRedirect(route('admin.moderation.show', $listing))
        ->assertSessionHas('success')
        ->assertSessionMissing('error');

    $lapak->refresh();
    $action->refresh();

    expect($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->status)->toBe('aktif')
        ->and($lapak->paused_at)->toBeNull()
        ->and($lapak->expires_at->equalTo($originalExpiry->copy()->addDays(3)))->toBeTrue()
        ->and($lapak->reminder_sent_at->equalTo($reminder))->toBeTrue()
        ->and($action->status)->toBe('pulih')
        ->and($action->admin_id)->toBe($this->admin->id)
        ->and($action->kode_alasan)->toBe('M1')
        ->and($action->resolved_by)->toBe($restorer->id)
        ->and($action->resolved_at->equalTo(now()))->toBeTrue()
        ->and(Notification::count())->toBe(2)
        ->and(Notification::where('user_id', $this->seller->id)->where('tipe', NotificationService::TYPE_LISTING_HIDDEN)->count())->toBe(1)
        ->and(Notification::where('user_id', $this->seller->id)->where('tipe', NotificationService::TYPE_LISTING_RESTORED)->count())->toBe(1)
        ->and(Appeal::count())->toBe(0);
});

test('R2. otorisasi restore: guest, user, penjual, admin ditangguhkan, dan GET ditolak', function () {
    ['listing' => $listing, 'lapak' => $lapak, 'action' => $action] = hideFixture($this);
    $payload = ['moderation_action_id' => $action->id];

    auth()->logout();
    postRestore($this, null, $listing, $payload)->assertRedirect(route('login'));

    foreach ([$this->regularUser, $this->seller] as $actor) {
        postRestore($this, $actor, $listing, $payload)->assertForbidden();
    }

    postRestore($this, $this->suspendedAdmin, $listing, $payload)->assertRedirect(route('login'));
    $this->assertGuest();

    $this->actingAs($this->admin)->get('/admin/moderasi/'.$listing->id.'/restore')->assertStatus(405);

    expect($listing->fresh()->status)->toBe('tersembunyi')
        ->and($lapak->fresh()->status)->toBe('jeda')
        ->and($action->fresh()->status)->toBe('menunggu')
        ->and($action->fresh()->resolved_by)->toBeNull()
        ->and(Notification::where('tipe', NotificationService::TYPE_LISTING_RESTORED)->count())->toBe(0);
});

test('R3. moderation_action_id wajib, valid, milik listing target, dan siklus terbuka', function () {
    ['listing' => $listing, 'lapak' => $lapak, 'action' => $action] = hideFixture($this);
    ['action' => $otherAction] = hideFixture($this);
    $expiry = $lapak->fresh()->expires_at->copy();

    postRestore($this, $this->admin, $listing, [])->assertSessionHasErrors('moderation_action_id');
    postRestore($this, $this->admin, $listing, ['moderation_action_id' => 'abc'])->assertSessionHasErrors('moderation_action_id');
    postRestore($this, $this->admin, $listing, ['moderation_action_id' => ['1']])->assertSessionHasErrors('moderation_action_id');
    postRestore($this, $this->admin, $listing, ['moderation_action_id' => 999999])->assertSessionHasErrors('moderation_action_id');
    postRestore($this, $this->admin, $listing, ['moderation_action_id' => $otherAction->id])
        ->assertSessionHasErrors('moderation_action_id')
        ->assertSessionMissing('success');

    expect($listing->fresh()->status)->toBe('tersembunyi')
        ->and($lapak->fresh()->expires_at->equalTo($expiry))->toBeTrue()
        ->and($action->fresh()->status)->toBe('menunggu')
        ->and($otherAction->fresh()->status)->toBe('menunggu');
});

test('R4. action stale lintas siklus ditolak dan duplicate restore tidak menambah masa sewa dua kali', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    ['listing' => $listing, 'lapak' => $lapak, 'action' => $firstAction] = hideFixture($this, [
        'expires_at' => $now->copy()->addDays(20),
    ]);

    $this->travelTo($now->copy()->addDay());
    postRestore($this, $this->admin, $listing, ['moderation_action_id' => $firstAction->id])->assertSessionHas('success');
    $expiryAfterRestore = $lapak->fresh()->expires_at->copy();

    // Duplicate restore dengan ID yang sama
    postRestore($this, $this->admin, $listing, ['moderation_action_id' => $firstAction->id])
        ->assertSessionHasErrors('moderation_action_id')
        ->assertSessionMissing('success');
    expect($lapak->fresh()->expires_at->equalTo($expiryAfterRestore))->toBeTrue();

    // Siklus baru: ID siklus lama tidak boleh memulihkan siklus baru
    postHide($this, $this->admin, $listing, ['kode_alasan' => 'M2'])->assertSessionHas('success');
    $secondAction = ModerationAction::where('listing_id', $listing->id)->latest('id')->firstOrFail();
    $this->travelTo($now->copy()->addDays(2));

    postRestore($this, $this->admin, $listing, ['moderation_action_id' => $firstAction->id])
        ->assertSessionHasErrors('moderation_action_id');
    expect($listing->fresh()->status)->toBe('tersembunyi')
        ->and($secondAction->fresh()->status)->toBe('menunggu');

    postRestore($this, $this->admin, $listing, ['moderation_action_id' => $secondAction->id])->assertSessionHas('success');
    expect($secondAction->fresh()->status)->toBe('pulih')
        ->and($firstAction->fresh()->resolved_at)->not->toBeNull();
});

test('R5. payload manipulatif tidak mengubah audit atau masa sewa', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);
    $other = User::factory()->admin()->verified()->create(['nim' => '2101093021']);

    ['listing' => $listing, 'lapak' => $lapak, 'action' => $action] = hideFixture($this, [
        'expires_at' => $now->copy()->addDays(10),
    ]);
    $originalExpiry = $lapak->fresh()->expires_at->copy();
    $this->travelTo($now->copy()->addDays(2));

    postRestore($this, $this->admin, $listing, [
        'moderation_action_id' => $action->id,
        'admin_id' => $other->id,
        'resolved_by' => $other->id,
        'resolved_at' => '2000-01-01 00:00:00',
        'status' => 'hangus',
        'expires_at' => now()->addYears(5)->toDateTimeString(),
        'paused_at' => now()->addYear()->toDateTimeString(),
        'can_restore' => true,
    ])->assertSessionHas('success');

    $action->refresh();
    expect($action->admin_id)->toBe($this->admin->id)
        ->and($action->resolved_by)->toBe($this->admin->id)
        ->and($action->status)->toBe('pulih')
        ->and($action->resolved_at->year)->toBe(now()->year)
        ->and($lapak->fresh()->expires_at->equalTo($originalExpiry->copy()->addDays(2)))->toBeTrue();
});

test('R6. domain error menghasilkan flash error tanpa sukses dan kegagalan transaksi me-rollback', function () {
    ['listing' => $listing, 'lapak' => $lapak, 'action' => $action] = hideFixture($this);

    // Domain error: lapak ditutup setelah listing disembunyikan
    $lapak->update(['status' => 'ditutup']);
    postRestore($this, $this->admin, $listing, ['moderation_action_id' => $action->id])
        ->assertSessionHas('error')
        ->assertSessionMissing('success');
    expect($listing->fresh()->status)->toBe('tersembunyi')
        ->and($action->fresh()->status)->toBe('menunggu');

    // Rollback: kegagalan saat menyelesaikan ModerationAction
    $lapak->update(['status' => 'jeda']);
    $pausedAt = $lapak->fresh()->paused_at->copy();
    Event::listen('eloquent.updating: '.ModerationAction::class, function () {
        throw new RuntimeException('Simulasi kegagalan DB');
    });

    $this->withoutExceptionHandling();
    expect(fn () => postRestore($this, $this->admin, $listing, ['moderation_action_id' => $action->id]))
        ->toThrow(RuntimeException::class);

    expect($listing->fresh()->status)->toBe('tersembunyi')
        ->and($lapak->fresh()->status)->toBe('jeda')
        ->and($lapak->fresh()->paused_at->equalTo($pausedAt))->toBeTrue()
        ->and($action->fresh()->status)->toBe('menunggu')
        ->and(Notification::where('tipe', NotificationService::TYPE_LISTING_RESTORED)->count())->toBe(0);
});

test('R7. riwayat beberapa siklus tampil terbaru dahulu dengan aktor hide dan restore benar serta fallback netral', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);
    $hider2 = User::factory()->admin()->verified()->create(['nim' => '2101093022', 'name' => 'Admin Hide Dua']);
    $restorer = User::factory()->admin()->verified()->create(['nim' => '2101093023', 'name' => 'Admin Pemulih']);

    ['listing' => $listing, 'action' => $first] = hideFixture($this, [], 'M1');
    $this->travelTo($now->copy()->addDay());
    postRestore($this, $restorer, $listing, ['moderation_action_id' => $first->id])->assertSessionHas('success');

    $this->travelTo($now->copy()->addDays(2));
    postHide($this, $hider2, $listing, ['kode_alasan' => 'M3'])->assertSessionHas('success');

    // Data historis tanpa resolved_by
    $legacy = ModerationAction::factory()->pulih()->create([
        'listing_id' => $listing->id,
        'admin_id' => $this->admin->id,
        'kode_alasan' => 'M5',
        'hidden_at' => $now->copy()->subDays(5),
        'resolved_by' => null,
    ]);

    $this->actingAs($this->admin)->get(route('admin.moderation.show', $listing))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('moderationHistory.data', 3)
            ->where('moderationHistory.data.0.kode_alasan', 'M3')
            ->where('moderationHistory.data.0.hidden_by_name', 'Admin Hide Dua')
            ->where('moderationHistory.data.0.status', 'menunggu')
            ->where('moderationHistory.data.0.resolved_by_name', null)
            ->where('moderationHistory.data.1.id', $first->id)
            ->where('moderationHistory.data.1.hidden_by_name', $this->admin->name)
            ->where('moderationHistory.data.1.resolved_by_name', 'Admin Pemulih')
            ->where('moderationHistory.data.1.status', 'pulih')
            ->where('moderationHistory.data.2.id', $legacy->id)
            ->where('moderationHistory.data.2.resolved_by_name', null)
            ->missing('moderationHistory.data.0.admin_id')
        );
});

test('R8. katalog, seller, antrean, dan scheduler konsisten setelah restore', function () {
    $now = now()->startOfSecond();
    $this->travelTo($now);

    ['listing' => $listing, 'lapak' => $lapak, 'action' => $action] = hideFixture($this, [
        'expires_at' => $now->copy()->addDays(5),
    ]);
    Inquiry::create(['listing_id' => $listing->id, 'buyer_id' => $this->regularUser->id, 'clicked_at' => now()]);

    // Perbaikan penjual saat disembunyikan
    $this->actingAs($this->seller)->put(route('seller.listings.update', $listing), [
        'judul' => 'Judul Diperbaiki Penjual',
        'category_id' => $this->categoryStandar->id,
        'brand_id' => $this->brandLenovo->id,
        'model' => $listing->model,
        'prosesor' => $listing->prosesor,
        'ram_gb' => $listing->ram_gb,
        'penyimpanan' => $listing->penyimpanan,
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'harga' => $listing->harga,
        'kondisi' => 'bekas_mulus',
        'deskripsi' => 'Deskripsi diperbaiki oleh penjual sebelum dipulihkan.',
        'no_wa' => '081277889900',
    ])->assertSessionHasNoErrors();

    $this->travelTo($now->copy()->addDay());
    postRestore($this, $this->admin, $listing, ['moderation_action_id' => $action->id])->assertSessionHas('success');

    $this->get(route('catalog.show', $listing))->assertOk();
    $this->get(route('catalog.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('listings.data', 1));
    expect($listing->fresh()->judul)->toBe('Judul Diperbaiki Penjual')
        ->and($listing->inquiries()->count())->toBe(1);

    $this->actingAs($this->admin)->get(route('admin.moderation.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.listing_aktif', 1)
            ->where('summary.listing_tersembunyi', 0)
            ->where('summary.moderasi_terbuka', 0)
            ->where('listings.data.0.eligibility.can_restore', false)
            ->where('listings.data.0.eligibility.can_hide', true)
            ->where('listings.data.0.open_moderation_action', null));

    // Scheduler: expires_at baru = 5 hari + 1 hari jeda; belum kedaluwarsa pada hari ke-5
    $this->travelTo($now->copy()->addDays(5));
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($lapak->fresh()->status)->toBe('aktif')
        ->and($listing->fresh()->status)->toBe('aktif');

    $this->travelTo($now->copy()->addDays(7));
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($lapak->fresh()->status)->not->toBe('aktif');
});
