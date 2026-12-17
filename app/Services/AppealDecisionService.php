<?php

namespace App\Services;

use App\Models\Appeal;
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
 * Fondasi otorisasi, pemisahan aktor, validasi, dan primitive transaksi atomik
 * untuk keputusan administrator atas pengajuan banding penjual (PRD FR-54–57, FR-62).
 *
 * Urutan row locking kanonik:
 * Lapak (lockForUpdate) -> Listing (lockForUpdate) -> ModerationAction (lockForUpdate) -> Appeal (lockForUpdate)
 */
class AppealDecisionService
{
    public const string DECISION_ACCEPT = 'diterima';

    public const string DECISION_REJECT = 'ditolak';

    /**
     * @var list<string>
     */
    public const array ALLOWED_DECISIONS = [
        self::DECISION_ACCEPT,
        self::DECISION_REJECT,
    ];

    public const int MIN_REJECTION_NOTE_LENGTH = 10;

    public const int MAX_NOTE_LENGTH = 1000;

    public function __construct(
        protected AppealConfigService $configService,
        protected ?ModerationService $moderationService = null,
        protected ?NotificationService $notificationService = null
    ) {}

    /**
     * Periksa apakah aktor merupakan administrator aktif yang sah untuk memutus banding.
     */
    public function canDecide(?User $actor): bool
    {
        return $actor instanceof User && $actor->isAdmin() && ! $actor->isSuspended();
    }

    /**
     * Pastikan aktor merupakan administrator aktif; lempar AuthorizationException jika tidak sah.
     */
    public function assertAdminActor(?User $actor): User
    {
        if (! $this->canDecide($actor)) {
            throw new AuthorizationException('Akses ditolak. Hanya administrator aktif yang dapat memutus pengajuan banding.');
        }

        /** @var User $actor */
        return $actor;
    }

    /**
     * Normalisasi catatan keputusan admin menjadi teks biasa bersih.
     * Penolakan wajib menyertakan alasan yang jelas (minimal 10 karakter); penerimaan bersifat opsional.
     */
    public function normalizeDecisionNote(?string $note, string $decision): ?string
    {
        if (! in_array($decision, self::ALLOWED_DECISIONS, true)) {
            throw new DomainException('Jenis keputusan banding tidak valid.');
        }

        $collapsed = '';
        if ($note !== null) {
            $withoutTags = strip_tags($note);
            $withoutControl = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $withoutTags) ?? '';
            $collapsed = trim(preg_replace('/\s+/u', ' ', $withoutControl) ?? '');
        }

        if ($collapsed === '') {
            if ($decision === self::DECISION_REJECT) {
                throw new DomainException('Alasan penolakan banding wajib diisi.');
            }

            return null;
        }

        $length = mb_strlen($collapsed);
        if ($decision === self::DECISION_REJECT && $length < self::MIN_REJECTION_NOTE_LENGTH) {
            throw new DomainException('Alasan penolakan banding minimal '.self::MIN_REJECTION_NOTE_LENGTH.' karakter.');
        }

        if ($length > self::MAX_NOTE_LENGTH) {
            throw new DomainException('Catatan keputusan banding maksimal '.self::MAX_NOTE_LENGTH.' karakter.');
        }

