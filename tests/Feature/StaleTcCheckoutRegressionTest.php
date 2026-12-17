<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AppealConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
});

/**
 * @return array<string, mixed>
 */
function makeCheckoutPayload(Plan $plan, Category $category, Brand $brand): array
{
    return [
        'plan_id' => $plan->id,
        'judul' => 'Lenovo ThinkPad T14s Gen 3',
        'category_id' => $category->id,
        'brand_id' => $brand->id,
        'model' => 'T14s Gen 3',
        'prosesor' => 'Intel Core i7-1260P',
        'ram_gb' => 16,
        'penyimpanan' => '512GB SSD',
        'gpu_dedicated' => false,
        'tipe_2in1' => false,
        'berat_kg' => 1.25,
        'kondisi' => 'bekas_mulus',
        'harga' => 9500000,
        'deskripsi' => 'Laptop mulus siap pakai untuk kuliah dan pemrograman.',
        'no_wa' => '081234567890',
        'photos' => [UploadedFile::fake()->image('laptop.jpg')],
        'syarat_ketentuan' => true,
    ];
}

test('checkout dari tab lama tanpa tc_version atau dengan tc_version palsu ditolak tanpa membuat transaksi', function () {
    $user = User::factory()->create(['status_verifikasi' => 'disetujui', 'is_suspended' => false]);
    $plan = Plan::factory()->create(['is_custom' => false, 'durasi_hari' => 90, 'harga' => 40000, 'is_active' => true]);
    $category = Category::factory()->create();
    $brand = Brand::factory()->create();

    $basePayload = makeCheckoutPayload($plan, $category, $brand);

    // 1. Tab lama tidak mengirim tc_version -> ditolak
    $this->actingAs($user)
        ->post(route('rental.checkout'), $basePayload)
        ->assertSessionHasErrors('tc_version');

    // 2. Manipulasi tc_version palsu -> ditolak
    $this->actingAs($user)
        ->post(route('rental.checkout'), [...$basePayload, 'tc_version' => 'v1-old-fake'])
        ->assertSessionHasErrors('tc_version');

    // 3. Mengirim tc_version terbaru tanpa mencentang syarat_ketentuan -> ditolak
    $this->actingAs($user)
        ->post(route('rental.checkout'), [...$basePayload, 'syarat_ketentuan' => false, 'tc_version' => AppealConfigService::CURRENT_TC_VERSION])
        ->assertSessionHasErrors('syarat_ketentuan');

    expect(Transaction::query()->count())->toBe(0);

    // 4. Tab baru dengan syarat_ketentuan=true dan tc_version sah -> berhasil
    $this->actingAs($user)
        ->post(route('rental.checkout'), [...$basePayload, 'tc_version' => AppealConfigService::CURRENT_TC_VERSION])
        ->assertRedirect();

    $tx = Transaction::query()->firstOrFail();
    expect($tx->tc_version)->toBe(AppealConfigService::CURRENT_TC_VERSION);
});
