<?php

use App\Enums\ModerationReason;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ModerationAction;
use App\Models\User;
use App\Services\ModerationService;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function () {
    $this->service = app(ModerationService::class);
});

/**
 * Helper pembuat aktor uji dengan NIM deterministik agar bebas bentrok random factory.
 *
 * @return array{admin: User, seller: User, buyer: User}
 */
function createModerationTestActors(): array
{
    return [
        'admin' => User::factory()->admin()->verified()->create([
            'nim' => '2101091901',
            'is_suspended' => false,
        ]),
        'seller' => User::factory()->verified()->create([
            'nim' => '2101091902',
            'role' => 'user',
            'is_suspended' => false,
        ]),
        'buyer' => User::factory()->verified()->create([
            'nim' => '2101091903',
            'role' => 'user',
            'is_suspended' => false,
        ]),
    ];
}

// ---------------------------------------------------------------------------
// Skenario 1-7: Moderation Reason Definition & Formatting
// ---------------------------------------------------------------------------

test('1 & 2. seluruh kode M1 sampai M8 tersedia beserta label resmi sesuai PRD 9.5', function () {
    expect(ModerationReason::values())->toBe(['M1', 'M2', 'M3', 'M4', 'M5', 'M6', 'M7', 'M8']);

    $expectedLabels = [
        'M1' => 'Barang bukan laptop',
        'M2' => 'Spesifikasi atau kondisi menyesatkan',
        'M3' => 'Kategori tidak sesuai kriteria 9.2',
        'M4' => 'Foto bukan barang sebenarnya',
        'M5' => 'Harga tidak wajar atau placeholder',
        'M6' => 'Konten terlarang',
        'M7' => 'Dugaan barang ilegal atau hasil kejahatan',
        'M8' => 'Listing ganda',
    ];

    $options = $this->service->reasonOptions();
    expect($options)->toHaveCount(8);

    foreach ($options as $item) {
        expect($expectedLabels)->toHaveKey($item['code'])
            ->and($item['label'])->toBe($expectedLabels[$item['code']])
            ->and($item['example'])->not->toBeEmpty();
    }
});

test('3. kode alasan di luar M1 sampai M8 ditolak', function (string $invalidCode) {
    expect(fn () => $this->service->resolveReason($invalidCode))
        ->toThrow(DomainException::class);
})->with(['M0', 'M9', 'INVALID', '', '   ', 'A1']);

test('4, 5, 6 & 7. pemformatan alasan menangani catatan kosong, whitespace, penggabungan catatan bersih, dan mengabaikan label palsu', function () {
    // 4. Catatan kosong menggunakan label standar resmi
    expect($this->service->formatReasonText('M2', null))
        ->toBe('Spesifikasi atau kondisi menyesatkan.');

    expect($this->service->formatReasonText(ModerationReason::MisleadingSpecOrCondition, ''))
        ->toBe('Spesifikasi atau kondisi menyesatkan.');

    // 5. Catatan berisi whitespace saja dianggap kosong
    expect($this->service->formatReasonText('M2', "   \n\t  "))
        ->toBe('Spesifikasi atau kondisi menyesatkan.');

    // 6. Catatan tambahan digabungkan dengan label resmi & disanitasi menjadi teks biasa tanpa tag HTML
    expect($this->service->formatReasonText(
        'M2',
        "  Kapasitas RAM pada deskripsi\ntidak sesuai dengan <script>alert(1)</script>foto spesifikasi.  "
    ))->toBe('Spesifikasi atau kondisi menyesatkan. Catatan: Kapasitas RAM pada deskripsi tidak sesuai dengan alert(1)foto spesifikasi.');

    // 7. Backend hanya menerima kode resmi (tidak ada jalur mengganti label resmi dari input client)
    $payloadFromClient = [
        'kode_alasan' => 'M5',
        'label' => 'Label Palsu Kiriman Client',
        'catatan' => null,
    ];
    expect($this->service->formatReasonText($payloadFromClient['kode_alasan'], $payloadFromClient['catatan']))
        ->toBe('Harga tidak wajar atau placeholder.')
        ->not->toContain('Label Palsu Kiriman Client');

    // Batas panjang catatan ditegakkan
    expect(fn () => $this->service->formatReasonText('M1', str_repeat('a', ModerationService::MAX_NOTE_LENGTH + 1)))
        ->toThrow(DomainException::class);
});

// ---------------------------------------------------------------------------
// Skenario 8-11: Admin Authorization
// ---------------------------------------------------------------------------

