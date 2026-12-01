<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\User;
use App\Services\ListingCategoryCompatibilityService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('public');

    $this->catMacbook = Category::firstOrCreate(['nama' => 'MacBook'], ['prioritas' => 1, 'kriteria' => 'Merek Apple']);
    $this->catGaming = Category::firstOrCreate(['nama' => 'Laptop Gaming'], ['prioritas' => 2, 'kriteria' => 'Dedicated GPU']);
    $this->cat2in1 = Category::firstOrCreate(['nama' => 'Laptop 2-in-1'], ['prioritas' => 3, 'kriteria' => 'Tipe 2-in-1']);
    $this->catUltrabook = Category::firstOrCreate(['nama' => 'Ultrabook'], ['prioritas' => 4, 'kriteria' => 'Berat < 1,5 kg']);
    $this->catStandar = Category::firstOrCreate(['nama' => 'Laptop Standar'], ['prioritas' => 5, 'kriteria' => 'Umum']);

    $this->brandApple = Brand::firstOrCreate(['nama' => 'Apple']);
    $this->brandAsus = Brand::firstOrCreate(['nama' => 'ASUS']);
    $this->brandLenovo = Brand::firstOrCreate(['nama' => 'Lenovo']);

    $this->service = app(ListingCategoryCompatibilityService::class);
});

test('1. laptop merek Apple merekomendasikan kategori MacBook dan memberi peringatan jika memilih kategori lain', function () {
    $mismatch = $this->service->evaluate([
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandApple->id,
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => 1.29,
    ]);

    expect($mismatch['is_evaluable'])->toBeTrue()
        ->and($mismatch['is_compatible'])->toBeFalse()
        ->and($mismatch['recommended_category_id'])->toBe($this->catMacbook->id)
        ->and($mismatch['recommended_category_name'])->toBe('MacBook')
        ->and($mismatch['warning'])->toContain('MacBook');

    $match = $this->service->evaluate([
        'category_id' => $this->catMacbook->id,
        'brand_id' => $this->brandApple->id,
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => 1.29,
    ]);

    expect($match['is_compatible'])->toBeTrue()
        ->and($match['warning'])->toBeNull();
});

test('2. laptop dengan GPU dedicated merekomendasikan Laptop Gaming', function () {
    $result = $this->service->evaluate([
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandAsus->id,
        'gpu_dedicated' => true,
        'tipe_2in1' => false,
        'berat_kg' => 2.1,
    ]);

    expect($result['is_evaluable'])->toBeTrue()
        ->and($result['is_compatible'])->toBeFalse()
        ->and($result['recommended_category_name'])->toBe('Laptop Gaming');
});

test('3. laptop tipe 2-in-1 merekomendasikan Laptop 2-in-1', function () {
    $result = $this->service->evaluate([
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandLenovo->id,
        'gpu_dedicated' => false,
        'tipe_2in1' => true,
        'berat_kg' => 1.4,
    ]);

    expect($result['is_evaluable'])->toBeTrue()
        ->and($result['is_compatible'])->toBeFalse()
        ->and($result['recommended_category_name'])->toBe('Laptop 2-in-1');
});

test('4. laptop dengan berat di bawah 1,5 kg merekomendasikan Ultrabook', function () {
    $result = $this->service->evaluate([
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandLenovo->id,
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => 1.35,
    ]);

    expect($result['is_evaluable'])->toBeTrue()
        ->and($result['is_compatible'])->toBeFalse()
        ->and($result['recommended_category_name'])->toBe('Ultrabook');
});

test('5. laptop dengan berat tepat 1,5 kg tidak masuk Ultrabook melainkan Laptop Standar', function () {
    $result = $this->service->evaluate([
        'category_id' => $this->catUltrabook->id,
        'brand_id' => $this->brandLenovo->id,
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => 1.5,
    ]);

    expect($result['is_evaluable'])->toBeTrue()
        ->and($result['is_compatible'])->toBeFalse()
        ->and($result['recommended_category_name'])->toBe('Laptop Standar');
});

test('6. laptop standar tanpa kriteria khusus merekomendasikan Laptop Standar', function () {
    $result = $this->service->evaluate([
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandAsus->id,
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => 1.85,
    ]);

    expect($result['is_evaluable'])->toBeTrue()
        ->and($result['is_compatible'])->toBeTrue()
        ->and($result['recommended_category_name'])->toBe('Laptop Standar')
        ->and($result['warning'])->toBeNull();
});

