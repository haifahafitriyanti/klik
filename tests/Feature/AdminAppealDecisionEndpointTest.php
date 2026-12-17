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

beforeEach(function () {
    config()->set('klik.appeal.enabled', true);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{owner: User, hideAdmin: User, decideAdmin: User, lapak: Lapak, listing: Listing, action: ModerationAction, appeal: Appeal}
 */
function createDecisionEndpointScenario(int $nomor = 1, ?string $tcVersion = AppealConfigService::CURRENT_TC_VERSION): array
{
    $now = Carbon::parse('2026-12-17 13:00:00');
    Carbon::setTestNow($now);

    $owner = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $hideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $decideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);

    $lapak = Lapak::factory()->create([
        'user_id' => $owner->id,
        'status' => 'jeda',
        'paused_at' => $now->copy()->subHours(5),
        'expires_at' => $now->copy()->addDays(20),
        'tc_version' => $tcVersion,
    ]);

    $listing = Listing::factory()->create([
        'lapak_id' => $lapak->id,
        'status' => 'tersembunyi',
    ]);

    $action = ModerationAction::factory()->create([
        'listing_id' => $listing->id,
        'admin_id' => $hideAdmin->id,
        'status' => 'banding',
        'hidden_at' => $now->copy()->subHours(5),
        'response_deadline' => $now->copy()->addHours(67),
    ]);

    for ($i = 1; $i < $nomor; $i++) {
        Appeal::factory()->nomor($i)->ditolak($decideAdmin->id)->create([
            'moderation_action_id' => $action->id,
            'bukti_path' => null,
        ]);
    }

    $appeal = Appeal::factory()->nomor($nomor)->create([
        'moderation_action_id' => $action->id,
        'status' => 'menunggu',
        'bukti_path' => null,
    ]);

    return compact('owner', 'hideAdmin', 'decideAdmin', 'lapak', 'listing', 'action', 'appeal');
}

test('endpoint keputusan mengembalikan 404 ketika feature flag default off', function () {
    config()->set('klik.appeal.enabled', false);
    $scenario = createDecisionEndpointScenario();

    $this->actingAs($scenario['decideAdmin'])
        ->post(route('admin.appeals.decide', $scenario['appeal']), [
            'decision' => 'diterima',
            'moderation_action_id' => $scenario['action']->id,
        ])
        ->assertNotFound();

    expect($scenario['appeal']->fresh()->status)->toBe('menunggu');
});

test('non-admin dan input keputusan manipulatif ditolak', function () {
    $scenario = createDecisionEndpointScenario();

    $this->actingAs($scenario['owner'])
        ->post(route('admin.appeals.decide', $scenario['appeal']), [
            'decision' => 'diterima',
            'moderation_action_id' => $scenario['action']->id,
        ])
        ->assertForbidden();

    $this->actingAs($scenario['decideAdmin'])
        ->post(route('admin.appeals.decide', $scenario['appeal']), [
            'decision' => 'hapus_semua',
            'moderation_action_id' => $scenario['action']->id,
        ])
        ->assertSessionHasErrors('decision');
});

test('admin dapat menerima banding melalui endpoint, memulihkan listing, mengirim notifikasi, dan menolak duplikat', function () {
    $scenario = createDecisionEndpointScenario();

    $this->actingAs($scenario['decideAdmin'])
        ->post(route('admin.appeals.decide', $scenario['appeal']), [
            'decision' => 'diterima',
            'moderation_action_id' => $scenario['action']->id,
            'catatan_admin' => 'Perbaikan telah terverifikasi.',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($scenario['appeal']->fresh()->status)->toBe('diterima')
        ->and($scenario['action']->fresh()->status)->toBe('pulih')
        ->and($scenario['listing']->fresh()->status)->toBe('aktif')
        ->and($scenario['lapak']->fresh()->status)->toBe('aktif')
        ->and(Notification::query()->where('user_id', $scenario['owner']->id)->where('tipe', NotificationService::TYPE_APPEAL_RESULT)->count())->toBe(1);

    // Duplicate decision ditolak dengan error flash
    $this->actingAs($scenario['decideAdmin'])
        ->post(route('admin.appeals.decide', $scenario['appeal']), [
            'decision' => 'diterima',
            'moderation_action_id' => $scenario['action']->id,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('decision')
        ->assertSessionHas('error');
});

test('penolakan ketiga pada lapak legacy melalui endpoint mengembalikan domain error tanpa menutup lapak', function () {
    $scenario = createDecisionEndpointScenario(3, null);

    $this->actingAs($scenario['decideAdmin'])
        ->post(route('admin.appeals.decide', $scenario['appeal']), [
            'decision' => 'ditolak',
            'moderation_action_id' => $scenario['action']->id,
            'catatan_admin' => 'Alasan penolakan ketiga untuk lapak legacy.',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('decision')
        ->assertSessionHas('error');

    expect($scenario['appeal']->fresh()->status)->toBe('menunggu')
        ->and($scenario['lapak']->fresh()->status)->toBe('jeda');
});
