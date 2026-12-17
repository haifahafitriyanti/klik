<?php

use App\Services\AppealConfigService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->service = new AppealConfigService;
});

test('konfigurasi default menonaktifkan fitur banding dan auto-close dengan tenggat 72 jam', function () {
    expect($this->service->isEnabled())->toBeFalse()
        ->and($this->service->isAutoCloseEnabled())->toBeFalse()
        ->and($this->service->isDemoMode())->toBeFalse()
        ->and($this->service->maxAttempts())->toBe(3)
        ->and($this->service->deadlineSeconds())->toBe(72 * 3600);
});

test('auto-close tetap nonaktif ketika fitur banding utama nonaktif', function () {
    config()->set('klik.appeal.enabled', false);
    config()->set('klik.appeal.auto_close_enabled', true);

    expect($this->service->isAutoCloseEnabled())->toBeFalse();
});

test('auto-close aktif hanya ketika fitur banding dan auto-close keduanya aktif', function () {
    config()->set('klik.appeal.enabled', true);
    config()->set('klik.appeal.auto_close_enabled', true);

    expect($this->service->isEnabled())->toBeTrue()
        ->and($this->service->isAutoCloseEnabled())->toBeTrue();
});

test('menghitung tenggat normal sesuai konfigurasi jam yang valid', function () {
    config()->set('klik.appeal.deadline_hours', 48);
    config()->set('klik.appeal.demo_deadline_minutes', null);

    $base = CarbonImmutable::parse('2026-12-17 10:00:00');
    $deadline = $this->service->calculateDeadline($base);

    expect($this->service->isDemoMode())->toBeFalse()
        ->and($this->service->deadlineSeconds())->toBe(48 * 3600)
        ->and($deadline->toDateTimeString())->toBe('2026-12-19 10:00:00');
});

test('mode demo memakai menit dan mengambil prioritas di atas konfigurasi jam normal', function () {
    config()->set('klik.appeal.deadline_hours', 72);
    config()->set('klik.appeal.demo_deadline_minutes', 2);

    $base = CarbonImmutable::parse('2026-12-17 10:00:00');
    $deadline = $this->service->calculateDeadline($base);

    expect($this->service->isDemoMode())->toBeTrue()
        ->and($this->service->deadlineSeconds())->toBe(120)
        ->and($deadline->toDateTimeString())->toBe('2026-12-17 10:02:00');
});

test('konfigurasi jam tenggat tidak valid ditolak dengan InvalidArgumentException', function (mixed $invalidHours) {
    config()->set('klik.appeal.deadline_hours', $invalidHours);
    config()->set('klik.appeal.demo_deadline_minutes', null);

    $this->service->deadlineSeconds();
})->with([
    'nol' => [0],
    'negatif' => [-1],
    'melebihi batas 720 jam' => [721],
    'teks bukan angka' => ['abc'],
    'desimal' => [1.5],
    'boolean' => [true],
])->throws(InvalidArgumentException::class);

test('konfigurasi menit demo tidak valid ditolak dengan InvalidArgumentException', function (mixed $invalidMinutes) {
    config()->set('klik.appeal.demo_deadline_minutes', $invalidMinutes);

    $this->service->deadlineSeconds();
})->with([
    'nol' => [0],
    'negatif' => [-5],
    'melebihi batas 10080 menit' => [10081],
    'teks bukan angka' => ['dua'],
    'desimal' => [2.5],
    'boolean' => [false],
])->throws(InvalidArgumentException::class);

test('konvensi batas waktu: sebelum tenggat masih terbuka, tepat atau lewat tenggat dianggap berakhir', function () {
    $deadline = CarbonImmutable::parse('2026-12-20 10:00:00');

    expect($this->service->isDeadlinePassed(CarbonImmutable::parse('2026-12-20 09:59:59'), $deadline))->toBeFalse()
        ->and($this->service->isDeadlinePassed(CarbonImmutable::parse('2026-12-20 10:00:00'), $deadline))->toBeTrue()
        ->and($this->service->isDeadlinePassed(CarbonImmutable::parse('2026-12-20 10:00:01'), $deadline))->toBeTrue();
});
