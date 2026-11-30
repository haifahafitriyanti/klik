<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Batas Waktu Pembayaran Transaksi (Menit)
    |--------------------------------------------------------------------------
    | Sesuai PRD FR-20: Batas pembayaran lokal transactions.expires_at = created_at + 30 menit.
    */
    'transaction_expiry_minutes' => (int) env('KLIK_TRANSACTION_EXPIRY_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | Batas Waktu Pembersihan Foto Sementara Yatim (Jam)
    |--------------------------------------------------------------------------
    | Sesuai PRD FR-81: Foto sementara di storage privat tanpa transaksi aktif
    | yang umurnya lebih dari batas ini akan dihapus otomatis.
    */
    'orphan_photo_max_age_hours' => (int) env('KLIK_ORPHAN_PHOTO_MAX_AGE_HOURS', 24),
];
