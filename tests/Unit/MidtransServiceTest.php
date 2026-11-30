<?php

namespace Tests\Unit;

use App\Models\Plan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\MidtransService;
use Tests\TestCase;

class MidtransServiceTest extends TestCase
{
    public function test_it_builds_snap_payload_strictly_for_qris_and_ewallet(): void
    {
        $plan = new Plan([
            'id' => 1,
            'nama' => '3 Bulan',
            'harga' => 40000,
            'durasi_hari' => 90,
            'is_custom' => false,
        ]);

        $user = new User([
            'id' => 99,
            'name' => 'Fulan Mahasiswa',
            'email' => 'fulan@pnp.ac.id',
        ]);

        $transaction = new Transaction([
            'order_id' => 'KLIK-20261130-TEST01',
            'jumlah' => 40000,
            'durasi_hari' => 90,
            'form_payload' => [
                'no_wa' => '081234567890',
            ],
        ]);
        $transaction->setRelation('plan', $plan);
        $transaction->setRelation('user', $user);

        $service = new MidtransService;
        $payload = $service->buildSnapPayload($transaction);

        // PRD FR-26: Pembayaran dibatasi pada QRIS dan e-wallet
        $this->assertEquals(['qris', 'gopay', 'shopeepay'], $payload['enabled_payments']);

        // Transaction details
        $this->assertEquals('KLIK-20261130-TEST01', $payload['transaction_details']['order_id']);
        $this->assertEquals(40000, $payload['transaction_details']['gross_amount']);

        // Item details
        $this->assertCount(1, $payload['item_details']);
        $this->assertEquals(40000, $payload['item_details'][0]['price']);
        $this->assertEquals('Sewa Lapak 3 Bulan', $payload['item_details'][0]['name']);

        // Customer details
        $this->assertEquals('Fulan Mahasiswa', $payload['customer_details']['first_name']);
        $this->assertEquals('fulan@pnp.ac.id', $payload['customer_details']['email']);
        $this->assertEquals('081234567890', $payload['customer_details']['phone']);
    }
}
