<?php

use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Helper pembuatan listing aktif untuk pengujian normalisasi URL foto.
 */
function createPhotoTestListing(?User $seller = null): Listing
{
    $owner = $seller ?? User::factory()->verified()->create(['is_suspended' => false]);

    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $owner->id,
        'expires_at' => now()->addDays(30),
    ]);

    return Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
    ]);
}

test('foto listing hasil checkout (listing_photos/...) dinormalisasi ke URL storage public di katalog, detail, homepage, dan dashboard penjual', function () {
    $seller = User::factory()->verified()->create(['is_suspended' => false]);
    $listing = createPhotoTestListing($seller);
    $relativePath = "listing_photos/{$listing->id}/laptop_checkout.jpg";

    ListingPhoto::factory()->create([
        'listing_id' => $listing->id,
        'path' => $relativePath,
    ]);

    $expectedUrl = Storage::disk('public')->url($relativePath);

    // Katalog
    $this->get(route('catalog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Catalog/Index')
            ->where('listings.data.0.photo_url', $expectedUrl)
        );

    // Detail Laptop
    $this->get(route('catalog.show', $listing->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Catalog/Show')
            ->where('listing.photos.0.url', $expectedUrl)
        );

    // Homepage
    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Welcome')
            ->where('latestListings.0.photo_url', $expectedUrl)
        );

    // Dashboard Penjual
    $this->actingAs($seller)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('lapaks.0.active_listing.photos.0.url', $expectedUrl)
        );
});

test('foto listing dari seeder (/images/...) tetap kompatibel tanpa prefix storage ganda di katalog, detail, dan dashboard penjual', function () {
    $seller = User::factory()->verified()->create(['is_suspended' => false]);
    $listing = createPhotoTestListing($seller);

    ListingPhoto::factory()->create([
        'listing_id' => $listing->id,
        'path' => '/images/hero-laptop.png',
    ]);

    $this->get(route('catalog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('listings.data.0.photo_url', '/images/hero-laptop.png')
        );

    $this->get(route('catalog.show', $listing->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('listing.photos.0.url', '/images/hero-laptop.png')
        );

    $this->actingAs($seller)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lapaks.0.active_listing.photos.0.url', '/images/hero-laptop.png')
        );
});

test('foto dengan URL penuh atau prefix storage valid tidak berubah dan tidak menghasilkan prefix ganda', function (string $storedPath, string $expectedUrl) {
    $listing = createPhotoTestListing();

    ListingPhoto::factory()->create([
        'listing_id' => $listing->id,
        'path' => $storedPath,
    ]);

    $this->get(route('catalog.show', $listing->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('listing.photos.0.url', $expectedUrl)
        );
})->with([
    'URL https penuh' => ['https://cdn.example.com/laptops/thinkpad.jpg', 'https://cdn.example.com/laptops/thinkpad.jpg'],
    'path /storage/ valid' => ['/storage/listing_photos/1/unit.jpg', '/storage/listing_photos/1/unit.jpg'],
    'path storage/ tanpa leading slash' => ['storage/listing_photos/1/unit.jpg', '/storage/listing_photos/1/unit.jpg'],
]);

test('listing tanpa foto mengembalikan null di katalog dan array kosong di detail serta dashboard penjual', function () {
    $seller = User::factory()->verified()->create(['is_suspended' => false]);
    $listing = createPhotoTestListing($seller);

    $this->get(route('catalog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('listings.data.0.photo_url', null)
        );

    $this->get(route('catalog.show', $listing->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('listing.photos', [])
        );

    $this->actingAs($seller)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lapaks.0.active_listing.photos', [])
        );
});

test('path foto privat seperti KTM, foto checkout sementara, atau path traversal tidak pernah diekspos', function (string $privatePath) {
    $listing = createPhotoTestListing();

    ListingPhoto::factory()->create([
        'listing_id' => $listing->id,
        'path' => $privatePath,
    ]);

    $this->get(route('catalog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('listings.data.0.photo_url', null)
        );

    $this->get(route('catalog.show', $listing->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('listing.photos', [])
        );
})->with([
    'berkas KTM' => ['ktm/rahasia_mahasiswa.jpg'],
    'berkas KTM leading slash' => ['/ktm/rahasia_mahasiswa.jpg'],
    'foto sementara checkout' => ['temp_listing_photos/5/temp.jpg'],
    'direktori private' => ['private/ktm/user.jpg'],
    'path traversal' => ['listing_photos/../../ktm/secret.jpg'],
]);
