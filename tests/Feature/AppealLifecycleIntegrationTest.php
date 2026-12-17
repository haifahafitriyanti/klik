<?php

use App\Models\Appeal;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\Notification;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AppealConfigService;
use App\Services\ModerationService;
use App\Services\NotificationService;
use App\Services\PaymentActivationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('appeals');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Helper aktivasi lapak + listing aktif melalui PaymentActivationService dengan tc_version.
 *
 * @return array{owner: User, lapak: Lapak, listing: Listing}
 */
function activateLapakForIntegration(User $owner, ?string $tcVersion, Carbon $now): array
{
    Carbon::setTestNow($now);

    $category = Category::factory()->create();
    $brand = Brand::factory()->create();

    $transaction = Transaction::factory()->create([
        'user_id' => $owner->id,
        'status' => 'pending',
        'tc_accepted_at' => $now,
        'tc_version' => $tcVersion,
        'form_payload' => [
            'judul' => 'ThinkPad T14s Gen 3',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'model' => 'T14s Gen 3',
            'prosesor' => 'Intel Core i7',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'berat_kg' => 1.25,
            'harga' => 9500000,
            'kondisi' => 'bekas_mulus',
            'deskripsi' => 'Laptop mulus siap pakai untuk kebutuhan kuliah.',
            'no_wa' => '081234567890',
            'temp_photos' => [],
        ],
    ]);

    app(PaymentActivationService::class)->activate($transaction, 'qris', 'settlement');
    /** @var Lapak $lapak */
    $lapak = $transaction->fresh()->lapak;
    /** @var Listing $listing */
    $listing = $lapak->listings()->firstOrFail();

    return compact('owner', 'lapak', 'listing');
}

test('integrasi end-to-end: aktivasi tc_version -> hide -> pengajuan banding -> accept admin berbeda -> katalog pulih dan expiry bergeser sekali', function () {
    config()->set('klik.appeal.enabled', true);
    config()->set('klik.appeal.auto_close_enabled', true);

    $start = Carbon::parse('2026-12-01 10:00:00');
    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $hideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $decideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    $data = activateLapakForIntegration($owner, AppealConfigService::CURRENT_TC_VERSION, $start);
    $originalExpiresAt = $data['lapak']->expires_at->copy();

    // 1. Admin hide listing -> deadline_activated_at terisi
    $hideAt = $start->copy()->addDays(2);
    Carbon::setTestNow($hideAt);
    $action = app(ModerationService::class)->hide($hideAdmin, $data['listing'], 'M2', 'Foto kurang jelas');

    expect($action->deadline_activated_at)->not->toBeNull()
        ->and($data['listing']->fresh()->status)->toBe('tersembunyi')
        ->and($data['lapak']->fresh()->status)->toBe('jeda');

    // Listing tidak tampil di katalog publik saat tersembunyi
    $this->get(route('catalog.show', $data['listing']))->assertNotFound();

    // 2. Penjual ajukan banding via endpoint dengan bukti privat
    Carbon::setTestNow($hideAt->copy()->addHours(10));
    $this->actingAs($owner)->post(route('seller.listings.appeals.store', $data['listing']), [
        'moderation_action_id' => $action->id,
        'alasan' => 'Foto dan deskripsi telah saya perbaiki sesuai ketentuan.',
        'bukti' => UploadedFile::fake()->image('perbaikan.jpg'),
    ])->assertRedirect()->assertSessionHas('status');

    $appeal = Appeal::query()->firstOrFail();
    expect($action->fresh()->status)->toBe('banding');

    // 3. Direct restore diblokir saat banding pending
    expect(fn () => app(ModerationService::class)->restore($decideAdmin, $data['listing'], $action))
        ->toThrow(DomainException::class);

    // 4. Admin berbeda menerima banding 24 jam setelah hide -> expiry digeser tepat 24 jam
    $acceptAt = $hideAt->copy()->addHours(24);
    Carbon::setTestNow($acceptAt);
    $this->actingAs($decideAdmin)->post(route('admin.appeals.decide', $appeal), [
        'decision' => 'diterima',
        'moderation_action_id' => $action->id,
        'catatan_admin' => 'Perbaikan diverifikasi valid.',
    ])->assertRedirect()->assertSessionHas('success');

    expect($appeal->fresh()->status)->toBe('diterima')
        ->and($action->fresh()->status)->toBe('pulih')
        ->and($data['listing']->fresh()->status)->toBe('aktif')
        ->and($data['lapak']->fresh()->status)->toBe('aktif')
        ->and($data['lapak']->fresh()->paused_at)->toBeNull()
        ->and($data['lapak']->fresh()->expires_at->toDateTimeString())->toBe($originalExpiresAt->copy()->addHours(24)->toDateTimeString())
        ->and(Notification::query()->where('user_id', $owner->id)->where('tipe', NotificationService::TYPE_APPEAL_RESULT)->count())->toBe(1);

    // Listing kembali tampil di katalog publik
    $this->get(route('catalog.show', $data['listing']))->assertOk();
});

