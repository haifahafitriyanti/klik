<?php

namespace App\Console\Commands;

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\Transaction;
use App\Services\AppealConfigService;
use App\Services\MidtransService;
use App\Services\NotificationService;
use App\Services\PaymentActivationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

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
        protected PaymentActivationService $activationService,
        protected NotificationService $notificationService,
        protected ?AppealConfigService $appealConfigService = null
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
        $remindersSent = $this->sendExpirationReminders();
        $closedNoAppeal = $this->closeExpiredModerationActionsWithoutAppeal();

        $this->info("Selesai: {$reconciled} transaksi diproses, {$cleanedPhotos} foto yatim dibersihkan, {$expiredLapaks} lapak kedaluwarsa, {$remindersSent} pengingat masa sewa dikirim, {$closedNoAppeal} lapak ditutup tanpa banding.");

        return Command::SUCCESS;
    }

    /**
     * FR-83: Tutup otomatis lapak moderasi yang melewati tenggat banding sah tanpa pengajuan banding pending.
     * Menggunakan urutan lock kanonik Lapak -> Listing -> ModerationAction -> Appeal.
     */
    protected function closeExpiredModerationActionsWithoutAppeal(): int
    {
        $appealConfig = $this->appealConfigService ?? app(AppealConfigService::class);
        if (! $appealConfig->isAutoCloseEnabled()) {
            return 0;
        }

        $now = Carbon::now();
        $closedCount = 0;

        ModerationAction::query()
            ->where('status', 'menunggu')
            ->whereNull('resolved_at')
            ->whereNotNull('deadline_activated_at')
            ->where('response_deadline', '<=', $now)
            ->orderBy('id')
            ->chunkById(100, function ($actions) use ($appealConfig, $now, &$closedCount): void {
                foreach ($actions as $action) {
                    DB::transaction(function () use ($action, $appealConfig, $now, &$closedCount): void {
                        $listingId = $action->listing_id;
                        $lapakId = Listing::query()->whereKey($listingId)->value('lapak_id');
                        if ($lapakId === null) {
                            return;
                        }

                        // Urutan lock kanonik: Lapak -> Listing -> ModerationAction -> Appeal
                        /** @var Lapak|null $lockedLapak */
                        $lockedLapak = Lapak::query()->whereKey($lapakId)->lockForUpdate()->first();
                        /** @var Listing|null $lockedListing */
                        $lockedListing = Listing::query()->whereKey($listingId)->lockForUpdate()->first();
                        /** @var ModerationAction|null $lockedAction */
                        $lockedAction = ModerationAction::query()->whereKey($action->id)->lockForUpdate()->first();

                        if (
                            ! $lockedLapak instanceof Lapak
                            || ! $lockedListing instanceof Listing
                            || ! $lockedAction instanceof ModerationAction
                            || (int) $lockedListing->lapak_id !== (int) $lockedLapak->id
                        ) {
                            return;
                        }

                        $hasPendingAppeal = Appeal::query()
                            ->where('moderation_action_id', $lockedAction->id)
                            ->where('status', 'menunggu')
                            ->lockForUpdate()
                            ->exists();

                        if (
                            $hasPendingAppeal
                            || $lockedAction->status !== 'menunggu'
                            || $lockedAction->resolved_at !== null
                            || $lockedAction->deadline_activated_at === null
                            || ! $appealConfig->isDeadlinePassed($now, $lockedAction->response_deadline)
                            || $lockedListing->status !== 'tersembunyi'
                            || $lockedLapak->status !== 'jeda'
                            || $lockedLapak->paused_at === null
                            || ! $appealConfig->hasAdequateTcVersion($lockedLapak->tc_version)
                        ) {
                            return;
                        }

                        // Tutup permanen secara sistem (resolved_by = null, paused_at dipertahankan sebagai histori)
                        $lockedAction->update([
                            'status' => 'tanpa_banding',
                            'resolved_at' => $now,
                            'resolved_by' => null,
                        ]);

                        $lockedLapak->update([
                            'status' => 'ditutup',
                        ]);

                        $judul = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $lockedListing->judul)) ?? '');
                        $dashboardPath = route('dashboard', [], false);
                        $message = implode(' ', [
                            "Tenggat waktu pengajuan banding untuk listing laptop \"{$judul}\" telah berakhir tanpa pengajuan banding.",
                            'Lapak Anda ditutup secara permanen dan sisa masa sewa dinyatakan hangus sesuai syarat ketentuan.',
                            "Lihat riwayat pada Dashboard Penjual ({$dashboardPath}).",
                        ]);

                        $this->notificationService->create(
                            $lockedLapak->user_id,
                            NotificationService::TYPE_LAPAK_CLOSED,
                            $lockedListing->id,
                            $message
                        );

                        $closedCount++;
                    });
                }
            });

        return $closedCount;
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
                $gatewayGrossAmount = $gatewayData && isset($gatewayData->gross_amount)
                    ? (int) round((float) $gatewayData->gross_amount)
                    : null;
                $isAmountValid = $gatewayGrossAmount === null || $gatewayGrossAmount === (int) $lockedTransaction->jumlah;

                $isGatewayPaidStatus = in_array($transactionStatus, ['capture', 'settlement'], true) && $fraudStatus === 'accept';

                if ($isGatewayPaidStatus && ! $isAmountValid) {
                    $lockedTransaction->gateway_status = $transactionStatus;
                    $lockedTransaction->perlu_tinjauan = true;
                    $lockedTransaction->review_reason = "Nominal gateway ({$gatewayGrossAmount}) tidak sesuai dengan jumlah transaksi lokal ({$lockedTransaction->jumlah}) saat rekonsiliasi FR-80.";
                    $lockedTransaction->save();

                    Log::alert("Rekonsiliasi FR-80: Transaksi {$orderId} ditandai perlu tinjauan karena nominal gateway tidak cocok.");
                } elseif ($isGatewayPaidStatus) {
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
     * FR-36, FR-71, FR-84: Kirim pengingat dalam website untuk lapak aktif dengan sisa masa sewa <= 5 hari
     * (termasuk catch-up bila sisa < 5 hari dan belum pernah menerima pengingat).
     * Pembuatan notifikasi dan pembaruan reminder_sent_at berjalan atomik dalam DB::transaction + lockForUpdate.
     */
    protected function sendExpirationReminders(): int
    {
        $now = Carbon::now();
        $threshold = $now->copy()->addDays(5);

        $candidateLapaks = Lapak::query()
            ->where('status', 'aktif')
            ->whereNull('reminder_sent_at')
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $threshold)
            ->get(['id']);

        $sentCount = 0;
        $message = 'Lapak Anda akan segera habis masa sewanya. Silakan periksa informasi masa berlaku lapak pada dashboard penjual.';

        foreach ($candidateLapaks as $lapak) {
            try {
                $sent = DB::transaction(function () use ($lapak, $now, $threshold, $message): bool {
                    /** @var Lapak|null $lockedLapak */
                    $lockedLapak = Lapak::query()
                        ->where('id', $lapak->id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        ! $lockedLapak instanceof Lapak
                        || $lockedLapak->status !== 'aktif'
                        || $lockedLapak->reminder_sent_at !== null
                        || $lockedLapak->expires_at->lessThanOrEqualTo($now)
                        || $lockedLapak->expires_at->greaterThan($threshold)
                    ) {
                        return false;
                    }

                    $this->notificationService->create(
                        $lockedLapak->user_id,
                        NotificationService::TYPE_LAPAK_EXPIRING,
                        $lockedLapak->id,
                        $message
                    );

                    $lockedLapak->reminder_sent_at = $now;
                    $lockedLapak->save();

                    return true;
                });

                if ($sent) {
                    $sentCount++;
                }
            } catch (Throwable $e) {
                Log::error('Gagal mengirim pengingat masa sewa lapak (FR-84): '.$e->getMessage(), [
                    'lapak_id' => $lapak->id,
                ]);
            }
        }

        return $sentCount;
    }

    /**
     * Bersihkan file foto sementara dari penyimpanan lokal melalui mekanisme aman PaymentActivationService.
     */
    protected function cleanupTransactionPhotos(Transaction $transaction): void
    {
        $this->activationService->cleanupTemporaryPhotos($transaction);
    }
}
