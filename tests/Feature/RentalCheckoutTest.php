<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AppealConfigService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    // Pastikan seeder paket, kategori, dan merek tersedia
    $this->plan3Bulan = Plan::firstOrCreate(
        ['nama' => '3 Bulan'],
        ['is_custom' => false, 'durasi_hari' => 90, 'harga' => 40000, 'is_active' => true]
    );

    $this->planCustom = Plan::firstOrCreate(
        ['nama' => 'Custom'],
        ['is_custom' => true, 'durasi_hari' => null, 'harga' => null, 'harga_per_minggu' => 4000, 'is_active' => true]
    );

    $this->category = Category::firstOrCreate(
        ['nama' => 'Laptop Standar'],
        ['prioritas' => 5, 'kriteria' => 'Laptop harian standar']
    );

    $this->brand = Brand::firstOrCreate(
        ['nama' => 'Lenovo']
    );

    // Pengguna yang telah diverifikasi dan disetujui
    $this->approvedUser = User::factory()->create([
        'nim' => '2101092001',
        'status_verifikasi' => 'disetujui',
        'role' => 'user',
        'is_suspended' => false,
    ]);

    // Pengguna yang masih menunggu verifikasi
    $this->pendingUser = User::factory()->create([
        'nim' => '2101092002',
        'status_verifikasi' => 'menunggu',
        'role' => 'user',
    ]);
});

test('tamu yang belum login tidak dapat mengakses halaman form checkout dan diarahkan ke login', function () {
    $response = $this->get(route('rental.create'));

    $response->assertRedirect(route('login'));
});

test('pengguna belum disetujui dialihkan ke halaman status verifikasi', function () {
    $response = $this->actingAs($this->pendingUser)->get(route('rental.create'));

    $response->assertRedirect(route('verification.status'));
});

test('pengguna disetujui dapat membuka halaman form checkout dengan sukses', function () {
    $response = $this->actingAs($this->approvedUser)->get(route('rental.create'));

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Rental/Checkout')
            ->has('plans')
            ->has('categories')
            ->has('brands')
        );
});

