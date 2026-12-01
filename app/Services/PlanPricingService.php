<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PlanPricingService
{
    /**
     * Hitung harga, durasi hari, dan tanggal berakhir berdasarkan paket dan durasi (minggu untuk paket custom).
     * Semua hitungan diulang di server dan angka dari klien tidak dipercaya (FR-20, FR-24).
     *
     * @param  Plan  $plan  Paket sewa yang dipilih
     * @param  int|null  $weeks  Jumlah minggu (wajib diisi 1-52 jika paket custom)
     * @param  Carbon|null  $startDate  Waktu mulai (default: sekarang)
     * @return array{
     *     plan_id: int,
     *     plan_nama: string,
     *     is_custom: bool,
     *     weeks: int|null,
     *     durasi_hari: int,
     *     jumlah: int,
     *     harga_formatted: string,
     *     expires_at: Carbon
     * }
     *
     * @throws InvalidArgumentException
     */
    public function calculate(Plan $plan, ?int $weeks = null, ?Carbon $startDate = null): array
    {
        $startDate = $startDate ?? now();

        if ($plan->is_custom) {
            if ($weeks === null || $weeks < 1 || $weeks > 52) {
                throw new InvalidArgumentException('Durasi paket custom harus berupa bilangan bulat antara 1 sampai 52 minggu.');
            }

            $ratePerWeek = (int) ($plan->harga_per_minggu ?? 4000);
            $durasiHari = $weeks * 7;
            $jumlah = $weeks * $ratePerWeek;

            return [
                'plan_id' => $plan->id,
                'plan_nama' => $plan->nama,
                'is_custom' => true,
                'weeks' => $weeks,
                'durasi_hari' => $durasiHari,
                'jumlah' => $jumlah,
                'harga_formatted' => 'Rp'.number_format($jumlah, 0, ',', '.'),
                'expires_at' => Carbon::parse($startDate)->addDays($durasiHari),
            ];
        }

        // Paket tetap (3 Bulan: 90 hari Rp40.000, 5 Bulan: 150 hari Rp65.000)
        $durasiHari = (int) $plan->durasi_hari;
        $jumlah = (int) $plan->harga;

        return [
            'plan_id' => $plan->id,
            'plan_nama' => $plan->nama,
            'is_custom' => false,
            'weeks' => null,
            'durasi_hari' => $durasiHari,
            'jumlah' => $jumlah,
            'harga_formatted' => 'Rp'.number_format($jumlah, 0, ',', '.'),
            'expires_at' => Carbon::parse($startDate)->addDays($durasiHari),
        ];
    }

    /**
     * Rekomendasikan paket tetap aktif yang lebih hemat untuk pilihan paket custom (PRD FR-25, 9.3).
     * Syarat: paket tetap aktif, durasi >= durasi custom, dan harga < harga custom.
     * Jika beberapa paket memenuhi syarat, prioritaskan harga total terendah (tie-breaker: durasi terpanjang).
     *
     * @param  iterable<Plan>  $availablePlans
     * @return array{
     *     plan_id: int,
     *     plan_nama: string,
     *     durasi_hari: int,
     *     harga: int,
     *     hemat: int,
     *     harga_formatted: string,
     *     hemat_formatted: string
     * }|null
     */
    public function recommendCheaperFixedPlan(Plan $customPlan, int $weeks, iterable $availablePlans): ?array
    {
        if (! $customPlan->is_custom) {
            return null;
        }

        $customPricing = $this->calculate($customPlan, $weeks);
        $customDays = $customPricing['durasi_hari'];
        $customPrice = $customPricing['jumlah'];

        $bestPlan = null;

        foreach ($availablePlans as $plan) {
            if ($plan->is_custom || ! $plan->is_active) {
                continue;
            }

            $planDays = (int) ($plan->durasi_hari ?? 0);
            $planPrice = (int) ($plan->harga ?? 0);

            if ($planDays < $customDays || $planPrice >= $customPrice) {
                continue;
            }

            if (! $bestPlan instanceof Plan) {
                $bestPlan = $plan;

                continue;
            }

            $bestPrice = (int) ($bestPlan->harga ?? 0);
            $bestDays = (int) ($bestPlan->durasi_hari ?? 0);

            if ($planPrice < $bestPrice || ($planPrice === $bestPrice && $planDays > $bestDays)) {
                $bestPlan = $plan;
            }
        }

        if (! $bestPlan instanceof Plan) {
            return null;
        }

        $bestPrice = (int) $bestPlan->harga;
        $savings = $customPrice - $bestPrice;

        return [
            'plan_id' => $bestPlan->id,
            'plan_nama' => $bestPlan->nama,
            'durasi_hari' => (int) $bestPlan->durasi_hari,
            'harga' => $bestPrice,
            'hemat' => $savings,
            'harga_formatted' => 'Rp'.number_format($bestPrice, 0, ',', '.'),
            'hemat_formatted' => 'Rp'.number_format($savings, 0, ',', '.'),
        ];
    }

    /**
     * Hasilkan Order ID unik untuk transaksi (format sesuai mockup: KLIK-YYMMDD-XXXXX).
     */
    public function generateOrderId(): string
    {
        do {
            $orderId = 'KLIK-'.now()->format('ymd').'-'.strtoupper(Str::random(5));
        } while (Transaction::where('order_id', $orderId)->exists());

        return $orderId;
    }
}
