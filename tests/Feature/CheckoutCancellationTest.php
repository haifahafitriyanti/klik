<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\MidtransService;
use App\Services\PaymentActivationService;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    config()->set('midtrans.server_key', 'SB-Mid-server-test-key-cancel');

    $this->plan = Plan::firstOrCreate(
        ['nama' => '3 Bulan'],
        ['is_custom' => false, 'durasi_hari' => 90, 'harga' => 40000, 'is_active' => true]
    );

    $this->category = Category::firstOrCreate(
        ['nama' => 'Laptop Standar'],
        ['prioritas' => 5, 'kriteria' => 'Laptop standar']
    );

    $this->brand = Brand::firstOrCreate(['nama' => 'Lenovo']);

    $this->seller = User::factory()->verified()->create(['is_suspended' => false]);
    $this->otherUser = User::factory()->verified()->create(['is_suspended' => false]);
    $this->admin = User::factory()->admin()->create(['is_suspended' => false]);
});

/**
 * Helper membuat transaksi pending dengan foto sementara di disk local.
 *
 * @param  array<string, mixed>  $overrides
 */
function createPendingCheckoutTransaction(User $user, Plan $plan, Category $category, Brand $brand, array $overrides = []): Transaction
{
    $tempPath = "temp_listing_photos/{$user->id}/photo_".uniqid().'.jpg';
    Storage::disk('local')->put($tempPath, 'fake-image-content');

    $explicitStatus = $overrides['status'] ?? null;
    unset($overrides['status']);

    $tx = Transaction::create(array_merge([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'lapak_id' => null,
        'order_id' => 'KLIK-TEST-'.strtoupper(substr(uniqid(), -6)),
        'jumlah' => 40000,
        'durasi_hari' => 90,
        'form_payload' => [
            'judul' => 'ThinkPad T480 Uji Batal',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'model' => 'T480',
            'prosesor' => 'Core i5',
            'ram_gb' => 16,
            'penyimpanan' => '512GB SSD',
            'gpu_dedicated' => false,
            'tipe_2in1' => false,
            'berat_kg' => 1.5,
            'kondisi' => 'mulus',
            'harga' => 4200000,
            'deskripsi' => 'Laptop uji pembatalan checkout.',
            'no_wa' => '081234567890',
            'temporary_photos' => [$tempPath],
        ],
        'expires_at' => now()->addMinutes(30),
        'tc_accepted_at' => now(),
    ], $overrides));

    $tx->refresh();

    if (is_string($explicitStatus)) {
        $tx->status = $explicitStatus;
        $tx->save();
    }

    return $tx;
}

/**
 * Helper membuat payload webhook Midtrans bertanda tangan valid.
 *
 * @return array<string, string>
 */
function buildSignedWebhook(Transaction $tx, string $transactionStatus = 'settlement', string $statusCode = '200'): array
{
    $grossAmount = number_format((float) $tx->jumlah, 2, '.', '');
    $serverKey = (string) config('midtrans.server_key');
    $signature = hash('sha512', $tx->order_id.$statusCode.$grossAmount.$serverKey);

    return [
        'order_id' => $tx->order_id,
        'status_code' => $statusCode,
        'gross_amount' => $grossAmount,
        'signature_key' => $signature,
        'transaction_status' => $transactionStatus,
        'fraud_status' => 'accept',
        'payment_type' => 'qris',
    ];
}

test('1 & 4. pengguna membatalkan transaksi pending miliknya dan pembatalan gateway berhasil', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand);
    $tempPhoto = $tx->form_payload['temporary_photos'][0];

    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('getTransactionStatus')
        ->once()
        ->with($tx->order_id)
        ->andReturn((object) ['transaction_status' => 'pending', 'fraud_status' => 'accept', 'payment_type' => 'qris']);
    $mock->shouldReceive('cancelTransaction')
        ->once()
        ->with($tx->order_id)
        ->andReturn([
            'attempted' => true,
            'cancelled' => true,
            'gateway_status' => 'cancel',
            'reason' => 'cancelled',
        ]);
    $this->app->instance(MidtransService::class, $mock);

    $response = $this->actingAs($this->seller)
        ->post(route('rental.transaction.cancel', ['order_id' => $tx->order_id]));

    $response->assertRedirect(route('rental.transaction.show', ['order_id' => $tx->order_id]));

    $fresh = $tx->fresh();
    expect($fresh->status)->toBe('cancel')
        ->and($fresh->gateway_status)->toBe('cancel')
        ->and($fresh->form_payload)->toBeNull()
        ->and(Storage::disk('local')->exists($tempPhoto))->toBeFalse()
        ->and(Lapak::count())->toBe(0)
        ->and(Listing::count())->toBe(0);
});

test('2. pengguna tidak dapat membatalkan transaksi milik pengguna lain (403 Forbidden)', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand);
    $tempPhoto = $tx->form_payload['temporary_photos'][0];

    $response = $this->actingAs($this->otherUser)
        ->post(route('rental.transaction.cancel', ['order_id' => $tx->order_id]));

    $response->assertForbidden();

    expect($tx->fresh()->status)->toBe('pending')
        ->and(Storage::disk('local')->exists($tempPhoto))->toBeTrue();
});