test('8, 9, 10 & 11. hak moderasi hanya dimiliki admin aktif dan tidak memberikan hak edit atau hapus listing penjual', function () {
    ['admin' => $admin, 'seller' => $seller, 'buyer' => $buyer] = createModerationTestActors();

    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $seller->id,
        'expires_at' => now()->addDays(30),
    ]);
    $listing = Listing::factory()->aktif()->create(['lapak_id' => $lapak->id]);
    $suspendedAdmin = User::factory()->admin()->suspended()->create(['nim' => '2101091904']);

    // 8. Admin aktif memiliki hak moderasi, namun TIDAK berhak mengedit atau menghapus listing penjual
    expect($admin->can('moderate', $listing))->toBeTrue()
        ->and($this->service->canModerate($admin))->toBeTrue()
        ->and($admin->can('update', $listing))->toBeFalse()
        ->and($admin->can('delete', $listing))->toBeFalse();

    // Admin suspended ditolak
    expect($suspendedAdmin->can('moderate', $listing))->toBeFalse()
        ->and($this->service->canModerate($suspendedAdmin))->toBeFalse();

    // Guest ditolak
    expect($this->service->canModerate(null))->toBeFalse();
    expect(fn () => $this->service->assertAdminActor(null))->toThrow(AuthorizationException::class);

    // 9. Pengguna biasa tidak memiliki hak moderasi
    expect($buyer->can('moderate', $listing))->toBeFalse()
        ->and($this->service->canModerate($buyer))->toBeFalse();

    // 10. Penjual tidak memperoleh hak moderasi terhadap listing miliknya sendiri
    expect($seller->can('moderate', $listing))->toBeFalse()
        ->and($this->service->canModerate($seller))->toBeFalse();

    // 11. Manipulasi atribut request / mass assignment role tidak dapat memberikan hak admin
    $forgedUser = User::factory()->verified()->create(['nim' => '2101091905', 'role' => 'user']);
    $forgedUser->fill(['role' => 'admin']); // role tidak ada di $fillable sehingga terabaikan
    expect($forgedUser->isAdmin())->toBeFalse()
        ->and($this->service->canModerate($forgedUser))->toBeFalse();
    expect(fn () => $this->service->assertAdminActor($forgedUser))->toThrow(AuthorizationException::class);
});

// ---------------------------------------------------------------------------
// Skenario 12-17: Hide Eligibility Rules
// ---------------------------------------------------------------------------

