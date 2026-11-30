<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ProcessTimeEventsOnDashboard
{
    /**
     * Handle an incoming request.
     * Pemicu cadangan ringan kejadian waktu saat dashboard dibuka (PRD FR-80, FR-82).
     * Menggunakan cache lock 1 menit agar aman dari race condition dan tidak membebani server.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Jalankan background check via cache lock jika lock tersedia
        $lock = Cache::lock('klik_proses_waktu_dashboard_trigger', 60);

        if ($lock->get()) {
            try {
                Artisan::call('klik:proses-waktu');
            } catch (\Throwable) {
                // Abaikan kesalahan silent agar request dashboard utama tidak terhambat
            } finally {
                // Biarkan lock kedaluwarsa sesuai TTL 60 detik (tidak di-release langsung agar menjadi throttle)
            }
        }

        return $next($request);
    }
}
