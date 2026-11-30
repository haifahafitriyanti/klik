<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\MidtransService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class ProcessTimeEventsCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Plan $plan;

    private Category $category;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->user = User::factory()->create([
            'status_verifikasi' => 'disetujui',
        ]);

        $this->category = Category::create([
            'nama' => 'Standard Office',
            'prioritas' => 1,
            'kriteria' => 'Office use',
        ]);

        $this->brand = Brand::create([
            'nama' => 'ThinkPad',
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
     * T-11: Transaksi pending yang kedaluwarsa diubah menjadi 'expire',
     * dan form_payload serta foto sementara dibersihkan (FR-80).
     */
    public function test_t11_expired_pending_transaction_becomes_expire_and_payload_cleaned(): void
    {
        $file = UploadedFile::fake()->image('laptop.jpg');
        $tempPath = $file->store("temp_listing_photos/{$this->user->id}", 'local');

        $transaction = new Transaction([
            'order_id' => 'KLIK-20261130-T11',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now()->subHours(1),
            'expires_at' => now()->subMinutes(10), // Sudah lewat expires_at
            'form_payload' => [
                'temporary_photos' => [$tempPath],
                'judul' => 'Asus ROG',
            ],
        ]);
        $transaction->status = 'pending';
        $transaction->save();

        $this->assertTrue(Storage::disk('local')->exists($tempPath));

        // Mock Midtrans service: status transaksi tidak ditemukan / expire di gateway
        $mockMidtrans = Mockery::mock(MidtransService::class);
        $mockMidtrans->shouldReceive('getTransactionStatus')
            ->with('KLIK-20261130-T11')
            ->andReturn(null);
        $this->app->instance(MidtransService::class, $mockMidtrans);

        Artisan::call('klik:proses-waktu');

        $transaction->refresh();
        $this->assertEquals('expire', $transaction->status);
        $this->assertEquals('expire', $transaction->gateway_status);
        $this->assertNull($transaction->form_payload);

        // Foto sementara dibersihkan dari disk
        $this->assertFalse(Storage::disk('local')->exists($tempPath));
    }

    /**
     * T-22: Perintah artisan idempoten (dijalankan dua kali berturut-turut tanpa efek ganda).
     */
    public function test_t22_command_is_idempotent_when_run_consecutively(): void
    {
        // 1. Setup transaksi kedaluwarsa
        $file = UploadedFile::fake()->image('laptop.jpg');
        $tempPath = $file->store("temp_listing_photos/{$this->user->id}", 'local');

        $transaction = new Transaction([
            'order_id' => 'KLIK-20261130-T22',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now()->subHours(1),
            'expires_at' => now()->subMinutes(10),
            'form_payload' => [
                'temporary_photos' => [$tempPath],
            ],
        ]);
        $transaction->status = 'pending';
        $transaction->save();

        // 2. Setup lapak yang sudah lewat masa sewa
        $lapak = Lapak::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now()->subDays(91),
            'started_at' => now()->subDays(91),
            'expires_at' => now()->subDay(), // Kemarin sudah lewat
        ]);

        $listing = Listing::create([
            'lapak_id' => $lapak->id,
            'category_id' => $this->category->id,
            'brand_id' => $this->brand->id,
            'judul' => 'ThinkPad Bekas Kantor',
            'model' => 'T480',
            'prosesor' => 'i5',
            'ram_gb' => 8,
            'penyimpanan' => '256GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'harga' => 3500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Mantap',
            'no_wa' => '08123',
            'status' => 'aktif',
            'terakhir_dikonfirmasi' => now()->subDays(10),
        ]);

        $mockMidtrans = Mockery::mock(MidtransService::class);
        $mockMidtrans->shouldReceive('getTransactionStatus')
            ->andReturn(null);
        $this->app->instance(MidtransService::class, $mockMidtrans);

        // Eksekusi PERTAMA
        $exitCode1 = Artisan::call('klik:proses-waktu');
        $this->assertEquals(0, $exitCode1);

        $lapak->refresh();
        $listing->refresh();
        $transaction->refresh();

        $this->assertEquals('habis', $lapak->status);
        $this->assertEquals('kedaluwarsa', $listing->status);
        $this->assertEquals('expire', $transaction->status);

        // Eksekusi KEDUA (Idempoten)
        $exitCode2 = Artisan::call('klik:proses-waktu');
        $this->assertEquals(0, $exitCode2);

        $lapak->refresh();
        $listing->refresh();
        $transaction->refresh();

        $this->assertEquals('habis', $lapak->status);
        $this->assertEquals('kedaluwarsa', $listing->status);
        $this->assertEquals('expire', $transaction->status);
    }

    /**
     * FR-80: Rekonsiliasi Gateway Berhasil (Jika di gateway Midtrans sudah settlement,
     * transaksi lokal diaktivasi menjadi paid dan lapak aktif dibuat).
     */
    public function test_reconcile_activates_if_gateway_is_settled(): void
    {
        $file = UploadedFile::fake()->image('laptop.jpg');
        $tempPath = $file->store("temp_listing_photos/{$this->user->id}", 'local');

        $transaction = new Transaction([
            'order_id' => 'KLIK-20261130-SETTLED',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now()->subHours(1),
            'expires_at' => now()->subMinutes(5), // Lewat batas lokal
            'form_payload' => [
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'judul' => 'Dell Latitude 7490',
                'model' => '7490',
                'prosesor' => 'Intel Core i7-8650U',
                'ram_gb' => 16,
                'penyimpanan' => '512GB SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'harga' => 4000000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Fullset',
                'no_wa' => '0812345678',
                'temporary_photos' => [$tempPath],
            ],
        ]);
        $transaction->status = 'pending';
        $transaction->save();

        // Gateway melaporkan transaksi ternyata sudah sukses/settlement
        $statusObj = (object) [
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
        ];

        $mockMidtrans = Mockery::mock(MidtransService::class);
        $mockMidtrans->shouldReceive('getTransactionStatus')
            ->with('KLIK-20261130-SETTLED')
            ->once()
            ->andReturn($statusObj);
        $this->app->instance(MidtransService::class, $mockMidtrans);

        Artisan::call('klik:proses-waktu');

        $transaction->refresh();
        $this->assertEquals('paid', $transaction->status);
        $this->assertNotNull($transaction->lapak_id);

        $this->assertDatabaseHas('lapaks', [
            'id' => $transaction->lapak_id,
            'status' => 'aktif',
        ]);
        $this->assertDatabaseHas('listings', [
            'lapak_id' => $transaction->lapak_id,
            'status' => 'aktif',
            'judul' => 'Dell Latitude 7490',
        ]);
    }

    /**
     * FR-82: Lapak berstatus jeda atau ditutup TIDAK diubah statusnya meskipun expires_at lewat.
     */
    public function test_paused_or_closed_lapaks_are_not_touched_by_expiration(): void
    {
        $lapakJeda = Lapak::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'status' => 'jeda',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now()->subDays(100),
            'started_at' => now()->subDays(100),
            'expires_at' => now()->subDays(10),
            'paused_at' => now()->subDays(15),
        ]);

        $lapakDitutup = Lapak::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'status' => 'ditutup',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now()->subDays(100),
            'started_at' => now()->subDays(100),
            'expires_at' => now()->subDays(10),
        ]);

        Artisan::call('klik:proses-waktu');

        $lapakJeda->refresh();
        $lapakDitutup->refresh();

        $this->assertEquals('jeda', $lapakJeda->status);
        $this->assertEquals('ditutup', $lapakDitutup->status);
    }
}
