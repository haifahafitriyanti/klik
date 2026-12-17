<?php

namespace App\Services;

use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\Transaction;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PaymentActivationService
{
    /**
     * Aktivasi pembayaran transaksi lokal.
     * Jalur aktivasi ini digunakan secara bersama oleh Mode Simulasi (FR-28) dan Webhook Midtrans (M7-F3).
     *
     * Berjalan di dalam database transaction dengan lockForUpdate untuk mencegah race condition (PRD FR-22).
     *
     * @param  Transaction  $transaction  Transaksi yang akan diaktifkan
     * @param  string  $paymentType  Jenis pembayaran (default: qris)
     * @param  string  $gatewayStatus  Status gateway (default: settlement)
     * @return bool True jika aktivasi berhasil, False jika transaksi sudah dibayar sebelumnya (idempoten)
     */
    public function activate(
        Transaction $transaction,
        string $paymentType = 'simulasi_qris',
        string $gatewayStatus = 'settlement'
    ): bool {
        return DB::transaction(function () use ($transaction, $paymentType, $gatewayStatus) {
            /** @var Transaction|null $lockedTransaction */
            $lockedTransaction = Transaction::where('id', $transaction->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedTransaction || $lockedTransaction->status === 'paid') {
                return false;
            }

            // 1. Buat TEPAT satu Lapak aktif (PRD 8.4 & 9.4)
            $now = Carbon::now();
            $durasiHari = (int) $lockedTransaction->durasi_hari;
            $expiresAt = $now->copy()->addDays($durasiHari);

            $lapak = Lapak::create([
                'user_id' => $lockedTransaction->user_id,
                'plan_id' => $lockedTransaction->plan_id,
                'status' => 'aktif',
                'harga_saat_beli' => (int) $lockedTransaction->jumlah,
                'durasi_hari' => $durasiHari,
                'tc_accepted_at' => $lockedTransaction->tc_accepted_at,
                'tc_version' => $lockedTransaction->tc_version,
                'started_at' => $now,
                'expires_at' => $expiresAt,
            ]);

            // 2. Buat TEPAT satu Listing aktif dari form_payload
            $payload = (array) ($lockedTransaction->form_payload ?? []);

            $listing = Listing::create([
                'lapak_id' => $lapak->id,
                'category_id' => (int) ($payload['category_id'] ?? 1),
                'brand_id' => (int) ($payload['brand_id'] ?? 1),
                'judul' => (string) ($payload['judul'] ?? 'Laptop Bekas'),
                'model' => (string) ($payload['model'] ?? '-'),
                'prosesor' => (string) ($payload['prosesor'] ?? '-'),
                'ram_gb' => (int) ($payload['ram_gb'] ?? 8),
                'penyimpanan' => (string) ($payload['penyimpanan'] ?? '-'),
                'gpu_dedicated' => (bool) ($payload['gpu_dedicated'] ?? false),
                'tipe_2in1' => (bool) ($payload['tipe_2in1'] ?? false),
                'berat_kg' => isset($payload['berat_kg']) ? (float) $payload['berat_kg'] : null,
                'harga' => (int) ($payload['harga'] ?? 0),
                'kondisi' => (string) ($payload['kondisi'] ?? 'bekas_mulus'),
                'deskripsi' => (string) ($payload['deskripsi'] ?? '-'),
                'no_wa' => (string) ($payload['no_wa'] ?? ''),
                'status' => 'aktif',
                'terakhir_dikonfirmasi' => $now,
            ]);

            // 3. Pindahkan foto sementara ke permanen + listing_photos
            $temporaryPhotos = (array) ($payload['temporary_photos'] ?? []);
            foreach ($temporaryPhotos as $tempPath) {
                if (is_string($tempPath) && Storage::disk('local')->exists($tempPath)) {
                    $filename = basename($tempPath);
                    $permanentPath = "listing_photos/{$listing->id}/{$filename}";

                    // Pindahkan file dari private/temp ke public storage
                    $stream = Storage::disk('local')->readStream($tempPath);
                    if ($stream !== null) {
                        Storage::disk('public')->writeStream($permanentPath, $stream);
                        fclose($stream);
                        Storage::disk('local')->delete($tempPath);
                    }

                    ListingPhoto::create([
                        'listing_id' => $listing->id,
                        'path' => $permanentPath,
                    ]);
                }
            }

            // 4. Perbarui baris transaksi menjadi paid & kaitkan lapak_id
            $lockedTransaction->status = 'paid';
            $lockedTransaction->lapak_id = $lapak->id;
            $lockedTransaction->payment_type = $paymentType;
            $lockedTransaction->gateway_status = $gatewayStatus;
            $lockedTransaction->paid_at = $now;
            $lockedTransaction->form_payload = null; // Kosongkan form_payload setelah aktif
            $lockedTransaction->save();

            return true;
        });
    }

    /**
     * Tangani payload notifikasi webhook dari Midtrans.
     * Mengembalikan array [status_code, message]
     *
     * @param  array<string, mixed>  $notification
     * @return array{status: int, message: string}
     */
    public function handle(array $notification): array
    {
        $orderId = (string) ($notification['order_id'] ?? '');
        $statusCode = (string) ($notification['status_code'] ?? '');
        $grossAmount = (string) ($notification['gross_amount'] ?? '');
        $signatureKey = (string) ($notification['signature_key'] ?? '');
        $transactionStatus = (string) ($notification['transaction_status'] ?? '');
        $fraudStatus = (string) ($notification['fraud_status'] ?? 'accept');
        $paymentType = (string) ($notification['payment_type'] ?? 'qris');

        // 1. Verifikasi signature_key dengan hash_equals
        $midtransService = app(MidtransService::class);
        if (! $midtransService->isValidSignature($orderId, $statusCode, $grossAmount, $signatureKey)) {
            Log::warning('Webhook Midtrans ditolak: Signature Key tidak valid', [
                'order_id' => $orderId,
                'status_code' => $statusCode,
                'gross_amount' => $grossAmount,
            ]);

            return ['status' => 403, 'message' => 'Invalid signature key'];
        }

        // 2. Cari transaksi lokal berdasarkan order_id
        $transaction = Transaction::where('order_id', $orderId)->first();
        if (! $transaction) {
            Log::warning('Webhook Midtrans ditolak: Transaksi tidak ditemukan', [
                'order_id' => $orderId,
            ]);

            return ['status' => 404, 'message' => 'Transaction not found'];
        }

        // 3. Bandingkan gross_amount dengan transactions.jumlah (FR-20)
        // Format gross_amount Midtrans dapat berupa string '40000' atau '40000.00'
        $incomingAmount = (int) round((float) $grossAmount);
        if ($incomingAmount !== (int) $transaction->jumlah) {
            Log::error('Webhook Midtrans ditolak: Gross amount nominal berbeda!', [
                'order_id' => $orderId,
                'gateway_gross_amount' => $grossAmount,
                'local_jumlah' => $transaction->jumlah,
            ]);

            return ['status' => 400, 'message' => 'Gross amount mismatch'];
        }

        // Tentukan apakah status gateway menandakan pembayaran sukses
        $isGatewaySuccess = in_array($transactionStatus, ['capture', 'settlement'], true) && $fraudStatus === 'accept';
        $isGatewayFailure = in_array($transactionStatus, ['cancel', 'deny', 'expire'], true);

        try {
            return DB::transaction(function () use (
                $transaction,
                $isGatewaySuccess,
                $isGatewayFailure,
                $transactionStatus,
                $paymentType
            ) {
                // 4. lockForUpdate pada baris transaksi dan baca status TERKINI
                /** @var Transaction|null $lockedTransaction */
                $lockedTransaction = Transaction::where('id', $transaction->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedTransaction) {
                    return ['status' => 404, 'message' => 'Transaction locked not found'];
                }

                $localStatus = $lockedTransaction->status;

                // 5b. Idempoten: Jika status lokal sudah paid, jangan buat apapun lagi
                if ($localStatus === 'paid') {
                    $lockedTransaction->gateway_status = $transactionStatus;
                    $lockedTransaction->save();

                    return ['status' => 200, 'message' => 'Transaction already processed (Idempotent)'];
                }

                // 5a. Gateway sukses dan lokal pending -> lokal paid; buat lapak + listing + foto
                if ($isGatewaySuccess && $localStatus === 'pending') {
                    $this->activate($lockedTransaction, $paymentType, $transactionStatus);

                    return ['status' => 200, 'message' => 'Payment activated successfully'];
                }

                // 5c. Bayar terlambat / edge-case (FR-20b, T-12):
                // Jika lokal sudah cancel/expire/failed dan gateway tiba-tiba sukses
                // JANGAN buat lapak; simpan gateway_status, tandai perlu_tinjauan = true, isi review_reason
                if ($isGatewaySuccess && in_array($localStatus, ['expire', 'cancel', 'failed'], true)) {
                    $lockedTransaction->gateway_status = $transactionStatus;
                    $lockedTransaction->perlu_tinjauan = true;
                    $lockedTransaction->review_reason = "Pembayaran sukses dari gateway ({$transactionStatus}) diterima saat transaksi lokal sudah {$localStatus}.";
                    $lockedTransaction->save();

                    Log::alert('Transaksi memerlukan tinjauan admin (FR-20b)', [
                        'order_id' => $lockedTransaction->order_id,
                        'local_status' => $localStatus,
                        'gateway_status' => $transactionStatus,
                    ]);

                    return ['status' => 200, 'message' => 'Payment marked for manual review'];
                }

                // 5d. Gateway expire/cancel/deny pada transaksi pending -> status lokal final, bersihkan payload dan foto sementara
                if ($isGatewayFailure && $localStatus === 'pending') {
                    $newStatus = match ($transactionStatus) {
                        'expire' => 'expire',
                        'cancel' => 'cancel',
                        default => 'failed',
                    };

                    $this->cleanupTemporaryPhotos($lockedTransaction);

                    $lockedTransaction->status = $newStatus;
                    $lockedTransaction->gateway_status = $transactionStatus;
                    $lockedTransaction->form_payload = null;
                    $lockedTransaction->save();

                    return ['status' => 200, 'message' => "Transaction marked as {$newStatus}"];
                }

                // 6. Selalu simpan gateway_status terakhir tanpa menimpa status lokal jika pending
                $lockedTransaction->gateway_status = $transactionStatus;
                $lockedTransaction->save();

                return ['status' => 200, 'message' => 'Notification recorded'];
            });
        } catch (QueryException $e) {
            // 7. Pelanggaran UNIQUE (order_id, lapak_id, active_lapak_id) ditangani aman, bukan 500
            Log::error('Pelanggaran constraint database pada webhook aktivasi: '.$e->getMessage(), [
                'order_id' => $orderId,
            ]);

            return ['status' => 200, 'message' => 'Duplicate or constraint conflict handled safely'];
        } catch (Exception $e) {
            Log::error('Terjadi error saat memproses webhook Midtrans: '.$e->getMessage(), [
                'order_id' => $orderId,
            ]);

            return ['status' => 500, 'message' => 'Internal Server Error'];
        }
    }

    /**
     * Batalkan transaksi pending secara aman (FR-20, FR-20a, FR-20b).
     * Request jaringan ke gateway dilakukan DI LUAR DB lock agar tidak menahan lock,
     * lalu transisi status lokal dilakukan secara atomik dengan lockForUpdate.
     *
     * @return array{cancelled: bool, gateway_cancelled: bool, reason: string}
     */
    public function cancel(Transaction $transaction, MidtransService $midtransService): array
    {
        if ($transaction->status === 'paid') {
            return [
                'cancelled' => false,
                'gateway_cancelled' => false,
                'reason' => 'already_paid',
            ];
        }

        if ($transaction->status !== 'pending') {
            $this->cleanupTemporaryPhotos($transaction);

            return [
                'cancelled' => true,
                'gateway_cancelled' => $transaction->gateway_status === 'cancel',
                'reason' => 'already_final',
            ];
        }

        // 1. Cek status & coba batalkan di gateway DI LUAR DB transaction/lock
        $gatewayStatusFromApi = null;
        $gatewayCancelled = false;

        $gatewayData = $midtransService->getTransactionStatus($transaction->order_id);
        if ($gatewayData !== null) {
            $gwStatus = (string) ($gatewayData->transaction_status ?? '');
            $fraudStatus = (string) ($gatewayData->fraud_status ?? 'accept');
            $paymentType = (string) ($gatewayData->payment_type ?? 'qris');

            // Jika ternyata sudah dibayar di gateway, aktifkan daripada membatalkan
            if (in_array($gwStatus, ['capture', 'settlement'], true) && $fraudStatus === 'accept') {
                $this->activate($transaction, $paymentType, $gwStatus);

                return [
                    'cancelled' => false,
                    'gateway_cancelled' => false,
                    'reason' => 'already_paid_on_gateway',
                ];
            }

            if (in_array($gwStatus, ['pending', 'authorize'], true)) {
                $cancelResult = $midtransService->cancelTransaction($transaction->order_id);
                $gatewayCancelled = $cancelResult['cancelled'];
                $gatewayStatusFromApi = $cancelResult['cancelled'] ? 'cancel' : $gwStatus;
            } elseif ($gwStatus !== '') {
                $gatewayStatusFromApi = $gwStatus;
                $gatewayCancelled = $gwStatus === 'cancel';
            }
        } else {
            // Order mungkin belum terbentuk di gateway atau terjadi gangguan jaringan
            $cancelResult = $midtransService->cancelTransaction($transaction->order_id);
            $gatewayCancelled = $cancelResult['cancelled'];
            $gatewayStatusFromApi = $cancelResult['cancelled'] ? 'cancel' : null;
        }

        // 2. Transisi status lokal secara atomik dengan lockForUpdate
        $tempPhotosToDelete = [];

        $result = DB::transaction(function () use ($transaction, $gatewayStatusFromApi, $gatewayCancelled, &$tempPhotosToDelete): array {
            /** @var Transaction|null $lockedTransaction */
            $lockedTransaction = Transaction::where('id', $transaction->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedTransaction) {
                return [
                    'cancelled' => false,
                    'gateway_cancelled' => false,
                    'reason' => 'not_found',
                ];
            }

            // Guard race condition: webhook mungkin sudah menyelesaikan pembayaran saat gateway dipanggil
            if ($lockedTransaction->status === 'paid') {
                return [
                    'cancelled' => false,
                    'gateway_cancelled' => false,
                    'reason' => 'already_paid',
                ];
            }

            if ($lockedTransaction->status !== 'pending') {
                return [
                    'cancelled' => true,
                    'gateway_cancelled' => $lockedTransaction->gateway_status === 'cancel',
                    'reason' => 'already_final',
                ];
            }

            $payload = (array) ($lockedTransaction->form_payload ?? []);
            $tempPhotosToDelete = (array) ($payload['temporary_photos'] ?? []);

            $lockedTransaction->status = 'cancel';
            if ($gatewayStatusFromApi !== null) {
                $lockedTransaction->gateway_status = $gatewayStatusFromApi;
            }
            $lockedTransaction->form_payload = null;
            $lockedTransaction->save();

            return [
                'cancelled' => true,
                'gateway_cancelled' => $gatewayCancelled,
                'reason' => $gatewayCancelled ? 'cancelled' : 'cancelled_locally',
            ];
        });

        // 3. Bersihkan foto sementara setelah status lokal final terkonfirmasi (FR-20a)
        if ($result['cancelled'] && $tempPhotosToDelete !== []) {
            $this->deleteTemporaryPhotoPaths($tempPhotosToDelete);
        }

        return $result;
    }

    /**
     * Bersihkan file foto sementara dari private storage jika transaksi dibatalkan atau kedaluwarsa.
     */
    public function cleanupTemporaryPhotos(Transaction $transaction): void
    {
        $payload = (array) ($transaction->form_payload ?? []);
        $temporaryPhotos = (array) ($payload['temporary_photos'] ?? []);

        $this->deleteTemporaryPhotoPaths($temporaryPhotos, $transaction->id);
    }

    /**
     * Hapus path foto sementara secara aman hanya dari direktori temp_listing_photos pada disk local.
     * Tidak pernah menyentuh foto permanen (disk public) atau berkas yang masih dipakai transaksi pending lain.
     *
     * @param  array<int|string, mixed>  $paths
     */
    protected function deleteTemporaryPhotoPaths(array $paths, ?int $excludeTransactionId = null): void
    {
        $cleanPaths = [];
        foreach ($paths as $tempPath) {
            if (! is_string($tempPath)) {
                continue;
            }

            $normalized = ltrim(trim($tempPath), '/');
            if (
                $normalized === ''
                || str_contains($normalized, '..')
                || ! str_starts_with($normalized, 'temp_listing_photos/')
            ) {
                continue;
            }

            $cleanPaths[] = $normalized;
        }

        if ($cleanPaths === []) {
            return;
        }

        // Pastikan tidak menghapus file yang masih direferensikan transaksi pending lain
        $referencedElsewhere = [];
        $otherPendingQuery = Transaction::query()
            ->where('status', 'pending')
            ->whereNotNull('form_payload');

        if ($excludeTransactionId !== null) {
            $otherPendingQuery->where('id', '!=', $excludeTransactionId);
        }

        foreach ($otherPendingQuery->get(['form_payload']) as $otherTx) {
            $otherPhotos = (array) (($otherTx->form_payload ?? [])['temporary_photos'] ?? []);
            foreach ($otherPhotos as $otherPhoto) {
                if (is_string($otherPhoto)) {
                    $referencedElsewhere[ltrim(trim($otherPhoto), '/')] = true;
                }
            }
        }

        foreach ($cleanPaths as $path) {
            if (isset($referencedElsewhere[$path])) {
                continue;
            }

            if (Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
            }
        }
    }
}
