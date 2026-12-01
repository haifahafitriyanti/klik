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

/**
 * Helper membuat 3 paket baseline PRD 9.3 (3 Bulan, 5 Bulan, Custom) di memori.
 *
 * @return array{plan3: Plan, plan5: Plan, custom: Plan, all: list<Plan>}
 */
function makeBaselinePrdPlans(): array
{
    $plan3 = new Plan([
        'nama' => '3 Bulan',
        'is_custom' => false,
        'durasi_hari' => 90,
        'harga' => 40000,
        'harga_per_minggu' => null,
        'is_active' => true,
    ]);
    $plan3->id = 1;

    $plan5 = new Plan([
        'nama' => '5 Bulan',
        'is_custom' => false,
        'durasi_hari' => 150,
        'harga' => 65000,
        'harga_per_minggu' => null,
        'is_active' => true,
    ]);
    $plan5->id = 2;

    $custom = new Plan([
        'nama' => 'Custom',
        'is_custom' => true,
        'durasi_hari' => null,
        'harga' => null,
        'harga_per_minggu' => 4000,
        'is_active' => true,
    ]);
    $custom->id = 3;

    return [
        'plan3' => $plan3,
        'plan5' => $plan5,
        'custom' => $custom,
        'all' => [$plan3, $plan5, $custom],
    ];
}

test('FR-25: rekomendasi paket tetap lebih hemat sesuai batas durasi dan harga baseline PRD', function (int $weeks, ?string $expectedPlanName, ?int $expectedSavings, ?int $expectedDays) {
    $plans = makeBaselinePrdPlans();

    $recommendation = $this->service->recommendCheaperFixedPlan($plans['custom'], $weeks, $plans['all']);

    if ($expectedPlanName === null) {
        expect($recommendation)->toBeNull();
    } else {
        expect($recommendation)->not->toBeNull()
            ->and($recommendation['plan_nama'])->toBe($expectedPlanName)
            ->and($recommendation['hemat'])->toBe($expectedSavings)
            ->and($recommendation['durasi_hari'])->toBe($expectedDays);
    }
})->with([
    'custom 10 minggu (Rp40.000, 70 hari) -> tidak lebih murah' => [10, null, null, null],
    'custom 11 minggu (Rp44.000, 77 hari) -> rekomendasi 3 Bulan hemat Rp4.000' => [11, '3 Bulan', 4000, 90],
    'custom 12 minggu (Rp48.000, 84 hari) -> rekomendasi 3 Bulan hemat Rp8.000' => [12, '3 Bulan', 8000, 90],
    'custom 13 minggu (Rp52.000, 91 hari) -> 3 Bulan durasi kurang, 5 Bulan lebih mahal' => [13, null, null, null],
    'custom 16 minggu (Rp64.000, 112 hari) -> 5 Bulan belum lebih murah' => [16, null, null, null],
    'custom 17 minggu (Rp68.000, 119 hari) -> rekomendasi 5 Bulan hemat Rp3.000' => [17, '5 Bulan', 3000, 150],
    'custom 21 minggu (Rp84.000, 147 hari) -> rekomendasi 5 Bulan hemat Rp19.000' => [21, '5 Bulan', 19000, 150],
    'custom 22 minggu (Rp88.000, 154 hari) -> 5 Bulan tidak memenuhi durasi' => [22, null, null, null],
]);

test('FR-25: paket rekomendasi nonaktif tidak ditampilkan dalam rekomendasi', function () {
    $plans = makeBaselinePrdPlans();
    $plans['plan3']->is_active = false;

    // Custom 11 minggu (Rp44.000): 3 Bulan nonaktif, 5 Bulan Rp65.000 lebih mahal -> null
    $recommendation = $this->service->recommendCheaperFixedPlan($plans['custom'], 11, $plans['all']);

    expect($recommendation)->toBeNull();
});

test('FR-25: memprioritaskan paket tetap dengan harga total terendah saat beberapa paket memenuhi syarat', function () {
    $plans = makeBaselinePrdPlans();

    $promoPlan = new Plan([
        'nama' => 'Promo 4 Bulan',
        'is_custom' => false,
        'durasi_hari' => 120,
        'harga' => 38000,
        'harga_per_minggu' => null,
        'is_active' => true,
    ]);
    $promoPlan->id = 4;

    // Custom 11 minggu (Rp44.000, 77 hari): 3 Bulan (Rp40.000) dan Promo 4 Bulan (Rp38.000) sama-sama valid -> pilih termurah (Rp38.000)
    $recommendation = $this->service->recommendCheaperFixedPlan($plans['custom'], 11, [...$plans['all'], $promoPlan]);

    expect($recommendation)->not->toBeNull()
        ->and($recommendation['plan_nama'])->toBe('Promo 4 Bulan')
        ->and($recommendation['harga'])->toBe(38000)
        ->and($recommendation['hemat'])->toBe(6000);
});

test('FR-25: perubahan harga paket dari admin langsung tercermin pada rekomendasi', function () {
    $plans = makeBaselinePrdPlans();
    // Simulasi admin menurunkan harga paket 3 Bulan menjadi Rp35.000
    $plans['plan3']->harga = 35000;

    // Custom 10 minggu (Rp40.000, 70 hari) kini merekomendasikan 3 Bulan (hemat Rp5.000)
    $recommendation = $this->service->recommendCheaperFixedPlan($plans['custom'], 10, $plans['all']);

    expect($recommendation)->not->toBeNull()
        ->and($recommendation['plan_nama'])->toBe('3 Bulan')
        ->and($recommendation['harga'])->toBe(35000)
        ->and($recommendation['hemat'])->toBe(5000);
});
