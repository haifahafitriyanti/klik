<?php

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\Notification;
use App\Models\User;
use App\Services\AppealConfigService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{owner: User, admin: User, lapak: Lapak, listing: Listing, action: ModerationAction}
 */
function createCutoverScenario(
    Carbon $hiddenAt,
    ?string $tcVersion = AppealConfigService::CURRENT_TC_VERSION,
    ?Carbon $deadlineActivatedAt = null,
    ?Carbon $responseDeadline = null,
    string $actionStatus = 'menunggu'
): array {
    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $admin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    $lapak = Lapak::factory()->create([
        'user_id' => $owner->id,
        'status' => 'jeda',
        'paused_at' => $hiddenAt,
        'expires_at' => $hiddenAt->copy()->addDays(20),
        'tc_version' => $tcVersion,
    ]);

    $listing = Listing::factory()->create([
        'lapak_id' => $lapak->id,
        'status' => 'tersembunyi',
    ]);

    $action = ModerationAction::factory()->create([
        'listing_id' => $listing->id,
        'admin_id' => $admin->id,
        'status' => $actionStatus,
        'hidden_at' => $hiddenAt,
        'response_deadline' => $responseDeadline ?? $hiddenAt->copy()->addHours(72),
        'deadline_activated_at' => $deadlineActivatedAt,
        'resolved_at' => null,
        'resolved_by' => null,
    ]);

    return compact('owner', 'admin', 'lapak', 'listing', 'action');
}

test('command cutover dry-run tidak memutasi data dan eksekusi cutover bersifat idempoten serta melindungi lapak legacy', function () {
    $hiddenAt = Carbon::parse('2026-12-10 08:00:00');
    $cutoverAt = Carbon::parse('2026-12-17 10:00:00');
    Carbon::setTestNow($cutoverAt);

    config()->set('klik.appeal.cutover_at', $cutoverAt->toDateTimeString());
    config()->set('klik.appeal.deadline_hours', 72);

    $eligible = createCutoverScenario($hiddenAt, AppealConfigService::CURRENT_TC_VERSION, null);
    $legacy = createCutoverScenario($hiddenAt, null, null);

    $originalPausedAt = $eligible['lapak']->paused_at->toDateTimeString();
    $originalExpiresAt = $eligible['lapak']->expires_at->toDateTimeString();

    // Dry-run tidak memutasi DB
    $this->artisan('klik:cutover-banding', ['--dry-run' => true])->assertSuccessful();
    expect($eligible['action']->fresh()->deadline_activated_at)->toBeNull();

    // Eksekusi pertama mengaktifkan eligible dengan tenggat penuh 72 jam sejak cutover_at
    $this->artisan('klik:cutover-banding')->assertSuccessful();

    $freshEligible = $eligible['action']->fresh();
    expect($freshEligible->deadline_activated_at->toDateTimeString())->toBe('2026-12-17 10:00:00')
        ->and($freshEligible->response_deadline->toDateTimeString())->toBe('2026-12-20 10:00:00')
        ->and($freshEligible->hidden_at->toDateTimeString())->toBe($hiddenAt->toDateTimeString())
        ->and($eligible['lapak']->fresh()->paused_at->toDateTimeString())->toBe($originalPausedAt)
        ->and($eligible['lapak']->fresh()->expires_at->toDateTimeString())->toBe($originalExpiresAt);

    // Lapak legacy tidak tersentuh
    expect($legacy['action']->fresh()->deadline_activated_at)->toBeNull();

    // Rerun dengan cutover_at berbeda tidak mereset deadline yang sudah aktif (idempoten)
    config()->set('klik.appeal.cutover_at', '2026-12-18 10:00:00');
    $this->artisan('klik:cutover-banding')->assertSuccessful();
    expect($eligible['action']->fresh()->response_deadline->toDateTimeString())->toBe('2026-12-20 10:00:00');
});

test('FR-83 tidak menutup lapak ketika feature flag auto-close default off', function () {
    config()->set('klik.appeal.enabled', true);
    config()->set('klik.appeal.auto_close_enabled', false);

    $now = Carbon::parse('2026-12-20 12:00:00');
    Carbon::setTestNow($now);

    $scenario = createCutoverScenario(
        $now->copy()->subDays(4),
        AppealConfigService::CURRENT_TC_VERSION,
        $now->copy()->subDays(4),
        $now->copy()->subHour()
    );

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect($scenario['action']->fresh()->status)->toBe('menunggu')
        ->and($scenario['lapak']->fresh()->status)->toBe('jeda');
});

