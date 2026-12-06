<?php

use App\Models\Lapak;
use App\Models\Listing;
use App\Models\Notification;
use App\Models\User;
use App\Services\ModerationService;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->userA = User::factory()->create([
        'nim' => '2401091001',
        'status_verifikasi' => 'disetujui',
    ]);

    $this->userB = User::factory()->create([
        'nim' => '2401091002',
        'status_verifikasi' => 'disetujui',
    ]);
});

test('pengunjung belum login dialihkan ke halaman login saat mengakses notifikasi', function () {
    $response = $this->get(route('notifications.index'));

    $response->assertRedirect(route('login'));
});

test('pengguna hanya dapat melihat notifikasi miliknya sendiri dan tidak dapat melihat notifikasi pengguna lain', function () {
    // 2 notifikasi untuk User A
    Notification::factory()->create([
        'user_id' => $this->userA->id,
        'tipe' => NotificationService::TYPE_LISTING_HIDDEN,
        'pesan' => 'Listing ThinkPad T480 milik User A disembunyikan.',
    ]);
    Notification::factory()->create([
        'user_id' => $this->userA->id,
        'tipe' => NotificationService::TYPE_LISTING_RESTORED,
        'pesan' => 'Listing ThinkPad T480 milik User A dipulihkan.',
    ]);

    // 1 notifikasi untuk User B
    Notification::factory()->create([
        'user_id' => $this->userB->id,
        'tipe' => NotificationService::TYPE_APPEAL_RESULT,
        'pesan' => 'Hasil banding rahasia milik User B.',
    ]);

    $response = $this->actingAs($this->userA)->get(route('notifications.index'));

    $response->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->component('Notifications/Index')
        ->has('notifications.data', 2)
        ->where('notifications.data.0.pesan', fn ($p) => str_contains((string) $p, 'User A'))
        ->where('notifications.data.1.pesan', fn ($p) => str_contains((string) $p, 'User A'))
        ->where('unreadCount', 2)
    );
});

test('counter notifikasi belum dibaca dihitung akurat dan diteruskan via props Inertia auth', function () {
    // User A: 3 notifikasi (2 belum dibaca, 1 sudah dibaca)
    Notification::factory()->belumDibaca()->create([
        'user_id' => $this->userA->id,
    ]);
    Notification::factory()->belumDibaca()->create([
        'user_id' => $this->userA->id,
    ]);
    Notification::factory()->dibaca()->create([
        'user_id' => $this->userA->id,
    ]);

    // User B: 5 belum dibaca
    Notification::factory()->count(5)->belumDibaca()->create([
        'user_id' => $this->userB->id,
    ]);

    // User A mengakses notifikasi -> counter tepat 2
    $responseA = $this->actingAs($this->userA)->get(route('notifications.index'));
    $responseA->assertOk();
    $responseA->assertInertia(fn (Assert $page) => $page
        ->where('auth.unread_notifications_count', 2)
        ->where('unreadCount', 2)
    );

    // User B mengakses notifikasi -> counter tepat 5
    $responseB = $this->actingAs($this->userB)->get(route('notifications.index'));
    $responseB->assertOk();
    $responseB->assertInertia(fn (Assert $page) => $page
        ->where('auth.unread_notifications_count', 5)
        ->where('unreadCount', 5)
    );
});

test('pengguna A dilarang menandai dibaca notifikasi milik pengguna B (403 Forbidden)', function () {
    $notifB = Notification::factory()->belumDibaca()->create([
        'user_id' => $this->userB->id,
        'pesan' => 'Notifikasi penting user B',
    ]);

    $response = $this->actingAs($this->userA)->post(route('notifications.markAsRead', $notifB));

    $response->assertForbidden();
    expect($notifB->fresh()->dibaca)->toBeFalse();
});

