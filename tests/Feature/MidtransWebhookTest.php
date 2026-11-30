<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MidtransWebhookTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Plan $plan;

    private Category $category;

    private Brand $brand;

    private string $serverKey = 'SB-Mid-server-test-key-12345';

    protected function setUp(): void
    {
        parent::setUp();

        config(['midtrans.server_key' => $this->serverKey]);
        Storage::fake('local');
        Storage::fake('public');

        $this->user = User::factory()->create([
            'status_verifikasi' => 'disetujui',
        ]);

        $this->category = Category::create([
            'nama' => 'Standard Work & Office',
            'prioritas' => 1,
            'kriteria' => 'Office use',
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

    private function generateSignature(string $orderId, string $statusCode, string $grossAmount): string
    {
        return hash('sha512', $orderId.$statusCode.$grossAmount.$this->serverKey);
    }

    private function createPendingTransaction(string $orderId = 'KLIK-20261130-WH01', int $amount = 40000): Transaction
    {
        // Simulasikan file foto sementara
        $file = UploadedFile::fake()->image('laptop.jpg');
        $tempPath = $file->store("temp_listing_photos/{$this->user->id}", 'local');

        $transaction = new Transaction([
            'order_id' => $orderId,
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'jumlah' => $amount,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'expires_at' => now()->addMinutes(30),
            'form_payload' => [
                'category_id' => $this->category->id,
                'brand_id' => $this->brand->id,
                'judul' => 'ThinkPad T480 Core i5',
                'model' => 'T480',
                'prosesor' => 'Intel Core i5-8350U',
                'ram_gb' => 16,
                'penyimpanan' => '512GB SSD',
                'gpu_dedicated' => false,
                'tipe_2in1' => false,
                'berat_kg' => 1.6,
                'harga' => 4500000,
                'kondisi' => 'bekas_mulus',
                'deskripsi' => 'Mulus no minus',
                'no_wa' => '081234567890',
                'temporary_photos' => [$tempPath],
            ],
        ]);
        $transaction->status = 'pending';
        $transaction->save();

        return $transaction;
    }

    /**
     * T-07: Aktivasi Sukses via Webhook (FR-20, FR-22).
     * Transaksi pending -> paid, buat TEPAT 1 lapaks aktif, 1 listings aktif, pindahkan foto, kosongkan payload.
     */
    public function test_t07_webhook_successful_payment_activates_lapak_and_listing_atomically(): void
    {
        $transaction = $this->createPendingTransaction('KLIK-20261130-T07');

        $orderId = $transaction->order_id;
        $statusCode = '200';
        $grossAmount = '40000.00';
        $signature = $this->generateSignature($orderId, $statusCode, $grossAmount);

        $response = $this->postJson(route('webhook.midtrans'), [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'signature_key' => $signature,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
        ]);

        $response->assertOk();
        $response->assertJson(['message' => 'Payment activated successfully']);

        // 1. Verifikasi transaksi lokal menjadi paid dan lapak_id terisi
        $transaction->refresh();
        $this->assertEquals('paid', $transaction->status);
        $this->assertEquals('qris', $transaction->payment_type);
        $this->assertEquals('settlement', $transaction->gateway_status);
        $this->assertNotNull($transaction->paid_at);
        $this->assertNotNull($transaction->lapak_id);
        $this->assertNull($transaction->form_payload);

        // 2. Verifikasi TEPAT 1 Lapak aktif dibuat
        $this->assertDatabaseHas('lapaks', [
            'id' => $transaction->lapak_id,
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'status' => 'aktif',
            'harga_saat_beli' => 40000,
            'durasi_hari' => 90,
        ]);
        $this->assertDatabaseCount('lapaks', 1);

        // 3. Verifikasi TEPAT 1 Listing aktif dibuat
        $this->assertDatabaseHas('listings', [
            'lapak_id' => $transaction->lapak_id,
            'judul' => 'ThinkPad T480 Core i5',
            'status' => 'aktif',
            'harga' => 4500000,
        ]);
        $this->assertDatabaseCount('listings', 1);

        // 4. Verifikasi foto berhasil dipindahkan ke public storage & listing_photos dibuat
        $this->assertDatabaseCount('listing_photos', 1);
    }

    /**
     * T-08: Webhook dengan signature_key salah ditolak tanpa perubahan data.
     */
    public function test_t08_webhook_invalid_signature_is_rejected_without_data_changes(): void
    {
        $transaction = $this->createPendingTransaction('KLIK-20261130-T08');

        $response = $this->postJson(route('webhook.midtrans'), [
            'order_id' => $transaction->order_id,
            'status_code' => '200',
            'gross_amount' => '40000.00',
            'signature_key' => 'sengaja_signature_palsu_dan_salah_total',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
        ]);

        $response->assertStatus(403);
        $response->assertJson(['message' => 'Invalid signature key']);

        $transaction->refresh();
        $this->assertEquals('pending', $transaction->status);
        $this->assertNull($transaction->lapak_id);
        $this->assertDatabaseCount('lapaks', 0);
        $this->assertDatabaseCount('listings', 0);
    }

    /**
     * T-09: Webhook yang sama dikirim dua kali (Idempoten).
     * Request pertama mengaktifkan; request kedua mengembalikan status 200 tanpa duplikasi data.
     */
    public function test_t09_webhook_duplicate_notification_is_idempotent(): void
    {
        $transaction = $this->createPendingTransaction('KLIK-20261130-T09');

        $payload = [
            'order_id' => $transaction->order_id,
            'status_code' => '200',
            'gross_amount' => '40000.00',
            'signature_key' => $this->generateSignature($transaction->order_id, '200', '40000.00'),
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
        ];

        // Kiriman pertama
        $res1 = $this->postJson(route('webhook.midtrans'), $payload);
        $res1->assertOk();
        $this->assertDatabaseCount('lapaks', 1);
        $this->assertDatabaseCount('listings', 1);

        // Kiriman kedua (duplikat)
        $res2 = $this->postJson(route('webhook.midtrans'), $payload);
        $res2->assertOk();
        $res2->assertJson(['message' => 'Transaction already processed (Idempotent)']);

        // Data tidak berlipat ganda
        $this->assertDatabaseCount('lapaks', 1);
        $this->assertDatabaseCount('listings', 1);
        $this->assertDatabaseCount('listing_photos', 1);
    }

    /**
     * T-10: Nominal gross_amount berbeda dengan transactions.jumlah ditolak dan dicatat di log.
     */
    public function test_t10_webhook_gross_amount_mismatch_is_rejected(): void
    {
        $transaction = $this->createPendingTransaction('KLIK-20261130-T10', 40000);

        // Pihak luar mencoba kirim gross_amount 10000
        $grossAmount = '10000.00';
        $signature = $this->generateSignature($transaction->order_id, '200', $grossAmount);

        $response = $this->postJson(route('webhook.midtrans'), [
            'order_id' => $transaction->order_id,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'signature_key' => $signature,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
        ]);

        $response->assertStatus(400);
        $response->assertJson(['message' => 'Gross amount mismatch']);

        $transaction->refresh();
        $this->assertEquals('pending', $transaction->status);
        $this->assertDatabaseCount('lapaks', 0);
    }

    /**
     * T-12: Pembayaran Terlambat (FR-20b).
     * Transaksi lokal sudah kedaluwarsa (expire), tetapi notifikasi sukses masuk dari gateway.
     * JANGAN buat lapak; simpan gateway_status, perlu_tinjauan = true, isi review_reason.
     */
    public function test_t12_webhook_late_payment_on_expired_transaction_marked_for_manual_review(): void
    {
        $transaction = $this->createPendingTransaction('KLIK-20261130-T12');
        $transaction->status = 'expire';
        $transaction->save();

        $grossAmount = '40000.00';
        $signature = $this->generateSignature($transaction->order_id, '200', $grossAmount);

        $response = $this->postJson(route('webhook.midtrans'), [
            'order_id' => $transaction->order_id,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'signature_key' => $signature,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
        ]);

        $response->assertOk();
        $response->assertJson(['message' => 'Payment marked for manual review']);

        $transaction->refresh();
        $this->assertEquals('expire', $transaction->status);
        $this->assertTrue($transaction->perlu_tinjauan);
        $this->assertNotNull($transaction->review_reason);
        $this->assertEquals('settlement', $transaction->gateway_status);

        // Pastikan tidak ada lapak atau listing yang dibuat
        $this->assertDatabaseCount('lapaks', 0);
        $this->assertDatabaseCount('listings', 0);
    }

    /**
     * Gateway Expire/Cancel pada transaksi pending -> status lokal berubah final, bersihkan foto sementara.
     */
    public function test_webhook_expire_cancels_pending_transaction_and_cleans_temporary_photos(): void
    {
        $transaction = $this->createPendingTransaction('KLIK-20261130-EXP');
        $tempPath = $transaction->form_payload['temporary_photos'][0];

        $this->assertTrue(Storage::disk('local')->exists($tempPath));

        $grossAmount = '40000.00';
        $signature = $this->generateSignature($transaction->order_id, '200', $grossAmount);

        $response = $this->postJson(route('webhook.midtrans'), [
            'order_id' => $transaction->order_id,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'signature_key' => $signature,
            'transaction_status' => 'expire',
            'fraud_status' => 'accept',
        ]);

        $response->assertOk();
        $response->assertJson(['message' => 'Transaction marked as expire']);

        $transaction->refresh();
        $this->assertEquals('expire', $transaction->status);
        $this->assertEquals('expire', $transaction->gateway_status);
        $this->assertNull($transaction->form_payload);

        // Foto sementara dibersihkan dari disk
        $this->assertFalse(Storage::disk('local')->exists($tempPath));
    }
}
