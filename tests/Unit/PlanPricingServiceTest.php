<?php

use App\Models\Plan;
use App\Services\PlanPricingService;

beforeEach(function () {
    $this->service = new PlanPricingService;
});

test('menghitung harga dan durasi untuk paket tetap 3 bulan (90 hari Rp40.000)', function () {
    $plan = new Plan([
        'nama' => '3 Bulan',
        'is_custom' => false,
        'durasi_hari' => 90,
        'harga' => 40000,
        'harga_per_minggu' => null,
    ]);
    $plan->id = 1;

    $result = $this->service->calculate($plan);

    expect($result['durasi_hari'])->toBe(90)
        ->and($result['jumlah'])->toBe(40000)
        ->and($result['is_custom'])->toBeFalse()
        ->and($result['weeks'])->toBeNull()
        ->and($result['harga_formatted'])->toBe('Rp40.000');
});

test('menghitung harga dan durasi untuk paket tetap 5 bulan (150 hari Rp65.000)', function () {
    $plan = new Plan([
        'nama' => '5 Bulan',
        'is_custom' => false,
        'durasi_hari' => 150,
        'harga' => 65000,
        'harga_per_minggu' => null,
    ]);
    $plan->id = 2;

    $result = $this->service->calculate($plan);

    expect($result['durasi_hari'])->toBe(150)
        ->and($result['jumlah'])->toBe(65000)
        ->and($result['is_custom'])->toBeFalse()
        ->and($result['weeks'])->toBeNull()
        ->and($result['harga_formatted'])->toBe('Rp65.000');
});

test('menghitung harga dan durasi paket custom untuk 1 minggu (7 hari Rp4.000)', function () {
    $plan = new Plan([
        'nama' => 'Custom',
        'is_custom' => true,
        'durasi_hari' => null,
        'harga' => null,
        'harga_per_minggu' => 4000,
    ]);
    $plan->id = 3;

    $result = $this->service->calculate($plan, 1);

    expect($result['durasi_hari'])->toBe(7)
        ->and($result['jumlah'])->toBe(4000)
        ->and($result['is_custom'])->toBeTrue()
        ->and($result['weeks'])->toBe(1)
        ->and($result['harga_formatted'])->toBe('Rp4.000');
});

test('menghitung harga dan durasi paket custom untuk 4 minggu (28 hari Rp16.000)', function () {
    $plan = new Plan([
        'nama' => 'Custom',
        'is_custom' => true,
        'durasi_hari' => null,
        'harga' => null,
        'harga_per_minggu' => 4000,
    ]);
    $plan->id = 3;

    $result = $this->service->calculate($plan, 4);

    expect($result['durasi_hari'])->toBe(28)
        ->and($result['jumlah'])->toBe(16000)
        ->and($result['is_custom'])->toBeTrue()
        ->and($result['weeks'])->toBe(4)
        ->and($result['harga_formatted'])->toBe('Rp16.000');
});

test('menghitung harga dan durasi paket custom untuk 52 minggu (364 hari Rp208.000)', function () {
    $plan = new Plan([
        'nama' => 'Custom',
        'is_custom' => true,
        'durasi_hari' => null,
        'harga' => null,
        'harga_per_minggu' => 4000,
    ]);
    $plan->id = 3;

    $result = $this->service->calculate($plan, 52);

    expect($result['durasi_hari'])->toBe(364)
        ->and($result['jumlah'])->toBe(208000)
        ->and($result['is_custom'])->toBeTrue()
        ->and($result['weeks'])->toBe(52)
        ->and($result['harga_formatted'])->toBe('Rp208.000');
});

test('paket custom dengan durasi 0 minggu ditolak dengan InvalidArgumentException', function () {
    $plan = new Plan([
        'nama' => 'Custom',
        'is_custom' => true,
        'durasi_hari' => null,
        'harga' => null,
        'harga_per_minggu' => 4000,
    ]);
    $plan->id = 3;

    $this->service->calculate($plan, 0);
})->throws(InvalidArgumentException::class, 'Durasi paket custom harus berupa bilangan bulat antara 1 sampai 52 minggu.');

test('paket custom dengan durasi 53 minggu ditolak dengan InvalidArgumentException', function () {
    $plan = new Plan([
        'nama' => 'Custom',
        'is_custom' => true,
        'durasi_hari' => null,
        'harga' => null,
        'harga_per_minggu' => 4000,
    ]);
    $plan->id = 3;

    $this->service->calculate($plan, 53);
})->throws(InvalidArgumentException::class, 'Durasi paket custom harus berupa bilangan bulat antara 1 sampai 52 minggu.');

test('paket custom tanpa menyertakan minggu ditolak dengan InvalidArgumentException', function () {
    $plan = new Plan([
        'nama' => 'Custom',
        'is_custom' => true,
        'durasi_hari' => null,
        'harga' => null,
        'harga_per_minggu' => 4000,
    ]);
    $plan->id = 3;

    $this->service->calculate($plan, null);
})->throws(InvalidArgumentException::class);
