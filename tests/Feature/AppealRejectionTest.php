<?php

use App\Models\Appeal;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\Notification;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AppealConfigService;
use App\Services\AppealDecisionService;
use App\Services\AppealService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use App\Services\PaymentActivationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->configService = new AppealConfigService;
    $this->notificationService = new NotificationService;
    $this->moderationService = new ModerationService($this->notificationService, $this->configService);
    $this->appealService = new AppealService($this->configService);
    $this->decisionService = new AppealDecisionService($this->configService, $this->moderationService, $this->notificationService);
    config()->set('klik.appeal.enabled', true);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{owner: User, hideAdmin: User, decideAdmin: User, lapak: Lapak, listing: Listing, action: ModerationAction, appeal: Appeal}
 */
function createRejectableAppealScenario(int $nomorBanding, ?string $tcVersion, Carbon $now): array
{
    Carbon::setTestNow($now);

    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $hideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $decideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    $pausedAt = $now->copy()->subHours(10);
    $lapak = Lapak::factory()->create([
        'user_id' => $owner->id,
        'status' => 'jeda',
        'paused_at' => $pausedAt,
        'expires_at' => $now->copy()->addDays(20),
        'tc_version' => $tcVersion,
    ]);

    $listing = Listing::factory()->create([
        'lapak_id' => $lapak->id,
        'status' => 'tersembunyi',
        'judul' => 'ASUS ROG Zephyrus G14',
    ]);

    $action = ModerationAction::factory()->create([
        'listing_id' => $listing->id,
        'admin_id' => $hideAdmin->id,
        'status' => 'banding',
        'hidden_at' => $pausedAt,
        'response_deadline' => $pausedAt->copy()->addHours(72),
        'deadline_activated_at' => $pausedAt,
        'resolved_at' => null,
        'resolved_by' => null,
    ]);

    for ($i = 1; $i < $nomorBanding; $i++) {
        Appeal::factory()->nomor($i)->ditolak($decideAdmin->id)->create([
            'moderation_action_id' => $action->id,
            'bukti_path' => null,
            'decided_at' => $now->copy()->subHours(5 - $i),
        ]);
    }

    $appeal = Appeal::factory()->nomor($nomorBanding)->create([
        'moderation_action_id' => $action->id,
        'status' => 'menunggu',
        'bukti_path' => null,
        'submitted_at' => $now->copy()->subHour(),
    ]);

    return compact('owner', 'hideAdmin', 'decideAdmin', 'lapak', 'listing', 'action', 'appeal');
}

test('penolakan pertama dan kedua mengembalikan action ke menunggu dengan deadline baru dihitung dari waktu keputusan server dan mengizinkan retry', function () {
    $now = Carbon::parse('2026-12-17 12:00:00');
    $scenario = createRejectableAppealScenario(1, AppealConfigService::CURRENT_TC_VERSION, $now);

    $rejected1 = $this->decisionService->reject(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        'Foto stiker spesifikasi belum terlihat jelas.'
    );

    // Deadline baru dihitung dari decided_at (17 Des 12:00 + 72 jam = 20 Des 12:00), bukan dari hidden_at
    $expectedDeadline1 = '2026-12-20 12:00:00';

    expect($rejected1->status)->toBe('ditolak')
        ->and($rejected1->decided_by)->toBe($scenario['decideAdmin']->id)
        ->and($rejected1->decided_at->toDateTimeString())->toBe('2026-12-17 12:00:00')
        ->and($rejected1->batas_banding_berikutnya->toDateTimeString())->toBe($expectedDeadline1)
        ->and($scenario['action']->fresh()->status)->toBe('menunggu')
        ->and($scenario['action']->fresh()->response_deadline->toDateTimeString())->toBe($expectedDeadline1)
        ->and($scenario['lapak']->fresh()->status)->toBe('jeda')
        ->and($scenario['listing']->fresh()->status)->toBe('tersembunyi');

    $notif1 = Notification::query()->where('user_id', $scenario['owner']->id)->firstOrFail();
    expect($notif1->tipe)->toBe(NotificationService::TYPE_APPEAL_RESULT)
        ->and($notif1->ref_id)->toBe($scenario['listing']->id)
        ->and($notif1->pesan)->toContain('2 kesempatan banding tersisa');

    // Penjual mengajukan banding ke-2 sebelum deadline baru
    Carbon::setTestNow(Carbon::parse('2026-12-18 09:00:00'));
    $appeal2 = $this->appealService->submit(
        $scenario['owner'],
        $scenario['listing'],
        $scenario['action'],
        'Foto stiker spesifikasi sudah diunggah dengan resolusi tinggi.'
    );
    expect($appeal2->nomor_banding)->toBe(2);

    // Penolakan ke-2
    Carbon::setTestNow(Carbon::parse('2026-12-18 14:00:00'));
    $rejected2 = $this->decisionService->reject(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $appeal2,
        'Harga masih belum wajar dibanding kondisi yang dijelaskan.'
    );

    $expectedDeadline2 = '2026-12-21 14:00:00';
    expect($rejected2->batas_banding_berikutnya->toDateTimeString())->toBe($expectedDeadline2)
        ->and($scenario['action']->fresh()->status)->toBe('menunggu')
        ->and($scenario['action']->fresh()->response_deadline->toDateTimeString())->toBe($expectedDeadline2)
        ->and($scenario['lapak']->fresh()->status)->toBe('jeda');
});

