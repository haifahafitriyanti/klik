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
 * Layanan domain pengajuan banding penjual atas tindakan moderasi listing (PRD FR-53, FR-54, FR-55, FR-57).
 *
 * Urutan row locking kanonik:
 * Lapak (lockForUpdate) -> Listing (lockForUpdate) -> ModerationAction (lockForUpdate) -> Appeal (lockForUpdate)
 */
class AppealService
{
    public const int MIN_REASON_LENGTH = 10;

    public const int MAX_REASON_LENGTH = 2000;

    public function __construct(
        protected AppealConfigService $configService
    ) {}

    /**
     * Normalisasi alasan banding menjadi teks biasa bersih dan validasi panjang karakter.
     */
    public function normalizeReason(string $reason): string
    {
        $withoutTags = strip_tags($reason);
        $withoutControl = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $withoutTags) ?? '';
        $collapsed = trim(preg_replace('/\s+/u', ' ', $withoutControl) ?? '');

        if ($collapsed === '') {
            throw new DomainException('Alasan pengajuan banding wajib diisi.');
        }

        $length = mb_strlen($collapsed);

        if ($length < self::MIN_REASON_LENGTH) {
            throw new DomainException('Alasan pengajuan banding minimal '.self::MIN_REASON_LENGTH.' karakter.');
        }

        if ($length > self::MAX_REASON_LENGTH) {
            throw new DomainException('Alasan pengajuan banding maksimal '.self::MAX_REASON_LENGTH.' karakter.');
        }

