<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $regularUser;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'status_verifikasi' => 'disetujui',
        ]);

        $this->regularUser = User::factory()->create([
            'role' => 'user',
            'status_verifikasi' => 'disetujui',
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
     * T-18: Non-admin mendapat 403 saat mengakses rute admin.
     */
    public function test_t18_non_admin_gets_403_on_all_admin_routes(): void
    {
        $this->actingAs($this->regularUser)->get(route('admin.transactions.index'))->assertStatus(403);
        $this->actingAs($this->regularUser)->get(route('admin.plans.index'))->assertStatus(403);
        $this->actingAs($this->regularUser)->get(route('admin.categories_brands.index'))->assertStatus(403);
    }

    /**
     * FR-64: Admin melihat daftar transaksi dan filter perlu_tinjauan.
     */
    public function test_fr64_admin_can_view_transactions_and_filter_perlu_tinjauan(): void
    {
        // Transaksi normal
        Transaction::create([
            'order_id' => 'KLIK-ORD-NORMAL',
            'user_id' => $this->regularUser->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'status' => 'paid',
            'expires_at' => now()->addMinutes(30),
            'tc_accepted_at' => now(),
            'perlu_tinjauan' => false,
        ]);

        // Transaksi yang perlu tinjauan (misal terlambat bayar)
        $reviewTx = new Transaction([
            'order_id' => 'KLIK-ORD-REVIEW',
            'user_id' => $this->regularUser->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'gateway_status' => 'settlement',
            'expires_at' => now()->subMinutes(30),
            'tc_accepted_at' => now()->subHours(1),
            'review_reason' => 'Bayar saat lokal sudah expire',
        ]);
        $reviewTx->status = 'expire';
        $reviewTx->perlu_tinjauan = true;
        $reviewTx->save();

        // Akses index tanpa filter -> tampil 2 transaksi
        $response = $this->actingAs($this->admin)->get(route('admin.transactions.index'));
        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Transactions')
            ->has('transactions.data', 2)
            ->where('stats.total_perlu_tinjauan', 1)
        );

        // Akses dengan filter perlu_tinjauan=ya -> tampil 1 transaksi
        $filterRes = $this->actingAs($this->admin)->get(route('admin.transactions.index', ['perlu_tinjauan' => 'ya']));
        $filterRes->assertOk();
        $filterRes->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Transactions')
            ->has('transactions.data', 1)
            ->where('transactions.data.0.order_id', 'KLIK-ORD-REVIEW')
        );
    }

    /**
     * FR-63: Kelola paket sewa (nama, durasi, harga, aktif/nonaktif).
     * Perubahan tidak boleh memengaruhi transaksi atau lapak lama.
     */
    public function test_fr63_admin_can_update_plan_without_affecting_existing_lapak_or_transaction(): void
    {
        // Transaksi & lapak lama dengan harga Rp40.000
        $oldTx = Transaction::create([
            'order_id' => 'KLIK-ORD-OLD',
            'user_id' => $this->regularUser->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'status' => 'paid',
            'expires_at' => now()->addMinutes(30),
            'tc_accepted_at' => now(),
        ]);

        $oldLapak = Lapak::create([
            'user_id' => $this->regularUser->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'started_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        // Admin menaikkan harga paket menjadi Rp50.000 dan durasi 100 hari
        $response = $this->actingAs($this->admin)->put(route('admin.plans.update', ['plan' => $this->plan->id]), [
            'nama' => '3 Bulan Plus',
            'harga' => 50000,
            'durasi_hari' => 100,
            'is_active' => true,
        ]);

        $response->assertRedirect();
        $this->plan->refresh();
        $this->assertEquals(50000, $this->plan->harga);
        $this->assertEquals(100, $this->plan->durasi_hari);

        // Verifikasi transaksi dan lapak lama TIDAK terpengaruh nilainya
        $oldTx->refresh();
        $oldLapak->refresh();
        $this->assertEquals(40000, $oldTx->jumlah);
        $this->assertEquals(90, $oldTx->durasi_hari);
        $this->assertEquals(40000, $oldLapak->harga_saat_beli);
        $this->assertEquals(90, $oldLapak->durasi_hari);
    }

    /**
     * FR-65: Kategori dan Merek CRUD sederhana; menghapus yang sudah dipakai listing ditolak.
     */
    public function test_fr65_categories_and_brands_crud_and_delete_restriction(): void
    {
        // 1. Tambah kategori & merek baru
        $this->actingAs($this->admin)->post(route('admin.categories.store'), [
            'nama' => 'Gaming Berat',
            'prioritas' => 5,
            'kriteria' => 'RTX GPU',
        ])->assertRedirect();

        $category = Category::where('nama', 'Gaming Berat')->firstOrFail();

        $this->actingAs($this->admin)->post(route('admin.brands.store'), [
            'nama' => 'Razer',
        ])->assertRedirect();

        $brand = Brand::where('nama', 'Razer')->firstOrFail();

        // 2. Kategori dan merek kosong boleh dihapus
        $this->actingAs($this->admin)->delete(route('admin.categories.destroy', ['category' => $category->id]))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('categories', ['id' => $category->id]);

        // Buat kategori baru untuk dipakai listing
        $categoryUsed = Category::create([
            'nama' => 'Ultrabook',
            'prioritas' => 2,
            'kriteria' => 'Tipis dan ringan',
        ]);

        // 3. Pasang listing yang memakai categoryUsed dan brand
        $lapak = Lapak::create([
            'user_id' => $this->regularUser->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'started_at' => now(),
            'expires_at' => now()->addDays(90),
        ]);

        Listing::create([
            'lapak_id' => $lapak->id,
            'category_id' => $categoryUsed->id,
            'brand_id' => $brand->id,
            'judul' => 'Razer Blade 15',
            'model' => 'Blade 15',
            'prosesor' => 'i7',
            'ram_gb' => 16,
            'penyimpanan' => '1TB',
            'gpu_dedicated' => true,
            'tipe_2in1' => false,
            'harga' => 15000000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Mantap',
            'no_wa' => '081234567890',
            'status' => 'aktif',
            'terakhir_dikonfirmasi' => now(),
        ]);

        // 4. Hapus kategori yang sudah dipakai listing -> Ditolak
        $this->actingAs($this->admin)->delete(route('admin.categories.destroy', ['category' => $categoryUsed->id]))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertDatabaseHas('categories', ['id' => $categoryUsed->id]);

        // 5. Hapus merek yang sudah dipakai listing -> Ditolak
        $this->actingAs($this->admin)->delete(route('admin.brands.destroy', ['brand' => $brand->id]))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertDatabaseHas('brands', ['id' => $brand->id]);
    }
}