test('penolakan ketiga dengan tc_version FR-27 sah menutup lapak permanen, mempertahankan paused_at sebagai histori, dan mengirim satu notifikasi lapak_closed', function () {
    $now = Carbon::parse('2026-12-17 15:00:00');
    $scenario = createRejectableAppealScenario(3, AppealConfigService::CURRENT_TC_VERSION, $now);
    $originalPausedAt = $scenario['lapak']->paused_at->toDateTimeString();
    $originalExpiresAt = $scenario['lapak']->expires_at->toDateTimeString();

    $rejected3 = $this->decisionService->reject(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        'Pelanggaran masih berulang pada pengajuan banding ketiga.'
    );

    expect($rejected3->status)->toBe('ditolak')
        ->and($rejected3->batas_banding_berikutnya)->toBeNull()
        ->and($rejected3->decided_by)->toBe($scenario['decideAdmin']->id)
        ->and($rejected3->decided_at->toDateTimeString())->toBe('2026-12-17 15:00:00');

    $freshAction = $scenario['action']->fresh();
    $freshLapak = $scenario['lapak']->fresh();

    expect($freshAction->status)->toBe('hangus')
        ->and($freshAction->resolved_by)->toBe($scenario['decideAdmin']->id)
        ->and($freshAction->resolved_at->toDateTimeString())->toBe('2026-12-17 15:00:00')
        ->and($freshLapak->status)->toBe('ditutup')
        ->and($freshLapak->paused_at->toDateTimeString())->toBe($originalPausedAt)
        ->and($freshLapak->expires_at->toDateTimeString())->toBe($originalExpiresAt)
        ->and($scenario['listing']->fresh()->status)->toBe('tersembunyi');

    $notifications = Notification::query()->where('user_id', $scenario['owner']->id)->get();
    expect($notifications)->toHaveCount(1)
        ->and($notifications->first()->tipe)->toBe(NotificationService::TYPE_LAPAK_CLOSED)
        ->and($notifications->first()->ref_id)->toBe($scenario['listing']->id);

    // Keputusan ganda ditolak
    expect(fn () => $this->decisionService->reject(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        'Mencoba menolak ulang banding ketiga.'
    ))->toThrow(DomainException::class);
});

test('lapak legacy tanpa tc_version terbaru dilindungi dari penutupan permanen pada penolakan ketiga tanpa meninggalkan state tidak konsisten', function () {
    $now = Carbon::parse('2026-12-17 15:00:00');
    $scenario = createRejectableAppealScenario(3, null, $now);

    expect(fn () => $this->decisionService->reject(
        $scenario['decideAdmin'],
        $scenario['listing'],
        $scenario['action'],
        $scenario['appeal'],
        'Mencoba menutup lapak lama tanpa persetujuan T&C versi baru.'
    ))->toThrow(DomainException::class, 'FR-27');

    // State tetap utuh (tidak berubah menjadi terminal atau tidak konsisten)
    expect($scenario['appeal']->fresh()->status)->toBe('menunggu')
        ->and($scenario['appeal']->fresh()->decided_at)->toBeNull()
        ->and($scenario['action']->fresh()->status)->toBe('banding')
        ->and($scenario['action']->fresh()->resolved_at)->toBeNull()
        ->and($scenario['lapak']->fresh()->status)->toBe('jeda')
        ->and(Notification::query()->where('user_id', $scenario['owner']->id)->count())->toBe(0);
});

test('aktivasi pembayaran meneruskan tc_version dari transaksi ke lapak baru', function () {
    $transaction = Transaction::factory()->create([
        'status' => 'pending',
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'form_payload' => [
            'judul' => 'Lenovo ThinkPad T14',
            'category_id' => Category::factory()->create()->id,
            'brand_id' => Brand::factory()->create()->id,
            'model' => 'T14 Gen 2',
            'prosesor' => 'Intel Core i5',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'berat_kg' => 1.46,
            'harga' => 7500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Laptop mulus siap pakai kuliah.',
            'no_wa' => '081234567890',
            'temp_photos' => [],
        ],
    ]);

    $activationService = app(PaymentActivationService::class);
    $activated = $activationService->activate($transaction, 'qris', 'settlement');
    $lapak = $transaction->fresh()->lapak;

    expect($activated)->toBeTrue()
        ->and($lapak)->toBeInstanceOf(Lapak::class)
        ->and($lapak->tc_version)->toBe(AppealConfigService::CURRENT_TC_VERSION);
});