test('7. laptop yang memenuhi lebih dari satu kategori mengikuti urutan prioritas PRD 9.2', function (array $specs, string $expectedCategory) {
    $result = $this->service->evaluate($specs);

    expect($result['is_evaluable'])->toBeTrue()
        ->and($result['recommended_category_name'])->toBe($expectedCategory);
})->with([
    'Apple + GPU dedicated + 2-in-1 + ringan -> MacBook (prioritas 1)' => [
        ['brand_name' => 'Apple', 'gpu_dedicated' => true, 'tipe_2in1' => true, 'berat_kg' => 1.2],
        'MacBook',
    ],
    'Non-Apple + GPU dedicated + 2-in-1 + ringan -> Laptop Gaming (prioritas 2)' => [
        ['brand_name' => 'ASUS', 'gpu_dedicated' => true, 'tipe_2in1' => true, 'berat_kg' => 1.3],
        'Laptop Gaming',
    ],
    'Non-Apple + tanpa GPU + 2-in-1 + ringan -> Laptop 2-in-1 (prioritas 3)' => [
        ['brand_name' => 'Lenovo', 'gpu_dedicated' => false, 'tipe_2in1' => true, 'berat_kg' => 1.25],
        'Laptop 2-in-1',
    ],
]);

test('8. spesifikasi yang belum lengkap tidak memunculkan peringatan prematur', function () {
    $result = $this->service->evaluate([
        'category_id' => null,
        'brand_id' => null,
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => null,
    ]);

    expect($result['is_evaluable'])->toBeFalse()
        ->and($result['is_compatible'])->toBeTrue()
        ->and($result['recommended_category_id'])->toBeNull()
        ->and($result['warning'])->toBeNull();
});

test('9. perubahan spesifikasi saat edit listing tetap diizinkan (soft warning, bukan hard rejection) tanpa mengubah listing historis', function () {
    $seller = User::factory()->verified()->create(['is_suspended' => false]);
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $seller->id,
        'expires_at' => now()->addDays(30),
    ]);

    $historicListing = Listing::factory()->terjual()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandLenovo->id,
    ]);

    $activeListing = Listing::factory()->aktif()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandAsus->id,
        'gpu_dedicated' => false,
    ]);

    // Penjual mengubah gpu_dedicated menjadi true tetapi tetap memilih Laptop Standar -> tetap tersimpan (soft warning)
    $response = $this->actingAs($seller)->put(route('seller.listings.update', $activeListing), [
        'judul' => 'ASUS VivoBook Pro Upgraded GPU',
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandAsus->id,
        'model' => 'VivoBook Pro',
        'prosesor' => 'AMD Ryzen 5',
        'ram_gb' => 16,
        'penyimpanan' => '512GB SSD',
        'gpu_dedicated' => true,
        'tipe_2in1' => false,
        'berat_kg' => 1.7,
        'kondisi' => 'mulus',
        'harga' => 7500000,
        'deskripsi' => 'Laptop mulus lengkap charger original siap COD kampus.',
        'no_wa' => '081234567890',
    ]);

    $response->assertRedirect();
    expect($activeListing->fresh()->gpu_dedicated)->toBeTrue()
        ->and($activeListing->fresh()->category_id)->toBe($this->catStandar->id)
        ->and($historicListing->fresh()->category_id)->toBe($this->catStandar->id);
});

test('10. penggantian laptop pada lapak existing berfungsi dan dashboard menyediakan prioritas kategori untuk evaluasi UI', function () {
    $seller = User::factory()->verified()->create(['is_suspended' => false]);
    $lapak = Lapak::factory()->aktif()->create([
        'user_id' => $seller->id,
        'expires_at' => now()->addDays(30),
    ]);

    $soldListing = Listing::factory()->terjual()->create([
        'lapak_id' => $lapak->id,
        'category_id' => $this->catStandar->id,
        'brand_id' => $this->brandLenovo->id,
    ]);

    // Dashboard mengirim prioritas kategori untuk evaluasi kesesuaian pada modal Edit & Ganti Laptop
    $this->actingAs($seller)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('categories.0.prioritas')
        );

    // Penggantian laptop pada lapak existing berhasil tanpa hard rejection
    $photo = UploadedFile::fake()->image('replacement.jpg', 800, 600);
    $replaceResponse = $this->actingAs($seller)->post(route('seller.listings.replace', $soldListing), [
        'judul' => 'MacBook Air M1 Pengganti Lapak',
        'category_id' => $this->catMacbook->id,
        'brand_id' => $this->brandApple->id,
        'model' => 'MacBook Air M1',
        'prosesor' => 'Apple M1',
        'ram_gb' => 8,
        'penyimpanan' => '256GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => 1.29,
        'kondisi' => 'mulus',
        'harga' => 9200000,
        'deskripsi' => 'MacBook Air M1 mulus siap pakai kuliah PNP.',
        'no_wa' => '081234567890',
        'photos' => [$photo],
    ]);

    $replaceResponse->assertRedirect();
    expect(Listing::where('lapak_id', $lapak->id)->where('status', 'aktif')->count())->toBe(1)
        ->and($soldListing->fresh()->status)->toBe('terjual');
});
