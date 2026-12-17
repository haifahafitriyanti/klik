<?php

use App\Models\Appeal;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('non-admin dan tamu tidak dapat mengakses antrean atau detail banding admin', function () {
    $seller = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $appeal = Appeal::factory()->create(['bukti_path' => null]);

    $this->get(route('admin.appeals.index'))->assertRedirect(route('login'));
    $this->actingAs($seller)->get(route('admin.appeals.index'))->assertForbidden();
    $this->actingAs($seller)->get(route('admin.appeals.show', $appeal))->assertForbidden();
});

test('admin aktif dapat melihat antrean banding dengan filter, pencarian, pagination, privasi bukti_path, dan query terkendali', function () {
    $admin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $seller = User::factory()->create(['name' => 'Budi Santoso', 'status_verifikasi' => 'disetujui']);
    $lapak = Lapak::factory()->create(['user_id' => $seller->id, 'status' => 'jeda', 'paused_at' => now()->subHour()]);
    $listing = Listing::factory()->create(['lapak_id' => $lapak->id, 'status' => 'tersembunyi', 'judul' => 'MacBook Air M2']);
    $action = ModerationAction::factory()->create([
        'listing_id' => $listing->id,
        'admin_id' => $admin->id,
        'status' => 'banding',
    ]);
    $appeal = Appeal::factory()->nomor(1)->create([
        'moderation_action_id' => $action->id,
        'status' => 'menunggu',
        'alasan' => 'Foto sudah saya perbaiki dengan foto asli.',
        'bukti_path' => 'private_proof_123.jpg',
    ]);

    DB::enableQueryLog();
    $response = $this->actingAs($admin)->get(route('admin.appeals.index', [
        'status' => 'menunggu',
        'search' => 'MacBook',
    ]));
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Appeals')
            ->where('feature_enabled', false)
            ->where('stats.total_menunggu', 1)
            ->has('appeals.data', 1, fn (Assert $row) => $row
                ->where('id', $appeal->id)
                ->where('has_bukti', true)
                ->where('bukti_url', route('appeals.evidence', $appeal))
                ->missing('bukti_path')
                ->where('listing.judul', 'MacBook Air M2')
                ->where('seller.name', 'Budi Santoso')
                ->missing('seller.email')
                ->etc()
            )
        );

    expect($queryCount)->toBeLessThanOrEqual(15);
});

test('admin aktif dapat membuka halaman inspeksi detail banding beserta histori dan tautan bukti privat', function () {
    $hideAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui']);
    $reviewAdmin = User::factory()->admin()->create(['status_verifikasi' => 'disetujui']);
    $appeal = Appeal::factory()->nomor(1)->create([
        'status' => 'menunggu',
        'bukti_path' => 'private_proof_456.pdf',
    ]);
    $appeal->moderationAction->update(['admin_id' => $hideAdmin->id, 'status' => 'banding']);

    $this->actingAs($reviewAdmin)
        ->get(route('admin.appeals.show', $appeal))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/AppealShow')
            ->where('appeal.id', $appeal->id)
            ->where('appeal.has_bukti', true)
            ->where('appeal.bukti_url', route('appeals.evidence', $appeal))
            ->missing('appeal.bukti_path')
            ->where('actor_separation.is_preferred_actor', true)
            ->has('history', 1)
        );
});
