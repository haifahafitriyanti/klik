<?php

namespace App\Services;

use App\Enums\ModerationReason;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fondasi aturan domain, pemformatan alasan, otorisasi aktor, serta evaluasi kelayakan
 * tindakan moderasi listing (PRD FR-50, FR-51, FR-52, FR-57, FR-59, Bagian 9.4 & 9.5).
 *
 * Strategi locking kanonik untuk fase mutasi (Phase 2.2 & 2.3):
 * Lapak (lockForUpdate) -> Listing (lockForUpdate) -> ModerationAction (lockForUpdate)
 */
class ModerationService
{
    public function __construct(
        protected NotificationService $notificationService,
        protected ?AppealConfigService $appealConfigService = null
    ) {}

    /**
     * Batas maksimum panjang karakter catatan tambahan moderasi dari admin.
     */
    public const MAX_NOTE_LENGTH = 1000;

    /**
     * Durasi default pengisian kolom response_deadline (NOT NULL pada ERD v6) saat hide.
     * Pada Minggu 8 tenggat ini hanya pemenuhan skema dan belum diberlakukan aktif (FR-83 ditunda ke Minggu 9).
     */
    public const PLACEHOLDER_RESPONSE_DEADLINE_HOURS = 72;

    /**
     * Daftar status tindakan moderasi yang masih berstatus terbuka/aktif.
     *
     * @var list<string>
     */
    public const OPEN_ACTION_STATUSES = ['menunggu', 'banding'];

    /**
     * Kembalikan daftar opsi kode alasan resmi M1-M8 untuk kebutuhan UI admin.
     *
     * @return list<array{code: string, label: string, example: string}>
     */
    public function reasonOptions(): array
    {
        return ModerationReason::options();
    }

    /**
     * Validasi dan ubah kode alasan menjadi enum ModerationReason resmi.
     * Menolak kode di luar M1-M8 dan tidak pernah mempercayai label dari client.
     */
    public function resolveReason(ModerationReason|string $reasonCode): ModerationReason
    {
        if ($reasonCode instanceof ModerationReason) {
            return $reasonCode;
        }

        $normalizedCode = strtoupper(trim($reasonCode));
        $reason = ModerationReason::tryFrom($normalizedCode);

        if (! $reason instanceof ModerationReason) {
            throw new DomainException('Kode alasan moderasi tidak valid. Pilih salah satu dari M1 sampai M8.');
        }

        return $reason;
    }

