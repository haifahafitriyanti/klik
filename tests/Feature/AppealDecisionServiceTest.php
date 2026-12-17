<?php

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\User;
use App\Services\AppealConfigService;
use App\Services\AppealDecisionService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->configService = new AppealConfigService;
    $this->decisionService = new AppealDecisionService($this->configService);
    $this->moderationService = new ModerationService(new NotificationService, $this->configService);
    config()->set('klik.appeal.enabled', true);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{owner: User, hideAdmin: User, lapak: Lapak, listing: Listing, action: ModerationAction, appeal: Appeal}
 */
function createPendingDecisionScenario(?Carbon $now = null): array
{
    $reference = $now ?? Carbon::parse('2026-12-17 10:00:00');
    Carbon::setTestNow($reference);

    $owner = User::factory()->create([
        'status_verifikasi' => 'disetujui',
        'is_suspended' => false,
    ]);

    $hideAdmin = User::factory()->admin()->create([
        'status_verifikasi' => 'disetujui',
        'is_suspended' => false,
    ]);

    $lapak = Lapak::factory()->create([
        'user_id' => $owner->id,
        'status' => 'jeda',
        'paused_at' => $reference->copy()->subHours(2),
        'expires_at' => $reference->copy()->addDays(30),
    ]);

    $listing = Listing::factory()->create([
        'lapak_id' => $lapak->id,
        'status' => 'tersembunyi',
    ]);

    $action = ModerationAction::factory()->create([
        'listing_id' => $listing->id,
        'admin_id' => $hideAdmin->id,
        'status' => 'banding',
        'hidden_at' => $reference->copy()->subHours(2),
        'response_deadline' => $reference->copy()->addHours(70),
        'resolved_at' => null,
        'resolved_by' => null,
    ]);

    $appeal = Appeal::factory()->nomor(1)->create([
        'moderation_action_id' => $action->id,
        'status' => 'menunggu',
        'bukti_path' => null,
        'submitted_at' => $reference->copy()->subHour(),
    ]);

    return compact('owner', 'hideAdmin', 'lapak', 'listing', 'action', 'appeal');
}

test('non-admin, tamu, dan admin ditangguhkan ditolak dengan AuthorizationException', function () {
    $scenario = createPendingDecisionScenario();
    $suspendedAdmin = User::factory()->admin()->create(['is_suspended' => true]);

    expect(fn () => $this->decisionService->withLockedDecisionContext(
        null,
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        AppealDecisionService::DECISION_ACCEPT,
        null,
        fn () => true
    ))->toThrow(AuthorizationException::class);

    expect(fn () => $this->decisionService->withLockedDecisionContext(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        AppealDecisionService::DECISION_ACCEPT,
        null,
        fn () => true
    ))->toThrow(AuthorizationException::class);

    expect(fn () => $this->decisionService->withLockedDecisionContext(
        $suspendedAdmin,
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        AppealDecisionService::DECISION_ACCEPT,
        null,
        fn () => true
    ))->toThrow(AuthorizationException::class);
});

