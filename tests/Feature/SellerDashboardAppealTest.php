<?php

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\User;
use App\Services\AppealConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{owner: User, admin: User, lapak: Lapak, listing: Listing, action: ModerationAction}
 */
function createSellerDashboardAppealScenario(?Carbon $now = null, ?Carbon $deadline = null): array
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

test('dashboard penjual menyembunyikan aksi banding dan deadline ketika feature flag default off', function () {
    config()->set('klik.appeal.enabled', false);
    $scenario = createSellerDashboardAppealScenario();

    $this->actingAs($scenario['owner'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('lapaks.0.hidden_listing.moderation.has_valid_open_action', true)
            ->where('lapaks.0.hidden_listing.moderation.appeal.feature_enabled', false)
            ->where('lapaks.0.hidden_listing.moderation.appeal.can_submit', false)
            ->where('lapaks.0.hidden_listing.moderation.appeal.deadline', null)
            ->has('lapaks.0.hidden_listing.moderation.appeal.history', 0)
        );
});

test('dashboard penjual menampilkan eligibility, sisa kesempatan, dan deadline server saat feature flag aktif', function () {
    config()->set('klik.appeal.enabled', true);
    $scenario = createSellerDashboardAppealScenario();

    $this->actingAs($scenario['owner'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('lapaks.0.hidden_listing.moderation.id', $scenario['action']->id)
            ->where('lapaks.0.hidden_listing.moderation.appeal.feature_enabled', true)
            ->where('lapaks.0.hidden_listing.moderation.appeal.can_submit', true)
            ->where('lapaks.0.hidden_listing.moderation.appeal.remaining_attempts', 3)
            ->where('lapaks.0.hidden_listing.moderation.appeal.has_pending', false)
            ->where('lapaks.0.hidden_listing.moderation.appeal.deadline', $scenario['action']->response_deadline->toISOString())
        );
});

test('dashboard penjual tidak menampilkan countdown saat banding menunggu keputusan admin dan tidak membocorkan bukti_path mentah', function () {
    config()->set('klik.appeal.enabled', true);
    $scenario = createSellerDashboardAppealScenario();

    $scenario['action']->update(['status' => 'banding']);
    $appeal = Appeal::factory()->nomor(1)->create([
        'moderation_action_id' => $scenario['action']->id,
        'status' => 'menunggu',
        'bukti_path' => 'appeal_private_uuid.jpg',
    ]);

    $this->actingAs($scenario['owner'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('lapaks.0.hidden_listing.moderation.appeal.can_submit', false)
            ->where('lapaks.0.hidden_listing.moderation.appeal.has_pending', true)
            ->where('lapaks.0.hidden_listing.moderation.appeal.deadline', null)
            ->where('lapaks.0.hidden_listing.moderation.appeal.remaining_attempts', 2)
            ->has('lapaks.0.hidden_listing.moderation.appeal.history', 1, fn (Assert $item) => $item
                ->where('id', $appeal->id)
                ->where('nomor_banding', 1)
                ->where('status', 'menunggu')
                ->where('has_bukti', true)
                ->where('bukti_url', route('appeals.evidence', $appeal))
                ->missing('bukti_path')
                ->etc()
            )
        );
});