test('pengguna dapat menandai satu notifikasi miliknya sebagai telah dibaca', function () {
    $notifA = Notification::factory()->belumDibaca()->create([
        'user_id' => $this->userA->id,
        'pesan' => 'Notifikasi belum dibaca',
    ]);

    $response = $this->actingAs($this->userA)->post(route('notifications.markAsRead', $notifA));

    $response->assertRedirect();
    expect($notifA->fresh()->dibaca)->toBeTrue();
});

test('pengguna dapat menandai semua notifikasinya sebagai dibaca tanpa memengaruhi pengguna lain', function () {
    // User A: 3 notifikasi belum dibaca
    $notifsA = Notification::factory()->count(3)->belumDibaca()->create([
        'user_id' => $this->userA->id,
    ]);

    // User B: 2 notifikasi belum dibaca
    $notifsB = Notification::factory()->count(2)->belumDibaca()->create([
        'user_id' => $this->userB->id,
    ]);

    $response = $this->actingAs($this->userA)->post(route('notifications.markAllAsRead'));

    $response->assertRedirect();

    // Pastikan seluruh notifikasi User A menjadi dibaca
    foreach ($notifsA as $notif) {
        expect($notif->fresh()->dibaca)->toBeTrue();
    }

    // Pastikan seluruh notifikasi User B tetap belum dibaca
    foreach ($notifsB as $notif) {
        expect($notif->fresh()->dibaca)->toBeFalse();
    }
});

test('NotificationService dapat membuat notifikasi dengan tipe dan referensi yang benar', function () {
    $service = app(NotificationService::class);

    $notif1 = $service->create(
        $this->userA,
        NotificationService::TYPE_LISTING_HIDDEN,
        10,
        'Listing #10 di-hide karena foto buram (M1).'
    );

    expect($notif1)->toBeInstanceOf(Notification::class)
        ->and($notif1->user_id)->toBe($this->userA->id)
        ->and($notif1->tipe)->toBe('listing_hidden')
        ->and($notif1->ref_id)->toBe(10)
        ->and($notif1->pesan)->toBe('Listing #10 di-hide karena foto buram (M1).')
        ->and($notif1->dibaca)->toBeFalse();

    $notif2 = $service->create(
        $this->userA->id,
        NotificationService::TYPE_LISTING_RESTORED,
        10,
        'Listing #10 telah dipulihkan oleh admin.'
    );

    expect($notif2->tipe)->toBe('listing_restored')
        ->and($notif2->ref_id)->toBe(10);

    $notif3 = $service->create(
        $this->userA,
        NotificationService::TYPE_APPEAL_RESULT,
        5,
        'Banding untuk listing #10 diterima.'
    );

    expect($notif3->tipe)->toBe('appeal_result')
        ->and($notif3->ref_id)->toBe(5);

    $notif4 = $service->create(
        $this->userA,
        NotificationService::TYPE_LAPAK_CLOSED,
        2,
        'Lapak #2 ditutup karena penolakan banding ketiga.'
    );

    expect($notif4->tipe)->toBe('lapak_closed')
        ->and($notif4->ref_id)->toBe(2);
});