test('pemisahan admin mengutamakan admin berbeda dan mengizinkan fallback satu admin dengan metadata audit', function () {
    $scenario = createPendingDecisionScenario();

    // Hanya 1 admin aktif -> fallback diizinkan
    $fallbackResult = $this->decisionService->withLockedDecisionContext(
        $scenario['hideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        AppealDecisionService::DECISION_ACCEPT,
        null,
        fn (array $ctx): array => $ctx['actor_separation']
    );

    expect($fallbackResult['is_same_as_hide_admin'])->toBeTrue()
        ->and($fallbackResult['has_other_active_admin'])->toBeFalse()
        ->and($fallbackResult['is_fallback'])->toBeTrue()
        ->and($fallbackResult['warning'])->not->toBeNull();

    // Tambah admin aktif kedua -> admin berbeda adalah aktor preferensi
    $secondAdmin = User::factory()->admin()->create(['is_suspended' => false]);
    $preferredResult = $this->decisionService->withLockedDecisionContext(
        $secondAdmin,
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        AppealDecisionService::DECISION_ACCEPT,
        null,
        fn (array $ctx): array => $ctx['actor_separation']
    );

    expect($preferredResult['is_same_as_hide_admin'])->toBeFalse()
        ->and($preferredResult['is_preferred_actor'])->toBeTrue()
        ->and($preferredResult['is_fallback'])->toBeFalse()
        ->and($preferredResult['warning'])->toBeNull();
});

test('penolakan wajib menyertakan alasan minimal 10 karakter teks biasa, sedangkan penerimaan opsional', function () {
    $scenario = createPendingDecisionScenario();

    expect(fn () => $this->decisionService->normalizeDecisionNote('', AppealDecisionService::DECISION_REJECT))
        ->toThrow(DomainException::class, 'Alasan penolakan banding wajib diisi.');

    expect(fn () => $this->decisionService->normalizeDecisionNote('Terlalu', AppealDecisionService::DECISION_REJECT))
        ->toThrow(DomainException::class, 'Alasan penolakan banding minimal 10 karakter.');

    expect($this->decisionService->normalizeDecisionNote('<b>Foto belum sesuai spesifikasi asli.</b>', AppealDecisionService::DECISION_REJECT))
        ->toBe('Foto belum sesuai spesifikasi asli.')
        ->and($this->decisionService->normalizeDecisionNote(null, AppealDecisionService::DECISION_ACCEPT))
        ->toBeNull();
});

test('keputusan dengan expected action/appeal stale atau banding yang sudah final ditolak', function () {
    $scenario = createPendingDecisionScenario();

    // Expected action ID salah (stale/cross-cycle)
    expect(fn () => $this->decisionService->withLockedDecisionContext(
        $scenario['hideAdmin'],
        $scenario['listing'],
        $scenario['action']->id + 999,
        $scenario['appeal']->id,
        AppealDecisionService::DECISION_ACCEPT,
        null,
        fn () => true
    ))->toThrow(DomainException::class, 'Tindakan moderasi yang dirujuk sudah tidak aktif atau berasal dari siklus berbeda.');

    // Expected appeal ID salah
    expect(fn () => $this->decisionService->withLockedDecisionContext(
        $scenario['hideAdmin'],
        $scenario['listing'],
        $scenario['action']->id,
        $scenario['appeal']->id + 999,
        AppealDecisionService::DECISION_ACCEPT,
        null,
        fn () => true
    ))->toThrow(DomainException::class, 'Pengajuan banding yang dirujuk sudah diputus sebelumnya atau bukan pengajuan terbaru.');

    // Banding sudah final (duplicate decision)
    $scenario['appeal']->status = 'diterima';
    $scenario['appeal']->decided_by = $scenario['hideAdmin']->id;
    $scenario['appeal']->decided_at = now();
    $scenario['appeal']->save();

    expect(fn () => $this->decisionService->withLockedDecisionContext(
        $scenario['hideAdmin'],
        $scenario['listing'],
        $scenario['action']->id,
        $scenario['appeal']->id,
        AppealDecisionService::DECISION_REJECT,
        'Alasan penolakan ganda yang seharusnya ditolak.',
        fn () => true
    ))->toThrow(DomainException::class, 'Tidak ditemukan tepat satu pengajuan banding yang sedang menunggu keputusan.');
});

test('direct restore diblokir pasca-deadline ketika fitur banding aktif, namun tetap berjalan saat fitur banding off', function () {
    $deadline = Carbon::parse('2026-12-20 10:00:00');
    Carbon::setTestNow($deadline);

    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $admin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $lapak = Lapak::factory()->create([
        'user_id' => $owner->id,
        'status' => 'jeda',
        'paused_at' => $deadline->copy()->subHours(72),
        'expires_at' => $deadline->copy()->addDays(20),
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
        'hidden_at' => $deadline->copy()->subHours(72),
        'response_deadline' => $deadline,
        'deadline_activated_at' => $deadline->copy()->subHours(72),
    ]);

    // Saat fitur banding ON dan now >= deadline -> direct restore diblokir
    config()->set('klik.appeal.enabled', true);
    expect(fn () => $this->moderationService->restore($admin, $listing, $action))
        ->toThrow(DomainException::class, 'Tenggat waktu banding telah berakhir sehingga pemulihan langsung tidak lagi diizinkan.');

    // Saat fitur banding OFF -> perilaku Minggu 8 dipertahankan (restore langsung tetap sah)
    config()->set('klik.appeal.enabled', false);
    $restored = $this->moderationService->restore($admin, $listing, $action);

    expect($restored->status)->toBe('pulih')
        ->and($listing->fresh()->status)->toBe('aktif')
        ->and($lapak->fresh()->status)->toBe('aktif');
});
