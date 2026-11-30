<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\MidtransService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class MidtransSnapPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $approvedUser;

    private Plan $plan;

    private Category $category;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->approvedUser = User::factory()->create([
            'status_verifikasi' => 'disetujui',
        ]);

        $this->category = Category::create([
            'nama' => 'Standard Work & Office',
            'prioritas' => 1,
            'kriteria' => 'Office use',
        ]);

        $this->brand = Brand::create([
            'nama' => 'Lenovo',
        ]);

        $this->plan = Plan::create([
            'nama' => '3 Bulan',
            'harga' => 40000,
            'durasi_hari' => 90,
            'is_custom' => false,
            'is_active' => true,
        ]);
    }

    public function test_transaction_page_provides_snap_parameters_and_never_exposes_server_key(): void
    {
        $mockMidtrans = Mockery::mock(MidtransService::class);
        $mockMidtrans->shouldReceive('getTransactionStatus')
            ->andReturnNull();
        $mockMidtrans->shouldReceive('createSnapToken')
            ->once()
            ->andReturn('dummy-snap-token-12345');
        $mockMidtrans->shouldReceive('getSnapJsUrl')
            ->once()
            ->andReturn('https://app.sandbox.midtrans.com/snap/snap.js');
        $mockMidtrans->shouldReceive('getClientKey')
            ->once()
            ->andReturn('SB-Mid-client-dummy');
        $this->app->instance(MidtransService::class, $mockMidtrans);

        $transaction = new Transaction([
            'order_id' => 'KLIK-20261130-SNAP01',
            'user_id' => $this->approvedUser->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'expires_at' => now()->addMinutes(30),
            'form_payload' => [
                'judul' => 'ThinkPad T480',
                'harga' => 4500000,
            ],
        ]);
        $transaction->status = 'pending';
        $transaction->save();

        $response = $this->actingAs($this->approvedUser)
            ->get(route('rental.transaction.show', ['order_id' => $transaction->order_id]));

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Rental/Transaction')
            ->has('transaction')
            ->where('transaction.order_id', 'KLIK-20261130-SNAP01')
            ->where('snapToken', 'dummy-snap-token-12345')
            ->has('clientKey')
            ->has('snapJsUrl')
            ->has('paymentMode')
            ->missing('server_key')
            ->missing('midtrans.server_key')
        );

        // Pastikan kata kunci server key Midtrans tidak bocor sama sekali di output HTML/props
        $serverKey = config('midtrans.server_key');
        if (! empty($serverKey)) {
            $this->assertStringNotContainsString($serverKey, $response->getContent());
        }
    }

    public function test_simulation_payment_activates_transaction_when_enabled(): void
    {
        config(['midtrans.payment_mode' => 'simulasi']);

        $transaction = new Transaction([
            'order_id' => 'KLIK-20261130-SIM01',
            'user_id' => $this->approvedUser->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'expires_at' => now()->addMinutes(30),
            'form_payload' => [
                'judul' => 'ThinkPad T480',
                'harga' => 4500000,
            ],
        ]);
        $transaction->status = 'pending';
        $transaction->save();

        $response = $this->actingAs($this->approvedUser)
            ->from(route('rental.transaction.show', ['order_id' => $transaction->order_id]))
            ->post(route('rental.transaction.simulate', ['order_id' => $transaction->order_id]));

        $response->assertRedirect(route('rental.transaction.show', ['order_id' => $transaction->order_id]));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('transactions', [
            'order_id' => 'KLIK-20261130-SIM01',
            'status' => 'paid',
        ]);
    }

    public function test_simulation_payment_is_forbidden_when_in_midtrans_mode_or_production(): void
    {
        config(['midtrans.payment_mode' => 'midtrans']);

        $transaction = new Transaction([
            'order_id' => 'KLIK-20261130-SIM02',
            'user_id' => $this->approvedUser->id,
            'plan_id' => $this->plan->id,
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'tc_accepted_at' => now(),
            'expires_at' => now()->addMinutes(30),
            'form_payload' => [],
        ]);
        $transaction->status = 'pending';
        $transaction->save();

        $response = $this->actingAs($this->approvedUser)
            ->from(route('rental.transaction.show', ['order_id' => $transaction->order_id]))
            ->post(route('rental.transaction.simulate', ['order_id' => $transaction->order_id]));

        $response->assertStatus(403);

        $this->assertDatabaseHas('transactions', [
            'order_id' => 'KLIK-20261130-SIM02',
            'status' => 'pending',
        ]);
    }
}
