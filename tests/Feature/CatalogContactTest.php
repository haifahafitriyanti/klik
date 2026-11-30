<?php

use App\Models\Inquiry;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Helper pembuatan listing aktif untuk pengujian kontak WhatsApp & COD.
 *
 * @param  array<string, mixed>  $listingAttributes
 * @param  array<string, mixed>  $sellerAttributes
 * @param  array<string, mixed>  $lapakAttributes
 */
function createContactableListing(
    array $listingAttributes = [],
    array $sellerAttributes = [],
    array $lapakAttributes = [],
): Listing {
    $seller = User::factory()->verified()->create(array_merge([
        'is_suspended' => false,
    ], $sellerAttributes));

    $lapak = Lapak::factory()->aktif()->create(array_merge([
        'user_id' => $seller->id,
        'expires_at' => now()->addDays(30),
    ], $lapakAttributes));

    return Listing::factory()->aktif()->create(array_merge([
        'lapak_id' => $lapak->id,
        'judul' => 'ThinkPad T480 Core i5 Ram 16GB',
        'no_wa' => '081234567890',
    ], $listingAttributes));
}

test('T-13: pembeli login disetujui menekan tombol WhatsApp mencatat inquiry dan diarahkan ke URL wa.me', function () {
    $this->travelTo(now()->startOfSecond());

    $listing = createContactableListing([
        'judul' => 'ASUS Vivobook Pro 14 OLED',
        'no_wa' => '081234567890',
    ]);

    $buyer = User::factory()->verified()->create(['is_suspended' => false]);

    $response = $this->actingAs($buyer)->post(route('catalog.contact', $listing->id));

    $expectedMessage = 'Halo, saya tertarik dengan laptop "ASUS Vivobook Pro 14 OLED" di KLiK PNP. Apakah masih tersedia untuk COD di kampus?';
    $expectedUrl = 'https://wa.me/6281234567890?text='.rawurlencode($expectedMessage);

    $response->assertRedirect($expectedUrl);

    $this->assertDatabaseCount('inquiries', 1);
    $this->assertDatabaseHas('inquiries', [
        'listing_id' => $listing->id,
        'buyer_id' => $buyer->id,
        'clicked_at' => now()->toDateTimeString(),
    ]);
});

test('T-13: request Inertia XHR menghasilkan 409 dengan header X-Inertia-Location ke wa.me dan mencatat inquiry', function () {
    $listing = createContactableListing([
        'judul' => 'Lenovo Legion 5 RTX 3050',
        'no_wa' => '081298765432',
    ]);

    $buyer = User::factory()->verified()->create(['is_suspended' => false]);

    $response = $this->actingAs($buyer)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post(route('catalog.contact', $listing->id));

    $expectedMessage = 'Halo, saya tertarik dengan laptop "Lenovo Legion 5 RTX 3050" di KLiK PNP. Apakah masih tersedia untuk COD di kampus?';
    $expectedUrl = 'https://wa.me/6281298765432?text='.rawurlencode($expectedMessage);

    $response->assertStatus(409);
    $response->assertHeader('X-Inertia-Location', $expectedUrl);

    expect(Inquiry::query()->where('listing_id', $listing->id)->where('buyer_id', $buyer->id)->count())->toBe(1);
});

test('nomor WhatsApp penjual dinormalisasi ke format internasional Indonesia 62 untuk berbagai input', function (string $rawPhone) {
    $listing = createContactableListing([
        'judul' => 'MacBook Air M1',
        'no_wa' => $rawPhone,
    ]);

    $buyer = User::factory()->verified()->create(['is_suspended' => false]);

    $response = $this->actingAs($buyer)->post(route('catalog.contact', $listing->id));

    $expectedMessage = 'Halo, saya tertarik dengan laptop "MacBook Air M1" di KLiK PNP. Apakah masih tersedia untuk COD di kampus?';
    $expectedUrl = 'https://wa.me/6281234567890?text='.rawurlencode($expectedMessage);

    $response->assertRedirect($expectedUrl);
})->with([
    'awalan 08' => ['081234567890'],
    'awalan +62 dengan pemisah' => ['+62 812-3456-7890'],
    'awalan 62' => ['6281234567890'],
    'awalan 620' => ['62081234567890'],
    'awalan 0062' => ['006281234567890'],
    'awalan 8 tanpa 0' => ['81234567890'],
]);

test('T-14: pengunjung belum login menekan tombol WhatsApp diarahkan ke login dan klik tidak tercatat', function () {
    $listing = createContactableListing();

    $response = $this->post(route('catalog.contact', $listing->id));

    $response->assertRedirect(route('login'));
    $this->assertDatabaseCount('inquiries', 0);
});

test('FR-14 dan 10.1: no_wa tidak ada di props Inertia maupun respons HTML halaman detail untuk tamu', function () {
    $listing = createContactableListing([
        'no_wa' => '081298765432',
    ]);

    $response = $this->get(route('catalog.show', $listing->id));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('Catalog/Show')
        ->missing('listing.no_wa')
        ->missing('listing.seller.no_wa')
        ->where('contact.can_contact', false)
        ->where('contact.is_owner', false)
        ->where('contact.requires_login', true)
        ->where('contact.requires_verification', false)
    );

    $response->assertDontSee('081298765432');
    $response->assertDontSee('6281298765432');
    $response->assertDontSee('wa.me');
});

