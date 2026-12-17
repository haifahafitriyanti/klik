<?php

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\User;
use App\Services\AppealConfigService;
use App\Services\AppealService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->service = new AppealService(new AppealConfigService);
    config()->set('klik.appeal.enabled', true);
});

/**
 * Helper membuat skenario listing tersembunyi + lapak jeda + action menunggu yang valid untuk banding.
 *
 * @return array{owner: User, admin: User, lapak: Lapak, listing: Listing, action: ModerationAction}
 */
function createAppealableScenario(?Carbon $now = null, ?Carbon $deadline = null): array
{
    $reference = $now ?? Carbon::parse('2026-12-17 10:00:00');
    Carbon::setTestNow($reference);

    $owner = User::factory()->create([
        'status_verifikasi' => 'disetujui',
        'is_suspended' => false,
    ]);

    $admin = User::factory()->admin()->create([
        'status_verifikasi' => 'disetujui',
        'is_suspended' => false,
    ]);

    $lapak = Lapak::factory()->create([
        'user_id' => $owner->id,
        'status' => 'jeda',
        'paused_at' => $reference->copy()->subHour(),
        'expires_at' => $reference->copy()->addDays(30),
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
    ]);

    $listing = Listing::factory()->create([
        'lapak_id' => $lapak->id,
        'status' => 'tersembunyi',
    ]);

    $action = ModerationAction::factory()->create([
        'listing_id' => $listing->id,
        'admin_id' => $admin->id,
        'status' => 'menunggu',
        'hidden_at' => $reference->copy()->subHour(),
        'response_deadline' => $deadline ?? $reference->copy()->addHours(71),
        'deadline_activated_at' => $reference->copy()->subHour(),
        'resolved_at' => null,
        'resolved_by' => null,
    ]);

    return compact('owner', 'admin', 'lapak', 'listing', 'action');
}

afterEach(function () {
    Carbon::setTestNow();
});

test('pengajuan banding ditolak ketika feature flag default off', function () {
    config()->set('klik.appeal.enabled', false);
    $scenario = createAppealableScenario();

    expect(fn () => $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        'Foto produk sudah saya perbarui sesuai ketentuan.'
    ))->toThrow(DomainException::class, 'Fitur pengajuan banding belum diaktifkan.');

    expect(Appeal::query()->count())->toBe(0)
        ->and($scenario['action']->fresh()->status)->toBe('menunggu');
});

test('tamu, akun belum disetujui, akun ditangguhkan, dan bukan pemilik ditolak dengan AuthorizationException', function () {
    $scenario = createAppealableScenario();
    $unapproved = User::factory()->create(['status_verifikasi' => 'menunggu', 'is_suspended' => false]);
    $suspended = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => true]);
    $otherOwner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    expect(fn () => $this->service->submit(null, $scenario['listing'], $scenario['action'], 'Alasan banding yang cukup panjang.'))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $this->service->submit($otherOwner, $scenario['listing'], $scenario['action'], 'Alasan banding yang cukup panjang.'))
        ->toThrow(AuthorizationException::class);

    $scenario['owner']->forceFill(['status_verifikasi' => 'menunggu'])->save();
    expect(fn () => $this->service->submit($scenario['owner'], $scenario['listing'], $scenario['action'], 'Alasan banding yang cukup panjang.'))
        ->toThrow(AuthorizationException::class);

    $scenario['owner']->forceFill(['status_verifikasi' => 'disetujui', 'is_suspended' => true])->save();
    expect(fn () => $this->service->submit($scenario['owner'], $scenario['listing'], $scenario['action'], 'Alasan banding yang cukup panjang.'))
        ->toThrow(AuthorizationException::class);

    // Pastikan tidak ada mutasi apa pun
    expect($unapproved->id)->not->toBeNull()
        ->and($suspended->id)->not->toBeNull()
        ->and(Appeal::query()->count())->toBe(0)
        ->and($scenario['action']->fresh()->status)->toBe('menunggu');
});

