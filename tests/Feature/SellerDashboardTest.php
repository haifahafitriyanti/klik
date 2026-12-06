<?php

namespace Tests\Feature;

use App\Enums\ModerationReason;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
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

    /**
     * Phase 1.2 (Skenario 1-9 & 17): Matriks otorisasi updateListing berdasarkan akun, kepemilikan,
     * hak admin, serta seluruh kombinasi status listing dan lapak.
     */
    public function test_update_listing_enforces_complete_authorization_and_state_matrix(): void
    {
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $basePayload = [
            'judul' => 'ThinkPad T480 Spesifikasi Diperbarui',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'T480',
            'prosesor' => 'Core i5-8350U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'berat_kg' => 1.65,
            'harga' => 4750000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Kondisi sangat terawat siap pakai kuliah.',
            'no_wa' => '081234567890',
        ];

        // 1. Pemilik berhasil mengedit listing aktif pada lapak aktif belum expired
        $activeLapak = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now,
            'started_at' => $now,
            'expires_at' => $now->copy()->addDays(30),
            'paused_at' => null,
        ]);

        $activeListing = Listing::create([
            'lapak_id' => $activeLapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ThinkPad T480 Awal',
            'model' => 'T480',
            'prosesor' => 'Core i5',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4200000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Deskripsi awal',
            'no_wa' => '081234567890',
            'status' => 'aktif',
        ]);

        $this->actingAs($this->sellerA)
            ->put(route('seller.listings.update', ['listing' => $activeListing->id]), $basePayload)
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('ThinkPad T480 Spesifikasi Diperbarui', $activeListing->fresh()->judul);
        $this->assertSame(4750000, $activeListing->fresh()->harga);

        // 8. Admin TIDAK otomatis dapat mengedit listing milik penjual lain
        $admin = User::factory()->admin()->verified()->create(['is_suspended' => false]);
        $this->assertFalse($admin->can('update', $activeListing));
        $this->actingAs($admin)
            ->put(route('seller.listings.update', ['listing' => $activeListing->id]), [
                ...$basePayload,
                'judul' => 'Coba Diedit Admin',
            ])
            ->assertStatus(403);
        $this->assertSame('ThinkPad T480 Spesifikasi Diperbarui', $activeListing->fresh()->judul);

        // 9. Pengguna belum disetujui (menunggu / ditolak) atau suspended ditolak oleh Policy & endpoint
        $pendingSeller = User::factory()->create(['status_verifikasi' => 'menunggu', 'is_suspended' => false]);
        $pendingLapak = Lapak::factory()->aktif()->create(['user_id' => $pendingSeller->id, 'plan_id' => $this->plan->id]);
        $pendingListing = Listing::factory()->aktif()->create([
            'lapak_id' => $pendingLapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
        ]);
        $this->assertFalse($pendingSeller->can('update', $pendingListing));
        $this->actingAs($pendingSeller)
            ->put(route('seller.listings.update', ['listing' => $pendingListing->id]), $basePayload)
            ->assertRedirect(route('verification.status'));

        $suspendedSeller = User::factory()->verified()->suspended()->create();
        $suspendedLapak = Lapak::factory()->aktif()->create(['user_id' => $suspendedSeller->id, 'plan_id' => $this->plan->id]);
        $suspendedListing = Listing::factory()->aktif()->create([
            'lapak_id' => $suspendedLapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
        ]);
        $this->assertFalse($suspendedSeller->can('update', $suspendedListing));

        // 3, 4, 5, 6, 17: Seluruh kombinasi tidak sah wajib ditolak (403)
        $forbiddenCombinations = [
            // 3. Listing terjual pada semua status lapak
            ['listing_status' => 'terjual', 'lapak_status' => 'aktif', 'expires_at' => $now->copy()->addDays(15), 'paused_at' => null],
            ['listing_status' => 'terjual', 'lapak_status' => 'jeda', 'expires_at' => $now->copy()->addDays(15), 'paused_at' => $now],
            ['listing_status' => 'terjual', 'lapak_status' => 'habis', 'expires_at' => $now->copy()->subDay(), 'paused_at' => null],
            ['listing_status' => 'terjual', 'lapak_status' => 'ditutup', 'expires_at' => $now->copy()->addDays(15), 'paused_at' => null],
            // 4. Listing kedaluwarsa pada semua status lapak
            ['listing_status' => 'kedaluwarsa', 'lapak_status' => 'aktif', 'expires_at' => $now->copy()->addDays(15), 'paused_at' => null],
            ['listing_status' => 'kedaluwarsa', 'lapak_status' => 'habis', 'expires_at' => $now->copy()->subDay(), 'paused_at' => null],
            ['listing_status' => 'kedaluwarsa', 'lapak_status' => 'ditutup', 'expires_at' => $now->copy()->addDays(15), 'paused_at' => null],
            // 5. Listing aktif pada lapak expired (tepat == now maupun sudah lewat)
            ['listing_status' => 'aktif', 'lapak_status' => 'aktif', 'expires_at' => $now, 'paused_at' => null],
            ['listing_status' => 'aktif', 'lapak_status' => 'aktif', 'expires_at' => $now->copy()->subMinute(), 'paused_at' => null],
            // 6. Lapak habis & ditutup dengan status listing aktif/tersembunyi
            ['listing_status' => 'aktif', 'lapak_status' => 'habis', 'expires_at' => $now->copy()->subDay(), 'paused_at' => null],
            ['listing_status' => 'tersembunyi', 'lapak_status' => 'habis', 'expires_at' => $now->copy()->subDay(), 'paused_at' => null],
            ['listing_status' => 'aktif', 'lapak_status' => 'ditutup', 'expires_at' => $now->copy()->addDays(10), 'paused_at' => null],
            ['listing_status' => 'tersembunyi', 'lapak_status' => 'ditutup', 'expires_at' => $now->copy()->addDays(10), 'paused_at' => null],
            // 17. Kombinasi inkonsisten: aktif+jeda, tersembunyi+aktif, jeda tanpa paused_at, aktif dengan paused_at
            ['listing_status' => 'aktif', 'lapak_status' => 'jeda', 'expires_at' => $now->copy()->addDays(10), 'paused_at' => $now],
            ['listing_status' => 'tersembunyi', 'lapak_status' => 'aktif', 'expires_at' => $now->copy()->addDays(10), 'paused_at' => null],
            ['listing_status' => 'tersembunyi', 'lapak_status' => 'jeda', 'expires_at' => $now->copy()->addDays(10), 'paused_at' => null],
            ['listing_status' => 'aktif', 'lapak_status' => 'aktif', 'expires_at' => $now->copy()->addDays(10), 'paused_at' => $now],
        ];

        foreach ($forbiddenCombinations as $case) {
            $lapakCase = Lapak::create([
                'user_id' => $this->sellerA->id,
                'plan_id' => $this->plan->id,
                'status' => $case['lapak_status'],
                'harga_saat_beli' => 40000,
                'durasi_hari' => 90,
                'tc_accepted_at' => $now->copy()->subDays(10),
                'started_at' => $now->copy()->subDays(10),
                'expires_at' => $case['expires_at'],
                'paused_at' => $case['paused_at'],
            ]);

            $listingCase = Listing::create([
                'lapak_id' => $lapakCase->id,
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'judul' => 'Judul Tidak Boleh Berubah',
                'model' => 'X280',
                'prosesor' => 'Core i5',
                'ram_gb' => 8,
                'penyimpanan' => '256GB SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'harga' => 3900000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Deskripsi asli',
                'no_wa' => '081234567890',
                'status' => $case['listing_status'],
                'sold_at' => $case['listing_status'] === 'terjual' ? $now->copy()->subHour() : null,
            ]);

            $this->actingAs($this->sellerA)
                ->put(route('seller.listings.update', ['listing' => $listingCase->id]), $basePayload)
                ->assertStatus(403);

            $this->assertSame('Judul Tidak Boleh Berubah', $listingCase->fresh()->judul);
        }
    }

    /**
     * Phase 1.2 (Skenario 2, 10-16, 18-23): Edit listing tersembunyi pada lapak jeda
     * (termasuk saat expires_at asli telah terlewat) serta proteksi mass assignment.
     */
    public function test_hidden_listing_on_paused_lapak_can_be_edited_without_self_restore_or_mass_assignment_leak(): void
    {
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $pausedAt = $now->copy()->subDays(5);
        // expires_at asli sudah terlewat 2 hari yang lalu selama lapak dibekukan (jeda)
        $originalExpiresAt = $now->copy()->subDays(2);
        $originalReminderSentAt = $now->copy()->subDays(6);

        $pausedLapak = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'jeda',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now->copy()->subDays(92),
            'started_at' => $now->copy()->subDays(92),
            'expires_at' => $originalExpiresAt,
            'paused_at' => $pausedAt,
            'reminder_sent_at' => $originalReminderSentAt,
        ]);

        $otherLapak = Lapak::create([
            'user_id' => $this->sellerB->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now,
            'started_at' => $now,
            'expires_at' => $now->copy()->addDays(60),
        ]);

        $transaction = new Transaction([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'lapak_id' => $pausedLapak->id,
            'order_id' => 'KLIK-261203-JEDA1',
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'expires_at' => $now->copy()->subDays(92)->addMinutes(30),
            'tc_accepted_at' => $now->copy()->subDays(92),
            'paid_at' => $now->copy()->subDays(92),
        ]);
        $transaction->status = 'paid';
        $transaction->save();

        $hiddenListing = Listing::create([
            'lapak_id' => $pausedLapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Judul Bermasalah Sebelum Perbaikan',
            'model' => 'Ideapad Gaming 3',
            'prosesor' => 'Ryzen 5 5600H',
            'ram_gb' => 8,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => true,
            'tipe_2in1' => false,
            'harga' => 1, // M5 placeholder sebelum diperbaiki penjual
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Deskripsi sebelum diperbaiki',
            'no_wa' => '081234567890',
            'status' => 'tersembunyi',
            'sold_at' => null,
        ]);

        // Kirim perbaikan spesifikasi SEKALIGUS payload berbahaya (mass assignment attempt #18-#23)
        $response = $this->actingAs($this->sellerA)
            ->put(route('seller.listings.update', ['listing' => $hiddenListing->id]), [
                'judul' => 'Lenovo Ideapad Gaming 3 RTX 3050 Mulus',
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'model' => 'Ideapad Gaming 3',
                'prosesor' => 'Ryzen 5 5600H',
                'ram_gb' => 16,
                'penyimpanan' => '512GB NVMe SSD',
                'gpu_dedicated' => true,
                'tipe_2in1' => false,
                'berat_kg' => 2.25,
                'harga' => 8500000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Spesifikasi dan harga wajar sudah diperbaiki sesuai arahan moderasi.',
                'no_wa' => '081298765432',
                // Percobaan manipulasi atribut terlarang:
                'status' => 'aktif',
                'lapak_id' => $otherLapak->id,
                'user_id' => $this->sellerB->id,
                'active_lapak_id' => $pausedLapak->id,
                'sold_at' => $now->toDateTimeString(),
                'expires_at' => $now->copy()->addYear()->toDateTimeString(),
                'paused_at' => null,
                'reminder_sent_at' => null,
                'harga_saat_beli' => 1000,
                'durasi_hari' => 365,
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $hiddenListing->refresh();
        $pausedLapak->refresh();
        $transaction->refresh();

        // Atribut spesifikasi sah berubah
        $this->assertSame('Lenovo Ideapad Gaming 3 RTX 3050 Mulus', $hiddenListing->judul);
        $this->assertSame(8500000, $hiddenListing->harga);
        $this->assertSame(16, $hiddenListing->ram_gb);

        // Seluruh atribut sensitif / moderasi / masa sewa TETAP UTUH (Skenario 10-13, 18-23)
        $this->assertSame('tersembunyi', $hiddenListing->status);
        $this->assertSame($pausedLapak->id, $hiddenListing->lapak_id);
        $this->assertNull($hiddenListing->sold_at);
        $this->assertSame('jeda', $pausedLapak->status);
        $this->assertSame($this->sellerA->id, $pausedLapak->user_id);
        $this->assertNotNull($pausedLapak->paused_at);
        $this->assertTrue($pausedLapak->paused_at->equalTo($pausedAt));
        $this->assertTrue($pausedLapak->expires_at->equalTo($originalExpiresAt));
        $this->assertNotNull($pausedLapak->reminder_sent_at);
        $this->assertTrue($pausedLapak->reminder_sent_at->equalTo($originalReminderSentAt));
        $this->assertSame(40000, $pausedLapak->harga_saat_beli);
        $this->assertSame(90, $pausedLapak->durasi_hari);
        $this->assertSame('paid', $transaction->status);

        // Skenario 15 & 16: Listing tersembunyi tetap TIDAK tampil di katalog publik & TIDAK bisa dikontak WA
        $this->get(route('catalog.index'))
            ->assertOk()
            ->assertDontSee('Lenovo Ideapad Gaming 3 RTX 3050 Mulus');

        $this->get(route('catalog.show', ['listing' => $hiddenListing->id]))
            ->assertNotFound();

        $this->actingAs($this->sellerB)
            ->post(route('catalog.contact', ['listing' => $hiddenListing->id]))
            ->assertNotFound();

        $this->assertDatabaseCount('inquiries', 0);
    }

    /**
     * Phase 1.2 (Skenario 24-28): Keamanan penggantian foto, proteksi foto milik listing lain,
     * kegagalan validasi tidak menghapus foto lama, rollback DB membersihkan foto baru tanpa menghapus foto lama,
     * dan berkas yang masih direferensikan database tidak terhapus.
     */
    public function test_update_listing_photo_replacement_isolation_and_rollback_safety(): void
    {
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $lapakA = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now,
            'started_at' => $now,
            'expires_at' => $now->copy()->addDays(45),
        ]);

        $listingA = Listing::create([
            'lapak_id' => $lapakA->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ThinkPad X1 Carbon Gen 8',
            'model' => 'X1 Carbon',
            'prosesor' => 'Core i7-10510U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 8900000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Kondisi istimewa ringan.',
            'no_wa' => '081234567890',
            'status' => 'aktif',
        ]);

        $oldPathA1 = (string) UploadedFile::fake()->image('old_a1.jpg')->store("listing_photos/{$listingA->id}", 'public');
        $oldPathShared = (string) UploadedFile::fake()->image('shared_ref.jpg')->store("listing_photos/{$listingA->id}", 'public');

        $photoA1 = ListingPhoto::create(['listing_id' => $listingA->id, 'path' => $oldPathA1]);
        $photoAShared = ListingPhoto::create(['listing_id' => $listingA->id, 'path' => $oldPathShared]);

        // Buat listing lain (milik Seller B) yang memiliki foto sendiri + 1 referensi ke path bersama untuk uji Skenario 25 & 28
        $lapakB = Lapak::create([
            'user_id' => $this->sellerB->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now,
            'started_at' => $now,
            'expires_at' => $now->copy()->addDays(45),
        ]);
        $listingB = Listing::create([
            'lapak_id' => $lapakB->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'MacBook Pro Milik Seller B',
            'model' => 'A2338',
            'prosesor' => 'Apple M1',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 11500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Milik Seller B.',
            'no_wa' => '081299998888',
            'status' => 'aktif',
        ]);
        $foreignPathB = (string) UploadedFile::fake()->image('foreign_b.jpg')->store("listing_photos/{$listingB->id}", 'public');
        $foreignPhotoB = ListingPhoto::create(['listing_id' => $listingB->id, 'path' => $foreignPathB]);
        ListingPhoto::create(['listing_id' => $listingB->id, 'path' => $oldPathShared]);

        $validSpecPayload = [
            'judul' => 'ThinkPad X1 Carbon Gen 8 Updated',
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'model' => 'X1 Carbon',
            'prosesor' => 'Core i7-10510U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 8800000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Kondisi istimewa ringan siap COD.',
            'no_wa' => '081234567890',
        ];

        // Skenario 26: Kegagalan validasi TIDAK menghapus foto lama
        $this->actingAs($this->sellerA)
            ->from(route('dashboard'))
            ->put(route('seller.listings.update', ['listing' => $listingA->id]), [
                ...$validSpecPayload,
                'judul' => 'Abc', // gagal min:5
                'photos' => [UploadedFile::fake()->image('should_not_apply.jpg')],
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('judul');

        $this->assertDatabaseHas('listing_photos', ['id' => $photoA1->id]);
        Storage::disk('public')->assertExists($oldPathA1);

        // Skenario 25: Foto milik listing lain TIDAK dapat dihapus melalui manipulasi remove_photo_ids
        $this->actingAs($this->sellerA)
            ->from(route('dashboard'))
            ->put(route('seller.listings.update', ['listing' => $listingA->id]), [
                ...$validSpecPayload,
                'remove_photo_ids' => [$foreignPhotoB->id],
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('remove_photo_ids');

        $this->assertDatabaseHas('listing_photos', ['id' => $foreignPhotoB->id]);
        Storage::disk('public')->assertExists($foreignPathB);

        // Skenario 27: Rollback database membersihkan berkas foto baru tanpa menghapus foto lama
        $filesBeforeRollback = Storage::disk('public')->allFiles("listing_photos/{$listingA->id}");
        Event::listen('eloquent.creating: '.ListingPhoto::class, function (): void {
            throw new RuntimeException('Simulasi kegagalan DB saat insert foto baru');
        });

        try {
            $this->actingAs($this->sellerA)
                ->put(route('seller.listings.update', ['listing' => $listingA->id]), [
                    ...$validSpecPayload,
                    'judul' => 'Judul Harus Ikut Rollback',
                    'photos' => [UploadedFile::fake()->image('orphan_candidate.jpg')],
                ]);
        } finally {
            Event::forget('eloquent.creating: '.ListingPhoto::class);
        }

        // Pastikan judul tidak berubah, foto lama tetap ada di DB & disk, dan tidak ada file baru orphan tertinggal
        $this->assertSame('ThinkPad X1 Carbon Gen 8', $listingA->fresh()->judul);
        $this->assertDatabaseHas('listing_photos', ['id' => $photoA1->id]);
        $this->assertDatabaseHas('listing_photos', ['id' => $photoAShared->id]);
        Storage::disk('public')->assertExists($oldPathA1);
        Storage::disk('public')->assertExists($oldPathShared);
        $this->assertSame($filesBeforeRollback, Storage::disk('public')->allFiles("listing_photos/{$listingA->id}"));

        // Skenario 24 & 28: Penggantian foto berhasil; foto lama tak ber-referensi dihapus,
        // sedangkan file yang masih direferensikan database ($oldPathShared) TETAP TERSEDIA
        $replaceResp = $this->actingAs($this->sellerA)
            ->put(route('seller.listings.update', ['listing' => $listingA->id]), [
                ...$validSpecPayload,
                'photos' => [UploadedFile::fake()->image('fresh_carbon.jpg')],
            ]);

        $replaceResp->assertRedirect();
        $replaceResp->assertSessionHas('success');

        $this->assertDatabaseMissing('listing_photos', ['id' => $photoA1->id]);
        $this->assertDatabaseMissing('listing_photos', ['id' => $photoAShared->id]);
        Storage::disk('public')->assertMissing($oldPathA1);
        // Skenario 28: $oldPathShared masih direferensikan oleh listingB -> TIDAK boleh terhapus
        Storage::disk('public')->assertExists($oldPathShared);
        Storage::disk('public')->assertExists($foreignPathB);

        $newPhotosA = ListingPhoto::query()->where('listing_id', $listingA->id)->get();
        $this->assertCount(1, $newPhotosA);
        Storage::disk('public')->assertExists($newPhotosA->first()->path);
        $this->assertNotNull($newPhotosA->first()->publicUrl());
    }

    /**
     * Phase 1.3 (Skenario 1-9): Dashboard Penjual menampilkan inquiries_count secara akurat,
     * melindungi identitas pembeli, mengisolasi antar-penjual, serta memisahkan histori klik saat ganti laptop.
     */
    public function test_dashboard_displays_inquiries_count_accurately_with_privacy_and_replacement_isolation(): void
    {
        $now = now()->startOfSecond();
        $this->travelTo($now);

        $buyerOne = User::factory()->verified()->create([
            'name' => 'Pembeli Rahasia Satu',
            'nim' => '2201092071',
            'email' => 'pembeli.rahasia.1@klik.test',
            'is_suspended' => false,
        ]);
        $buyerTwo = User::factory()->verified()->create([
            'name' => 'Pembeli Rahasia Dua',
            'nim' => '2201092072',
            'email' => 'pembeli.rahasia.2@klik.test',
            'is_suspended' => false,
        ]);
        $pendingUser = User::factory()->create([
            'status_verifikasi' => 'menunggu',
            'is_suspended' => false,
        ]);

        // Lapak & listing milik Seller A (awal: 0 klik)
        $lapakA = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now,
            'started_at' => $now,
            'expires_at' => $now->copy()->addDays(60),
        ]);

        $listingA = Listing::create([
            'lapak_id' => $lapakA->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ThinkPad T490 Milik Seller A',
            'model' => 'T490',
            'prosesor' => 'Core i5-8265U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 4800000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Laptop siap COD kampus PNP.',
            'no_wa' => '081234567890',
            'status' => 'aktif',
        ]);

        // Lapak & listing milik Seller B dengan 5 inquiry (tidak boleh bocor ke Dashboard Seller A)
        $lapakB = Lapak::create([
            'user_id' => $this->sellerB->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => $now,
            'started_at' => $now,
            'expires_at' => $now->copy()->addDays(60),
        ]);
        $listingB = Listing::create([
            'lapak_id' => $lapakB->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ASUS VivoBook Milik Seller B',
            'model' => 'A416',
            'prosesor' => 'Core i3',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 3600000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Milik Seller B.',
            'no_wa' => '081299998888',
            'status' => 'aktif',
        ]);
        for ($i = 0; $i < 5; $i++) {
            Inquiry::create([
                'listing_id' => $listingB->id,
                'buyer_id' => $buyerOne->id,
                'clicked_at' => $now,
            ]);
        }

        // Skenario 1, 2, 6: Tanpa inquiry pada listingA -> nilai 0, dan tidak memuat lapak/listing Seller B
        $this->actingAs($this->sellerA)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('ASUS VivoBook Milik Seller B')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->has('lapaks', 1)
                ->where('lapaks.0.id', $lapakA->id)
                ->where('lapaks.0.active_listing.id', $listingA->id)
                ->where('lapaks.0.active_listing.inquiries_count', 0)
                ->missing('lapaks.0.active_listing.inquiries')
            );

        // Skenario 5: Klik yang ditolak (guest, unverified, pemilik sendiri) TIDAK menambah inquiries_count
        auth()->guard('web')->logout();
        $this->post(route('catalog.contact', $listingA->id))->assertRedirect(route('login'));
        $this->actingAs($pendingUser)->post(route('catalog.contact', $listingA->id))->assertRedirect(route('verification.status'));
        $this->actingAs($this->sellerA)->post(route('catalog.contact', $listingA->id))->assertForbidden();

        // Skenario 3 & 4: Klik WhatsApp valid meningkatkan jumlah klik (termasuk klik berulang pembeli yang sama: 2x buyerOne + 1x buyerTwo = 3 klik)
        $this->actingAs($buyerOne)->post(route('catalog.contact', $listingA->id))->assertRedirect();
        $this->actingAs($buyerOne)->post(route('catalog.contact', $listingA->id))->assertRedirect();
        $this->actingAs($buyerTwo)->post(route('catalog.contact', $listingA->id))->assertRedirect();

        // Skenario 7: Props hanya berisi angka agregat inquiries_count = 3, tanpa mengekspos nama/NIM/email/objek pembeli
        $dashboardAfterClicks = $this->actingAs($this->sellerA)->get(route('dashboard'));
        $dashboardAfterClicks->assertOk();
        $dashboardAfterClicks->assertDontSee('Pembeli Rahasia Satu');
        $dashboardAfterClicks->assertDontSee('Pembeli Rahasia Dua');
        $dashboardAfterClicks->assertDontSee('2201092071');
        $dashboardAfterClicks->assertDontSee('2201092072');
        $dashboardAfterClicks->assertDontSee('pembeli.rahasia.1@klik.test');
        $dashboardAfterClicks->assertInertia(fn (Assert $page) => $page
            ->where('lapaks.0.active_listing.inquiries_count', 3)
            ->missing('lapaks.0.active_listing.inquiries')
        );

        // Skenario 8 & 9: Tandai terjual lalu ganti laptop -> histori klik (3) tetap di listing lama, listing pengganti baru mulai dari 0
        $this->actingAs($this->sellerA)
            ->post(route('seller.listings.sold', ['listing' => $listingA->id]))
            ->assertRedirect();

        $this->actingAs($this->sellerA)
            ->post(route('seller.listings.replace', ['listing' => $listingA->id]), [
                'judul' => 'Lenovo Legion Pengganti Baru',
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'model' => 'Legion 5',
                'prosesor' => 'Ryzen 7 5800H',
                'ram_gb' => 16,
                'penyimpanan' => '512GB NVMe',
                'gpu_dedicated' => true,
                'tipe_2in1' => false,
                'harga' => 9500000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Laptop pengganti siap pakai.',
                'no_wa' => '081234567890',
                'photos' => [UploadedFile::fake()->image('legion_replacement.jpg')],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($this->sellerA)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapaks.0.active_listing.judul', 'Lenovo Legion Pengganti Baru')
                ->where('lapaks.0.active_listing.inquiries_count', 0)
                ->missing('lapaks.0.active_listing.inquiries')
                ->has('lapaks.0.history_listings', 1)
                ->where('lapaks.0.history_listings.0.id', $listingA->id)
                ->where('lapaks.0.history_listings.0.inquiries_count', 3)
                ->missing('lapaks.0.history_listings.0.inquiries')
            );
    }

    /**
     * Phase 1.3: Agregasi withCount('inquiries') pada Dashboard Penjual bebas dari N+1 query.
     */
    public function test_dashboard_inquiries_count_avoids_n_plus_one_queries(): void
    {
        $now = now()->startOfSecond();
        $buyer = User::factory()->verified()->create(['is_suspended' => false]);

        $lapak1 = Lapak::factory()->aktif()->create(['user_id' => $this->sellerA->id, 'plan_id' => $this->plan->id]);
        $l1 = Listing::factory()->aktif()->create([
            'lapak_id' => $lapak1->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
        ]);
        Inquiry::create(['listing_id' => $l1->id, 'buyer_id' => $buyer->id, 'clicked_at' => $now]);

        // Warm cache lock ProcessTimeEventsOnDashboard agar pengukuran murni membandingkan query dashboard
        $this->actingAs($this->sellerA)->get(route('dashboard'))->assertOk();

        // Ukur jumlah query saat 1 lapak & 1 listing
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->sellerA)->get(route('dashboard'))->assertOk();
        $queriesWithOneListing = count(DB::getQueryLog());

        // Tambah 2 lapak baru dengan total 5 listing tambahan & banyak inquiry
        for ($k = 0; $k < 2; $k++) {
            $extraLapak = Lapak::factory()->aktif()->create(['user_id' => $this->sellerA->id, 'plan_id' => $this->plan->id]);
            $soldHist = Listing::factory()->terjual()->create([
                'lapak_id' => $extraLapak->id,
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
            ]);
            $activeCur = Listing::factory()->aktif()->create([
                'lapak_id' => $extraLapak->id,
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
            ]);

            for ($c = 0; $c < 3; $c++) {
                Inquiry::create(['listing_id' => $soldHist->id, 'buyer_id' => $buyer->id, 'clicked_at' => $now]);
                Inquiry::create(['listing_id' => $activeCur->id, 'buyer_id' => $buyer->id, 'clicked_at' => $now]);
            }
        }

        DB::flushQueryLog();
        $this->get(route('dashboard'))->assertOk();
        $queriesWithSixListings = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Jumlah query harus identik (konstan, tidak bertambah seiring bertambahnya listing/inquiry)
        $this->assertSame($queriesWithOneListing, $queriesWithSixListings);
    }

    /**
     * Phase 4.2: Siklus lengkap Dashboard Penjual saat listing disembunyikan admin hingga dipulihkan:
     * - Listing tersembunyi tampil di hidden_listing (bukan duplikat di history_listings), histori terjual lama utuh
     * - Sisa sewa dibekukan presisi detik (expires_at - paused_at) sebelum maupun sesudah lewat expires_at asli
     * - Alasan moderasi tampil sebagai teks bersih tanpa membocorkan identitas admin/response_deadline atau ke penjual lain
     * - Edit spesifikasi berhasil tanpa self-restore; terjual/ganti ditolak; katalog publik 404; scheduler skip jeda
     * - Setelah restore, listing kembali aktif dengan spesifikasi baru, expiry final bergeser, dan sisa sewa berjalan kembali
     */
    public function test_seller_dashboard_displays_moderation_state_freezes_rental_across_expiry_and_resumes_after_restore(): void
    {
        $hideMoment = Carbon::parse('2026-12-01 09:00:00');
        $this->travelTo($hideMoment);

        $admin = User::factory()->admin()->verified()->create([
            'name' => 'Admin Moderasi Rahasia',
            'nim' => '2101098801',
            'is_suspended' => false,
        ]);

        // Sisa sewa tepat 4 hari + 6 jam = 367.200 detik (pembulatan intdiv 86.400 = 4 hari penuh)
        $originalExpiresAt = Carbon::parse('2026-12-05 15:00:00');
        $lapakA = Lapak::create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 30,
            'tc_accepted_at' => Carbon::parse('2026-11-05 15:00:00'),
            'started_at' => Carbon::parse('2026-11-05 15:00:00'),
            'expires_at' => $originalExpiresAt,
            'paused_at' => null,
        ]);

        $previousSoldListing = Listing::create([
            'lapak_id' => $lapakA->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ThinkPad T470 Riwayat Terjual',
            'model' => 'T470',
            'prosesor' => 'Core i5-7200U',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 3100000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Sudah terjual sebelumnya.',
            'no_wa' => '081234567890',
            'status' => 'terjual',
            'sold_at' => Carbon::parse('2026-11-20 10:00:00'),
        ]);

        $targetListing = Listing::create([
            'lapak_id' => $lapakA->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Lenovo ThinkPad T14 Spek Keliru',
            'model' => 'T14 Gen 1',
            'prosesor' => 'Core i5-10210U',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 5500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Tertulis RAM 16GB padahal foto 8GB.',
            'no_wa' => '081234567890',
            'status' => 'aktif',
        ]);

        $photoPath = (string) UploadedFile::fake()->image('t14.jpg')->store("listing_photos/{$targetListing->id}", 'public');
        ListingPhoto::create(['listing_id' => $targetListing->id, 'path' => $photoPath]);

        Inquiry::create(['listing_id' => $previousSoldListing->id, 'buyer_id' => $this->sellerB->id, 'clicked_at' => $hideMoment->copy()->subDays(12)]);
        Inquiry::create(['listing_id' => $targetListing->id, 'buyer_id' => $this->sellerB->id, 'clicked_at' => $hideMoment->copy()->subHour()]);
        Inquiry::create(['listing_id' => $targetListing->id, 'buyer_id' => $this->sellerB->id, 'clicked_at' => $hideMoment->copy()->subMinutes(20)]);

        // Listing tersembunyi milik Seller B dengan alasan berbeda (tidak boleh bocor ke Seller A)
        $lapakB = Lapak::factory()->aktif()->create([
            'user_id' => $this->sellerB->id,
            'plan_id' => $this->plan->id,
            'expires_at' => Carbon::parse('2026-12-20 09:00:00'),
            'paused_at' => null,
        ]);
        $listingB = Listing::factory()->aktif()->create([
            'lapak_id' => $lapakB->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'Laptop Rahasia Milik Seller B',
        ]);

        $moderationService = app(ModerationService::class);
        $moderationService->hide($admin, $listingB, ModerationReason::SuspectedIllegalGoods, 'Catatan khusus Seller B.');

        // 1. Admin menyembunyikan listing Seller A dengan kode M2 + catatan ber-tag HTML
        $openAction = $moderationService->hide(
            $admin,
            $targetListing,
            ModerationReason::MisleadingSpecOrCondition,
            'RAM pada foto tertulis <b>8GB</b> <script>alert(1)</script> mohon sesuaikan.'
        );

        $expectedFrozenSeconds = (4 * 86400) + (6 * 3600); // 367.200 detik

        // 2. Periksa props saat masih sebelum expires_at asli (+2 hari -> 2026-12-03 12:00:00)
        $this->travelTo(Carbon::parse('2026-12-03 12:00:00'));

        $beforeExpiryResp = $this->actingAs($this->sellerA)->get(route('dashboard'));
        $beforeExpiryResp->assertOk();
        $beforeExpiryResp->assertDontSee('Laptop Rahasia Milik Seller B');
        $beforeExpiryResp->assertDontSee('Catatan khusus Seller B');
        $beforeExpiryResp->assertDontSee('Admin Moderasi Rahasia');
        $beforeExpiryResp->assertDontSee('2101098801');

        $beforeExpiryResp->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('lapaks', 1)
            ->where('lapaks.0.id', $lapakA->id)
            ->where('lapaks.0.status', 'jeda')
            ->where('lapaks.0.is_paused', true)
            ->where('lapaks.0.has_valid_pause', true)
            ->where('lapaks.0.is_expired', false)
            ->where('lapaks.0.sisa_detik', $expectedFrozenSeconds)
            ->where('lapaks.0.sisa_hari', 4)
            ->where('lapaks.0.can_replace', false)
            ->where('lapaks.0.active_listing', null)
            ->where('lapaks.0.hidden_listing.id', $targetListing->id)
            ->where('lapaks.0.hidden_listing.status', 'tersembunyi')
            ->where('lapaks.0.hidden_listing.inquiries_count', 2)
            ->where('lapaks.0.hidden_listing.can_edit', true)
            ->where('lapaks.0.hidden_listing.can_mark_sold', false)
            ->where('lapaks.0.hidden_listing.moderation.has_valid_open_action', true)
            ->where('lapaks.0.hidden_listing.moderation.kode_alasan', 'M2')
            ->where('lapaks.0.hidden_listing.moderation.label_alasan', 'Spesifikasi atau kondisi menyesatkan')
            ->where('lapaks.0.hidden_listing.moderation.alasan', 'Spesifikasi atau kondisi menyesatkan. Catatan: RAM pada foto tertulis 8GB alert(1) mohon sesuaikan.')
            ->where('lapaks.0.hidden_listing.moderation.hidden_at_formatted', '01 Desember 2026, 09:00 WIB')
            ->missing('lapaks.0.hidden_listing.moderation.admin_id')
            ->missing('lapaks.0.hidden_listing.moderation.response_deadline')
            ->has('lapaks.0.history_listings', 1)
            ->where('lapaks.0.history_listings.0.id', $previousSoldListing->id)
            ->where('lapaks.0.history_listings.0.inquiries_count', 1)
            ->where('auth.unread_notifications_count', 1)
        );

        // 3. Majukan ke 2026-12-11 09:00:00 (+10 hari sejak hide, 6 hari melewati expires_at asli!) + jalankan scheduler
        $restoreMoment = Carbon::parse('2026-12-11 09:00:00');
        $this->travelTo($restoreMoment);
        $this->artisan('klik:proses-waktu')->assertSuccessful();

        // Sisa sewa tetap beku persis 367.200 detik (4 hari), bukan habis!
        $this->actingAs($this->sellerA)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapaks.0.status', 'jeda')
                ->where('lapaks.0.is_expired', false)
                ->where('lapaks.0.sisa_detik', $expectedFrozenSeconds)
                ->where('lapaks.0.sisa_hari', 4)
                ->where('lapaks.0.hidden_listing.can_edit', true)
            );

        // 4. Penjual memperbaiki spesifikasi listing tersembunyi tanpa mengaktifkan sendiri; terjual & ganti laptop ditolak
        $this->actingAs($this->sellerA)
            ->from(route('dashboard'))
            ->put(route('seller.listings.update', ['listing' => $targetListing->id]), [
                'judul' => 'Lenovo ThinkPad T14 RAM 8GB Sesuai Foto',
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'model' => 'T14 Gen 1',
                'prosesor' => 'Core i5-10210U',
                'ram_gb' => 8,
                'penyimpanan' => '512GB SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'harga' => 5200000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Kapasitas RAM telah diperbaiki menjadi 8GB sesuai foto unit.',
                'no_wa' => '081234567890',
                'status' => 'aktif',
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->actingAs($this->sellerA)
            ->post(route('seller.listings.sold', ['listing' => $targetListing->id]))
            ->assertForbidden();
        $this->actingAs($this->sellerA)
            ->post(route('seller.listings.replace', ['listing' => $previousSoldListing->id]), [])
            ->assertForbidden();

        // Listing masih tersembunyi di publik & WA 404 sebelum admin melakukan restore
        $this->get(route('catalog.show', $targetListing))->assertNotFound();
        $this->actingAs($this->sellerB)->post(route('catalog.contact', $targetListing))->assertNotFound();

        // 5. Admin melakukan restore pada 2026-12-11 09:00:00 -> expires_at bergeser +10 hari menjadi 2026-12-15 15:00:00
        $moderationService->restore($admin, $targetListing->fresh(), $openAction->id);

        $this->actingAs($this->sellerA)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapaks.0.status', 'aktif')
                ->where('lapaks.0.is_paused', false)
                ->where('lapaks.0.is_expired', false)
                ->where('lapaks.0.sisa_detik', $expectedFrozenSeconds)
                ->where('lapaks.0.sisa_hari', 4)
                ->where('lapaks.0.expires_at', Carbon::parse('2026-12-15 15:00:00')->toISOString())
                ->where('lapaks.0.hidden_listing', null)
                ->where('lapaks.0.active_listing.id', $targetListing->id)
                ->where('lapaks.0.active_listing.judul', 'Lenovo ThinkPad T14 RAM 8GB Sesuai Foto')
                ->where('lapaks.0.active_listing.ram_gb', 8)
                ->where('lapaks.0.active_listing.inquiries_count', 2)
                ->where('lapaks.0.active_listing.can_edit', true)
                ->where('lapaks.0.active_listing.can_mark_sold', true)
                ->has('lapaks.0.history_listings', 1)
                ->where('auth.unread_notifications_count', 2)
            );

        $this->assertSame(
            2,
            Notification::where('user_id', $this->sellerA->id)
                ->whereIn('tipe', [NotificationService::TYPE_LISTING_HIDDEN, NotificationService::TYPE_LISTING_RESTORED])
                ->count()
        );

        // 6. Majukan waktu +1 hari 6 jam setelah restore (2026-12-12 15:00:00) -> sisa masa sewa kembali berjalan normal (sisa 3 hari)
        $this->travelTo(Carbon::parse('2026-12-12 15:00:00'));

        $this->actingAs($this->sellerA)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapaks.0.status', 'aktif')
                ->where('lapaks.0.sisa_detik', 3 * 86400)
                ->where('lapaks.0.sisa_hari', 3)
            );
    }

    /**
     * Phase 4.2: Fallback aman saat tidak ada atau lebih dari satu ModerationAction terbuka,
     * anomali paused_at tidak menghasilkan nilai negatif atau aksi ilegal, serta bebas N+1 query.
     */
    public function test_seller_dashboard_handles_ambiguous_actions_and_invalid_pause_safely_without_n_plus_one(): void
    {
        $now = Carbon::parse('2026-12-06 10:00:00');
        $this->travelTo($now);

        $admin = User::factory()->admin()->verified()->create(['is_suspended' => false]);

        // Kasus 1: Lapak jeda valid tetapi tanpa ModerationAction terbuka -> fallback netral tanpa mengarang alasan
        $lapakNoAction = Lapak::factory()->create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'jeda',
            'started_at' => $now->copy()->subDays(5),
            'paused_at' => $now->copy()->subDay(),
            'expires_at' => $now->copy()->addDays(10),
        ]);
        $listingNoAction = Listing::factory()->create([
            'lapak_id' => $lapakNoAction->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'status' => 'tersembunyi',
        ]);

        // Kasus 2: Lapak jeda dengan > 1 ModerationAction terbuka (ambigu) -> fallback netral tanpa mengarang alasan
        $lapakAmbiguous = Lapak::factory()->create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'jeda',
            'started_at' => $now->copy()->subDays(5),
            'paused_at' => $now->copy()->subDay(),
            'expires_at' => $now->copy()->addDays(10),
        ]);
        $listingAmbiguous = Listing::factory()->create([
            'lapak_id' => $lapakAmbiguous->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'status' => 'tersembunyi',
        ]);
        ModerationAction::factory()->count(2)->create([
            'listing_id' => $listingAmbiguous->id,
            'admin_id' => $admin->id,
            'kode_alasan' => 'M1',
            'status' => 'menunggu',
        ]);

        // Kasus 3: Anomali paused_at (paused_at >= expires_at maupun paused_at null) -> sisa_detik >= 0, tidak expired, can_edit false
        $lapakInvalidPause = Lapak::factory()->create([
            'user_id' => $this->sellerA->id,
            'plan_id' => $this->plan->id,
            'status' => 'jeda',
            'started_at' => $now->copy()->subDays(20),
            'paused_at' => $now->copy()->subDay(),
            'expires_at' => $now->copy()->subDays(2), // paused_at melewati expires_at -> tidak valid
        ]);
        $listingInvalidPause = Listing::factory()->create([
            'lapak_id' => $lapakInvalidPause->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'status' => 'tersembunyi',
        ]);

        $response = $this->actingAs($this->sellerA)->get(route('dashboard'));
        $response->assertOk();

        $lapakProps = collect($response->viewData('page')['props']['lapaks'])->keyBy('id');

        // Verifikasi Kasus 1 (0 action terbuka)
        $this->assertFalse($lapakProps[$lapakNoAction->id]['hidden_listing']['moderation']['has_valid_open_action']);
        $this->assertNull($lapakProps[$lapakNoAction->id]['hidden_listing']['moderation']['kode_alasan']);
        $this->assertNull($lapakProps[$lapakNoAction->id]['hidden_listing']['moderation']['alasan']);
        $this->assertSame($listingNoAction->id, $lapakProps[$lapakNoAction->id]['hidden_listing']['id']);

        // Verifikasi Kasus 2 (> 1 action terbuka ambigu)
        $this->assertFalse($lapakProps[$lapakAmbiguous->id]['hidden_listing']['moderation']['has_valid_open_action']);
        $this->assertNull($lapakProps[$lapakAmbiguous->id]['hidden_listing']['moderation']['kode_alasan']);
        $this->assertNull($lapakProps[$lapakAmbiguous->id]['hidden_listing']['moderation']['alasan']);

        // Verifikasi Kasus 3 (invalid pause: tidak negatif, bukan Masa Sewa Habis, tidak menawarkan aksi edit/sold/replace ilegal)
        $this->assertFalse($lapakProps[$lapakInvalidPause->id]['has_valid_pause']);
        $this->assertFalse($lapakProps[$lapakInvalidPause->id]['is_expired']);
        $this->assertSame(0, $lapakProps[$lapakInvalidPause->id]['sisa_detik']);
        $this->assertSame(0, $lapakProps[$lapakInvalidPause->id]['sisa_hari']);
        $this->assertFalse($lapakProps[$lapakInvalidPause->id]['can_replace']);
        $this->assertFalse($lapakProps[$lapakInvalidPause->id]['hidden_listing']['can_edit']);
        $this->assertFalse($lapakProps[$lapakInvalidPause->id]['hidden_listing']['can_mark_sold']);
        $this->assertSame($listingInvalidPause->id, $lapakProps[$lapakInvalidPause->id]['hidden_listing']['id']);

        // Verifikasi query count konstan (bebas N+1) saat jumlah lapak jeda bertambah
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->sellerA)->get(route('dashboard'))->assertOk();
        $queriesBeforeExtra = count(DB::getQueryLog());

        for ($i = 0; $i < 4; $i++) {
            $extraPausedLapak = Lapak::factory()->create([
                'user_id' => $this->sellerA->id,
                'plan_id' => $this->plan->id,
                'status' => 'jeda',
                'started_at' => $now->copy()->subDays(10),
                'paused_at' => $now->copy()->subHours(3),
                'expires_at' => $now->copy()->addDays(15),
            ]);
            $extraHidden = Listing::factory()->create([
                'lapak_id' => $extraPausedLapak->id,
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'status' => 'tersembunyi',
            ]);
            ModerationAction::factory()->create([
                'listing_id' => $extraHidden->id,
                'admin_id' => $admin->id,
                'kode_alasan' => 'M4',
                'status' => 'menunggu',
            ]);
        }

        DB::flushQueryLog();
        $this->actingAs($this->sellerA)->get(route('dashboard'))->assertOk();
        $queriesAfterExtra = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($queriesBeforeExtra, $queriesAfterExtra);
    }
}