test('notifikasi hide dan restore moderasi tampil pada halaman notifikasi penjual dengan tautan dashboard, unread count akurat, mark-as-read, serta terisolasi dari pengguna lain', function () {
    $hideTime = Carbon::parse('2026-12-03 09:00:00');
    $this->travelTo($hideTime);

    $admin = User::factory()->admin()->verified()->create([
        'name' => 'Admin Moderasi Internal',
        'nim' => '2101099001',
        'is_suspended' => false,
    ]);

    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->userA->id,
        'expires_at' => Carbon::parse('2026-12-15 09:00:00'),
        'paused_at' => null,
    ]);

    $listing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'judul' => 'Lenovo Legion 5 Pro RTX',
    ]);

    $moderationService = app(ModerationService::class);

    // 1. Admin melakukan hide dengan catatan yang mengandung karakter HTML
    $action = $moderationService->hide(
        $admin,
        $listing,
        'M2',
        'Foto layar <b>berbeda</b> dengan deskripsi <script>alert(1)</script>'
    );

    // 2. Majukan 2 hari -> restore (expires_at baru: 17 Desember 2026, 09:00 WIB)
    $this->travelTo(Carbon::parse('2026-12-05 09:00:00'));
    $moderationService->restore($admin, $listing->fresh(), $action->id);

    // 3. Penjual (User A) membuka halaman notifikasi -> 2 belum dibaca, terbaru di atas (restore lalu hide)
    $sellerResponse = $this->actingAs($this->userA)->get(route('notifications.index'));
    $sellerResponse->assertOk();
    $sellerResponse->assertInertia(fn (Assert $page) => $page
        ->component('Notifications/Index')
        ->where('unreadCount', 2)
        ->where('auth.unread_notifications_count', 2)
        ->has('notifications.data', 2)
        ->where('notifications.data.0.tipe', NotificationService::TYPE_LISTING_RESTORED)
        ->where('notifications.data.0.ref_id', $listing->id)
        ->where('notifications.data.0.dibaca', false)
        ->where('notifications.data.0.action_url', '/dashboard')
        ->where('notifications.data.0.action_label', 'Buka Dashboard Penjual')
        ->where('notifications.data.0.pesan', fn (string $pesan): bool => str_contains($pesan, 'Lenovo Legion 5 Pro RTX')
            && str_contains($pesan, '17 Desember 2026, 09:00 WIB')
            && ! str_contains($pesan, $admin->name))
        ->where('notifications.data.1.tipe', NotificationService::TYPE_LISTING_HIDDEN)
        ->where('notifications.data.1.ref_id', $listing->id)
        ->where('notifications.data.1.dibaca', false)
        ->where('notifications.data.1.action_url', '/dashboard')
        ->where('notifications.data.1.action_label', 'Buka Dashboard Penjual')
        ->where('notifications.data.1.pesan', fn (string $pesan): bool => str_contains($pesan, 'Lenovo Legion 5 Pro RTX')
            && str_contains($pesan, 'M2')
            && str_contains($pesan, 'Spesifikasi atau kondisi menyesatkan')
            && ! str_contains($pesan, '<script>')
            && ! str_contains($pesan, '<b>')
            && ! str_contains($pesan, $admin->name))
    );

    $hideNotif = Notification::where('tipe', NotificationService::TYPE_LISTING_HIDDEN)->sole();
    $restoreNotif = Notification::where('tipe', NotificationService::TYPE_LISTING_RESTORED)->sole();

    // 4. Pengguna lain (User B) dan Admin tidak melihat notifikasi milik penjual serta dilarang menandai dibaca (403)
    $this->actingAs($this->userB)
        ->get(route('notifications.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('unreadCount', 0)
            ->has('notifications.data', 0)
        );

    $this->actingAs($admin)
        ->get(route('notifications.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('unreadCount', 0)
            ->has('notifications.data', 0)
        );

    $this->actingAs($this->userB)
        ->post(route('notifications.markAsRead', $hideNotif))
        ->assertForbidden();
    $this->actingAs($admin)
        ->post(route('notifications.markAsRead', $restoreNotif))
        ->assertForbidden();

    expect($hideNotif->fresh()->dibaca)->toBeFalse()
        ->and($restoreNotif->fresh()->dibaca)->toBeFalse();

    // 5. Penjual menandai satu notifikasi dibaca -> unreadCount turun menjadi 1, lalu tandai semua -> 0
    $this->actingAs($this->userA)
        ->post(route('notifications.markAsRead', $hideNotif))
        ->assertRedirect();

    $this->actingAs($this->userA)
        ->get(route('notifications.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('unreadCount', 1)
            ->where('auth.unread_notifications_count', 1)
        );

    $this->actingAs($this->userA)
        ->post(route('notifications.markAllAsRead'))
        ->assertRedirect();

    $this->actingAs($this->userA)
        ->get(route('notifications.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('unreadCount', 0)
            ->where('auth.unread_notifications_count', 0)
        );
});
