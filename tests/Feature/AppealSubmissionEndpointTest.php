<?php

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\User;
use App\Services\AppealConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('appeals');
    config()->set('klik.appeal.enabled', true);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{owner: User, otherOwner: User, admin: User, lapak: Lapak, listing: Listing, action: ModerationAction}
 */
function createAppealEndpointScenario(?Carbon $now = null, ?Carbon $deadline = null): array
{
    $reference = $now ?? Carbon::parse('2026-12-17 10:00:00');
    Carbon::setTestNow($reference);

    $owner = User::factory()->create([
        'status_verifikasi' => 'disetujui',
        'is_suspended' => false,
    ]);

    $otherOwner = User::factory()->create([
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

    return compact('owner', 'otherOwner', 'admin', 'lapak', 'listing', 'action');
}

test('disk privat appeals dikonfigurasi dengan visibility private dan serve false', function () {
    expect(config('filesystems.disks.appeals.visibility'))->toBe('private')
        ->and(config('filesystems.disks.appeals.serve'))->toBeFalse();
});

test('endpoint pengajuan mengembalikan 404 ketika feature flag default off dan tidak menyimpan file', function () {
    config()->set('klik.appeal.enabled', false);
    $scenario = createAppealEndpointScenario();

    $response = $this->actingAs($scenario['owner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Saya sudah memperbaiki foto dan deskripsi laptop.',
            'bukti' => UploadedFile::fake()->image('bukti.jpg'),
        ]
    );

    $response->assertNotFound();
    expect(Appeal::query()->count())->toBe(0)
        ->and(Storage::disk('appeals')->allFiles())->toBeEmpty();
});

test('penjual dapat mengajukan banding tanpa file bukti', function () {
    $scenario = createAppealEndpointScenario();

    $response = $this->actingAs($scenario['owner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Spesifikasi dan foto laptop telah saya perbarui sesuai aturan.',
        ]
    );

    $response->assertRedirect();
    $response->assertSessionHas('status');

    $appeal = Appeal::query()->firstOrFail();
    expect($appeal->bukti_path)->toBeNull()
        ->and($appeal->nomor_banding)->toBe(1)
        ->and($appeal->status)->toBe('menunggu')
        ->and($scenario['action']->fresh()->status)->toBe('banding');
});

test('penjual dapat mengajukan banding dengan bukti gambar privat dan field spoofed diabaikan', function () {
    $scenario = createAppealEndpointScenario();

    $response = $this->actingAs($scenario['owner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Terlampir bukti foto asli unit laptop.',
            'bukti' => UploadedFile::fake()->image('original_client_name.png', 400, 400),
            'status' => 'diterima',
            'nomor_banding' => 3,
            'bukti_path' => '../etc/passwd',
        ]
    );

    $response->assertRedirect();
    $response->assertSessionHas('status');

    $appeal = Appeal::query()->firstOrFail();
    expect($appeal->status)->toBe('menunggu')
        ->and($appeal->nomor_banding)->toBe(1)
        ->and($appeal->bukti_path)->not->toBeNull()
        ->and($appeal->bukti_path)->not->toContain('original_client_name')
        ->and($appeal->bukti_path)->toEndWith('.png');

    Storage::disk('appeals')->assertExists((string) $appeal->bukti_path);
});

test('file bukti tidak valid atau melebihi 5 MB ditolak tanpa menyimpan file', function () {
    $scenario = createAppealEndpointScenario();

    // File SVG aktif ditolak
    $svgResponse = $this->actingAs($scenario['owner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Mencoba mengunggah file SVG yang tidak diizinkan.',
            'bukti' => UploadedFile::fake()->create('xss.svg', 10, 'image/svg+xml'),
        ]
    );
    $svgResponse->assertSessionHasErrors('bukti');

    // File > 5 MB (5121 KB) ditolak
    $oversizeResponse = $this->actingAs($scenario['owner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Mencoba mengunggah file melebihi batas ukuran 5 MB.',
            'bukti' => UploadedFile::fake()->create('besar.pdf', 5121, 'application/pdf'),
        ]
    );
    $oversizeResponse->assertSessionHasErrors('bukti');

    expect(Appeal::query()->count())->toBe(0)
        ->and(Storage::disk('appeals')->allFiles())->toBeEmpty();
});

test('tamu, bukan pemilik, dan akun ditangguhkan ditolak tanpa meninggalkan file yatim', function () {
    $scenario = createAppealEndpointScenario();

    // Guest -> redirect login
    $this->post(route('seller.listings.appeals.store', $scenario['listing']), [
        'moderation_action_id' => $scenario['action']->id,
        'alasan' => 'Tamu mencoba mengajukan banding.',
        'bukti' => UploadedFile::fake()->image('guest.jpg'),
    ])->assertRedirect(route('login'));

    // Cross-owner -> 403
    $this->actingAs($scenario['otherOwner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Pemilik lapak lain mencoba mengajukan banding.',
            'bukti' => UploadedFile::fake()->image('other.jpg'),
        ]
    )->assertForbidden();

    // Suspended owner -> dicegah middleware dengan redirect login
    $scenario['owner']->forceFill(['is_suspended' => true])->save();
    $this->actingAs($scenario['owner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Akun ditangguhkan mencoba mengajukan banding.',
            'bukti' => UploadedFile::fake()->image('suspended.jpg'),
        ]
    )->assertRedirect(route('login'));

    expect(Appeal::query()->count())->toBe(0)
        ->and(Storage::disk('appeals')->allFiles())->toBeEmpty();
});

test('file bukti baru dibersihkan otomatis ketika pengajuan gagal karena domain error atau duplikat', function () {
    $deadline = Carbon::parse('2026-12-20 10:00:00');
    $scenario = createAppealEndpointScenario($deadline->copy()->addMinute(), $deadline);

    $response = $this->actingAs($scenario['owner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Mengajukan banding setelah tenggat berakhir dengan file bukti.',
            'bukti' => UploadedFile::fake()->image('orphan.jpg'),
        ]
    );

    $response->assertRedirect();
    $response->assertSessionHasErrors('appeal');
    expect(Appeal::query()->count())->toBe(0)
        ->and(Storage::disk('appeals')->allFiles())->toBeEmpty();
});

test('akses bukti banding privat hanya diizinkan untuk pemilik terkait dan admin aktif', function () {
    $scenario = createAppealEndpointScenario();

    $this->actingAs($scenario['owner'])->post(
        route('seller.listings.appeals.store', $scenario['listing']),
        [
            'moderation_action_id' => $scenario['action']->id,
            'alasan' => 'Melampirkan bukti privat untuk pengujian otorisasi akses.',
            'bukti' => UploadedFile::fake()->image('proof.jpg'),
        ]
    );

    $appeal = Appeal::query()->firstOrFail();

    // Pemilik sah -> 200 OK + header keamanan
    $ownerResponse = $this->actingAs($scenario['owner'])->get(route('appeals.evidence', $appeal));
    $ownerResponse->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Admin aktif -> 200 OK
    $adminResponse = $this->actingAs($scenario['admin'])->get(route('appeals.evidence', $appeal));
    $adminResponse->assertOk();

    // Pemilik lain -> 403
    $this->actingAs($scenario['otherOwner'])->get(route('appeals.evidence', $appeal))
        ->assertForbidden();

    // Admin ditangguhkan -> dicegah middleware dengan redirect login
    $scenario['admin']->forceFill(['is_suspended' => true])->save();
    $this->actingAs($scenario['admin'])->get(route('appeals.evidence', $appeal))
        ->assertRedirect(route('login'));

    // Path traversal -> 404
    $appeal->update(['bukti_path' => '../secret.jpg']);
    $this->actingAs($scenario['owner'])->get(route('appeals.evidence', $appeal))
        ->assertNotFound();
});