test('FR-83 menutup lapak yang melewati tenggat sah tanpa banding, mempertahankan paused_at, idempoten, dan tidak menutup pending appeal T-31 atau legacy', function () {
    config()->set('klik.appeal.enabled', true);
    config()->set('klik.appeal.auto_close_enabled', true);

    $now = Carbon::parse('2026-12-20 12:00:00');
    Carbon::setTestNow($now);

    // 1. Eligible untuk auto-close (tepat pada batas deadline)
    $expired = createCutoverScenario(
        $now->copy()->subHours(72),
        AppealConfigService::CURRENT_TC_VERSION,
        $now->copy()->subHours(72),
        $now
    );
    $originalPausedAt = $expired['lapak']->paused_at->toDateTimeString();

    // 2. Status banding (pending admin) melewati tenggat -> T-31 TIDAK boleh ditutup
    $pendingAdmin = createCutoverScenario(
        $now->copy()->subDays(5),
        AppealConfigService::CURRENT_TC_VERSION,
        $now->copy()->subDays(5),
        $now->copy()->subDays(2),
        'banding'
    );
    Appeal::factory()->nomor(1)->create([
        'moderation_action_id' => $pendingAdmin['action']->id,
        'status' => 'menunggu',
        'bukti_path' => null,
    ]);

    // 3. Action placeholder Minggu 8 (deadline_activated_at = null) -> TIDAK boleh ditutup
    $placeholder = createCutoverScenario(
        $now->copy()->subDays(5),
        AppealConfigService::CURRENT_TC_VERSION,
        null,
        $now->copy()->subDays(2)
    );

    // 4. Lapak legacy (tc_version = null) -> TIDAK boleh ditutup
    $legacy = createCutoverScenario(
        $now->copy()->subDays(5),
        null,
        $now->copy()->subDays(5),
        $now->copy()->subDays(2)
    );

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect($expired['action']->fresh()->status)->toBe('tanpa_banding')
        ->and($expired['action']->fresh()->resolved_by)->toBeNull()
        ->and($expired['action']->fresh()->resolved_at->toDateTimeString())->toBe($now->toDateTimeString())
        ->and($expired['lapak']->fresh()->status)->toBe('ditutup')
        ->and($expired['lapak']->fresh()->paused_at->toDateTimeString())->toBe($originalPausedAt)
        ->and($expired['listing']->fresh()->status)->toBe('tersembunyi')
        ->and(Notification::query()->where('user_id', $expired['owner']->id)->where('tipe', NotificationService::TYPE_LAPAK_CLOSED)->count())->toBe(1);

    // Ketiga kasus terlindungi tetap tidak berubah
    expect($pendingAdmin['action']->fresh()->status)->toBe('banding')
        ->and($pendingAdmin['lapak']->fresh()->status)->toBe('jeda')
        ->and($placeholder['action']->fresh()->status)->toBe('menunggu')
        ->and($placeholder['lapak']->fresh()->status)->toBe('jeda')
        ->and($legacy['action']->fresh()->status)->toBe('menunggu')
        ->and($legacy['lapak']->fresh()->status)->toBe('jeda');

    // Rerun idempoten tidak menggandakan notifikasi
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect(Notification::query()->where('user_id', $expired['owner']->id)->where('tipe', NotificationService::TYPE_LAPAK_CLOSED)->count())->toBe(1);
});

test('cutover dengan KLIK_APPEAL_CUTOVER_AT yang sudah lampau tetap memberikan tenggat penuh 72 jam sejak aktivasi aktual dan tidak menyebabkan penutupan retroaktif', function () {
    $hiddenAt = Carbon::parse('2026-12-01 08:00:00');
    $pastCutoverAt = Carbon::parse('2026-12-05 10:00:00'); // sudah 12 hari lampau
    $actualRunAt = Carbon::parse('2026-12-17 14:00:00');
    Carbon::setTestNow($actualRunAt);

    config()->set('klik.appeal.enabled', true);
    config()->set('klik.appeal.auto_close_enabled', true);
    config()->set('klik.appeal.cutover_at', $pastCutoverAt->toDateTimeString());
    config()->set('klik.appeal.deadline_hours', 72);

    $scenario = createCutoverScenario($hiddenAt, AppealConfigService::CURRENT_TC_VERSION, null);

    $this->artisan('klik:cutover-banding')->assertSuccessful();

    $freshAction = $scenario['action']->fresh();
    expect($freshAction->deadline_activated_at->toDateTimeString())->toBe('2026-12-17 14:00:00')
        ->and($freshAction->response_deadline->toDateTimeString())->toBe('2026-12-20 14:00:00');

    // Scheduler segera dijalankan setelah cutover -> TIDAK boleh menutup secara retroaktif
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($scenario['action']->fresh()->status)->toBe('menunggu')
        ->and($scenario['lapak']->fresh()->status)->toBe('jeda');

    // Rerun di waktu berbeda tidak mereset deadline
    Carbon::setTestNow(Carbon::parse('2026-12-18 14:00:00'));
    $this->artisan('klik:cutover-banding')->assertSuccessful();
    expect($scenario['action']->fresh()->response_deadline->toDateTimeString())->toBe('2026-12-20 14:00:00');
});
