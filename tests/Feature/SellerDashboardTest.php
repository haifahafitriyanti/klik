<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\Plan;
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
}