test('pengajuan banding pertama berhasil, menghitung nomor server, mengubah action menjadi banding, tanpa mengubah lapak dan expiry', function () {
    $now = Carbon::parse('2026-12-17 10:00:00');
    $scenario = createAppealableScenario($now);
    $originalPausedAt = $scenario['lapak']->paused_at->toDateTimeString();
    $originalExpiresAt = $scenario['lapak']->expires_at->toDateTimeString();

    $appeal = $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        '<b>Saya sudah mengganti foto dan melengkapi spesifikasi laptop.</b>'
    );

    expect($appeal->moderation_action_id)->toBe($scenario['action']->id)
        ->and($appeal->nomor_banding)->toBe(1)
        ->and($appeal->status)->toBe('menunggu')
        ->and($appeal->alasan)->toBe('Saya sudah mengganti foto dan melengkapi spesifikasi laptop.')
        ->and($appeal->bukti_path)->toBeNull()
        ->and($appeal->submitted_at->toDateTimeString())->toBe('2026-12-17 10:00:00');

    $freshAction = $scenario['action']->fresh();
    $freshLapak = $scenario['lapak']->fresh();
    $freshListing = $scenario['listing']->fresh();

    expect($freshAction->status)->toBe('banding')
        ->and($freshListing->status)->toBe('tersembunyi')
        ->and($freshLapak->status)->toBe('jeda')
        ->and($freshLapak->paused_at->toDateTimeString())->toBe($originalPausedAt)
        ->and($freshLapak->expires_at->toDateTimeString())->toBe($originalExpiresAt);
});

test('pengajuan banding nomor 2 dan 3 berhasil setelah penolakan sebelumnya, sedangkan pengajuan ke-4 ditolak', function () {
    $now = Carbon::parse('2026-12-17 10:00:00');
    $scenario = createAppealableScenario($now);

    // Banding 1 sudah ditolak
    Appeal::factory()->nomor(1)->ditolak($scenario['admin']->id)->create([
        'moderation_action_id' => $scenario['action']->id,
        'bukti_path' => null,
    ]);

    $appeal2 = $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        'Pengajuan banding kedua dengan penjelasan tambahan.'
    );
    expect($appeal2->nomor_banding)->toBe(2)
        ->and($scenario['action']->fresh()->status)->toBe('banding');

    // Simulasi admin menolak banding 2 -> action kembali menunggu
    $appeal2->status = 'ditolak';
    $appeal2->decided_by = $scenario['admin']->id;
    $appeal2->decided_at = $now->copy()->addHour();
    $appeal2->save();
    ModerationAction::query()->whereKey($scenario['action']->id)->update(['status' => 'menunggu']);

    $appeal3 = $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        'Pengajuan banding ketiga dan terakhir dengan klarifikasi lengkap.'
    );
    expect($appeal3->nomor_banding)->toBe(3)
        ->and($scenario['action']->fresh()->status)->toBe('banding');

    // Simulasi banding 3 ditolak namun action dipaksa menunggu -> kuota tetap habis (maks 3)
    $appeal3->status = 'ditolak';
    $appeal3->decided_by = $scenario['admin']->id;
    $appeal3->decided_at = $now->copy()->addHours(2);
    $appeal3->save();
    ModerationAction::query()->whereKey($scenario['action']->id)->update(['status' => 'menunggu']);

    expect(fn () => $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        'Mencoba pengajuan banding keempat yang seharusnya ditolak.'
    ))->toThrow(DomainException::class, 'Kuota pengajuan banding maksimal (3 kali) telah habis.');

    expect(Appeal::query()->where('moderation_action_id', $scenario['action']->id)->count())->toBe(3);
});

