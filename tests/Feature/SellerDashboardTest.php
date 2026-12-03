<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Inquiry;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SellerDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $sellerA;

    private User $sellerB;

    private Plan $plan;

    private Category $category;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->sellerA = User::factory()->create([
            'status_verifikasi' => 'disetujui',
        ]);

        $this->sellerB = User::factory()->create([
            'status_verifikasi' => 'disetujui',
        ]);

        $this->category = Category::create([
            'nama' => 'Standard Office',
            'prioritas' => 1,
            'kriteria' => 'Office',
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
    }

    /**
     * Dashboard: Keadaan kosong saat belum memiliki lapak sewa.
     */
    public function test_dashboard_renders_empty_state_when_no_lapak(): void
    {
        $response = $this->actingAs($this->sellerA)->get(route('dashboard'));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('lapaks', 0)
        );
    }

    /**
     * T-15: Penjual A tidak bisa mengedit listing milik penjual B (ListingPolicy).
     */
    public function test_t15_seller_cannot_edit_another_sellers_listing(): void
    {
        // Buat lapak & listing milik Penjual B
        $lapakB = Lapak::create([
            'user_id' => $this->sellerB->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'started_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        $listingB = Listing::create([
            'lapak_id' => $lapakB->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Laptop Penjual B',
            'model' => 'IdeaPad',
            'prosesor' => 'Ryzen 5',
            'ram_gb' => 8,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 5000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Deskripsi B',
            'no_wa' => '081234567890',
            'status' => 'aktif',
            'terakhir_dikonfirmasi' => now(),
        ]);

        // Penjual A mencoba mengedit listing Penjual B -> Ditolak (403)
        $response = $this->actingAs($this->sellerA)->put(route('seller.listings.update', ['listing' => $listingB->id]), [
            'judul' => 'Coba Diubah Penjual A',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'IdeaPad',
            'prosesor' => 'Ryzen 5',
            'ram_gb' => 8,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Coba hack',
            'no_wa' => '081234567890',
        ]);

        $response->assertStatus(403);

        $listingB->refresh();
        $this->assertEquals('Laptop Penjual B', $listingB->judul);
    }

    /**
     * T-19: Tandai Terjual: listing aktif -> terjual, sold_at tercatat, hilang dari katalog (FR-33).
     */
    public function test_t19_mark_as_sold_sets_status_terjual_and_removes_from_catalog(): void
    {
        $lapakA = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'started_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        $listingA = Listing::create([
            'lapak_id' => $lapakA->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ThinkPad X280 Siap Jual',
            'model' => 'X280',
            'prosesor' => 'Intel i5-8250U',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 3800000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Laptop mulus',
            'no_wa' => '081234567890',
            'status' => 'aktif',
            'terakhir_dikonfirmasi' => now(),
        ]);

        // Cek bahwa awalnya muncul di katalog
        $catalogRes = $this->get(route('catalog.index'));
        $catalogRes->assertSee('ThinkPad X280 Siap Jual');

        // Tandai terjual oleh pemiliknya
        $response = $this->actingAs($this->sellerA)->post(route('seller.listings.sold', ['listing' => $listingA->id]));
        $response->assertRedirect();

        $listingA->refresh();
        $this->assertEquals('terjual', $listingA->status);
        $this->assertNotNull($listingA->sold_at);

        // Pastikan hilang dari katalog publik
        $catalogResAfter = $this->get(route('catalog.index'));
        $catalogResAfter->assertDontSee('ThinkPad X280 Siap Jual');
    }

    /**
     * FR-38 & T-27: Ganti laptop baru berhasil jika lapak aktif dan listing sebelumnya terjual.
     */
    public function test_t27_replace_laptop_succeeds_when_lapak_active_and_previous_sold(): void
    {
        $lapakA = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'started_at' => now(),
            'expires_at' => now()->addDays(60), // Masih ada 60 hari sewa
        ]);

        $soldListing = Listing::create([
            'lapak_id' => $lapakA->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ThinkPad Lama (Sudah Terjual)',
            'model' => 'T470',
            'prosesor' => 'Intel i5-7200U',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 3000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Sudah laku',
            'no_wa' => '081234567890',
            'status' => 'terjual',
            'sold_at' => now()->subDay(),
            'terakhir_dikonfirmasi' => now()->subDays(5),
        ]);

        $photoFile = UploadedFile::fake()->image('laptop_baru.jpg');

        $response = $this->actingAs($this->sellerA)->post(route('seller.listings.replace', ['listing' => $soldListing->id]), [
            'judul' => 'ThinkPad Baru Pengganti',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'T480',
            'prosesor' => 'Intel i5-8350U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Laptop pengganti mantap',
            'no_wa' => '081234567890',
            'photos' => [$photoFile],
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        // Verifikasi listing baru tercipta dan aktif
        $this->assertDatabaseHas('listings', [
            'lapak_id' => $lapakA->id,
            'judul' => 'ThinkPad Baru Pengganti',
            'status' => 'aktif',
        ]);

        // Listing baru langsung muncul di katalog
        $catalogRes = $this->get(route('catalog.index'));
        $catalogRes->assertSee('ThinkPad Baru Pengganti');
    }

    /**
     * FR-38 & T-28: Ganti laptop ditolak bila lapak jeda, ditutup, habis, atau listing masih aktif.
     */
    public function test_t28_replace_laptop_is_rejected_if_lapak_is_not_active_or_listing_not_sold(): void
    {
        // 1. Lapak Jeda
        $lapakJeda = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'jeda',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'started_at' => now(),
            'expires_at' => now()->addDays(50),
        ]);

        $listingJeda = Listing::create([
            'lapak_id' => $lapakJeda->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Laptop Lapak Jeda',
            'model' => 'X1',
            'prosesor' => 'i7',
            'ram_gb' => 16,
            'penyimpanan' => '512GB',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 7000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Jeda',
            'no_wa' => '081234567890',
            'status' => 'terjual',
            'sold_at' => now(),
            'terakhir_dikonfirmasi' => now(),
        ]);

        $photoFile = UploadedFile::fake()->image('laptop.jpg');

        $res1 = $this->actingAs($this->sellerA)->post(route('seller.listings.replace', ['listing' => $listingJeda->id]), [
            'judul' => 'Coba Ganti di Lapak Jeda',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'X1',
            'prosesor' => 'i7',
            'ram_gb' => 16,
            'penyimpanan' => '512GB',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 7000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Jeda',
            'no_wa' => '081234567890',
            'photos' => [$photoFile],
        ]);
        $res1->assertStatus(403); // Ditolak oleh Policy

        // 2. Listing masih AKTIF (belum terjual)
        $lapakAktif = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'started_at' => now(),
            'expires_at' => now()->addDays(50),
        ]);

        $listingMasihAktif = Listing::create([
            'lapak_id' => $lapakAktif->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Laptop Masih Aktif Tayang',
            'model' => 'X1',
            'prosesor' => 'i7',
            'ram_gb' => 16,
            'penyimpanan' => '512GB',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 7000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Aktif',
            'no_wa' => '081234567890',
            'status' => 'aktif',
            'terakhir_dikonfirmasi' => now(),
        ]);

        $res2 = $this->actingAs($this->sellerA)->post(route('seller.listings.replace', ['listing' => $listingMasihAktif->id]), [
            'judul' => 'Coba Ganti Padahal Masih Aktif',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'X1',
            'prosesor' => 'i7',
            'ram_gb' => 16,
            'penyimpanan' => '512GB',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 7000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Aktif',
            'no_wa' => '081234567890',
            'photos' => [$photoFile],
        ]);
        $res2->assertStatus(403);
    }

    /**
     * T-26: Dua permintaan ganti laptop bersamaan -> maksimal satu listing aktif per lapak (FR-34, active_lapak_id).
     */
    public function test_t26_prevent_multiple_active_listings_on_same_lapak(): void
    {
        $lapakA = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'started_at' => now(),
            'expires_at' => now()->addDays(60),
        ]);

        $soldListing = Listing::create([
            'lapak_id' => $lapakA->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Laptop 1 Terjual',
            'model' => 'T470',
            'prosesor' => 'i5',
            'ram_gb' => 8,
            'penyimpanan' => '256GB',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 3000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Sold',
            'no_wa' => '081234567890',
            'status' => 'terjual',
            'sold_at' => now(),
            'terakhir_dikonfirmasi' => now(),
        ]);

        $photoFile1 = UploadedFile::fake()->image('laptop1.jpg');
        $photoFile2 = UploadedFile::fake()->image('laptop2.jpg');

        // Request 1 berhasil
        $res1 = $this->actingAs($this->sellerA)->post(route('seller.listings.replace', ['listing' => $soldListing->id]), [
            'judul' => 'Laptop Pengganti Pertama',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'T480',
            'prosesor' => 'i5',
            'ram_gb' => 16,
            'penyimpanan' => '512GB',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Pengganti 1',
            'no_wa' => '081234567890',
            'photos' => [$photoFile1],
        ]);
        $res1->assertSessionHas('success');

        // Request 2 (misal dikirim paralel saat listing pengganti sudah aktif) -> Ditolak (403) oleh policy replaceLaptop
        $res2 = $this->actingAs($this->sellerA)->post(route('seller.listings.replace', ['listing' => $soldListing->id]), [
            'judul' => 'Laptop Pengganti Kedua (Duplikat)',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'T480s',
            'prosesor' => 'i7',
            'ram_gb' => 16,
            'penyimpanan' => '512GB',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Pengganti 2',
            'no_wa' => '081234567890',
            'photos' => [$photoFile2],
        ]);
        $res2->assertStatus(403);

        // Verifikasi di database: TEPAT hanya 1 listing aktif pada lapak ini
        $activeListingsCount = Listing::where('lapak_id', $lapakA->id)
            ->where('status', 'aktif')
            ->count();
        $this->assertEquals(1, $activeListingsCount);
    }

    /**
     * Phase 1.1: Tandai terjual mempertahankan lapak aktif, expires_at, transaksi, riwayat, dan inquiry;
     * serta request berulang tidak mengubah sold_at.
     */
    public function test_mark_as_sold_preserves_lapak_lifecycle_inquiries_and_prevents_repeat_sold_at_overwrite(): void
    {
        $initialNow = now()->startOfSecond();
        $this->travelTo($initialNow);

        $expectedExpiresAt = $initialNow->copy()->addDays(90);

        $lapak = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $initialNow,
            'started_at' => $initialNow,
            'expires_at' => $expectedExpiresAt,
            'paused_at' => null,
        ]);

        $transaction = new Transaction([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'lapak_id' => $lapak->id,
            'order_id' => 'KLIK-261203-SOLD1',
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'expires_at' => $initialNow->copy()->addMinutes(30),
            'tc_accepted_at' => $initialNow,
            'paid_at' => $initialNow,
        ]);
        $transaction->status = 'paid';
        $transaction->save();

        $listing = Listing::create([
            'lapak_id' => $lapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ThinkPad T14 Siap COD',
            'model' => 'T14 Gen 1',
            'prosesor' => 'Ryzen 5 Pro 4650U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB NVMe',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 5800000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Kondisi terawat siap pakai',
            'no_wa' => '081234567890',
            'status' => 'aktif',
            'terakhir_dikonfirmasi' => $initialNow,
        ]);

        $inquiry = Inquiry::create([
            'listing_id' => $listing->id,
            'buyer_id' => $this->sellerB->id,
            'clicked_at' => $initialNow,
        ]);

        $soldMoment = $initialNow->copy()->addMinutes(10);
        $this->travelTo($soldMoment);

        $response = $this->actingAs($this->sellerA)
            ->post(route('seller.listings.sold', ['listing' => $listing->id]));

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $lapak->refresh();
        $listing->refresh();
        $transaction->refresh();

        $this->assertSame('aktif', $lapak->status);
        $this->assertNull($lapak->paused_at);
        $this->assertTrue($lapak->expires_at->equalTo($expectedExpiresAt));
        $this->assertSame('terjual', $listing->status);
        $this->assertNotNull($listing->sold_at);
        $this->assertTrue($listing->sold_at->equalTo($soldMoment));
        $this->assertSame('paid', $transaction->status);
        $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'listing_id' => $listing->id]);

        // Riwayat listing tetap tersedia pada dashboard penjual
        $this->actingAs($this->sellerA)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapaks.0.status', 'aktif')
                ->where('lapaks.0.active_listing', null)
                ->has('lapaks.0.history_listings', 1)
                ->where('lapaks.0.history_listings.0.id', $listing->id)
                ->where('lapaks.0.history_listings.0.status', 'terjual')
            );

        // Request berulang pada waktu berbeda ditolak dan TIDAK menimpa sold_at
        $this->travelTo($soldMoment->copy()->addHour());

        $repeatResponse = $this->actingAs($this->sellerA)
            ->post(route('seller.listings.sold', ['listing' => $listing->id]));

        $repeatResponse->assertStatus(403);

        $listing->refresh();
        $this->assertTrue($listing->sold_at->equalTo($soldMoment));
    }

    /**
     * Phase 1.1: Matriks penolakan markAsSold untuk pengguna lain, status listing tidak aktif,
     * status lapak jeda/habis/ditutup, serta tepat saat mencapai expires_at.
     */
    public function test_mark_as_sold_rejects_non_owner_and_invalid_listing_or_lapak_states(): void
    {
        $now = now()->startOfSecond();
        $this->travelTo($now);

        // 1. Pengguna lain ditolak
        $lapakOwner = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now,
            'started_at' => $now,
            'expires_at' => $now->copy()->addDays(30),
        ]);
        $activeListing = Listing::create([
            'lapak_id' => $lapakOwner->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Laptop Milik Seller A',
            'model' => 'T480',
            'prosesor' => 'Core i5',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Milik Seller A',
            'no_wa' => '081234567890',
            'status' => 'aktif',
        ]);

        $this->actingAs($this->sellerB)
            ->post(route('seller.listings.sold', ['listing' => $activeListing->id]))
            ->assertStatus(403);
        $this->assertSame('aktif', $activeListing->fresh()->status);

        // 2. Listing tersembunyi & kedaluwarsa ditolak
        foreach (['tersembunyi', 'kedaluwarsa'] as $invalidListingStatus) {
            $listingInvalid = Listing::create([
                'lapak_id' => $lapakOwner->id,
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'judul' => "Laptop Status {$invalidListingStatus}",
                'model' => 'T480',
                'prosesor' => 'Core i5',
                'ram_gb' => 8,
                'penyimpanan' => '256GB SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'harga' => 4000000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Status non aktif',
                'no_wa' => '081234567890',
                'status' => $invalidListingStatus,
            ]);

            $this->actingAs($this->sellerA)
                ->post(route('seller.listings.sold', ['listing' => $listingInvalid->id]))
                ->assertStatus(403);
            $this->assertSame($invalidListingStatus, $listingInvalid->fresh()->status);
            $this->assertNull($listingInvalid->fresh()->sold_at);
        }

        // 3. Lapak jeda, habis, dan ditutup ditolak
        foreach (['jeda', 'habis', 'ditutup'] as $invalidLapakStatus) {
            $lapakInvalid = Lapak::create([
                'user_id' => $this->sellerA->id,
                'plan_id' => $this->plan->id,
                'status' => $invalidLapakStatus,
                'harga_saat_beli' => 40000,
                'durasi_hari' => 90,
                'tc_accepted_at' => $now,
                'started_at' => $now,
                'expires_at' => $now->copy()->addDays(30),
                'paused_at' => $invalidLapakStatus === 'jeda' ? $now : null,
            ]);

            $listingOnInvalidLapak = Listing::create([
                'lapak_id' => $lapakInvalid->id,
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'judul' => "Laptop Lapak {$invalidLapakStatus}",
                'model' => 'T480',
                'prosesor' => 'Core i5',
                'ram_gb' => 8,
                'penyimpanan' => '256GB SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'harga' => 4000000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Lapak tidak aktif',
                'no_wa' => '081234567890',
                'status' => 'aktif',
            ]);

            $this->actingAs($this->sellerA)
                ->post(route('seller.listings.sold', ['listing' => $listingOnInvalidLapak->id]))
                ->assertStatus(403);
            $this->assertSame('aktif', $listingOnInvalidLapak->fresh()->status);
        }

        // 4. Lapak yang tepat mencapai expires_at (expires_at == now) ditolak
        $lapakExactExpiry = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now->copy()->subDays(90),
            'started_at' => $now->copy()->subDays(90),
            'expires_at' => $now,
        ]);

        $listingExactExpiry = Listing::create([
            'lapak_id' => $lapakExactExpiry->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Laptop Tepat Expired',
            'model' => 'T480',
            'prosesor' => 'Core i5',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Tepat batas waktu',
            'no_wa' => '081234567890',
            'status' => 'aktif',
        ]);

        $this->actingAs($this->sellerA)
            ->post(route('seller.listings.sold', ['listing' => $listingExactExpiry->id]))
            ->assertStatus(403);
        $this->assertSame('aktif', $listingExactExpiry->fresh()->status);
    }

    /**
     * Phase 1.1: Penggantian laptop mempertahankan lapak, masa sewa, foto lama, inquiry lama,
     * tidak membuat transaksi baru, serta menolak listing tersembunyi/lapak habis/ditutup/expired/non-owner.
     */
    public function test_replace_laptop_preserves_history_photos_inquiries_and_rejects_hidden_or_invalid_states(): void
    {
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $expectedExpiresAt = $now->copy()->addDays(45);

        $lapak = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now->copy()->subDays(45),
            'started_at' => $now->copy()->subDays(45),
            'expires_at' => $expectedExpiresAt,
        ]);

        $soldListing = Listing::create([
            'lapak_id' => $lapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ASUS Zenbook Lama Terjual',
            'model' => 'UX425',
            'prosesor' => 'Core i5-1135G7',
            'ram_gb' => 8,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 6200000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Unit lama sudah laku COD',
            'no_wa' => '081234567890',
            'status' => 'terjual',
            'sold_at' => $now->copy()->subDay(),
        ]);

        $oldPhotoPath = UploadedFile::fake()->image('old_zenbook.jpg')->store("listing_photos/{$soldListing->id}", 'public');
        ListingPhoto::create([
            'listing_id' => $soldListing->id,
            'path' => (string) $oldPhotoPath,
        ]);

        $oldInquiry = Inquiry::create([
            'listing_id' => $soldListing->id,
            'buyer_id' => $this->sellerB->id,
            'clicked_at' => $now->copy()->subDays(2),
        ]);

        $validPayload = [
            'judul' => 'Dell Latitude 7400 Pengganti',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'Latitude 7400',
            'prosesor' => 'Core i7-8665U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 5400000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Pengganti mulus baterai awet',
            'no_wa' => '081234567890',
            'photos' => [UploadedFile::fake()->image('latitude_baru.jpg')],
        ];

        // Pengguna lain ditolak (403)
        $this->actingAs($this->sellerB)
            ->post(route('seller.listings.replace', ['listing' => $soldListing->id]), $validPayload)
            ->assertStatus(403);

        $initialLapakCount = Lapak::count();
        $initialTxCount = Transaction::count();

        // Pemilik berhasil mengganti laptop
        $response = $this->actingAs($this->sellerA)
            ->post(route('seller.listings.replace', ['listing' => $soldListing->id]), $validPayload);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $lapak->refresh();
        $this->assertSame($initialLapakCount, Lapak::count());
        $this->assertSame($initialTxCount, Transaction::count());
        $this->assertSame(40000, $lapak->harga_saat_beli);
        $this->assertSame(90, $lapak->durasi_hari);
        $this->assertTrue($lapak->expires_at->equalTo($expectedExpiresAt));

        // Listing lama, foto lama, dan inquiry lama tetap utuh
        $this->assertDatabaseHas('listings', [
            'id' => $soldListing->id,
            'status' => 'terjual',
        ]);
        Storage::disk('public')->assertExists((string) $oldPhotoPath);
        $this->assertDatabaseHas('inquiries', [
            'id' => $oldInquiry->id,
            'listing_id' => $soldListing->id,
        ]);

        // Skenario penolakan ketika terdapat listing tersembunyi pada lapak (meskipun status lapak masih aktif / inkonsisten)
        $lapakWithHidden = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now,
            'started_at' => $now,
            'expires_at' => $now->copy()->addDays(30),
        ]);
        $hiddenListing = Listing::create([
            'lapak_id' => $lapakWithHidden->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Laptop Sedang Tersembunyi',
            'model' => 'Ideapad 3',
            'prosesor' => 'Ryzen 3',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 3500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Sedang di-hide',
            'no_wa' => '081234567890',
            'status' => 'tersembunyi',
        ]);
        $soldAfterHidden = Listing::create([
            'lapak_id' => $lapakWithHidden->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Riwayat Terjual di Lapak Sama',
            'model' => 'Ideapad 3',
            'prosesor' => 'Ryzen 3',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 3500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Riwayat',
            'no_wa' => '081234567890',
            'status' => 'terjual',
            'sold_at' => $now,
        ]);

        // Baik mengirim ke listing tersembunyi maupun ke listing terjual pada lapak yang masih punya listing tersembunyi WAJIB ditolak
        $this->actingAs($this->sellerA)
            ->post(route('seller.listings.replace', ['listing' => $hiddenListing->id]), [
                ...$validPayload,
                'photos' => [UploadedFile::fake()->image('try1.jpg')],
            ])
            ->assertStatus(403);

        $this->actingAs($this->sellerA)
            ->post(route('seller.listings.replace', ['listing' => $soldAfterHidden->id]), [
                ...$validPayload,
                'photos' => [UploadedFile::fake()->image('try2.jpg')],
            ])
            ->assertStatus(403);

        // Skenario penolakan lapak habis, ditutup, dan tepat expired
        foreach ([
            ['status' => 'habis', 'expires_at' => $now->copy()->addDays(10)],
            ['status' => 'ditutup', 'expires_at' => $now->copy()->addDays(10)],
            ['status' => 'aktif', 'expires_at' => $now],
        ] as $case) {
            $invalidLapak = Lapak::create([
                'user_id' => $this->sellerA->id,
                'plan_id' => $this->plan->id,
                'status' => $case['status'],
                'harga_saat_beli' => 40000,
                'durasi_hari' => 90,
                'tc_accepted_at' => $now->copy()->subDays(90),
                'started_at' => $now->copy()->subDays(90),
                'expires_at' => $case['expires_at'],
            ]);

            $soldOnInvalid = Listing::create([
                'lapak_id' => $invalidLapak->id,
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'judul' => 'Laptop Terjual di Lapak Nonaktif',
                'model' => 'X280',
                'prosesor' => 'Core i5',
                'ram_gb' => 8,
                'penyimpanan' => '256GB SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'harga' => 3500000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Terjual',
                'no_wa' => '081234567890',
                'status' => 'terjual',
                'sold_at' => $now->copy()->subDay(),
            ]);

            $this->actingAs($this->sellerA)
                ->post(route('seller.listings.replace', ['listing' => $soldOnInvalid->id]), [
                    ...$validPayload,
                    'photos' => [UploadedFile::fake()->image('try3.jpg')],
                ])
                ->assertStatus(403);
        }
    }
}