test('12-17. evaluasi hide eligibility memeriksa status listing, lapak, batas expires_at, konsistensi paused_at, dan konflik aksi terbuka', function () {
    ['admin' => $admin, 'seller' => $seller] = createModerationTestActors();

    $now = now()->startOfSecond();
    $this->travelTo($now);

    // 12. Listing aktif pada lapak aktif belum expired memenuhi syarat
    $validLapak = Lapak::factory()->aktif()->create([
        'user_id' => $seller->id,
        'expires_at' => $now->copy()->addDays(20),
        'paused_at' => null,
    ]);
    $validListing = Listing::factory()->aktif()->create(['lapak_id' => $validLapak->id]);

    expect($this->service->canHide($admin, $validListing, $validLapak, 'M2', $now))->toBeTrue()
        ->and($this->service->assertCanHide($admin, $validListing, $validLapak, 'M2', $now))
        ->toBe(ModerationReason::MisleadingSpecOrCondition);

    // Non-admin ditolak walaupun listing memenuhi syarat
    expect($this->service->canHide($seller, $validListing, $validLapak, 'M2', $now))->toBeFalse();

    // 13. Listing terjual, tersembunyi, dan kedaluwarsa ditolak
    foreach (['terjual', 'tersembunyi', 'kedaluwarsa'] as $badListingStatus) {
        $nonActiveListing = Listing::factory()->create([
            'lapak_id' => $validLapak->id,
            'status' => $badListingStatus,
            'sold_at' => $badListingStatus === 'terjual' ? $now : null,
        ]);

        expect($this->service->canHide($admin, $nonActiveListing, $validLapak, 'M1', $now))->toBeFalse();
    }

    // 14. Lapak jeda, habis, dan ditutup ditolak
    foreach (['jeda', 'habis', 'ditutup'] as $badLapakStatus) {
        $badLapak = Lapak::factory()->create([
            'user_id' => $seller->id,
            'status' => $badLapakStatus,
            'expires_at' => $now->copy()->addDays(20),
            'paused_at' => $badLapakStatus === 'jeda' ? $now : null,
        ]);
        $listingOnBadLapak = Listing::factory()->aktif()->create(['lapak_id' => $badLapak->id]);

        expect($this->service->canHide($admin, $listingOnBadLapak, $badLapak, 'M1', $now))->toBeFalse();
    }

    // 15 & 16. Lapak sudah lewat expires_at maupun tepat mencapai expires_at ditolak
    foreach ([$now->copy()->subMinute(), $now->copy()] as $expiredBoundary) {
        $expiredLapak = Lapak::factory()->aktif()->create([
            'user_id' => $seller->id,
            'expires_at' => $expiredBoundary,
            'paused_at' => null,
        ]);
        $listingOnExpired = Listing::factory()->aktif()->create(['lapak_id' => $expiredLapak->id]);

        expect($this->service->canHide($admin, $listingOnExpired, $expiredLapak, 'M1', $now))->toBeFalse();
    }

    // 17. Kondisi paused_at tidak konsisten (terisi padahal lapak aktif) atau sudah ada tindakan moderasi terbuka ditolak
    $inconsistentLapak = Lapak::factory()->aktif()->create([
        'user_id' => $seller->id,
        'expires_at' => $now->copy()->addDays(15),
        'paused_at' => $now->copy()->subHour(),
    ]);
    $inconsistentListing = Listing::factory()->aktif()->create(['lapak_id' => $inconsistentLapak->id]);
    expect($this->service->canHide($admin, $inconsistentListing, $inconsistentLapak, 'M1', $now))->toBeFalse();

    ModerationAction::factory()->create([
        'listing_id' => $validListing->id,
        'admin_id' => $admin->id,
        'kode_alasan' => 'M4',
        'status' => 'menunggu',
    ]);
    expect($this->service->canHide($admin, $validListing, $validLapak, 'M4', $now))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Skenario 18-26: Restore Eligibility Rules
// ---------------------------------------------------------------------------

test('18-26. evaluasi restore eligibility memeriksa kondisi jeda, mengizinkan lewat expires_at asli, dan menolak anomali status maupun konflik listing aktif', function () {
    ['admin' => $admin, 'seller' => $seller] = createModerationTestActors();

    $now = now()->startOfSecond();
    $this->travelTo($now);

    // 18. Listing tersembunyi + lapak jeda valid + 1 tindakan menunggu memenuhi syarat
    $jedaLapak = Lapak::factory()->create([
        'user_id' => $seller->id,
        'status' => 'jeda',
        'started_at' => $now->copy()->subDays(10),
        'paused_at' => $now->copy()->subDays(2),
        'expires_at' => $now->copy()->addDays(20),
    ]);
    $hiddenListing = Listing::factory()->create([
        'lapak_id' => $jedaLapak->id,
        'status' => 'tersembunyi',
    ]);
    $openAction = ModerationAction::factory()->create([
        'listing_id' => $hiddenListing->id,
        'admin_id' => $admin->id,
        'kode_alasan' => 'M2',
        'status' => 'menunggu',
        'resolved_at' => null,
    ]);

    expect($this->service->canRestore($admin, $hiddenListing, $jedaLapak, $now))->toBeTrue()
        ->and($this->service->assertCanRestore($admin, $hiddenListing, $jedaLapak, $now)->id)
        ->toBe($openAction->id);

    // 19. Tetap memenuhi syarat walaupun expires_at asli sudah terlewat saat jeda (selama paused_at < expires_at asli)
    $pastOriginalExpiryLapak = Lapak::factory()->create([
        'user_id' => $seller->id,
        'status' => 'jeda',
        'started_at' => $now->copy()->subDays(95),
        'paused_at' => $now->copy()->subDays(10),
        'expires_at' => $now->copy()->subDays(3),
    ]);
    $pastExpiryHiddenListing = Listing::factory()->create([
        'lapak_id' => $pastOriginalExpiryLapak->id,
        'status' => 'tersembunyi',
    ]);
    ModerationAction::factory()->create([
        'listing_id' => $pastExpiryHiddenListing->id,
        'admin_id' => $admin->id,
        'kode_alasan' => 'M5',
        'status' => 'menunggu',
        'resolved_at' => null,
    ]);

    expect($this->service->canRestore($admin, $pastExpiryHiddenListing, $pastOriginalExpiryLapak, $now))->toBeTrue();

    // 20. Lapak habis dan ditutup ditolak
    foreach (['habis', 'ditutup'] as $closedStatus) {
        $closedLapak = Lapak::factory()->create([
            'user_id' => $seller->id,
            'status' => $closedStatus,
            'paused_at' => $now->copy()->subDays(2),
            'expires_at' => $now->copy()->addDays(10),
        ]);
        $listingClosed = Listing::factory()->create([
            'lapak_id' => $closedLapak->id,
            'status' => 'tersembunyi',
        ]);
        ModerationAction::factory()->create([
            'listing_id' => $listingClosed->id,
            'admin_id' => $admin->id,
            'status' => 'menunggu',
        ]);

        expect($this->service->canRestore($admin, $listingClosed, $closedLapak, $now))->toBeFalse();
    }

    // 21. Listing aktif, terjual, atau kedaluwarsa ditolak
    foreach (['aktif', 'terjual', 'kedaluwarsa'] as $wrongListingStatus) {
        $lapakCheck = Lapak::factory()->create([
            'user_id' => $seller->id,
            'status' => 'jeda',
            'paused_at' => $now->copy()->subDay(),
            'expires_at' => $now->copy()->addDays(10),
        ]);
        $wrongListing = Listing::factory()->create([
            'lapak_id' => $lapakCheck->id,
            'status' => $wrongListingStatus,
            'sold_at' => $wrongListingStatus === 'terjual' ? $now : null,
        ]);
        ModerationAction::factory()->create([
            'listing_id' => $wrongListing->id,
            'admin_id' => $admin->id,
            'status' => 'menunggu',
        ]);

        expect($this->service->canRestore($admin, $wrongListing, $lapakCheck, $now))->toBeFalse();
    }

    // 22 & 23. paused_at kosong, di masa depan, atau mencapai/melewati expires_at asli ditolak
    foreach ([
        null,
        $now->copy()->addMinute(),
        $now->copy()->addDays(10), // == expires_at
        $now->copy()->addDays(12), // > expires_at
    ] as $invalidPausedAt) {
        $badPauseLapak = Lapak::factory()->create([
            'user_id' => $seller->id,
            'status' => 'jeda',
            'paused_at' => $invalidPausedAt,
            'expires_at' => $now->copy()->addDays(10),
        ]);
        $badPauseListing = Listing::factory()->create([
            'lapak_id' => $badPauseLapak->id,
            'status' => 'tersembunyi',
        ]);
        ModerationAction::factory()->create([
            'listing_id' => $badPauseListing->id,
            'admin_id' => $admin->id,
            'status' => 'menunggu',
        ]);

        expect($this->service->canRestore($admin, $badPauseListing, $badPauseLapak, $now))->toBeFalse();
    }

    // 24. Tindakan moderasi yang sudah pulih (tidak ada yang menunggu) ditolak
    $alreadyRestoredLapak = Lapak::factory()->create([
        'user_id' => $seller->id,
        'status' => 'jeda',
        'paused_at' => $now->copy()->subDay(),
        'expires_at' => $now->copy()->addDays(10),
    ]);
    $alreadyRestoredListing = Listing::factory()->create([
        'lapak_id' => $alreadyRestoredLapak->id,
        'status' => 'tersembunyi',
    ]);
    ModerationAction::factory()->pulih()->create([
        'listing_id' => $alreadyRestoredListing->id,
        'admin_id' => $admin->id,
    ]);
    expect($this->service->canRestore($admin, $alreadyRestoredListing, $alreadyRestoredLapak, $now))->toBeFalse();

    // 25. Lebih dari satu tindakan moderasi aktif yang ambigu ditolak
    ModerationAction::factory()->create([
        'listing_id' => $hiddenListing->id,
        'admin_id' => $admin->id,
        'status' => 'menunggu',
    ]);
    expect($this->service->canRestore($admin, $hiddenListing, $jedaLapak, $now))->toBeFalse();

    // 26. Keberadaan listing aktif lain pada lapak yang sama menyebabkan restore ditolak
    $conflictLapak = Lapak::factory()->create([
        'user_id' => $seller->id,
        'status' => 'jeda',
        'paused_at' => $now->copy()->subDay(),
        'expires_at' => $now->copy()->addDays(15),
    ]);
    $hiddenCandidate = Listing::factory()->create([
        'lapak_id' => $conflictLapak->id,
        'status' => 'tersembunyi',
    ]);
    Listing::factory()->aktif()->create([
        'lapak_id' => $conflictLapak->id,
    ]);
    ModerationAction::factory()->create([
        'listing_id' => $hiddenCandidate->id,
        'admin_id' => $admin->id,
        'status' => 'menunggu',
    ]);

    expect($this->service->canRestore($admin, $hiddenCandidate, $conflictLapak, $now))->toBeFalse();
});
