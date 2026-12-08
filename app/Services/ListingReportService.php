<?php

namespace App\Services;

use App\Enums\ReportReason;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\Report;
use App\Models\User;
use App\Policies\ListingPolicy;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Layanan pelaporan listing oleh pembeli (PRD FR-44, FR-62 P1, T-34, T-35).
 *
 * Menegakkan urutan row lock kanonik Lapak -> Listing -> Report agar konsisten
 * dan bebas deadlock terhadap transaksi hide, markAsSold, edit, maupun kedaluwarsa.
 */
class ListingReportService
{
    public const DUPLICATE_ACTIVE_REPORT_MESSAGE = 'Anda sudah memiliki laporan aktif yang sedang diproses untuk listing ini.';

    public const INACTIVE_LISTING_MESSAGE = 'Listing ini sudah tidak aktif atau tidak lagi tayang di katalog sehingga tidak dapat dilaporkan.';

    public const FINAL_REPORT_STATUS_MESSAGE = 'Laporan yang sudah selesai bersifat final dan tidak dapat diubah kembali.';

    public const SKIP_REVIEW_STATUS_MESSAGE = 'Laporan berstatus menunggu harus ditandai sedang ditinjau terlebih dahulu sebelum diselesaikan.';

    public const STALE_REPORT_STATUS_MESSAGE = 'Status laporan sudah diperbarui sebelumnya. Muat ulang halaman untuk melihat status terbaru.';

    /**
     * Daftar status tujuan mutasi laporan yang sah dari antrean admin (siklus: menunggu -> ditinjau -> selesai).
     *
     * @var list<string>
     */
    public const ALLOWED_ADMIN_TARGET_STATUSES = ['ditinjau', 'selesai'];

    public function __construct(
        protected ListingPolicy $listingPolicy
    ) {}

    /**
     * Kembalikan daftar opsi alasan laporan resmi untuk kebutuhan validasi & UI.
     *
     * @return list<array{value: string, label: string}>
     */
    public function reasonOptions(): array
    {
        return ReportReason::options();
    }

    /**
     * Validasi dan ubah input alasan menjadi enum ReportReason resmi.
     */
    public function resolveReason(ReportReason|string $reason): ReportReason
    {
        if ($reason instanceof ReportReason) {
            return $reason;
        }

        $resolved = ReportReason::tryFrom(trim($reason));
        if (! $resolved instanceof ReportReason) {
            throw new DomainException('Alasan laporan tidak valid.');
        }

        return $resolved;
    }