        return $collapsed;
    }

    /**
     * Evaluasi preferensi pemisahan administrator (keputusan bisnis #5 Phase 0.2).
     * Pemisahan admin adalah preferensi, bukan larangan mutlak; fallback diizinkan dengan audit trail.
     *
     * @return array{is_same_as_hide_admin: bool, has_other_active_admin: bool, is_preferred_actor: bool, is_fallback: bool, warning: string|null}
     */
    public function evaluateActorSeparation(User $admin, ModerationAction $action): array
    {
        $isSameAsHideAdmin = (int) $action->admin_id === (int) $admin->id;
        $hasOtherActiveAdmin = User::query()
            ->where('role', 'admin')
            ->where('is_suspended', false)
            ->where('id', '!=', $admin->id)
            ->exists();

        $warning = null;
        if ($isSameAsHideAdmin) {
            $warning = $hasOtherActiveAdmin
                ? 'Tersedia administrator aktif lain; disarankan keputusan banding diproses oleh admin yang berbeda dari pelaku hide.'
                : 'Fallback satu admin aktif: keputusan diproses oleh admin yang sama dengan pelaku hide dan dicatat pada audit trail.';
        }

        return [
            'is_same_as_hide_admin' => $isSameAsHideAdmin,
            'has_other_active_admin' => $hasOtherActiveAdmin,
            'is_preferred_actor' => ! $isSameAsHideAdmin,
            'is_fallback' => $isSameAsHideAdmin && ! $hasOtherActiveAdmin,
            'warning' => $warning,
        ];
    }

    /**
     * Evaluasi kelayakan keputusan admin atas pengajuan banding.
     * Wajib dipanggil ulang setelah row lock kanonik diperoleh.
     *
     * @param  Collection<int, ModerationAction>|null  $lockedOpenActions
     * @param  Collection<int, Appeal>|null  $lockedAppeals
     * @return array{
     *     eligible: bool,
     *     reason: string|null,
     *     action: ModerationAction|null,
     *     appeal: Appeal|null,
     *     actor_separation: array{is_same_as_hide_admin: bool, has_other_active_admin: bool, is_preferred_actor: bool, is_fallback: bool, warning: string|null}|null
     * }
     */
    public function evaluateDecisionEligibility(
        ?User $actor,
        Listing $listing,
        ModerationAction|int $expectedAction,
        Appeal|int $expectedAppeal,
        ?Lapak $lapak = null,
        ?Collection $lockedOpenActions = null,
        ?Collection $lockedAppeals = null
    ): array {
        if (! $this->configService->isEnabled()) {
            return [
                'eligible' => false,
                'reason' => 'Fitur banding belum diaktifkan.',
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        if (! $this->canDecide($actor)) {
            return [
                'eligible' => false,
                'reason' => 'Aktor tidak memiliki hak otorisasi administrator aktif untuk memutus banding.',
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        /** @var User $actor */
        $resolvedLapak = $lapak ?? $listing->lapak;
        if (! $resolvedLapak instanceof Lapak || (int) $listing->lapak_id !== (int) $resolvedLapak->id) {
            return [
                'eligible' => false,
                'reason' => 'Data lapak listing tidak ditemukan atau tidak konsisten.',
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        if ($listing->status !== 'tersembunyi' || $resolvedLapak->status !== 'jeda' || $resolvedLapak->paused_at === null) {
            return [
                'eligible' => false,
                'reason' => 'Status listing atau lapak tidak berada dalam kondisi jeda moderasi yang valid.',
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        $openActions = $lockedOpenActions ?? ModerationAction::query()
            ->where('listing_id', $listing->id)
            ->whereIn('status', ModerationService::OPEN_ACTION_STATUSES)
            ->orderByDesc('id')
            ->get();

        if ($openActions->count() !== 1) {
            return [
                'eligible' => false,
                'reason' => 'Tidak ditemukan tepat satu tindakan moderasi terbuka pada listing ini.',
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        /** @var ModerationAction $openAction */
        $openAction = $openActions->first();
        $expectedActionId = $expectedAction instanceof ModerationAction
            ? (int) $expectedAction->id
            : (int) $expectedAction;

        if ((int) $openAction->id !== $expectedActionId) {
            return [
                'eligible' => false,
                'reason' => 'Tindakan moderasi yang dirujuk sudah tidak aktif atau berasal dari siklus berbeda.',
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        if ($openAction->status !== 'banding' || $openAction->resolved_at !== null) {
            return [
                'eligible' => false,
                'reason' => "Tindakan moderasi berstatus '{$openAction->status}' tidak memiliki banding aktif yang dapat diputus.",
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        $appeals = $lockedAppeals ?? Appeal::query()
            ->where('moderation_action_id', $openAction->id)
            ->orderBy('nomor_banding')
            ->get();

        $pendingAppeals = $appeals->filter(fn (Appeal $item): bool => $item->isMenunggu())->values();
        if ($pendingAppeals->count() !== 1) {
            return [
                'eligible' => false,
                'reason' => 'Tidak ditemukan tepat satu pengajuan banding yang sedang menunggu keputusan.',
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        /** @var Appeal $pendingAppeal */
        $pendingAppeal = $pendingAppeals->first();
        /** @var Appeal|null $latestAppeal */
        $latestAppeal = $appeals->last();
        $expectedAppealId = $expectedAppeal instanceof Appeal
            ? (int) $expectedAppeal->id
            : (int) $expectedAppeal;

        if (
            ! $latestAppeal instanceof Appeal
            || (int) $pendingAppeal->id !== (int) $latestAppeal->id
            || (int) $pendingAppeal->id !== $expectedAppealId
            || $pendingAppeal->decided_at !== null
            || $pendingAppeal->decided_by !== null
        ) {
            return [
                'eligible' => false,
                'reason' => 'Pengajuan banding yang dirujuk sudah diputus sebelumnya atau bukan pengajuan terbaru.',
                'action' => null,
                'appeal' => null,
                'actor_separation' => null,
            ];
        }

        return [
            'eligible' => true,
            'reason' => null,
            'action' => $openAction,
            'appeal' => $pendingAppeal,
            'actor_separation' => $this->evaluateActorSeparation($actor, $openAction),
        ];
    }

    /**
     * Primitive transaksi atomik untuk eksekusi keputusan banding (accept/reject pada fase 2.2 & 2.3).
     * Memperoleh lock kanonik Lapak -> Listing -> ModerationAction -> Appeal dan merevalidasi seluruh aturan sebelum callback.
     *
     * @template TResult
     *
     * @param  callable(array{
     *     admin: User,
     *     lapak: Lapak,
     *     listing: Listing,
     *     action: ModerationAction,
     *     appeal: Appeal,
     *     appeals: Collection<int, Appeal>,
     *     note: string|null,
     *     now: Carbon,
     *     actor_separation: array{is_same_as_hide_admin: bool, has_other_active_admin: bool, is_preferred_actor: bool, is_fallback: bool, warning: string|null}
     * }): TResult  $callback
     * @return TResult
     */
    public function withLockedDecisionContext(
        ?User $actor,
        Listing|int $listing,
        ModerationAction|int $expectedAction,
        Appeal|int $expectedAppeal,
        string $decision,
        ?string $note,
        callable $callback
    ): mixed {
        if (! $this->configService->isEnabled()) {
            throw new DomainException('Fitur banding belum diaktifkan.');
        }

        $admin = $this->assertAdminActor($actor);
        $cleanNote = $this->normalizeDecisionNote($note, $decision);

        if ($listing instanceof Listing) {
            $listingId = (int) $listing->id;
            $initialLapakId = (int) $listing->lapak_id;
        } else {
            $listingId = $listing;
            $foundLapakId = Listing::query()->whereKey($listingId)->value('lapak_id');
            if ($foundLapakId === null) {
                throw new DomainException('Listing terkait pengajuan banding tidak ditemukan.');
            }
            $initialLapakId = (int) $foundLapakId;
        }

        return DB::transaction(function () use ($admin, $listingId, $initialLapakId, $expectedAction, $expectedAppeal, $cleanNote, $callback) {
            // 1. Kunci baris Lapak (urutan kanonik ke-1)
            /** @var Lapak|null $lockedLapak */
            $lockedLapak = Lapak::query()
                ->where('id', $initialLapakId)
                ->lockForUpdate()
                ->first();

            // 2. Kunci baris Listing (urutan kanonik ke-2)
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

            // 3. Revalidasi admin aktif terkini setelah lock
            /** @var User|null $freshAdmin */
            $freshAdmin = User::query()->find($admin->id);
            $verifiedAdmin = $this->assertAdminActor($freshAdmin);

            // 4. Kunci tindakan moderasi terbuka pada listing ini (urutan kanonik ke-3)
            /** @var Collection<int, ModerationAction> $lockedOpenActions */
            $lockedOpenActions = ModerationAction::query()
                ->where('listing_id', $lockedListing->id)
                ->whereIn('status', ModerationService::OPEN_ACTION_STATUSES)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            /** @var ModerationAction|null $candidateAction */
            $candidateAction = $lockedOpenActions->count() === 1 ? $lockedOpenActions->first() : null;

            // 5. Kunci seluruh baris Appeal pada tindakan moderasi terkait (urutan kanonik ke-4)
            /** @var Collection<int, Appeal> $lockedAppeals */
            $lockedAppeals = $candidateAction instanceof ModerationAction
                ? Appeal::query()
                    ->where('moderation_action_id', $candidateAction->id)
                    ->orderBy('nomor_banding')
                    ->lockForUpdate()
                    ->get()
                : new Collection;

            $evaluation = $this->evaluateDecisionEligibility(
                $verifiedAdmin,
                $lockedListing,
                $expectedAction,
                $expectedAppeal,
                $lockedLapak,
                $lockedOpenActions,
                $lockedAppeals
            );

            if (
                ! $evaluation['eligible']
                || ! $evaluation['action'] instanceof ModerationAction
                || ! $evaluation['appeal'] instanceof Appeal
                || $evaluation['actor_separation'] === null
            ) {
                throw new DomainException((string) $evaluation['reason']);
            }

            return $callback([
                'admin' => $verifiedAdmin,
                'lapak' => $lockedLapak,
                'listing' => $lockedListing,
                'action' => $evaluation['action'],
                'appeal' => $evaluation['appeal'],
                'appeals' => $lockedAppeals,
                'note' => $cleanNote,
                'now' => Carbon::now(),
                'actor_separation' => $evaluation['actor_separation'],
            ]);
        });
    }

    /**
     * Terima pengajuan banding penjual dan pulihkan listing + lapak secara atomik dalam satu transaksi (FR-52, FR-57, FR-70).
     * Menggunakan kembali primitive restoreLockedResources dari ModerationService tanpa duplikasi logika atau double extension.
     */
    public function accept(
        ?User $actor,
        Listing|int $listing,
        ModerationAction|int $expectedAction,
        Appeal|int $expectedAppeal,
        ?string $note = null
    ): Appeal {
        $moderationService = $this->moderationService ?? app(ModerationService::class);
        $notificationService = $this->notificationService ?? app(NotificationService::class);

        try {
            return $this->withLockedDecisionContext(
                $actor,
                $listing,
                $expectedAction,
                $expectedAppeal,
                self::DECISION_ACCEPT,
                $note,
                function (array $ctx) use ($moderationService, $notificationService): Appeal {
                    $adjustedExpiresAt = $moderationService->restoreLockedResources(
                        $ctx['lapak'],
                        $ctx['listing'],
                        $ctx['action'],
                        $ctx['admin'],
                        $ctx['now']
                    );

                    /** @var Appeal $appeal */
                    $appeal = $ctx['appeal'];
                    $appeal->status = self::DECISION_ACCEPT;
                    $appeal->decided_by = $ctx['admin']->id;
                    $appeal->catatan_admin = $ctx['note'];
                    $appeal->decided_at = $ctx['now'];
                    $appeal->batas_banding_berikutnya = null;
                    $appeal->save();

                    $notificationService->create(
                        $ctx['lapak']->user_id,
                        NotificationService::TYPE_APPEAL_RESULT,
                        $ctx['listing']->id,
                        $this->buildAcceptedNotificationMessage($ctx['listing'], $adjustedExpiresAt, $ctx['note'])
                    );

                    return $appeal->fresh() ?? $appeal;
                }
            );
        } catch (QueryException $e) {
            if ($this->isUniqueActiveLapakViolation($e)) {
                throw new DomainException('Gagal menerima banding: Lapak ini sudah memiliki listing aktif.');
            }

            throw $e;
        }
    }

    /**
     * Tolak pengajuan banding penjual secara atomik dalam satu transaksi kanonik (FR-54–57, FR-70).
     * - Penolakan ke-1 dan ke-2: action kembali menunggu dengan deadline baru dihitung dari waktu keputusan server.
     * - Penolakan ke-3: menutup lapak permanen (hangus/ditutup, paused_at dipertahankan sebagai histori) HANYA bila FR-27 tc_version sah.
     */
    public function reject(
        ?User $actor,
        Listing|int $listing,
        ModerationAction|int $expectedAction,
        Appeal|int $expectedAppeal,
        string $reason
    ): Appeal {
        $notificationService = $this->notificationService ?? app(NotificationService::class);

        return $this->withLockedDecisionContext(
            $actor,
            $listing,
            $expectedAction,
            $expectedAppeal,
            self::DECISION_REJECT,
            $reason,
            function (array $ctx) use ($notificationService): Appeal {
                /** @var Appeal $appeal */
                $appeal = $ctx['appeal'];
                /** @var ModerationAction $action */
                $action = $ctx['action'];
                /** @var Lapak $lapak */
                $lapak = $ctx['lapak'];
                /** @var Listing $listing */
                $listing = $ctx['listing'];
                /** @var User $admin */
                $admin = $ctx['admin'];
                /** @var Carbon $now */
                $now = $ctx['now'];
                /** @var string $cleanNote */
                $cleanNote = (string) $ctx['note'];

                $isFinalAttempt = $appeal->nomor_banding >= $this->configService->maxAttempts();

                if ($isFinalAttempt) {
                    if (! $this->configService->hasAdequateTcVersion($lapak->tc_version)) {
                        throw new DomainException(
                            'Penutupan permanen ditolak: lapak lama belum memiliki persetujuan syarat ketentuan versi terbaru (FR-27).'
                        );
                    }

                    $appeal->status = self::DECISION_REJECT;
                    $appeal->decided_by = $admin->id;
                    $appeal->catatan_admin = $cleanNote;
                    $appeal->decided_at = $now;
                    $appeal->batas_banding_berikutnya = null;
                    $appeal->save();

                    $action->update([
                        'status' => 'hangus',
                        'resolved_at' => $now,
                        'resolved_by' => $admin->id,
                    ]);

                    // Pertahankan paused_at sebagai histori terminal sesuai keputusan #6 Phase 0.2
                    $lapak->update([
                        'status' => 'ditutup',
                    ]);

                    $notificationService->create(
                        $lapak->user_id,
                        NotificationService::TYPE_LAPAK_CLOSED,
                        $listing->id,
                        $this->buildThirdRejectionClosureMessage($listing, $cleanNote)
                    );

                    return $appeal->fresh() ?? $appeal;
                }

                $nextDeadline = $this->configService->calculateDeadline($now);
                $remainingAttempts = max(0, $this->configService->maxAttempts() - $appeal->nomor_banding);

                $appeal->status = self::DECISION_REJECT;
                $appeal->decided_by = $admin->id;
                $appeal->catatan_admin = $cleanNote;
                $appeal->decided_at = $now;
                $appeal->batas_banding_berikutnya = Carbon::instance($nextDeadline);
                $appeal->save();

                $action->update([
                    'status' => 'menunggu',
                    'response_deadline' => $nextDeadline,
                ]);

                $notificationService->create(
                    $lapak->user_id,
                    NotificationService::TYPE_APPEAL_RESULT,
                    $listing->id,
                    $this->buildRetryRejectionMessage($listing, $appeal->nomor_banding, $remainingAttempts, $nextDeadline, $cleanNote)
                );

                return $appeal->fresh() ?? $appeal;
            }
        );
    }

    /**
     * Bentuk pesan notifikasi in-app Bahasa Indonesia ketika banding ke-1 atau ke-2 ditolak (FR-70).
     */
    protected function buildRetryRejectionMessage(
        Listing $listing,
        int $nomorBanding,
        int $remainingAttempts,
        CarbonInterface $nextDeadline,
        string $cleanNote
    ): string {
        $judul = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $listing->judul)) ?? '');
        $formattedDeadline = $nextDeadline->copy()->locale('id')->translatedFormat('d F Y, H:i').' WIB';
        $noteSentence = preg_match('/[.!?]$/u', $cleanNote) === 1 ? $cleanNote : "{$cleanNote}.";
        $dashboardPath = route('dashboard', [], false);

        return implode(' ', [
            "Pengajuan banding ke-{$nomorBanding} untuk listing laptop \"{$judul}\" ditolak oleh admin.",
            "Alasan penolakan: {$noteSentence}",
            "Anda masih memiliki {$remainingAttempts} kesempatan banding tersisa hingga {$formattedDeadline}.",
            "Perbaiki listing dan ajukan banding kembali melalui Dashboard Penjual ({$dashboardPath}).",
        ]);
    }

    /**
     * Bentuk pesan notifikasi in-app Bahasa Indonesia ketika banding ke-3 ditolak dan lapak ditutup permanen (FR-56, FR-70).
     */
    protected function buildThirdRejectionClosureMessage(
        Listing $listing,
        string $cleanNote
    ): string {
        $judul = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $listing->judul)) ?? '');
        $noteSentence = preg_match('/[.!?]$/u', $cleanNote) === 1 ? $cleanNote : "{$cleanNote}.";
        $dashboardPath = route('dashboard', [], false);

        return implode(' ', [
            "Pengajuan banding ke-3 untuk listing laptop \"{$judul}\" ditolak oleh admin.",
            "Alasan penolakan: {$noteSentence}",
            'Batas maksimal pengajuan banding telah tercapai sehingga lapak Anda ditutup secara permanen dan sisa masa sewa dinyatakan hangus sesuai syarat ketentuan.',
            "Lihat riwayat pada Dashboard Penjual ({$dashboardPath}).",
        ]);
    }

    /**
     * Bentuk pesan notifikasi in-app Bahasa Indonesia ketika banding diterima dan listing dipulihkan (FR-70).
     */
    protected function buildAcceptedNotificationMessage(
        Listing $listing,
        CarbonInterface $adjustedExpiresAt,
        ?string $cleanNote
    ): string {
        $judul = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $listing->judul)) ?? '');
        $formattedExpiry = $adjustedExpiresAt->copy()->locale('id')->translatedFormat('d F Y, H:i').' WIB';
        $dashboardPath = route('dashboard', [], false);

        $parts = [
            "Banding Anda untuk listing laptop \"{$judul}\" telah diterima oleh admin.",
            "Listing telah dipulihkan dan masa sewa lapak Anda kembali aktif hingga {$formattedExpiry}.",
        ];

        if ($cleanNote !== null) {
            $noteSentence = preg_match('/[.!?]$/u', $cleanNote) === 1
                ? $cleanNote
                : "{$cleanNote}.";
            $parts[] = "Catatan admin: {$noteSentence}";
        }

        $parts[] = "Silakan kelola listing Anda melalui Dashboard Penjual ({$dashboardPath}).";

        return implode(' ', $parts);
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
}
