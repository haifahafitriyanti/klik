<?php

namespace App\Services;

use App\Models\Transaction;
use Exception;
use Illuminate\Support\Facades\Log;
use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Transaction as MidtransTransaction;

class MidtransService
{
    public function __construct()
    {
        Config::$serverKey = (string) config('midtrans.server_key');
        Config::$clientKey = (string) config('midtrans.client_key');
        Config::$isProduction = (bool) config('midtrans.is_production', false);
        Config::$isSanitized = (bool) config('midtrans.is_sanitized', true);
        Config::$is3ds = (bool) config('midtrans.is_3ds', true);

        if (! Config::$isProduction) {
            Config::$curlOptions[CURLOPT_SSL_VERIFYPEER] = false;
            Config::$curlOptions[CURLOPT_SSL_VERIFYHOST] = 0;
            Config::$curlOptions[CURLOPT_HTTPHEADER] = ['X-Environment: Sandbox'];
        }
    }

    /**
     * Susun payload parameter Snap sesuai dokumentasi resmi Midtrans.
     * Metode pembayaran dibatasi ke QRIS dan e-wallet sesuai PRD FR-26.
     *
     * @return array<string, mixed>
     */
    public function buildSnapPayload(Transaction $transaction): array
    {
        $planNama = $transaction->plan->nama ?? 'Sewa Lapak';
        $userName = $transaction->user->name ?? 'Mahasiswa PNP';
        $userEmail = $transaction->user->email ?? 'mahasiswa@klik.test';
        $userPhone = (string) ($transaction->form_payload['no_wa'] ?? '');

        return [
            'transaction_details' => [
                'order_id' => $transaction->order_id,
                'gross_amount' => (int) $transaction->jumlah,
            ],
            // Parameter resmi Midtrans Snap untuk membatasi metode ke QRIS & e-wallet (FR-26)
            'enabled_payments' => [
                'qris',
                'gopay',
                'shopeepay',
            ],
            'customer_details' => [
                'first_name' => $userName,
                'email' => $userEmail,
                'phone' => $userPhone,
            ],
            'item_details' => [
                [
                    'id' => 'PLAN-'.$transaction->plan_id,
                    'price' => (int) $transaction->jumlah,
                    'quantity' => 1,
                    'name' => 'Sewa Lapak '.$planNama,
                ],
            ],
            'expiry' => [
                'start_time' => now()->format('Y-m-d H:i:s O'),
                'unit' => 'minute',
                'duration' => config('klik.transaction_expiry_minutes', 30),
            ],
        ];
    }

    /**
     * Minta Snap Token ke gateway Midtrans Sandbox.
     *
     * @throws Exception
     */
    public function createSnapToken(Transaction $transaction): string
    {
        $payload = $this->buildSnapPayload($transaction);

        return Snap::getSnapToken($payload);
    }

    /**
     * Dapatkan URL script snap.js sesuai environment (Sandbox vs Production).
     */
    public function getSnapJsUrl(): string
    {
        return config('midtrans.is_production')
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js';
    }

    /**
     * Dapatkan Client Key publik untuk dimuat pada frontend Snap JS.
     */
    public function getClientKey(): string
    {
        return (string) config('midtrans.client_key');
    }

    /**
     * Verifikasi signature key webhook dari Midtrans.
     * Rumus: SHA512(order_id + status_code + gross_amount + ServerKey)
     */
    public function isValidSignature(string $orderId, string $statusCode, string $grossAmount, string $signatureKey): bool
    {
        $serverKey = (string) config('midtrans.server_key');
        $expectedSignature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        return hash_equals($expectedSignature, $signatureKey);
    }

    /**
     * Cek status transaksi langsung ke Midtrans Transaction Status API (FR-80).
     *
     * @return object|null Mengembalikan response object dari Midtrans, atau null jika tidak ditemukan / error 404
     */
    public function getTransactionStatus(string $orderId): ?object
    {
        try {
            /** @var object $status */
            $status = MidtransTransaction::status($orderId);

            return $status;
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Ajukan pembatalan transaksi ke Midtrans Cancel API (FR-20).
     * Tidak pernah mengasumsikan pembatalan berhasil bila gateway tidak mengonfirmasi.
     *
     * @return array{attempted: bool, cancelled: bool, gateway_status: string|null, reason: string}
     */
    public function cancelTransaction(string $orderId): array
    {
        try {
            $statusCode = (string) MidtransTransaction::cancel($orderId);

            if (in_array($statusCode, ['200', '201'], true)) {
                return [
                    'attempted' => true,
                    'cancelled' => true,
                    'gateway_status' => 'cancel',
                    'reason' => 'cancelled',
                ];
            }

            return [
                'attempted' => true,
                'cancelled' => false,
                'gateway_status' => null,
                'reason' => 'rejected_by_gateway',
            ];
        } catch (Exception $e) {
            $message = $e->getMessage();
            $isNotFound = (int) $e->getCode() === 404 || str_contains($message, '404');

            Log::info('Pembatalan Midtrans tidak terkonfirmasi: '.$message, [
                'order_id' => $orderId,
                'code' => $e->getCode(),
            ]);

            return [
                'attempted' => true,
                'cancelled' => false,
                'gateway_status' => null,
                'reason' => $isNotFound ? 'not_found' : 'gateway_error',
            ];
        }
    }
}