test('3. pembatalan transaksi paid ditolak dan tidak merusak lapak, listing, maupun foto permanen', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand);
    app(PaymentActivationService::class)->activate($tx, 'qris', 'settlement');
    $tx->refresh();

    $permanentPhoto = ListingPhoto::firstOrFail();
    expect($tx->status)->toBe('paid')
        ->and(Storage::disk('public')->exists($permanentPhoto->path))->toBeTrue();

    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldNotReceive('cancelTransaction');
    $this->app->instance(MidtransService::class, $mock);

    $response = $this->actingAs($this->seller)
        ->post(route('rental.transaction.cancel', ['order_id' => $tx->order_id]));

    $response->assertRedirect(route('rental.transaction.show', ['order_id' => $tx->order_id]));

    expect($tx->fresh()->status)->toBe('paid')
        ->and(Lapak::count())->toBe(1)
        ->and(Listing::count())->toBe(1)
        ->and(Storage::disk('public')->exists($permanentPhoto->path))->toBeTrue();
});

test('5. pembatalan gateway gagal tidak memalsukan gateway_status menjadi cancel', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand);

    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('getTransactionStatus')
        ->once()
        ->with($tx->order_id)
        ->andReturn((object) ['transaction_status' => 'pending', 'fraud_status' => 'accept', 'payment_type' => 'qris']);
    $mock->shouldReceive('cancelTransaction')
        ->once()
        ->with($tx->order_id)
        ->andReturn([
            'attempted' => true,
            'cancelled' => false,
            'gateway_status' => null,
            'reason' => 'rejected_by_gateway',
        ]);
    $this->app->instance(MidtransService::class, $mock);

    $this->actingAs($this->seller)
        ->post(route('rental.transaction.cancel', ['order_id' => $tx->order_id]))
        ->assertRedirect();

    $fresh = $tx->fresh();
    expect($fresh->status)->toBe('cancel')
        ->and($fresh->gateway_status)->toBe('pending');
});

test('6. order belum tersedia di gateway (404) tetap membatalkan secara lokal dengan gateway_status null', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand);

    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('getTransactionStatus')
        ->once()
        ->with($tx->order_id)
        ->andReturn(null);
    $mock->shouldReceive('cancelTransaction')
        ->once()
        ->with($tx->order_id)
        ->andReturn([
            'attempted' => true,
            'cancelled' => false,
            'gateway_status' => null,
            'reason' => 'not_found',
        ]);
    $this->app->instance(MidtransService::class, $mock);

    $this->actingAs($this->seller)
        ->post(route('rental.transaction.cancel', ['order_id' => $tx->order_id]))
        ->assertRedirect();

    $fresh = $tx->fresh();
    expect($fresh->status)->toBe('cancel')
        ->and($fresh->gateway_status)->toBeNull()
        ->and($fresh->form_payload)->toBeNull();
});

test('7. network timeout atau error API saat cancellation ditangani aman tanpa mengasumsikan gateway batal', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand);

    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('getTransactionStatus')
        ->once()
        ->with($tx->order_id)
        ->andReturn(null);
    $mock->shouldReceive('cancelTransaction')
        ->once()
        ->with($tx->order_id)
        ->andReturn([
            'attempted' => true,
            'cancelled' => false,
            'gateway_status' => null,
            'reason' => 'gateway_error',
        ]);
    $this->app->instance(MidtransService::class, $mock);

    $this->actingAs($this->seller)
        ->post(route('rental.transaction.cancel', ['order_id' => $tx->order_id]))
        ->assertRedirect();

    $fresh = $tx->fresh();
    expect($fresh->status)->toBe('cancel')
        ->and($fresh->gateway_status)->toBeNull();
});

test('8 & 14. webhook berhasil setelah cancel menandai perlu_tinjauan tanpa membuat lapak dan tampil di dashboard admin', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand, [
        'status' => 'cancel',
        'form_payload' => null,
    ]);

    $payload = buildSignedWebhook($tx, 'settlement');

    $this->postJson(route('webhook.midtrans'), $payload)->assertOk();

    $fresh = $tx->fresh();
    expect($fresh->status)->toBe('cancel')
        ->and($fresh->gateway_status)->toBe('settlement')
        ->and($fresh->perlu_tinjauan)->toBeTrue()
        ->and($fresh->review_reason)->toContain('cancel')
        ->and($fresh->lapak_id)->toBeNull()
        ->and(Lapak::count())->toBe(0)
        ->and(Listing::count())->toBe(0);

    // Pastikan transaksi terlambat tampil pada dashboard transaksi admin (FR-64, FR-20b)
    $this->actingAs($this->admin)
        ->get(route('admin.transactions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Transactions')
            ->where('transactions.data.0.order_id', $tx->order_id)
            ->where('transactions.data.0.status', 'cancel')
            ->where('transactions.data.0.gateway_status', 'settlement')
            ->where('transactions.data.0.perlu_tinjauan', true)
        );
});