test('pengguna belum disetujui (menunggu atau ditolak) tidak menerima no_wa di halaman detail dan diarahkan ke status verifikasi saat POST', function (string $status) {
    $listing = createContactableListing([
        'no_wa' => '081298765432',
    ]);

    $user = User::factory()->create([
        'status_verifikasi' => $status,
        'is_suspended' => false,
    ]);

    $showResponse = $this->actingAs($user)->get(route('catalog.show', $listing->id));

    $showResponse->assertOk();
    $showResponse->assertInertia(fn (Assert $page) => $page
        ->component('Catalog/Show')
        ->missing('listing.no_wa')
        ->missing('listing.seller.no_wa')
        ->where('contact.can_contact', false)
        ->where('contact.is_owner', false)
        ->where('contact.requires_login', false)
        ->where('contact.requires_verification', true)
    );
    $showResponse->assertDontSee('081298765432');
    $showResponse->assertDontSee('6281298765432');

    $contactResponse = $this->actingAs($user)->post(route('catalog.contact', $listing->id));
    $contactResponse->assertRedirect(route('verification.status'));
    $this->assertDatabaseCount('inquiries', 0);
})->with([
    'menunggu' => ['menunggu'],
    'ditolak' => ['ditolak'],
]);

test('pembeli disetujui menerima status can_contact true tanpa membocorkan no_wa di props halaman detail', function () {
    $listing = createContactableListing([
        'no_wa' => '081298765432',
    ]);
    $buyer = User::factory()->verified()->create(['is_suspended' => false]);

    $response = $this->actingAs($buyer)->get(route('catalog.show', $listing->id));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('Catalog/Show')
        ->missing('listing.no_wa')
        ->missing('listing.seller.no_wa')
        ->where('contact.can_contact', true)
        ->where('contact.is_owner', false)
        ->where('contact.requires_login', false)
        ->where('contact.requires_verification', false)
    );
    $response->assertDontSee('081298765432');
    $response->assertDontSee('6281298765432');
});

test('pengguna suspended diarahkan ke login dan tidak dapat mencatat inquiry', function () {
    $listing = createContactableListing();
    $suspendedBuyer = User::factory()->verified()->suspended()->create();

    $response = $this->actingAs($suspendedBuyer)->post(route('catalog.contact', $listing->id));

    $response->assertRedirect(route('login'));
    $this->assertDatabaseCount('inquiries', 0);
});

test('penjual tidak dapat menghubungi atau mencatat inquiry pada listing miliknya sendiri', function () {
    $seller = User::factory()->verified()->create(['is_suspended' => false]);
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $seller->id,
        'expires_at' => now()->addDays(30),
    ]);
    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
    ]);

    $showResponse = $this->actingAs($seller)->get(route('catalog.show', $listing->id));
    $showResponse->assertOk();
    $showResponse->assertInertia(fn (Assert $page) => $page
        ->component('Catalog/Show')
        ->where('contact.can_contact', false)
        ->where('contact.is_owner', true)
        ->where('contact.requires_login', false)
        ->where('contact.requires_verification', false)
    );

    $contactResponse = $this->actingAs($seller)->post(route('catalog.contact', $listing->id));
    $contactResponse->assertForbidden();
    $this->assertDatabaseCount('inquiries', 0);
});

test('listing tersembunyi terjual kedaluwarsa atau lapak tidak aktif tidak dapat dihubungi meski URL ditebak', function (string $listingStatus, string $lapakStatus, int $expiresOffsetDays) {
    $seller = User::factory()->verified()->create(['is_suspended' => false]);
    $lapak = Lapak::factory()->create([
        'user_id' => $seller->id,
        'status' => $lapakStatus,
        'expires_at' => now()->addDays($expiresOffsetDays),
    ]);
    $listing = Listing::factory()->create([
        'lapak_id' => $lapak->id,
        'status' => $listingStatus,
        'sold_at' => $listingStatus === 'terjual' ? now() : null,
    ]);

    $buyer = User::factory()->verified()->create(['is_suspended' => false]);

    $response = $this->actingAs($buyer)->post(route('catalog.contact', $listing->id));

    $response->assertNotFound();
    $this->assertDatabaseCount('inquiries', 0);
})->with([
    'listing tersembunyi' => ['tersembunyi', 'aktif', 30],
    'listing terjual' => ['terjual', 'aktif', 30],
    'listing kedaluwarsa' => ['kedaluwarsa', 'aktif', 30],
    'lapak jeda' => ['aktif', 'jeda', 30],
    'lapak ditutup' => ['aktif', 'ditutup', 30],
    'lapak habis masa sewa' => ['aktif', 'aktif', -1],
]);

test('listing yang tidak ada mengembalikan 404 tanpa mencatat inquiry', function () {
    $buyer = User::factory()->verified()->create(['is_suspended' => false]);

    $response = $this->actingAs($buyer)->post(route('catalog.contact', 999999));

    $response->assertNotFound();
    $this->assertDatabaseCount('inquiries', 0);
});

test('admin dapat menghubungi listing aktif milik penjual lain', function () {
    $listing = createContactableListing([
        'judul' => 'Dell XPS 13 9310',
        'no_wa' => '081234567890',
    ]);
    $admin = User::factory()->admin()->create(['is_suspended' => false]);

    $response = $this->actingAs($admin)->post(route('catalog.contact', $listing->id));

    $expectedMessage = 'Halo, saya tertarik dengan laptop "Dell XPS 13 9310" di KLiK PNP. Apakah masih tersedia untuk COD di kampus?';
    $expectedUrl = 'https://wa.me/6281234567890?text='.rawurlencode($expectedMessage);

    $response->assertRedirect($expectedUrl);
    $this->assertDatabaseCount('inquiries', 1);
});