        return $collapsed;
    }

    /**
     * Periksa apakah aktor merupakan pemilik lapak yang disetujui dan tidak ditangguhkan.
     */
    public function canSubmitAsOwner(?User $actor, Lapak $lapak): bool
    {
        return $actor instanceof User
            && $actor->isApproved()
            && ! $actor->isSuspended()
            && (int) $lapak->user_id === (int) $actor->id;
    }

    /**
     * Pastikan aktor memenuhi otorisasi pemilik lapak; lempar AuthorizationException jika tidak sah.
     */
    public function assertEligibleOwner(?User $actor, Lapak $lapak): User
    {
        if (! $actor instanceof User) {
            throw new AuthorizationException('Akses ditolak. Anda harus masuk terlebih dahulu untuk mengajukan banding.');
        }

        if ($actor->isSuspended()) {
            throw new AuthorizationException('Akses ditolak. Akun Anda sedang ditangguhkan.');
        }

        if (! $actor->isApproved()) {
            throw new AuthorizationException('Akses ditolak. Akun Anda belum diverifikasi untuk mengajukan banding.');
        }

        if ((int) $lapak->user_id !== (int) $actor->id) {
            throw new AuthorizationException('Akses ditolak. Anda bukan pemilik lapak dari listing ini.');
        }

        return $actor;
    }

    /**
     * Evaluasi seluruh aturan kelayakan pengajuan banding penjual.
     * Wajib dipanggil ulang setelah row lock kanonik diperoleh pada fase mutasi.
     *
     * @param  Collection<int, ModerationAction>|null  $lockedOpenActions
     * @param  Collection<int, Appeal>|null  $lockedAppeals
     * @return array{eligible: bool, reason: string|null, action: ModerationAction|null, next_nomor: int|null}
     */
    public function evaluateSubmitEligibility(
        ?User $actor,
        Listing $listing,
        ModerationAction|int $expectedAction,
        ?Lapak $lapak = null,
        ?CarbonInterface $now = null,
        ?Collection $lockedOpenActions = null,
        ?Collection $lockedAppeals = null
    ): array {
        if (! $this->configService->isEnabled()) {
            return [
                'eligible' => false,
                'reason' => 'Fitur pengajuan banding belum diaktifkan.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        $resolvedLapak = $lapak ?? $listing->lapak;
        if (! $resolvedLapak instanceof Lapak || (int) $listing->lapak_id !== (int) $resolvedLapak->id) {
            return [
                'eligible' => false,
                'reason' => 'Data lapak listing tidak ditemukan atau tidak konsisten.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        if (! $this->canSubmitAsOwner($actor, $resolvedLapak)) {
            return [
                'eligible' => false,
                'reason' => 'Aktor tidak memiliki hak otorisasi pemilik lapak yang sah untuk mengajukan banding.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        if ($listing->status !== 'tersembunyi') {
            return [
                'eligible' => false,
                'reason' => "Listing berstatus '{$listing->status}' tidak memenuhi syarat untuk pengajuan banding.",
                'action' => null,
                'next_nomor' => null,
            ];
        }

        if ($resolvedLapak->status !== 'jeda' || $resolvedLapak->paused_at === null) {
            return [
                'eligible' => false,
                'reason' => 'Lapak tidak berada dalam status jeda moderasi yang valid.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        if ($lockedOpenActions !== null) {
            $openActions = $lockedOpenActions;
        } else {
            $openActions = ModerationAction::query()
                ->where('listing_id', $listing->id)
                ->whereIn('status', ModerationService::OPEN_ACTION_STATUSES)
                ->orderByDesc('id')
                ->get();
        }

        if ($openActions->isEmpty()) {
            return [
                'eligible' => false,
                'reason' => 'Tidak ditemukan tindakan moderasi terbuka untuk diajukan banding.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        if ($openActions->count() > 1) {
            return [
                'eligible' => false,
                'reason' => 'Terdapat lebih dari satu tindakan moderasi terbuka yang ambigu pada listing ini.',
                'action' => null,
                'next_nomor' => null,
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
                'next_nomor' => null,
            ];
        }

        if ($openAction->status !== 'menunggu' || $openAction->resolved_at !== null) {
            return [
                'eligible' => false,
                'reason' => "Tindakan moderasi berstatus '{$openAction->status}' tidak dapat menerima pengajuan banding baru.",
                'action' => null,
                'next_nomor' => null,
            ];
        }

        if (! $this->configService->hasAdequateTcVersion($resolvedLapak->tc_version)) {
            return [
                'eligible' => false,
                'reason' => 'Lapak lama belum memiliki persetujuan syarat ketentuan versi terbaru (FR-27) sehingga tidak dapat memulai siklus banding otomatis.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        if ($openAction->deadline_activated_at === null) {
            return [
                'eligible' => false,
                'reason' => 'Tenggat waktu banding untuk tindakan moderasi ini belum diaktifkan.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        $referenceNow = $now ?? Carbon::now();
        if ($this->configService->isDeadlinePassed($referenceNow, $openAction->response_deadline)) {
            return [
                'eligible' => false,
                'reason' => 'Tenggat waktu pengajuan banding telah berakhir.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        $appeals = $lockedAppeals ?? Appeal::query()
            ->where('moderation_action_id', $openAction->id)
            ->orderBy('nomor_banding')
            ->get();

        $hasPendingAppeal = $appeals->contains(fn (Appeal $appeal): bool => $appeal->isMenunggu());
        if ($hasPendingAppeal) {
            return [
                'eligible' => false,
                'reason' => 'Masih terdapat pengajuan banding yang sedang menunggu keputusan admin.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        $attemptCount = $appeals->count();
        if ($attemptCount >= $this->configService->maxAttempts()) {
            return [
                'eligible' => false,
                'reason' => 'Kuota pengajuan banding maksimal ('.$this->configService->maxAttempts().' kali) telah habis.',
                'action' => null,
                'next_nomor' => null,
            ];
        }

        $nextNomor = $attemptCount + 1;

        return [
            'eligible' => true,
            'reason' => null,
            'action' => $openAction,
            'next_nomor' => $nextNomor,
        ];
    }

    /**
     * Ajukan banding penjual secara atomik dengan canonical row locking:
     * Lapak -> Listing -> ModerationAction -> Appeal.
     * Tidak mengubah status lapak, paused_at, maupun expires_at.
     */
    public function submit(
        ?User $actor,
        Listing|int $listing,
        ModerationAction|int $expectedAction,
        string $reason,
        ?string $buktiPath = null
    ): Appeal {
        if (! $this->configService->isEnabled()) {
            throw new DomainException('Fitur pengajuan banding belum diaktifkan.');
        }

        if (! $actor instanceof User) {
            throw new AuthorizationException('Akses ditolak. Anda harus masuk terlebih dahulu untuk mengajukan banding.');
        }

        $cleanReason = $this->normalizeReason($reason);

        if ($listing instanceof Listing) {
            $listingId = (int) $listing->id;
            $initialLapakId = (int) $listing->lapak_id;
        } else {
            $listingId = $listing;
            $foundLapakId = Listing::query()->whereKey($listingId)->value('lapak_id');
            if ($foundLapakId === null) {
                throw new DomainException('Listing untuk pengajuan banding tidak ditemukan.');
            }
            $initialLapakId = (int) $foundLapakId;
        }

        try {
            return DB::transaction(function () use ($actor, $listingId, $initialLapakId, $expectedAction, $cleanReason, $buktiPath): Appeal {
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

                // 3. Revalidasi otorisasi aktor terkini setelah lock diperoleh
                /** @var User|null $freshActor */
                $freshActor = User::query()->find($actor->id);
                $this->assertEligibleOwner($freshActor, $lockedLapak);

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

                // 6. Satu timestamp server konsisten untuk validasi tenggat & pencatatan
                $now = Carbon::now();

                $evaluation = $this->evaluateSubmitEligibility(
                    $freshActor,
                    $lockedListing,
                    $expectedAction,
                    $lockedLapak,
                    $now,
                    $lockedOpenActions,
                    $lockedAppeals
                );

                if (
                    ! $evaluation['eligible']
                    || ! $evaluation['action'] instanceof ModerationAction
                    || $evaluation['next_nomor'] === null
                ) {
                    throw new DomainException((string) $evaluation['reason']);
                }

                $openAction = $evaluation['action'];
                $nextNomor = $evaluation['next_nomor'];

                // 7. Buat Appeal baru dengan status eksplisit (tidak bergantung pada mass assignment status)
                $appeal = new Appeal([
                    'moderation_action_id' => $openAction->id,
                    'nomor_banding' => $nextNomor,
                    'alasan' => $cleanReason,
                    'bukti_path' => $buktiPath,
                    'submitted_at' => $now,
                ]);
                $appeal->status = 'menunggu';
                $appeal->save();

                // 8. Ubah status ModerationAction menjadi banding secara atomik (lapak tetap jeda, expires_at utuh)
                $openAction->update([
                    'status' => 'banding',
                ]);

                return $appeal->fresh() ?? $appeal;
            });
        } catch (QueryException $e) {
            if ($this->isUniqueAppealAttemptViolation($e)) {
                throw new DomainException('Pengajuan banding untuk siklus ini sudah tercatat. Muat ulang halaman untuk melihat status terbaru.');
            }

            throw $e;
        }
    }

    /**
     * Periksa apakah QueryException berasal dari pelanggaran UNIQUE (moderation_action_id, nomor_banding).
     */
    protected function isUniqueAppealAttemptViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = $exception->getMessage();

        if (! in_array($sqlState, ['23000', '23505'], true) && $driverCode !== 1062) {
            return false;
        }

        return str_contains($message, 'uq_appeals_action_nomor')
            || (str_contains($message, 'moderation_action_id') && str_contains($message, 'nomor_banding'));
    }
}