test('9. webhook berhasil setelah expire menandai perlu_tinjauan tanpa membuat lapak', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand, [
        'status' => 'expire',
        'form_payload' => null,
    ]);

    $payload = buildSignedWebhook($tx, 'settlement');

    $this->postJson(route('webhook.midtrans'), $payload)->assertOk();

    $fresh = $tx->fresh();
    expect($fresh->status)->toBe('expire')
        ->and($fresh->gateway_status)->toBe('settlement')
        ->and($fresh->perlu_tinjauan)->toBeTrue()
        ->and($fresh->review_reason)->toContain('expire')
        ->and(Lapak::count())->toBe(0)
        ->and(Listing::count())->toBe(0);
});

test('10. webhook duplikat bersifat idempoten dan hanya membuat satu lapak serta satu listing', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand);
    $payload = buildSignedWebhook($tx, 'settlement');

    $this->postJson(route('webhook.midtrans'), $payload)->assertOk();
    $this->postJson(route('webhook.midtrans'), $payload)->assertOk();

    expect($tx->fresh()->status)->toBe('paid')
        ->and(Lapak::count())->toBe(1)
        ->and(Listing::count())->toBe(1);
});

test('11. race condition saat webhook paralel mengaktifkan transaksi di tengah proses cancel tidak menimpa status paid', function () {
    $tx = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand);
    $activationService = app(PaymentActivationService::class);

    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('getTransactionStatus')
        ->once()
        ->with($tx->order_id)
        ->andReturnUsing(function () use ($tx, $activationService) {
            // Simulasi webhook paralel masuk dan mengaktifkan transaksi saat request gateway berlangsung
            $activationService->activate($tx, 'qris', 'settlement');

            return (object) ['transaction_status' => 'pending', 'fraud_status' => 'accept', 'payment_type' => 'qris'];
        });
    $mock->shouldReceive('cancelTransaction')
        ->once()
        ->with($tx->order_id)
        ->andReturn([
            'attempted' => true,
            'cancelled' => false,
            'gateway_status' => null,
            'reason' => 'rejected_by_gateway',
        ]);

    $result = $activationService->cancel($tx, $mock);

    $permanentPhoto = ListingPhoto::firstOrFail();

    expect($result['cancelled'])->toBeFalse()
        ->and($result['reason'])->toBe('already_paid')
        ->and($tx->fresh()->status)->toBe('paid')
        ->and(Lapak::count())->toBe(1)
        ->and(Listing::count())->toBe(1)
        ->and(Storage::disk('public')->exists($permanentPhoto->path))->toBeTrue();
});

test('12 & 13. cleanup foto sementara aman, tidak menghapus foto permanen atau file transaksi lain, dan idempoten saat diulang', function () {
    $sharedTempPath = "temp_listing_photos/{$this->seller->id}/shared.jpg";
    $ownTempPath = "temp_listing_photos/{$this->seller->id}/own_only.jpg";
    $permanentPath = 'listing_photos/99/permanent.jpg';

    Storage::disk('local')->put($sharedTempPath, 'shared');
    Storage::disk('local')->put($ownTempPath, 'own');
    Storage::disk('public')->put($permanentPath, 'permanent');

    // Transaksi pending lain masih mereferensikan $sharedTempPath
    createPendingCheckoutTransaction($this->otherUser, $this->plan, $this->category, $this->brand, [
        'form_payload' => [
            'temporary_photos' => [$sharedTempPath],
        ],
    ]);

    $txToCancel = createPendingCheckoutTransaction($this->seller, $this->plan, $this->category, $this->brand, [
        'form_payload' => [
            'temporary_photos' => [$ownTempPath, $sharedTempPath, $permanentPath, 'temp_listing_photos/missing.jpg'],
        ],
    ]);

    $mock = Mockery::mock(MidtransService::class);
    $mock->shouldReceive('getTransactionStatus')->once()->andReturn(null);
    $mock->shouldReceive('cancelTransaction')->once()->andReturn([
        'attempted' => true,
        'cancelled' => false,
        'gateway_status' => null,
        'reason' => 'not_found',
    ]);

    $service = app(PaymentActivationService::class);
    $firstCancel = $service->cancel($txToCancel, $mock);
    // Jalankan ulang pembatalan & cleanup (idempoten, file sudah tidak ada)
    $secondCancel = $service->cancel($txToCancel->fresh(), $mock);
    $service->cleanupTemporaryPhotos($txToCancel->fresh());

    expect($firstCancel['cancelled'])->toBeTrue()
        ->and($secondCancel['cancelled'])->toBeTrue()
        ->and(Storage::disk('local')->exists($ownTempPath))->toBeFalse()
        ->and(Storage::disk('local')->exists($sharedTempPath))->toBeTrue()
        ->and(Storage::disk('public')->exists($permanentPath))->toBeTrue();
});
