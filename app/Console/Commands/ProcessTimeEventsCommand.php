<?php

namespace App\Console\Commands;

use App\Models\Lapak;
use App\Models\Listing;
use App\Models\Transaction;
use App\Services\MidtransService;
use App\Services\PaymentActivationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ProcessTimeEventsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'klik:proses-waktu';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Proses kejadian berbasis waktu secara idempoten (rekonsiliasi transaksi pending, pembersihan foto yatim, dan kedaluwarsa lapak).';

    public function __construct(
        protected MidtransService $midtransService,
        protected PaymentActivationService $activationService
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Memulai pemrosesan kejadian berbasis waktu KLiK...');

        $reconciled = $this->processPendingTransactions();
        $cleanedPhotos = $this->cleanupOrphanPhotos();
        $expiredLapaks = $this->expireLapaksAndListings();

        $this->info("Selesai: {$reconciled} transaksi diproses, {$cleanedPhotos} foto yatim dibersihkan, {$expiredLapaks} lapak kedaluwarsa.");

        return Command::SUCCESS;
    }

    /**
     * FR-80: Transaksi pending dengan expires_at lewat.
     * Rekonsiliasi dulu ke Midtrans (Transaction Status API).
     * Jika gateway sukses, proses lewat PaymentActivationService yang sama;
     * jika tidak ada/expire/cancel, set lokal expire, hapus payload dan foto sementara.
     * lockForUpdate per transaksi agar aman terhadap webhook paralel.
     */
    protected function processPendingTransactions(): int
    {
        $now = Carbon::now();

        // Cari transaksi pending yang sudah melewati batas expires_at
        $expiredPendingTransactions = Transaction::query()
            ->where('status', 'pending')
            ->where('expires_at', '<=', $now)
            ->get();

        $count = 0;

        foreach ($expiredPendingTransactions as $tx) {
            DB::transaction(function () use ($tx, &$count) {
                /** @var Transaction|null $lockedTransaction */
                $lockedTransaction = Transaction::where('id', $tx->id)
                    ->lockForUpdate()
                    ->first();

                // Pastikan status masih pending saat di-lock (mungkin sudah diselesaikan webhook paralel)
                if (! $lockedTransaction || $lockedTransaction->status !== 'pending') {
                    return;
                }

                $orderId = $lockedTransaction->order_id;
                $gatewayData = $this->midtransService->getTransactionStatus($orderId);

                $transactionStatus = $gatewayData ? (string) ($gatewayData->transaction_status ?? '') : null;
                $fraudStatus = $gatewayData ? (string) ($gatewayData->fraud_status ?? 'accept') : 'accept';
                $paymentType = $gatewayData ? (string) ($gatewayData->payment_type ?? 'qris') : 'qris';

                $isGatewaySuccess = in_array($transactionStatus, ['capture', 'settlement'], true) && $fraudStatus === 'accept';

                if ($isGatewaySuccess) {
                    // Gateway ternyata sukses -> jalankan aktivasi resmi (buat lapak, listing, pindahkan foto)
                    $this->activationService->activate($lockedTransaction, $paymentType, (string) $transactionStatus);
                    Log::info("Rekonsiliasi FR-80: Transaksi {$orderId} diaktivasi sukses sesuai status gateway.");
                } else {
                    // Gateway tidak ada / expire / cancel / deny -> set lokal expire, bersihkan payload dan foto sementara
                    $this->cleanupTransactionPhotos($lockedTransaction);

                    $lockedTransaction->status = 'expire';
                    $lockedTransaction->gateway_status = $transactionStatus ?? 'expire';
                    $lockedTransaction->form_payload = null;
                    $lockedTransaction->save();

                    Log::info("Rekonsiliasi FR-80: Transaksi {$orderId} kedaluwarsa lokal dan foto sementara dibersihkan.");
                }

                $count++;
            });
        }

        return $count;
    }

    /**
     * FR-81: Hapus foto sementara tanpa transaksi yang lebih dari 24 jam.
     */
    protected function cleanupOrphanPhotos(): int
    {
        $maxAgeHours = config('klik.orphan_photo_max_age_hours', 24);
        $thresholdTime = Carbon::now()->subHours($maxAgeHours)->getTimestamp();

        $disk = Storage::disk('local');
        $tempDir = 'temp_listing_photos';

        if (! $disk->exists($tempDir)) {
            return 0;
        }

        $allFiles = $disk->allFiles($tempDir);

        if (empty($allFiles)) {
            return 0;
        }

        // Ambil semua foto sementara yang saat ini masih aktif direferensikan oleh transaksi pending
        $activePendingPhotos = [];
        $pendingTransactions = Transaction::query()
            ->where('status', 'pending')
            ->whereNotNull('form_payload')
            ->get(['form_payload']);

        foreach ($pendingTransactions as $tx) {
            $payload = (array) ($tx->form_payload ?? []);
            $photos = (array) ($payload['temporary_photos'] ?? []);
            foreach ($photos as $photo) {
                if (is_string($photo)) {
                    $activePendingPhotos[$photo] = true;
                }
            }
        }

        $deletedCount = 0;

        foreach ($allFiles as $file) {
            // Jika foto tersebut tidak terikat ke transaksi pending manapun
            if (! isset($activePendingPhotos[$file])) {
                $lastModified = $disk->lastModified($file);

                // Jika usianya sudah melewati batas jam
                if ($lastModified <= $thresholdTime) {
                    $disk->delete($file);
                    $deletedCount++;
                }
            }
        }

        return $deletedCount;
    }

    /**
     * FR-82: Lapak AKTIF yang lewat expires_at -> habis, listing aktifnya -> kedaluwarsa.
     * Jangan menyentuh lapak berstatus jeda/ditutup.
     */
    protected function expireLapaksAndListings(): int
    {
        $now = Carbon::now();

        // Cari lapak berstatus 'aktif' yang waktu expires_at sudah terlewati
        $expiredLapaks = Lapak::query()
            ->where('status', 'aktif')
            ->where('expires_at', '<=', $now)
            ->get();

        $count = 0;

        foreach ($expiredLapaks as $lapak) {
            DB::transaction(function () use ($lapak, &$count) {
                /** @var Lapak|null $lockedLapak */
                $lockedLapak = Lapak::where('id', $lapak->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedLapak || $lockedLapak->status !== 'aktif') {
                    return;
                }

                // Ubah status lapak menjadi 'habis'
                $lockedLapak->status = 'habis';
                $lockedLapak->save();

                // Ubah seluruh listing aktif milik lapak ini menjadi 'kedaluwarsa'
                Listing::where('lapak_id', $lockedLapak->id)
                    ->where('status', 'aktif')
                    ->update([
                        'status' => 'kedaluwarsa',
                    ]);

                $count++;
            });
        }

        return $count;
    }

    /**
     * Bersihkan file foto sementara dari penyimpanan lokal.
     */
    protected function cleanupTransactionPhotos(Transaction $transaction): void
    {
        $payload = (array) ($transaction->form_payload ?? []);
        $temporaryPhotos = (array) ($payload['temporary_photos'] ?? []);

        foreach ($temporaryPhotos as $tempPath) {
            if (is_string($tempPath) && Storage::disk('local')->exists($tempPath)) {
                Storage::disk('local')->delete($tempPath);
            }
        }
    }
}
