<?php

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\Notification;
use App\Models\User;
use App\Services\AppealConfigService;
use App\Services\AppealDecisionService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->configService = new AppealConfigService;
    $this->notificationService = new NotificationService;
    $this->moderationService = new ModerationService($this->notificationService, $this->configService);
    $this->decisionService = new AppealDecisionService($this->configService, $this->moderationService, $this->notificationService);
    config()->set('klik.appeal.enabled', true);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{owner: User, hideAdmin: User, decideAdmin: User, lapak: Lapak, listing: Listing, action: ModerationAction, appeal: Appeal}
 */
function createAcceptableAppealScenario(Carbon $pausedAt, Carbon $originalExpiresAt, Carbon $now, ?Carbon $reminderSentAt = null): array
{
    Carbon::setTestNow($now);

    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $hideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $decideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    $lapak = Lapak::factory()->create([
        'user_id' => $owner->id,
        'status' => 'jeda',
        'paused_at' => $pausedAt,
        'expires_at' => $originalExpiresAt,
        'reminder_sent_at' => $reminderSentAt,
    ]);

    $listing = Listing::factory()->create([
        'lapak_id' => $lapak->id,
        'status' => 'tersembunyi',
        'judul' => 'ThinkPad X1 Carbon Gen 9',
    ]);

    $action = ModerationAction::factory()->create([
        'listing_id' => $listing->id,
        'admin_id' => $hideAdmin->id,
        'status' => 'banding',
        'hidden_at' => $pausedAt,
        'response_deadline' => $pausedAt->copy()->addHours(72),
        'resolved_at' => null,
        'resolved_by' => null,
    ]);

    $appeal = Appeal::factory()->nomor(1)->create([
        'moderation_action_id' => $action->id,
        'status' => 'menunggu',
        'bukti_path' => null,
        'submitted_at' => $pausedAt->copy()->addHour(),
    ]);

    return compact('owner', 'hideAdmin', 'decideAdmin', 'lapak', 'listing', 'action', 'appeal');
}

test('penerimaan banding setelah jeda panjang melewati expiry lama memulihkan listing, menggeser expiry sekali, mempertahankan reminder_sent_at, dan membuat tepat satu notifikasi appeal_result', function () {
    $pausedAt = Carbon::parse('2026-12-01 10:00:00');
    $originalExpiresAt = Carbon::parse('2026-12-05 10:00:00'); // sisa 4 hari saat dijeda
    $now = Carbon::parse('2026-12-17 10:00:00'); // jeda 16 hari (melewati expiry lama)
    $reminderSentAt = Carbon::parse('2026-11-30 09:00:00');

    $scenario = createAcceptableAppealScenario($pausedAt, $originalExpiresAt, $now, $reminderSentAt);

    $accepted = $this->decisionService->accept(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        'Foto dan spesifikasi sudah diperbaiki.'
    );

    // 4 hari tersisa sejak 17 Des 10:00 -> 21 Des 10:00
    $expectedExpiresAt = '2026-12-21 10:00:00';

    expect($accepted->status)->toBe('diterima')
        ->and($accepted->decided_by)->toBe($scenario['decideAdmin']->id)
        ->and($accepted->decided_at->toDateTimeString())->toBe('2026-12-17 10:00:00')
        ->and($accepted->catatan_admin)->toBe('Foto dan spesifikasi sudah diperbaiki.');

    $freshAction = $scenario['action']->fresh();
    $freshLapak = $scenario['lapak']->fresh();
    $freshListing = $scenario['listing']->fresh();

    expect($freshAction->status)->toBe('pulih')
        ->and($freshAction->admin_id)->toBe($scenario['hideAdmin']->id)
        ->and($freshAction->resolved_by)->toBe($scenario['decideAdmin']->id)
        ->and($freshAction->resolved_at->toDateTimeString())->toBe('2026-12-17 10:00:00')
        ->and($freshListing->status)->toBe('aktif')
        ->and($freshLapak->status)->toBe('aktif')
        ->and($freshLapak->paused_at)->toBeNull()
        ->and($freshLapak->expires_at->toDateTimeString())->toBe($expectedExpiresAt)
        ->and($freshLapak->reminder_sent_at->toDateTimeString())->toBe($reminderSentAt->toDateTimeString());

    // Tepat satu notifikasi appeal_result (tanpa duplikasi listing_restored)
    $notifications = Notification::query()->where('user_id', $scenario['owner']->id)->get();
    expect($notifications)->toHaveCount(1)
        ->and($notifications->first()->tipe)->toBe(NotificationService::TYPE_APPEAL_RESULT)
        ->and($notifications->first()->ref_id)->toBe($scenario['listing']->id)
        ->and($notifications->first()->pesan)->toContain('21 Desember 2026, 10:00 WIB');

    // Percobaan accept ganda ditolak dan tidak menggandakan perpanjangan masa sewa
    expect(fn () => $this->decisionService->accept(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal']
    ))->toThrow(DomainException::class);

    expect($scenario['lapak']->fresh()->expires_at->toDateTimeString())->toBe($expectedExpiresAt)
        ->and(Notification::query()->where('user_id', $scenario['owner']->id)->count())->toBe(1);
});

test('penerimaan banding dengan durasi jeda nol detik tidak mengubah expires_at dan tetap memulihkan listing', function () {
    $now = Carbon::parse('2026-12-17 10:00:00');
    $originalExpiresAt = Carbon::parse('2026-12-30 10:00:00');
    $scenario = createAcceptableAppealScenario($now, $originalExpiresAt, $now);

    $this->decisionService->accept(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal']
    );

    expect($scenario['lapak']->fresh()->expires_at->toDateTimeString())->toBe('2026-12-30 10:00:00')
        ->and($scenario['lapak']->fresh()->status)->toBe('aktif')
        ->and($scenario['listing']->fresh()->status)->toBe('aktif');
});

test('kegagalan pembuatan notifikasi me-rollback seluruh perubahan appeal, action, listing, dan lapak', function () {
    $pausedAt = Carbon::parse('2026-12-16 10:00:00');
    $originalExpiresAt = Carbon::parse('2026-12-30 10:00:00');
    $now = Carbon::parse('2026-12-17 10:00:00');
    $scenario = createAcceptableAppealScenario($pausedAt, $originalExpiresAt, $now);

    $failingNotificationService = new class extends NotificationService
    {
        public function create(User|int $user, string $tipe, ?int $refId, string $pesan): Notification
        {
            throw new RuntimeException('Simulasi kegagalan notifikasi');
        }
    };

    $serviceWithFailingNotif = new AppealDecisionService(
        $this->configService,
        $this->moderationService,
        $failingNotificationService
    );

    expect(fn () => $serviceWithFailingNotif->accept(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal']
    ))->toThrow(RuntimeException::class, 'Simulasi kegagalan notifikasi');

    expect($scenario['appeal']->fresh()->status)->toBe('menunggu')
        ->and($scenario['appeal']->fresh()->decided_at)->toBeNull()
        ->and($scenario['action']->fresh()->status)->toBe('banding')
        ->and($scenario['action']->fresh()->resolved_at)->toBeNull()
        ->and($scenario['listing']->fresh()->status)->toBe('tersembunyi')
        ->and($scenario['lapak']->fresh()->status)->toBe('jeda')
        ->and($scenario['lapak']->fresh()->paused_at->toDateTimeString())->toBe($pausedAt->toDateTimeString())
        ->and($scenario['lapak']->fresh()->expires_at->toDateTimeString())->toBe($originalExpiresAt->toDateTimeString());
});