test('integrasi end-to-end: reject 1 -> retry -> reject 2 -> retry -> reject 3 -> lapak terminal tidak dapat dipulihkan atau diganti laptop', function () {
    config()->set('klik.appeal.enabled', true);

    $start = Carbon::parse('2026-12-01 10:00:00');
    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $hideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $decideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    $data = activateLapakForIntegration($owner, AppealConfigService::CURRENT_TC_VERSION, $start);
    $action = app(ModerationService::class)->hide($hideAdmin, $data['listing'], 'M4', 'Harga tidak wajar');

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        Carbon::setTestNow($start->copy()->addHours($attempt * 4));
        $this->actingAs($owner)->post(route('seller.listings.appeals.store', $data['listing']), [
            'moderation_action_id' => $action->id,
            'alasan' => "Pengajuan banding ke-{$attempt} dengan penjelasan lengkap.",
        ])->assertRedirect()->assertSessionHas('status');

        $appeal = Appeal::query()->where('moderation_action_id', $action->id)->orderByDesc('id')->firstOrFail();

        Carbon::setTestNow($start->copy()->addHours($attempt * 4 + 1));
        $this->actingAs($decideAdmin)->post(route('admin.appeals.decide', $appeal), [
            'decision' => 'ditolak',
            'moderation_action_id' => $action->id,
            'catatan_admin' => "Penolakan ke-{$attempt} karena belum memenuhi syarat.",
        ])->assertRedirect()->assertSessionHas('success');
    }

    expect($action->fresh()->status)->toBe('hangus')
        ->and($data['lapak']->fresh()->status)->toBe('ditutup')
        ->and($data['lapak']->fresh()->paused_at)->not->toBeNull()
        ->and(Notification::query()->where('user_id', $owner->id)->where('tipe', NotificationService::TYPE_LAPAK_CLOSED)->count())->toBe(1);

    // Lapak terminal tidak dapat direct restore
    expect(fn () => app(ModerationService::class)->restore($decideAdmin, $data['listing'], $action))
        ->toThrow(DomainException::class);

    // Lapak terminal tidak dapat replace laptop
    $this->actingAs($owner)->post(route('seller.listings.replace', $data['listing']), [])
        ->assertForbidden();
});

test('integrasi cutover terlambat memberikan tenggat penuh 72 jam lalu FR-83 menutup otomatis setelah tenggat baru terlewati', function () {
    $start = Carbon::parse('2026-12-01 10:00:00');
    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $admin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    $data = activateLapakForIntegration($owner, AppealConfigService::CURRENT_TC_VERSION, $start);

    // Hide saat feature flag OFF -> deadline_activated_at = null (placeholder Minggu 8)
    config()->set('klik.appeal.enabled', false);
    config()->set('klik.appeal.auto_close_enabled', false);
    $action = app(ModerationService::class)->hide($admin, $data['listing'], 'M1', 'Data tidak lengkap');
    expect($action->deadline_activated_at)->toBeNull();

    // 5 hari berlalu (melewati placeholder 72 jam) -> cutover dijalankan terlambat
    $cutoverAt = $start->copy()->addDays(5);
    Carbon::setTestNow($cutoverAt);
    config()->set('klik.appeal.enabled', true);
    config()->set('klik.appeal.auto_close_enabled', true);
    config()->set('klik.appeal.cutover_at', $cutoverAt->toDateTimeString());

    $this->artisan('klik:cutover-banding')->assertSuccessful();
    expect($action->fresh()->response_deadline->toDateTimeString())->toBe($cutoverAt->copy()->addHours(72)->toDateTimeString());

    // 1 jam setelah cutover -> FR-83 TIDAK menutup (masih dalam 72 jam penuh)
    Carbon::setTestNow($cutoverAt->copy()->addHour());
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($action->fresh()->status)->toBe('menunggu')
        ->and($data['lapak']->fresh()->status)->toBe('jeda');

    // 72 jam setelah cutover -> FR-83 menutup otomatis
    Carbon::setTestNow($cutoverAt->copy()->addHours(72));
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($action->fresh()->status)->toBe('tanpa_banding')
        ->and($action->fresh()->resolved_by)->toBeNull()
        ->and($data['lapak']->fresh()->status)->toBe('ditutup')
        ->and($data['lapak']->fresh()->paused_at)->not->toBeNull();
});

test('integrasi perlindungan lapak legacy dan kompatibilitas Minggu 8 saat feature flag OFF', function () {
    $start = Carbon::parse('2026-12-01 10:00:00');
    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $admin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    // Lapak legacy (tc_version = null)
    $data = activateLapakForIntegration($owner, null, $start);

    config()->set('klik.appeal.enabled', true);
    config()->set('klik.appeal.auto_close_enabled', true);
    $action = app(ModerationService::class)->hide($admin, $data['listing'], 'M1', 'Data kurang');

    // Lapak legacy tidak mendapat deadline_activated_at
    expect($action->deadline_activated_at)->toBeNull();

    // Setelah 5 hari: FR-83 tidak menutup, dan direct restore Minggu 8 tetap sah
    Carbon::setTestNow($start->copy()->addDays(5));
    $this->artisan('klik:proses-waktu')->assertSuccessful();
    expect($action->fresh()->status)->toBe('menunggu')
        ->and($data['lapak']->fresh()->status)->toBe('jeda');

    $restored = app(ModerationService::class)->restore($admin, $data['listing'], $action);
    expect($restored->status)->toBe('pulih')
        ->and($data['lapak']->fresh()->status)->toBe('aktif');
});
