<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Midtrans Configuration (PRD FR-21, FR-26, FR-28)
    |--------------------------------------------------------------------------
    | Kredensial dan pengaturan integrasi payment gateway Midtrans mode Sandbox.
    | Server Key disimpan hanya di server dan tidak boleh diteruskan ke frontend.
    */
    'server_key' => env('MIDTRANS_SERVER_KEY', ''),
    'client_key' => env('MIDTRANS_CLIENT_KEY', ''),
    'merchant_id' => env('MIDTRANS_MERCHANT_ID', ''),
    'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
    'is_sanitized' => (bool) env('MIDTRANS_IS_SANITIZED', true),
    'is_3ds' => (bool) env('MIDTRANS_IS_3DS', true),

    /*
    |--------------------------------------------------------------------------
    | Mode Pembayaran (FR-28 Cadangan Demo)
    |--------------------------------------------------------------------------
    | 'midtrans' : Pembayaran aktif menggunakan Midtrans Snap Sandbox.
    | 'simulasi' : Mode demo simulasi pembayaran lokal (nonaktif di production).
    */
    'payment_mode' => env('KLIK_PAYMENT_MODE', 'midtrans'),
];
