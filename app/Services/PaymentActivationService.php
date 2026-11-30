<?php

namespace App\Services;

use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PaymentActivationService
{
    /**
     * Aktivasi pembayaran transaksi lokal.
     * Jalur aktivasi ini digunakan secara bersama oleh Mode Simulasi (FR-28) dan Webhook Midtrans (M7-F3).
     *
     * Berjalan di dalam database transaction dengan lockForUpdate untuk mencegah race condition (PRD FR-22).
     *
     * @param  Transaction  $transaction  Transaksi yang akan diaktifkan
     * @param  string  $paymentType  Jenis pembayaran (default: simulasi_qris)
     * @param  string  $gatewayStatus  Status gateway (default: settlement)
     * @return bool True jika aktivasi berhasil, False jika transaksi sudah dibayar sebelumnya (idempoten)
     */
    public function activate(
        Transaction $transaction,
        string $paymentType = 'simulasi_qris',
        string $gatewayStatus = 'settlement'
    ): bool {
        return DB::transaction(function () use ($transaction, $paymentType, $gatewayStatus) {
            /** @var Transaction|null $lockedTransaction */
            $lockedTransaction = Transaction::where('id', $transaction->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedTransaction || $lockedTransaction->status === 'paid') {
                return false;
            }

            // Perbarui status transaksi lokal menjadi paid secara eksplisit (kolom dilindungi dari mass assignment)
            $lockedTransaction->status = 'paid';
            $lockedTransaction->payment_type = $paymentType;
            $lockedTransaction->gateway_status = $gatewayStatus;
            $lockedTransaction->paid_at = Carbon::now();
            $lockedTransaction->save();

            return true;
        });
    }
}
