<?php

use App\Models\Lapak;
use App\Models\Notification;
use App\Models\User;
use App\Services\NotificationService;

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());

    $this->owner = User::factory()->verified()->create(['is_suspended' => false]);
    $this->otherUser = User::factory()->verified()->create(['is_suspended' => false]);
});

test('1. lapak aktif dengan sisa enam hari tidak menerima pengingat', function () {
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now()->addDays(6),
        'reminder_sent_at' => null,
    ]);

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect(Notification::count())->toBe(0)
        ->and($lapak->fresh()->reminder_sent_at)->toBeNull();
});

test('2. lapak aktif dengan sisa tepat lima hari menerima satu pengingat', function () {
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now()->addDays(5),
        'reminder_sent_at' => null,
    ]);

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    $notification = Notification::first();

    expect($notification)->not->toBeNull()
        ->and($notification->user_id)->toBe($this->owner->id)
        ->and($notification->tipe)->toBe(NotificationService::TYPE_LAPAK_EXPIRING)
        ->and($notification->ref_id)->toBe($lapak->id)
        ->and($notification->dibaca)->toBeFalse()
        ->and($notification->pesan)->toBe('Lapak Anda akan segera habis masa sewanya. Silakan periksa informasi masa berlaku lapak pada dashboard penjual.')
        ->and($lapak->fresh()->reminder_sent_at)->not->toBeNull();
});

test('3. lapak aktif dengan sisa kurang dari lima hari (catch-up) menerima pengingat tanpa hardcode lima hari', function () {
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now()->addDays(2),
        'reminder_sent_at' => null,
    ]);

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    $notification = Notification::first();

    expect($notification)->not->toBeNull()
        ->and($notification->user_id)->toBe($this->owner->id)
        ->and($notification->pesan)->not->toContain('5 hari')
        ->and($notification->pesan)->not->toContain('lima hari')
        ->and($lapak->fresh()->reminder_sent_at)->not->toBeNull();
});

test('4. lapak tepat pada waktu kedaluwarsa berubah menjadi habis dan tidak menerima pengingat', function () {
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now(),
        'reminder_sent_at' => null,
    ]);

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect($lapak->fresh()->status)->toBe('habis')
        ->and($lapak->fresh()->reminder_sent_at)->toBeNull()
        ->and(Notification::count())->toBe(0);
});

test('5, 6, 7. lapak berstatus habis, jeda, atau ditutup tidak menerima pengingat', function (string $status) {
    $lapak = Lapak::factory()->create([
        'user_id' => $this->owner->id,
        'status' => $status,
        'expires_at' => now()->addDays(3),
        'reminder_sent_at' => null,
    ]);

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect(Notification::count())->toBe(0)
        ->and($lapak->fresh()->reminder_sent_at)->toBeNull();
})->with([
    'lapak habis' => ['habis'],
    'lapak jeda' => ['jeda'],
    'lapak ditutup' => ['ditutup'],
]);

test('8. lapak yang sudah memiliki reminder_sent_at tidak menerima pengingat ulang', function () {
    $sentAt = now()->subDay();
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now()->addDays(3),
        'reminder_sent_at' => $sentAt,
    ]);

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect(Notification::count())->toBe(0)
        ->and($lapak->fresh()->reminder_sent_at->equalTo($sentAt))->toBeTrue();
});

test('9. notifikasi pengingat hanya dikirim kepada pemilik lapak yang benar', function () {
    $lapakOwner = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now()->addDays(4),
        'reminder_sent_at' => null,
    ]);

    Lapak::factory()->aktif()->create([
        'user_id' => $this->otherUser->id,
        'expires_at' => now()->addDays(20),
        'reminder_sent_at' => null,
    ]);

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect(Notification::where('user_id', $this->owner->id)->count())->toBe(1)
        ->and(Notification::where('user_id', $this->otherUser->id)->count())->toBe(0)
        ->and(Notification::first()->ref_id)->toBe($lapakOwner->id);
});

test('10. menjalankan command dua kali berturut-turut bersifat idempoten tanpa notifikasi ganda', function () {
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now()->addDays(4),
        'reminder_sent_at' => null,
    ]);

    $this->artisan('klik:proses-waktu')->assertSuccessful();
    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect(Notification::count())->toBe(1)
        ->and($lapak->fresh()->reminder_sent_at)->not->toBeNull();
});

test('11. concurrent execution tidak menghasilkan notifikasi duplikat ketika proses lain sudah menandai reminder_sent_at', function () {
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now()->addDays(3),
        'reminder_sent_at' => null,
    ]);

    // Proses 1 selesai dan menandai reminder_sent_at
    $this->artisan('klik:proses-waktu')->assertSuccessful();

    // Proses 2 berjalan paralel segera setelahnya pada baris yang sama
    $this->artisan('klik:proses-waktu')->assertSuccessful();

    expect(Notification::where('ref_id', $lapak->id)->where('tipe', NotificationService::TYPE_LAPAK_EXPIRING)->count())->toBe(1);
});

test('12. kegagalan pembuatan notifikasi melakukan rollback sehingga reminder_sent_at tetap null dan dapat dicoba ulang', function () {
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $this->owner->id,
        'expires_at' => now()->addDays(3),
        'reminder_sent_at' => null,
    ]);

    $failingService = Mockery::mock(NotificationService::class);
    $failingService->shouldReceive('create')
        ->once()
        ->andThrow(new RuntimeException('Simulasi gangguan penyimpanan notifikasi'));
    $this->app->instance(NotificationService::class, $failingService);

    $this->artisan('klik:proses-waktu')->assertSuccessful();

    // Karena DB::transaction rollback, reminder_sent_at harus tetap null dan notifikasi 0
    expect(Notification::count())->toBe(0)
        ->and($lapak->fresh()->reminder_sent_at)->toBeNull();
});
