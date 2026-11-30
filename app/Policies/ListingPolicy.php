<?php

namespace App\Policies;

use App\Models\Listing;
use App\Models\User;

class ListingPolicy
{
    /**
     * Tentukan apakah pengguna boleh mengedit listing.
     * PRD FR-32 & T-15: Penjual A tidak bisa mengedit listing milik penjual B.
     * Listing tersembunyi boleh diedit oleh pemiliknya, tetapi tidak boleh diaktifkan sendiri (Minggu 8).
     */
    public function update(User $user, Listing $listing): bool
    {
        // Listing terhubung ke lapak, dan lapak terhubung ke user_id
        return $listing->lapak && $listing->lapak->user_id === $user->id;
    }

    /**
     * Tentukan apakah pengguna boleh menandai listing sebagai terjual.
     * PRD FR-33 & T-19: Hanya pemilik lapak dan listing berstatus 'aktif' yang boleh ditandai terjual.
     */
    public function markAsSold(User $user, Listing $listing): bool
    {
        return $listing->lapak
            && $listing->lapak->user_id === $user->id
            && $listing->status === 'aktif';
    }

    /**
     * Tentukan apakah pengguna boleh mengganti laptop pada lapak ini.
     * PRD FR-38 & T-27, T-28:
     * - Hanya jika lapak milik user
     * - Status lapak harus 'aktif' dan belum melewati expires_at
     * - Listing terakhir di lapak ini harus berstatus 'terjual' (bukan tersembunyi/aktif)
     */
    public function replaceLaptop(User $user, Listing $listing): bool
    {
        $lapak = $listing->lapak;
        if (! $lapak || $lapak->user_id !== $user->id) {
            return false;
        }

        if ($lapak->status !== 'aktif' || $lapak->expires_at->isPast()) {
            return false;
        }

        // Ambil listing terbaru pada lapak ini
        $latestListing = $lapak->listings()->latest('id')->first();

        return $latestListing && $latestListing->id === $listing->id && $latestListing->status === 'terjual';
    }
}
