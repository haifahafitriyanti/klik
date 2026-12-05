<?php

use App\Enums\ModerationReason;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Inquiry;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\ModerationAction;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ModerationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
