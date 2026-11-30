<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Batas Waktu Pembayaran Transaksi (Menit)
    |--------------------------------------------------------------------------
    | Sesuai PRD FR-20: Batas pembayaran lokal transactions.expires_at = created_at + 30 menit.
    */
    'transaction_expiry_minutes' => (int) env('KLIK_TRANSACTION_EXPIRY_MINUTES', 30),
];