test('pengajuan tepat pada batas deadline atau setelahnya ditolak, 1 detik sebelumnya diterima', function () {
    $deadline = Carbon::parse('2026-12-20 10:00:00');
    $scenario = createAppealableScenario($deadline->copy()->subHours(2), $deadline);

    // Tepat pada deadline -> ditolak (now >= deadline)
    Carbon::setTestNow($deadline);
    expect(fn () => $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        'Pengajuan tepat pada detik deadline.'
    ))->toThrow(DomainException::class, 'Tenggat waktu pengajuan banding telah berakhir.');

    // 1 detik setelah deadline -> ditolak
    Carbon::setTestNow($deadline->copy()->addSecond());
    expect(fn () => $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        'Pengajuan setelah deadline terlewati.'
    ))->toThrow(DomainException::class, 'Tenggat waktu pengajuan banding telah berakhir.');

    // 1 detik sebelum deadline -> diterima (now < deadline)
    Carbon::setTestNow($deadline->copy()->subSecond());
    $appeal = $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        'Pengajuan satu detik sebelum tenggat berakhir.'
    );

    expect($appeal->nomor_banding)->toBe(1)
        ->and($appeal->status)->toBe('menunggu');
});

test('pengajuan dengan expected moderation_action_id stale atau duplikat pending ditolak', function () {
    $scenario = createAppealableScenario();

    $oldAction = ModerationAction::factory()->create([
        'listing_id' => $scenario['listing']->id,
        'admin_id' => $scenario['admin']->id,
        'status' => 'pulih',
        'resolved_at' => now()->subDay(),
        'resolved_by' => $scenario['admin']->id,
    ]);

    // Stale action ID ditolak
    expect(fn () => $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $oldAction->id,
        'Mencoba memakai ID moderasi lama.'
    ))->toThrow(DomainException::class, 'Tindakan moderasi yang dirujuk sudah tidak aktif atau berasal dari siklus berbeda.');

    // Submit pertama sah -> status action menjadi banding
    $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action']->id,
        'Pengajuan pertama yang sah untuk siklus aktif.'
    );

    // Duplicate pending ditolak
    expect(fn () => $this->service->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action']->id,
        'Mencoba mengajukan banding ganda saat masih menunggu.'
    ))->toThrow(DomainException::class, "Tindakan moderasi berstatus 'banding' tidak dapat menerima pengajuan banding baru.");

    expect(Appeal::query()->count())->toBe(1);
});

test('pelanggaran unique constraint uq_appeals_action_nomor ditangani menjadi DomainException', function () {
    $service = new class(new AppealConfigService) extends AppealService
    {
        public function checkUniqueViolation(QueryException $e): bool
        {
            return $this->isUniqueAppealAttemptViolation($e);
        }
    };

    $uniqueException = new QueryException(
        'sqlite',
        'insert into "appeals" ...',
        [],
        new Exception('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: appeals.moderation_action_id, appeals.nomor_banding')
    );
    $uniqueException->errorInfo = ['23000', 1062, 'Duplicate entry for key uq_appeals_action_nomor'];

    $otherException = new QueryException(
        'sqlite',
        'select * from appeals',
        [],
        new Exception('SQLSTATE[HY000]: General error: database is locked')
    );
    $otherException->errorInfo = ['HY000', 5, 'database is locked'];

    expect($service->checkUniqueViolation($uniqueException))->toBeTrue()
        ->and($service->checkUniqueViolation($otherException))->toBeFalse();
});

test('rollback transaksi menghapus baris appeal jika pembaruan ModerationAction gagal', function () {
    $scenario = createAppealableScenario();

    ModerationAction::updating(function () {
        throw new RuntimeException('Simulasi kegagalan pembaruan action');
    });

    try {
        expect(fn () => $this->service->submit(
            $scenario['owner'],
            $scenario['listing'],
            $scenario['action'],
            'Alasan banding valid untuk menguji rollback transaksi.'
        ))->toThrow(RuntimeException::class, 'Simulasi kegagalan pembaruan action');
    } finally {
        ModerationAction::flushEventListeners();
    }

    expect(Appeal::query()->count())->toBe(0)
        ->and($scenario['action']->fresh()->status)->toBe('menunggu');
});
