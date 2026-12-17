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

    /*
    |--------------------------------------------------------------------------
    | Konfigurasi Fitur Banding & Tenggat (FR-53–58, FR-83)
    |--------------------------------------------------------------------------
    | Feature flag default OFF agar jalur banding dan penutupan otomatis (FR-83)
    | tidak aktif sebelum seluruh lifecycle, cutover, dan verifikasi selesai.
    | Perubahan tenggat hanya berlaku untuk deadline baru, tidak retroaktif.
    */
    'appeal' => [
        'enabled' => filter_var(env('KLIK_APPEAL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'auto_close_enabled' => filter_var(env('KLIK_APPEAL_AUTO_CLOSE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'deadline_hours' => env('KLIK_APPEAL_DEADLINE_HOURS', 72),
        'demo_deadline_minutes' => env('KLIK_APPEAL_DEMO_DEADLINE_MINUTES'),
        'cutover_at' => env('KLIK_APPEAL_CUTOVER_AT'),
    ],
];
