<?php

use App\Models\Notification;
use App\Models\User;
use App\Services\NotificationService;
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