    /**
     * Normalisasi catatan tambahan opsional menjadi teks biasa bersih.
     * Catatan kosong atau hanya whitespace dikembalikan sebagai null.
     */
    public function normalizeNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        // Hapus tag HTML/script dan karakter kontrol agar tersimpan sebagai teks biasa murni
        $withoutTags = strip_tags($note);
        $withoutControl = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $withoutTags) ?? '';
        $collapsed = trim(preg_replace('/\s+/u', ' ', $withoutControl) ?? '');

        if ($collapsed === '') {
            return null;
        }

        if (mb_strlen($collapsed) > self::MAX_NOTE_LENGTH) {
            throw new DomainException('Catatan tambahan moderasi maksimal '.self::MAX_NOTE_LENGTH.' karakter.');
        }

        return $collapsed;
    }

    /**
     * Bentuk teks kolom moderation_actions.alasan (TEXT NOT NULL) menggunakan label resmi PRD 9.5.
     * Label yang dikirim client diabaikan sepenuhnya; hanya kode resmi dan catatan bersih yang dipakai.
     */
    public function formatReasonText(ModerationReason|string $reasonCode, ?string $note = null): string
    {
        $reason = $this->resolveReason($reasonCode);
        $officialLabel = rtrim($reason->label(), '.');
        $cleanNote = $this->normalizeNote($note);

        if ($cleanNote === null) {
            return "{$officialLabel}.";
        }

        return "{$officialLabel}. Catatan: {$cleanNote}";
    }

    /**
     * Periksa apakah aktor merupakan administrator aktif yang sah untuk melakukan moderasi.
     */
    public function canModerate(?User $actor): bool
    {
        return $actor instanceof User && $actor->isAdmin() && ! $actor->isSuspended();
    }

    /**
     * Pastikan aktor memiliki hak moderasi admin, lempar AuthorizationException bila tidak sah.
     */
    public function assertAdminActor(?User $actor): User
    {
        if (! $this->canModerate($actor)) {
            throw new AuthorizationException('Akses ditolak. Hanya administrator aktif yang dapat melakukan tindakan moderasi.');
        }

        /** @var User $actor */
        return $actor;
    }

    /**
     * Evaluasi seluruh aturan kelayakan hide listing (FR-50, FR-52).
     * Wajib dipanggil kembali setelah row lock Lapak -> Listing diperoleh pada fase mutasi.
     *
     * @return array{eligible: bool, reason: string|null}
     */
    public function evaluateHideEligibility(
        ?User $actor,
        Listing $listing,
        ?Lapak $lapak = null,
        ModerationReason|string|null $reasonCode = 'M1',
        ?CarbonInterface $now = null
    ): array {
        if (! $this->canModerate($actor)) {
            return [
                'eligible' => false,
                'reason' => 'Aktor tidak memiliki hak otorisasi administrator untuk menyembunyikan listing.',
            ];
        }

        if ($reasonCode === null) {
            return [
                'eligible' => false,
                'reason' => 'Kode alasan moderasi wajib dipilih.',
            ];
        }

        try {
            $this->resolveReason($reasonCode);
        } catch (DomainException $e) {
            return [
                'eligible' => false,
                'reason' => $e->getMessage(),
            ];
        }

        $resolvedLapak = $lapak ?? $listing->lapak;
        if (! $resolvedLapak instanceof Lapak || (int) $listing->lapak_id !== (int) $resolvedLapak->id) {
            return [
                'eligible' => false,
                'reason' => 'Data lapak listing tidak ditemukan atau tidak konsisten.',
            ];
        }

        if ($listing->status !== 'aktif') {
            return [
                'eligible' => false,
                'reason' => "Listing berstatus '{$listing->status}' tidak dapat disembunyikan. Hanya listing aktif yang dapat di-hide.",
            ];
        }

        if ($resolvedLapak->status !== 'aktif') {
            return [
                'eligible' => false,
                'reason' => "Lapak berstatus '{$resolvedLapak->status}' tidak memenuhi syarat untuk di-hide.",
            ];
        }

        if ($resolvedLapak->paused_at !== null) {
            return [
                'eligible' => false,
                'reason' => 'Data jeda lapak tidak konsisten (paused_at terisi pada lapak aktif).',
            ];
        }

        $referenceNow = $now ?? Carbon::now();
        if ($resolvedLapak->expires_at->lessThanOrEqualTo($referenceNow)) {
            return [
                'eligible' => false,
                'reason' => 'Masa sewa lapak telah berakhir sehingga listing tidak dapat di-hide.',
            ];
        }

        $hasConflictingOpenAction = $listing->relationLoaded('moderationActions')
            ? $listing->moderationActions->contains(
                fn (ModerationAction $action): bool => in_array($action->status, self::OPEN_ACTION_STATUSES, true)
            )
            : ModerationAction::query()
                ->where('listing_id', $listing->id)
                ->whereIn('status', self::OPEN_ACTION_STATUSES)
                ->exists();

        if ($hasConflictingOpenAction) {
            return [
                'eligible' => false,
                'reason' => 'Terdapat tindakan moderasi yang masih aktif/terbuka pada listing ini.',
            ];
        }

        return [
            'eligible' => true,
            'reason' => null,
        ];
    }

    /**
     * Boolean wrapper kelayakan hide listing.
     */
    public function canHide(
        ?User $actor,
        Listing $listing,
        ?Lapak $lapak = null,
        ModerationReason|string|null $reasonCode = 'M1',
        ?CarbonInterface $now = null
    ): bool {
        return $this->evaluateHideEligibility($actor, $listing, $lapak, $reasonCode, $now)['eligible'];
    }

    /**
     * Validasi tegas kelayakan hide; melempar AuthorizationException atau DomainException bila tidak sah.
     */
    public function assertCanHide(
        ?User $actor,
        Listing $listing,
        ?Lapak $lapak = null,
        ModerationReason|string|null $reasonCode = null,
        ?CarbonInterface $now = null
    ): ModerationReason {
        $this->assertAdminActor($actor);

        if ($reasonCode === null) {
            throw new DomainException('Kode alasan moderasi wajib dipilih.');
        }

        $reason = $this->resolveReason($reasonCode);
        $evaluation = $this->evaluateHideEligibility($actor, $listing, $lapak, $reason, $now);

        if (! $evaluation['eligible']) {
            throw new DomainException((string) $evaluation['reason']);
        }

        return $reason;
    }

    /**
     * Sembunyikan listing aktif secara atomik, bekukan masa sewa lapak (jeda), dan catat riwayat ModerationAction
     * (PRD FR-50, FR-52, FR-57).
     *
     * Menggunakan urutan row locking kanonik: Lapak -> Listing -> ModerationAction.
     */
    public function hide(
        ?User $actor,
        Listing|int $listing,
        ModerationReason|string $reasonCode,
        ?string $note = null
    ): ModerationAction {
        $admin = $this->assertAdminActor($actor);
        $reason = $this->resolveReason($reasonCode);
        $cleanNote = $this->normalizeNote($note);
        $formattedReason = $this->formatReasonText($reason, $cleanNote);

        if ($listing instanceof Listing) {
            $listingId = (int) $listing->id;
            $initialLapakId = (int) $listing->lapak_id;
        } else {
            $listingId = $listing;
            $foundLapakId = Listing::query()->whereKey($listingId)->value('lapak_id');
            if ($foundLapakId === null) {
                throw new DomainException('Listing yang akan dimoderasi tidak ditemukan.');
            }
            $initialLapakId = (int) $foundLapakId;
        }

        return DB::transaction(function () use ($admin, $listingId, $initialLapakId, $reason, $cleanNote, $formattedReason): ModerationAction {
            // 1. Kunci baris Lapak terlebih dahulu (urutan kanonik ke-1)
            /** @var Lapak|null $lockedLapak */
            $lockedLapak = Lapak::query()
                ->where('id', $initialLapakId)
                ->lockForUpdate()
                ->first();

            // 2. Kunci baris Listing terbaru (urutan kanonik ke-2)
            /** @var Listing|null $lockedListing */
            $lockedListing = Listing::query()
                ->where('id', $listingId)
                ->lockForUpdate()
                ->first();

            if (
                ! $lockedLapak instanceof Lapak
                || ! $lockedListing instanceof Listing
                || (int) $lockedListing->lapak_id !== (int) $lockedLapak->id
            ) {
                throw new DomainException('Data lapak atau listing tidak ditemukan atau tidak konsisten.');
            }

            // 3. Kunci tindakan moderasi terbuka pada listing ini (urutan kanonik ke-3)
            $hasOpenAction = ModerationAction::query()
                ->where('listing_id', $lockedListing->id)
                ->whereIn('status', self::OPEN_ACTION_STATUSES)
                ->lockForUpdate()
                ->exists();

            if ($hasOpenAction) {
                throw new DomainException('Terdapat tindakan moderasi yang masih aktif/terbuka pada listing ini.');
            }

            // 4. Satu timestamp konsisten setelah seluruh lock diperoleh
            $now = Carbon::now();

            // 5. Ambil ulang aktor admin terkini & validasi ulang seluruh kelayakan hide tanpa relasi stale
            /** @var User|null $freshAdmin */
            $freshAdmin = User::query()->find($admin->id);
            $this->assertCanHide($freshAdmin, $lockedListing, $lockedLapak, $reason, $now);

            // 6. Ubah hanya status listing menjadi tersembunyi (active_lapak_id otomatis mengikuti generated column)
            $lockedListing->update([
                'status' => 'tersembunyi',
            ]);

            // 7. Bekukan masa sewa lapak menjadi jeda dengan timestamp yang identik (paused_at < expires_at terjamin)
            $lockedLapak->update([
                'status' => 'jeda',
                'paused_at' => $now,
            ]);

            // 8. Catat satu baris ModerationAction terbuka.
            // Aktifkan deadline & marker deadline_activated_at hanya bila fitur banding aktif dan lapak memenuhi FR-27 tc_version.
            $appealConfig = $this->appealConfigService ?? app(AppealConfigService::class);
            $isAppealCycleEligible = $appealConfig->isEnabled()
                && $appealConfig->hasAdequateTcVersion($lockedLapak->tc_version);

            $moderationAction = ModerationAction::create([
                'listing_id' => $lockedListing->id,
                'admin_id' => $freshAdmin->id,
                'kode_alasan' => $reason->value,
                'alasan' => $formattedReason,
                'hidden_at' => $now,
                'response_deadline' => $isAppealCycleEligible
                    ? $appealConfig->calculateDeadline($now)
                    : $now->copy()->addHours(self::PLACEHOLDER_RESPONSE_DEADLINE_HOURS),
                'deadline_activated_at' => $isAppealCycleEligible ? $now : null,
                'status' => 'menunggu',
                'resolved_at' => null,
            ]);

            // 9. Buat tepat satu notifikasi in-app kepada pemilik lapak dalam transaksi & koneksi DB yang sama (FR-51, FR-70)
            $this->notificationService->create(
                $lockedLapak->user_id,
                NotificationService::TYPE_LISTING_HIDDEN,
                $lockedListing->id,
                $this->buildHideNotificationMessage($lockedListing, $reason, $cleanNote)
            );

            return $moderationAction;
        });
    }

    /**
     * Evaluasi seluruh aturan kelayakan restore listing untuk scope Minggu 8 (FR-52, FR-59).
     * Mengizinkan pemulihan walaupun expires_at asli telah terlewat selama kondisi jeda valid.
     * Mendukung expectedActionId untuk mencegah stale/duplicate request lintas siklus moderasi.
     * Wajib dipanggil kembali setelah row lock Lapak -> Listing -> ModerationAction diperoleh.
     *
     * @param  Collection<int, ModerationAction>|null  $lockedOpenActions
     * @return array{eligible: bool, reason: string|null, action: ModerationAction|null}
     */
    public function evaluateRestoreEligibility(
        ?User $actor,
        Listing $listing,
        ?Lapak $lapak = null,
        ?CarbonInterface $now = null,
        ModerationAction|int|null $expectedAction = null,
        ?Collection $lockedOpenActions = null
    ): array {
        if (! $this->canModerate($actor)) {
            return [
                'eligible' => false,
                'reason' => 'Aktor tidak memiliki hak otorisasi administrator untuk memulihkan listing.',
                'action' => null,
            ];
        }

        $resolvedLapak = $lapak ?? $listing->lapak;
        if (! $resolvedLapak instanceof Lapak || (int) $listing->lapak_id !== (int) $resolvedLapak->id) {
            return [
                'eligible' => false,
                'reason' => 'Data lapak listing tidak ditemukan atau tidak konsisten.',
                'action' => null,
            ];
        }

        if ($listing->status !== 'tersembunyi') {
            return [
                'eligible' => false,
                'reason' => "Listing berstatus '{$listing->status}' tidak dapat dipulihkan. Hanya listing tersembunyi yang dapat di-restore.",
                'action' => null,
            ];
        }

        if ($resolvedLapak->status !== 'jeda') {
            return [
                'eligible' => false,
                'reason' => "Lapak berstatus '{$resolvedLapak->status}' tidak dapat dipulihkan melalui restore moderasi.",
                'action' => null,
            ];
        }

        $referenceNow = $now ?? Carbon::now();
        if ($resolvedLapak->paused_at === null) {
            return [
                'eligible' => false,
                'reason' => 'Waktu jeda (paused_at) tidak tersedia pada lapak yang sedang jeda.',
                'action' => null,
            ];
        }

        if ($resolvedLapak->paused_at->greaterThan($referenceNow)) {
            return [
                'eligible' => false,
                'reason' => 'Waktu jeda (paused_at) tidak konsisten karena berada di masa depan.',
                'action' => null,
            ];
        }

        if ($resolvedLapak->paused_at->greaterThanOrEqualTo($resolvedLapak->expires_at)) {
            return [
                'eligible' => false,
                'reason' => 'Data jeda tidak konsisten karena paused_at mencapai atau melewati expires_at asli.',
                'action' => null,
            ];
        }

        if ($lockedOpenActions !== null) {
            $openActions = $lockedOpenActions;
        } elseif ($listing->relationLoaded('moderationActions')) {
            $openActions = $listing->moderationActions
                ->filter(fn (ModerationAction $action): bool => in_array($action->status, self::OPEN_ACTION_STATUSES, true))
                ->sortByDesc('id')
                ->values();
        } else {
            $openActions = ModerationAction::query()
                ->where('listing_id', $listing->id)
                ->whereIn('status', self::OPEN_ACTION_STATUSES)
                ->orderByDesc('id')
                ->get();
        }

        if ($openActions->isEmpty()) {
            return [
                'eligible' => false,
                'reason' => 'Tidak ditemukan tindakan moderasi terbuka untuk dipulihkan.',
                'action' => null,
            ];
        }

        if ($openActions->count() > 1) {
            return [
                'eligible' => false,
                'reason' => 'Terdapat lebih dari satu tindakan moderasi aktif yang ambigu pada listing ini.',
                'action' => null,
            ];
        }

        /** @var ModerationAction $openAction */
        $openAction = $openActions->first();
        if ($openAction->status !== 'menunggu' || $openAction->resolved_at !== null) {
            return [
                'eligible' => false,
                'reason' => "Tindakan moderasi berstatus '{$openAction->status}' tidak memenuhi syarat pemulihan langsung Minggu 8.",
                'action' => null,
            ];
        }

        $appealConfig = $this->appealConfigService ?? app(AppealConfigService::class);
        if (
            $appealConfig->isEnabled()
            && $openAction->deadline_activated_at !== null
            && $appealConfig->hasAdequateTcVersion($resolvedLapak->tc_version)
            && $appealConfig->isDeadlinePassed($referenceNow, $openAction->response_deadline)
        ) {
            return [
                'eligible' => false,
                'reason' => 'Tenggat waktu banding telah berakhir sehingga pemulihan langsung tidak lagi diizinkan.',
                'action' => null,
            ];
        }

        if ($expectedAction !== null) {
            $expectedActionId = $expectedAction instanceof ModerationAction
                ? (int) $expectedAction->id
                : (int) $expectedAction;

            if ((int) $openAction->id !== $expectedActionId) {
                return [
                    'eligible' => false,
                    'reason' => 'Tindakan moderasi yang dirujuk sudah tidak aktif atau berasal dari siklus moderasi berbeda.',
                    'action' => null,
                ];
            }
        }

        $hasOtherActiveListing = $resolvedLapak->relationLoaded('activeListing')
            ? $resolvedLapak->activeListing !== null && (int) $resolvedLapak->activeListing->id !== (int) $listing->id
            : Listing::query()
                ->where('lapak_id', $resolvedLapak->id)
                ->where('status', 'aktif')
                ->exists();

        if ($hasOtherActiveListing) {
            return [
                'eligible' => false,
                'reason' => 'Lapak ini sudah memiliki listing aktif lain sehingga pemulihan ditolak.',
                'action' => null,
            ];
        }

        return [
            'eligible' => true,
            'reason' => null,
            'action' => $openAction,
        ];
    }

    /**
     * Boolean wrapper kelayakan restore listing.
     */
    public function canRestore(
        ?User $actor,
        Listing $listing,
        ?Lapak $lapak = null,
        ?CarbonInterface $now = null,
        ModerationAction|int|null $expectedAction = null
    ): bool {
        return $this->evaluateRestoreEligibility($actor, $listing, $lapak, $now, $expectedAction)['eligible'];
    }

    /**
     * Validasi tegas kelayakan restore; melempar AuthorizationException atau DomainException bila tidak sah
     * dan mengembalikan satu baris ModerationAction terbuka yang siap dipulihkan.
     *
     * @param  Collection<int, ModerationAction>|null  $lockedOpenActions
     */
    public function assertCanRestore(
        ?User $actor,
        Listing $listing,
        ?Lapak $lapak = null,
        ?CarbonInterface $now = null,
        ModerationAction|int|null $expectedAction = null,
        ?Collection $lockedOpenActions = null
    ): ModerationAction {
        $this->assertAdminActor($actor);

        $evaluation = $this->evaluateRestoreEligibility(
            $actor,
            $listing,
            $lapak,
            $now,
            $expectedAction,
            $lockedOpenActions
        );

        if (! $evaluation['eligible'] || ! $evaluation['action'] instanceof ModerationAction) {
            throw new DomainException((string) $evaluation['reason']);
        }

        return $evaluation['action'];
    }

    /**
     * Pulihkan listing tersembunyi pada lapak jeda secara atomik & idempoten,
     * geser expires_at sebesar durasi jeda aktual dalam detik tepat satu kali,
     * dan catat audit pemulih pada resolved_by tanpa menimpa admin_id pelaku hide (PRD FR-52, FR-57, FR-59).
     *
     * Menggunakan urutan row locking kanonik: Lapak -> Listing -> ModerationAction.
     */
    public function restore(
        ?User $actor,
        Listing|int $listing,
        ModerationAction|int|null $expectedAction = null
    ): ModerationAction {
        $admin = $this->assertAdminActor($actor);

        if ($listing instanceof Listing) {
            $listingId = (int) $listing->id;
            $initialLapakId = (int) $listing->lapak_id;
        } else {
            $listingId = $listing;
            $foundLapakId = Listing::query()->whereKey($listingId)->value('lapak_id');
            if ($foundLapakId === null) {
                throw new DomainException('Listing yang akan dipulihkan tidak ditemukan.');
            }
            $initialLapakId = (int) $foundLapakId;
        }

        try {
            return DB::transaction(function () use ($admin, $listingId, $initialLapakId, $expectedAction): ModerationAction {
                // 1. Kunci baris Lapak terlebih dahulu (urutan kanonik ke-1)
                /** @var Lapak|null $lockedLapak */
                $lockedLapak = Lapak::query()
                    ->where('id', $initialLapakId)
                    ->lockForUpdate()
                    ->first();

                // 2. Kunci baris Listing target & cek konflik listing aktif pada lapak ini (urutan kanonik ke-2)
                /** @var Listing|null $lockedListing */
                $lockedListing = Listing::query()
                    ->where('id', $listingId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $lockedLapak instanceof Lapak
                    || ! $lockedListing instanceof Listing
                    || (int) $lockedListing->lapak_id !== (int) $lockedLapak->id
                ) {
                    throw new DomainException('Data lapak atau listing tidak ditemukan atau tidak konsisten.');
                }

                $hasLockedActiveListing = Listing::query()
                    ->where('lapak_id', $lockedLapak->id)
                    ->where('status', 'aktif')
                    ->lockForUpdate()
                    ->exists();

                if ($hasLockedActiveListing) {
                    throw new DomainException('Lapak ini sudah memiliki listing aktif lain sehingga pemulihan ditolak.');
                }

                // 3. Kunci tindakan moderasi terbuka pada listing ini (urutan kanonik ke-3)
                /** @var Collection<int, ModerationAction> $lockedOpenActions */
                $lockedOpenActions = ModerationAction::query()
                    ->where('listing_id', $lockedListing->id)
                    ->whereIn('status', self::OPEN_ACTION_STATUSES)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->get();

                // 4. Satu timestamp konsisten setelah seluruh lock diperoleh
                $now = Carbon::now();

                // 5. Ambil ulang aktor admin terkini & validasi ulang seluruh kelayakan restore
                /** @var User|null $freshAdmin */
                $freshAdmin = User::query()->find($admin->id);
                $openAction = $this->assertCanRestore(
                    $freshAdmin,
                    $lockedListing,
                    $lockedLapak,
                    $now,
                    $expectedAction,
                    $lockedOpenActions
                );

                // 6–9. Jalankan primitive pemulihan atomik bersama (dipakai direct restore & accept banding)
                $adjustedExpiresAt = $this->restoreLockedResources(
                    $lockedLapak,
                    $lockedListing,
                    $openAction,
                    $freshAdmin,
                    $now
                );

                // 10. Buat tepat satu notifikasi pemulihan memakai expires_at final backend dalam transaksi & koneksi DB yang sama (FR-70)
                $this->notificationService->create(
                    $lockedLapak->user_id,
                    NotificationService::TYPE_LISTING_RESTORED,
                    $lockedListing->id,
                    $this->buildRestoreNotificationMessage($lockedListing, $adjustedExpiresAt)
                );

                return $openAction->fresh() ?? $openAction;
            });
        } catch (QueryException $e) {
            if ($this->isUniqueActiveLapakViolation($e)) {
                throw new DomainException('Gagal memulihkan listing: Lapak ini sudah memiliki listing aktif.');
            }

            throw $e;
        }
    }

    /**
     * Primitive pemulihan atomik bersama untuk direct restore (FR-59) dan penerimaan banding (FR-54).
     * Wajib dipanggil di dalam transaksi dengan row lock kanonik Lapak -> Listing -> ModerationAction.
     * Menggeser expires_at tepat satu kali sebesar durasi jeda aktual dalam detik dan mempertahankan reminder_sent_at.
     */
    public function restoreLockedResources(
        Lapak $lockedLapak,
        Listing $lockedListing,
        ModerationAction $openAction,
        User $admin,
        Carbon $now
    ): CarbonInterface {
        if ($lockedLapak->paused_at === null) {
            throw new DomainException('Waktu jeda (paused_at) tidak tersedia pada lapak yang sedang jeda.');
        }

        if ($lockedLapak->paused_at->greaterThan($now)) {
            throw new DomainException('Waktu jeda (paused_at) tidak konsisten karena berada di masa depan.');
        }

        if ($lockedLapak->paused_at->greaterThanOrEqualTo($lockedLapak->expires_at)) {
            throw new DomainException('Data jeda tidak konsisten karena paused_at mencapai atau melewati expires_at asli.');
        }

        $hasOtherActiveListing = Listing::query()
            ->where('lapak_id', $lockedLapak->id)
            ->where('status', 'aktif')
            ->where('id', '!=', $lockedListing->id)
            ->lockForUpdate()
            ->exists();

        if ($hasOtherActiveListing) {
            throw new DomainException('Lapak ini sudah memiliki listing aktif lain sehingga pemulihan ditolak.');
        }

        $pausedDurationSeconds = (int) $lockedLapak->paused_at->diffInSeconds($now, false);
        $adjustedExpiresAt = $lockedLapak->expires_at->copy()->addSeconds($pausedDurationSeconds);

        $lockedLapak->update([
            'status' => 'aktif',
            'expires_at' => $adjustedExpiresAt,
            'paused_at' => null,
        ]);

        $lockedListing->update([
            'status' => 'aktif',
        ]);

        $openAction->update([
            'status' => 'pulih',
            'resolved_at' => $now,
            'resolved_by' => $admin->id,
        ]);

        return $adjustedExpiresAt;
    }

    /**
     * Periksa apakah QueryException disebabkan oleh pelanggaran constraint UNIQUE active_lapak_id.
     */
    protected function isUniqueActiveLapakViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = $exception->getMessage();

        if (! in_array($sqlState, ['23000', '23505'], true) && $driverCode !== 1062) {
            return false;
        }

        return str_contains($message, 'uq_listings_active_lapak_id')
            || str_contains($message, 'listings.active_lapak_id')
            || str_contains($message, 'active_lapak_id');
    }

    /**
     * Bentuk pesan notifikasi in-app Bahasa Indonesia saat listing disembunyikan (PRD FR-51, FR-70).
     * Tidak menyertakan countdown atau instruksi banding karena merupakan cakupan Minggu 9.
     */
    protected function buildHideNotificationMessage(
        Listing $listing,
        ModerationReason $reason,
        ?string $cleanNote
    ): string {
        $judul = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $listing->judul)) ?? '');
        $officialLabel = rtrim($reason->label(), '.');
        $dashboardPath = route('dashboard', [], false);

        $parts = [
            "Listing laptop \"{$judul}\" telah disembunyikan oleh admin.",
            "Alasan moderasi ({$reason->value}): {$officialLabel}.",
        ];

        if ($cleanNote !== null) {
            $noteSentence = preg_match('/[.!?]$/u', $cleanNote) === 1
                ? $cleanNote
                : "{$cleanNote}.";
            $parts[] = "Catatan tambahan: {$noteSentence}";
        }

        $parts[] = 'Masa sewa lapak Anda dijeda sementara selama listing disembunyikan.';
        $parts[] = "Anda dapat memperbaiki data listing melalui Dashboard Penjual ({$dashboardPath}).";

        return implode(' ', $parts);
    }

    /**
     * Bentuk pesan notifikasi in-app Bahasa Indonesia saat listing dipulihkan (PRD FR-52, FR-70).
     * Menggunakan nilai tanggal berakhir sewa final dari backend tanpa menghitung ulang.
     */
    protected function buildRestoreNotificationMessage(
        Listing $listing,
        CarbonInterface $adjustedExpiresAt
    ): string {
        $judul = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $listing->judul)) ?? '');
        $formattedExpiry = $adjustedExpiresAt->copy()->locale('id')->translatedFormat('d F Y, H:i').' WIB';
        $dashboardPath = route('dashboard', [], false);

        return implode(' ', [
            "Listing laptop \"{$judul}\" telah dipulihkan oleh admin.",
            "Masa sewa lapak Anda kembali dilanjutkan dan berlaku hingga {$formattedExpiry}.",
            "Silakan kelola listing Anda melalui Dashboard Penjual ({$dashboardPath}).",
        ]);
    }
}