test('checkout paket 3 bulan berhasil membuat transaksi pending dengan order_id unik dan data disalin', function () {
    $photo = UploadedFile::fake()->image('laptop1.jpg', 800, 600);

    $payload = [
        'plan_id' => $this->plan3Bulan->id,
        'judul' => 'Lenovo ThinkPad T480 Core i5 RAM 16GB',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'ThinkPad T480',
        'prosesor' => 'Intel Core i5-8350U',
        'ram_gb' => 16,
        'penyimpanan' => '512 GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => 1.45,
        'kondisi' => 'Bekas - Pemakaian Wajar',
        'harga' => 3800000,
        'deskripsi' => 'Laptop normal siap pakai kuliah, kelengkapan charger original.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    // Harus dialihkan ke halaman detail transaksi
    $transaction = Transaction::where('user_id', $this->approvedUser->id)->latest('id')->first();
    expect($transaction)->not->toBeNull();

    $response->assertRedirect(route('rental.transaction.show', ['order_id' => $transaction->order_id]));

    // Validasi data transaksi tersimpan sesuai PRD FR-20, FR-23, FR-27
    expect($transaction->status)->toBe('pending')
        ->and($transaction->jumlah)->toBe(40000)
        ->and($transaction->durasi_hari)->toBe(90)
        ->and($transaction->lapak_id)->toBeNull()
        ->and($transaction->order_id)->toStartWith('KLIK-')
        ->and($transaction->tc_accepted_at)->not->toBeNull()
        ->and($transaction->expires_at->isFuture())->toBeTrue()
        ->and($transaction->form_payload['judul'])->toBe('Lenovo ThinkPad T480 Core i5 RAM 16GB')
        ->and($transaction->form_payload['temporary_photos'])->toHaveCount(1);

    // BUKTI UTAMA: Checkout TIDAK membuat lapaks, listings, atau foto permanen
    expect(Lapak::count())->toBe(0)
        ->and(Listing::count())->toBe(0)
        ->and(ListingPhoto::count())->toBe(0);
});

test('checkout paket custom 4 minggu berhasil menghitung durasi 28 hari dan harga Rp16.000', function () {
    $photo = UploadedFile::fake()->image('custom_laptop.jpg', 600, 600);

    $payload = [
        'plan_id' => $this->planCustom->id,
        'custom_weeks' => 4,
        'judul' => 'Laptop Asus ROG Custom 4 Minggu',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'ROG G531',
        'prosesor' => 'Intel Core i7-9750H',
        'ram_gb' => 16,
        'penyimpanan' => '1 TB SSD',
        'gpu_dedicated' => true,
        'tipe_2in1' => false,
        'berat_kg' => 2.3,
        'kondisi' => 'Bekas - Mulus',
        'harga' => 8500000,
        'deskripsi' => 'Laptop gaming rawatan pribadi, baterai baru ganti.',
        'no_wa' => '082198765432',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $transaction = Transaction::where('user_id', $this->approvedUser->id)->latest('id')->first();
    expect($transaction)->not->toBeNull();

    $response->assertRedirect(route('rental.transaction.show', ['order_id' => $transaction->order_id]));

    // Durasi: 4 minggu x 7 hari = 28 hari. Jumlah: 4 minggu x Rp4.000 = Rp16.000
    expect($transaction->durasi_hari)->toBe(28)
        ->and($transaction->jumlah)->toBe(16000)
        ->and($transaction->status)->toBe('pending');

    // BUKTI: Lapak dan listing tetap 0
    expect(Lapak::count())->toBe(0)
        ->and(Listing::count())->toBe(0);
});

test('manipulasi harga atau durasi dari klien tidak berpengaruh pada transaksi yang tersimpan di database', function () {
    $photo = UploadedFile::fake()->image('laptop_hack.jpg', 800, 600);

    // Klien mencoba mengirim 'jumlah' = 100 dan 'durasi_hari' = 999 secara nakal
    $payload = [
        'plan_id' => $this->plan3Bulan->id,
        'jumlah' => 100, // Upaya manipulasi harga
        'durasi_hari' => 999, // Upaya manipulasi durasi
        'judul' => 'Lenovo Manipulated Price Test',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'ThinkPad T480',
        'prosesor' => 'Intel Core i5',
        'ram_gb' => 8,
        'penyimpanan' => '256 GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 3000000,
        'deskripsi' => 'Deskripsi testing manipulasi.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $transaction = Transaction::where('user_id', $this->approvedUser->id)->latest('id')->first();
    expect($transaction)->not->toBeNull();

    // Server wajib mengulang hitungan dan mengabaikan nilai klien: tetap Rp40.000 dan 90 hari!
    expect($transaction->jumlah)->toBe(40000)
        ->and($transaction->durasi_hari)->toBe(90);
});

test('paket custom dengan minggu bernilai 0 ditolak oleh validasi server', function () {
    $photo = UploadedFile::fake()->image('laptop.jpg');

    $payload = [
        'plan_id' => $this->planCustom->id,
        'custom_weeks' => 0, // Nilai tidak sah
        'judul' => 'Laptop Testing Validasi Nol Minggu',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'Model X',
        'prosesor' => 'Intel i5',
        'ram_gb' => 8,
        'penyimpanan' => '256 GB',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 2500000,
        'deskripsi' => 'Deskripsi testing validasi nol.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $response->assertSessionHasErrors('custom_weeks');
    expect(Transaction::count())->toBe(0);
});

test('paket custom dengan minggu bernilai 53 ditolak oleh validasi server', function () {
    $photo = UploadedFile::fake()->image('laptop.jpg');

    $payload = [
        'plan_id' => $this->planCustom->id,
        'custom_weeks' => 53, // Nilai melebihi batas 52
        'judul' => 'Laptop Testing Validasi 53 Minggu',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'Model X',
        'prosesor' => 'Intel i5',
        'ram_gb' => 8,
        'penyimpanan' => '256 GB',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 2500000,
        'deskripsi' => 'Deskripsi testing validasi 53.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $response->assertSessionHasErrors('custom_weeks');
    expect(Transaction::count())->toBe(0);
});

test('checkout tanpa mencentang checkbox syarat dan ketentuan ditolak', function () {
    $photo = UploadedFile::fake()->image('laptop.jpg');

    $payload = [
        'plan_id' => $this->plan3Bulan->id,
        'judul' => 'Laptop Testing Syarat dan Ketentuan',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'Model X',
        'prosesor' => 'Intel i5',
        'ram_gb' => 8,
        'penyimpanan' => '256 GB',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 2500000,
        'deskripsi' => 'Deskripsi testing.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => false, // Tidak dicentang
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $response->assertSessionHasErrors('syarat_ketentuan');
    expect(Transaction::count())->toBe(0);
});

test('checkout dengan berkas bukan gambar atau foto melebihi 2MB ditolak validasi', function () {
    $pdfFile = UploadedFile::fake()->create('document.pdf', 500, 'application/pdf');
    $hugePhoto = UploadedFile::fake()->image('huge_photo.jpg')->size(2500); // 2.5 MB

    $payload = [
        'plan_id' => $this->plan3Bulan->id,
        'judul' => 'Laptop Testing Ukuran dan Format Foto',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'Model X',
        'prosesor' => 'Intel i5',
        'ram_gb' => 8,
        'penyimpanan' => '256 GB',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 2500000,
        'deskripsi' => 'Deskripsi testing.',
        'no_wa' => '081234567890',
        'photos' => [$pdfFile, $hugePhoto],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $response->assertSessionHasErrors(['photos.0', 'photos.1']);
    expect(Transaction::count())->toBe(0);
});

test('checkout dengan paket nonaktif ditolak dan tidak membuat transaksi maupun menyimpan foto sementara', function () {
    $inactivePlan = Plan::create([
        'nama' => 'Paket Promo Nonaktif',
        'is_custom' => false,
        'durasi_hari' => 30,
        'harga' => 15000,
        'is_active' => false,
    ]);

    $photo = UploadedFile::fake()->image('inactive_plan.jpg', 800, 600);

    $payload = [
        'plan_id' => $inactivePlan->id,
        'judul' => 'Lenovo ThinkPad T480 Paket Nonaktif',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'ThinkPad T480',
        'prosesor' => 'Intel Core i5',
        'ram_gb' => 8,
        'penyimpanan' => '256 GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 3200000,
        'deskripsi' => 'Deskripsi testing paket nonaktif tidak boleh checkout.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $response->assertSessionHasErrors('plan_id');
    expect(Transaction::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
});

test('checkout dengan plan_id tidak ditemukan ditolak dan tidak membuat transaksi', function () {
    $photo = UploadedFile::fake()->image('missing_plan.jpg', 800, 600);

    $payload = [
        'plan_id' => 999999,
        'judul' => 'Lenovo ThinkPad Paket Tidak Ada',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'ThinkPad T480',
        'prosesor' => 'Intel Core i5',
        'ram_gb' => 8,
        'penyimpanan' => '256 GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 3200000,
        'deskripsi' => 'Deskripsi testing paket tidak ditemukan.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $response->assertSessionHasErrors('plan_id');
    expect(Transaction::count())->toBe(0);
});

test('manipulasi plan_id melalui HTTP request ke paket custom nonaktif atau nilai tidak valid ditolak', function (mixed $tamperedPlanId) {
    $photo = UploadedFile::fake()->image('tampered_plan.jpg', 800, 600);

    if ($tamperedPlanId === 'inactive_custom') {
        $inactiveCustom = Plan::create([
            'nama' => 'Custom Nonaktif',
            'is_custom' => true,
            'durasi_hari' => null,
            'harga' => null,
            'harga_per_minggu' => 1000,
            'is_active' => false,
        ]);
        $tamperedPlanId = $inactiveCustom->id;
    }

    $payload = [
        'plan_id' => $tamperedPlanId,
        'custom_weeks' => 2,
        'judul' => 'Lenovo Manipulasi Plan ID',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'ThinkPad T480',
        'prosesor' => 'Intel Core i5',
        'ram_gb' => 8,
        'penyimpanan' => '256 GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 3200000,
        'deskripsi' => 'Deskripsi testing manipulasi plan_id dari klien.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $response = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload);

    $response->assertSessionHasErrors('plan_id');
    expect(Transaction::count())->toBe(0);
})->with([
    'paket custom nonaktif' => ['inactive_custom'],
    'nilai negatif' => [-1],
    'string bukan angka' => ['abc'],
]);

test('transaksi existing tidak berubah ketika paket dinonaktifkan setelah pembelian', function () {
    $photo = UploadedFile::fake()->image('existing_tx.jpg', 800, 600);

    $payload = [
        'plan_id' => $this->plan3Bulan->id,
        'judul' => 'Lenovo Transaksi Sebelum Paket Nonaktif',
        'category_id' => $this->category->id,
        'brand_id' => $this->brand->id,
        'model' => 'ThinkPad T480',
        'prosesor' => 'Intel Core i5',
        'ram_gb' => 16,
        'penyimpanan' => '512 GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'kondisi' => 'Bekas',
        'harga' => 3800000,
        'deskripsi' => 'Deskripsi testing snapshot transaksi existing.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
        'syarat_ketentuan' => true,
        'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
        'tc_version' => \App\Services\AppealConfigService::CURRENT_TC_VERSION,
    ];

    $this->actingAs($this->approvedUser)->post(route('rental.checkout'), $payload)->assertRedirect();

    $transaction = Transaction::where('user_id', $this->approvedUser->id)->latest('id')->firstOrFail();

    // Admin menonaktifkan paket setelah transaksi sudah dibuat
    $this->plan3Bulan->update(['is_active' => false]);

    $freshTransaction = $transaction->fresh();
    expect($freshTransaction)->not->toBeNull()
        ->and($freshTransaction->jumlah)->toBe(40000)
        ->and($freshTransaction->durasi_hari)->toBe(90)
        ->and($freshTransaction->status)->toBe('pending')
        ->and($freshTransaction->plan_id)->toBe($this->plan3Bulan->id);

    // Checkout BARU dengan paket yang baru dinonaktifkan wajib ditolak
    $newPhoto = UploadedFile::fake()->image('after_disable.jpg', 800, 600);
    $secondResponse = $this->actingAs($this->approvedUser)->post(route('rental.checkout'), array_merge($payload, [
        'photos' => [$newPhoto],
    ]));

    $secondResponse->assertSessionHasErrors('plan_id');
    expect(Transaction::count())->toBe(1);
});

test('FR-25: halaman checkout meneruskan paket aktif dan perubahan harga paket dari admin tanpa paket nonaktif', function () {
    $this->plan3Bulan->update(['harga' => 35000]);

    Plan::create([
        'nama' => 'Paket Nonaktif Rekomendasi',
        'is_custom' => false,
        'durasi_hari' => 120,
        'harga' => 10000,
        'is_active' => false,
    ]);

    $response = $this->actingAs($this->approvedUser)->get(route('rental.create', [
        'plan_id' => $this->planCustom->id,
        'minggu' => 11,
    ]));

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Rental/Checkout')
            ->where('selectedPlanId', $this->planCustom->id)
            ->where('initialWeeks', 11)
            ->where('plans', function ($plans) {
                $collection = collect($plans);
                $hasInactive = $collection->contains('nama', 'Paket Nonaktif Rekomendasi');
                $plan3 = $collection->firstWhere('nama', '3 Bulan');

                return ! $hasInactive && $plan3 !== null && (int) $plan3['harga'] === 35000;
            })
        );
});
