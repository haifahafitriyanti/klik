<?php

use App\Models\Plan;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('shared props existing tetap dipertahankan dan flash default bernilai null', function () {
    $user = User::factory()->verified()->create(['is_suspended' => false]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('name')
            ->has('auth.user')
            ->has('auth.unread_notifications_count')
            ->has('sidebarOpen')
            ->where('flash.success', null)
            ->where('flash.error', null)
            ->where('flash.warning', null)
        );
});

test('halaman checkout menerima shared flash message success, error, dan warning', function () {
    $user = User::factory()->verified()->create(['is_suspended' => false]);

    $response = $this->actingAs($user)
        ->withSession([
            'success' => 'Checkout siap diproses.',
            'error' => 'Terjadi kesalahan sementara.',
            'warning' => 'Periksa kembali durasi paket.',
        ])
        ->get(route('rental.create'));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Rental/Checkout')
            ->where('flash.success', 'Checkout siap diproses.')
            ->where('flash.error', 'Terjadi kesalahan sementara.')
            ->where('flash.warning', 'Periksa kembali durasi paket.')
        );
});

test('dashboard penjual menerima flash message dari aksi redirect dan tidak berulang pada navigasi berikutnya', function () {
    $admin = User::factory()->admin()->create(['is_suspended' => false]);
    $plan = Plan::create([
        'nama' => 'Paket Uji Navigasi',
        'is_custom' => false,
        'durasi_hari' => 90,
        'harga' => 40000,
        'is_active' => true,
    ]);

    // Aksi controller mengembalikan redirect()->back()->with('success', ...)
    $this->actingAs($admin)
        ->from(route('dashboard'))
        ->put(route('admin.plans.update', $plan), [
            'nama' => 'Paket Uji Navigasi',
            'durasi_hari' => 90,
            'harga' => 42000,
            'is_active' => true,
        ])
        ->assertRedirect(route('dashboard'));

    // Kunjungan pertama setelah redirect: flash message tampil
    $firstResponse = $this->actingAs($admin)->get(route('dashboard'));
    $firstResponse->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('flash.success', 'Paket Paket Uji Navigasi berhasil diperbarui.')
            ->where('flash.error', null)
            ->where('flash.warning', null)
        );

    // Kunjungan berikutnya: flash message sudah habis (tidak tampil berulang)
    $secondResponse = $this->actingAs($admin)->get(route('dashboard'));
    $secondResponse->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('flash.success', null)
            ->where('flash.error', null)
            ->where('flash.warning', null)
        );
});

test('panel admin menerima flash message dari aksi controller tanpa membocorkan kunci session sensitif', function () {
    $admin = User::factory()->admin()->create(['is_suspended' => false]);
    $plan = Plan::create([
        'nama' => 'Paket Uji Flash',
        'is_custom' => false,
        'durasi_hari' => 90,
        'harga' => 40000,
        'is_active' => true,
    ]);

    // Simpan data sensitif di session untuk memastikan tidak ikut terekspose di flash props
    $updateResponse = $this->actingAs($admin)
        ->withSession(['internal_secret' => 'rahasia-server'])
        ->from(route('admin.plans.index'))
        ->put(route('admin.plans.update', $plan), [
            'nama' => 'Paket Uji Flash Updated',
            'durasi_hari' => 90,
            'harga' => 45000,
            'is_active' => true,
        ]);

    $updateResponse->assertRedirect(route('admin.plans.index'));

    $pageResponse = $this->actingAs($admin)->get(route('admin.plans.index'));
    $pageResponse->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Plans')
            ->where('flash.success', 'Paket Paket Uji Flash Updated berhasil diperbarui.')
            ->where('flash.error', null)
            ->where('flash.warning', null)
            ->missing('flash.internal_secret')
        );
});