    /**
     * Normalisasi catatan opsional menjadi teks biasa bersih tanpa tag HTML/karakter kontrol.
     * Catatan kosong atau hanya spasi dikembalikan sebagai null.
     */
    public function normalizeNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $withoutTags = strip_tags($note);
        $withoutControl = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $withoutTags) ?? '';
        $collapsed = trim(preg_replace('/\s+/u', ' ', $withoutControl) ?? '');

        if ($collapsed === '') {
            return null;
        }

        if (mb_strlen($collapsed) > Report::MAX_NOTE_LENGTH) {
            throw new DomainException('Catatan laporan maksimal '.Report::MAX_NOTE_LENGTH.' karakter.');
        }

        return $collapsed;
    }

    /**
     * Simpan laporan baru secara atomik setelah mengunci Lapak -> Listing dan memverifikasi ulang
     * kepemilikan, kelayakan pelapor, kelayakan tayang publik listing, serta ketiadaan laporan aktif ganda.
     */
    public function submit(
        ?User $actor,
        Listing|int $listing,
        ReportReason|string $reason,
        ?string $note = null
    ): Report {
        if (! $actor instanceof User) {
            throw new AuthorizationException('Anda harus masuk menggunakan akun mahasiswa yang disetujui untuk melaporkan listing.');
        }

        $resolvedReason = $this->resolveReason($reason);
        $cleanNote = $this->normalizeNote($note);

        if ($listing instanceof Listing) {
            $listingId = (int) $listing->id;
            $initialLapakId = (int) $listing->lapak_id;
        } else {
            $listingId = $listing;
            $foundLapakId = Listing::query()->whereKey($listingId)->value('lapak_id');
            if ($foundLapakId === null) {
                throw new DomainException('Listing yang akan dilaporkan tidak ditemukan.');
            }
            $initialLapakId = (int) $foundLapakId;
        }

        try {
            return DB::transaction(function () use ($actor, $listingId, $initialLapakId, $resolvedReason, $cleanNote): Report {
                // 1. Kunci baris Lapak terlebih dahulu (urutan kanonik ke-1)
                /** @var Lapak|null $lockedLapak */
                $lockedLapak = Lapak::query()
                    ->whereKey($initialLapakId)
                    ->lockForUpdate()
                    ->first();

                // 2. Kunci baris Listing terbaru (urutan kanonik ke-2)
                /** @var Listing|null $lockedListing */
                $lockedListing = Listing::query()
                    ->whereKey($listingId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $lockedLapak instanceof Lapak
                    || ! $lockedListing instanceof Listing
                    || (int) $lockedListing->lapak_id !== (int) $lockedLapak->id
                ) {
                    throw new DomainException('Listing yang akan dilaporkan tidak ditemukan.');
                }

                // 3. Ambil data segar pelapor & pemilik lapak setelah lock diperoleh
                /** @var User|null $freshReporter */
                $freshReporter = User::query()->find($actor->id);
                if (! $freshReporter instanceof User) {
                    throw new AuthorizationException('Akun pelapor tidak valid.');
                }

                $lockedListing->setRelation('lapak', $lockedLapak);
                if (! $this->listingPolicy->report($freshReporter, $lockedListing)) {
                    throw new AuthorizationException('Anda tidak berhak melaporkan listing ini.');
                }

                $now = Carbon::now();
                /** @var User|null $freshSeller */
                $freshSeller = User::query()->find($lockedLapak->user_id);

                if (! $this->listingPolicy->isReportablePublicState($lockedListing, $lockedLapak, $freshSeller, $now)) {
                    throw new DomainException(self::INACTIVE_LISTING_MESSAGE);
                }

                // 4. Kunci dan periksa laporan aktif milik pelapor pada listing ini
                $hasActiveReport = Report::query()
                    ->where('listing_id', $lockedListing->id)
                    ->where('reporter_id', $freshReporter->id)
                    ->whereIn('status', Report::ACTIVE_STATUSES)
                    ->lockForUpdate()
                    ->exists();

                if ($hasActiveReport) {
                    throw new DomainException(self::DUPLICATE_ACTIVE_REPORT_MESSAGE);
                }

                // 5. Simpan laporan baru dengan atribut eksplisit dari server (tanpa auto-hide, tanpa mengubah listing/lapak)
                return Report::create([
                    'listing_id' => $lockedListing->id,
                    'reporter_id' => $freshReporter->id,
                    'alasan' => $resolvedReason->value,
                    'catatan' => $cleanNote,
                    'status' => 'menunggu',
                ]);
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueActiveReportViolation($exception)) {
                throw new DomainException(self::DUPLICATE_ACTIVE_REPORT_MESSAGE);
            }

            throw $exception;
        }
    }

    /**
     * Tangani secara spesifik hanya pelanggaran UNIQUE uq_reports_one_active_per_user
     * tanpa menyembunyikan QueryException SQL lain yang tidak terkait.
     */
    public function isUniqueActiveReportViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = $exception->getMessage();

        $isUniqueState = in_array($sqlState, ['23000', '23505'], true)
            || in_array($driverCode, [1062, 19, 2067], true);

        if (! $isUniqueState) {
            return false;
        }

        return str_contains($message, 'uq_reports_one_active_per_user')
            || str_contains($message, 'uq_reports_one_active')
            || (str_contains($message, 'reports.listing_id') && str_contains($message, 'reports.active_reporter_id'));
    }

    /**
     * Perbarui status laporan pada antrean admin secara atomik mengikuti siklus ketat
     * menunggu -> ditinjau -> selesai (selesai bersifat final, tidak dapat diaktifkan kembali).
     *
     * Tidak melakukan auto-hide, auto-restore, perubahan status listing/lapak,
     * maupun pembuatan ModerationAction/Notification.
     */
    public function updateStatus(?User $actor, Report|int $report, string $nextStatus): Report
    {
        if (! $actor instanceof User || ! $this->listingPolicy->moderate($actor)) {
            throw new AuthorizationException('Hanya administrator aktif yang berhak memperbarui status laporan.');
        }

        $normalizedTarget = trim($nextStatus);
        if (! in_array($normalizedTarget, self::ALLOWED_ADMIN_TARGET_STATUSES, true)) {
            throw new DomainException('Status tujuan laporan tidak valid.');
        }

        $reportId = $report instanceof Report ? (int) $report->id : $report;

        return DB::transaction(function () use ($actor, $reportId, $normalizedTarget): Report {
            /** @var Report|null $lockedReport */
            $lockedReport = Report::query()
                ->whereKey($reportId)
                ->lockForUpdate()
                ->first();

            /** @var User|null $freshAdmin */
            $freshAdmin = User::query()->find($actor->id);
            if (! $freshAdmin instanceof User || ! $this->listingPolicy->moderate($freshAdmin)) {
                throw new AuthorizationException('Hanya administrator aktif yang berhak memperbarui status laporan.');
            }

            if (! $lockedReport instanceof Report) {
                throw new DomainException('Laporan listing tidak ditemukan.');
            }

            if ($lockedReport->status === 'selesai') {
                throw new DomainException(self::FINAL_REPORT_STATUS_MESSAGE);
            }

            if ($lockedReport->status === $normalizedTarget) {
                throw new DomainException(self::STALE_REPORT_STATUS_MESSAGE);
            }

            if ($lockedReport->status === 'menunggu' && $normalizedTarget === 'selesai') {
                throw new DomainException(self::SKIP_REVIEW_STATUS_MESSAGE);
            }

            if ($lockedReport->status !== 'menunggu' && $lockedReport->status !== 'ditinjau') {
                throw new DomainException('Perubahan status laporan tidak diizinkan.');
            }

            $lockedReport->status = $normalizedTarget;
            $lockedReport->save();

            return $lockedReport;
        });
    }
}
