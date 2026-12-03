<?php

namespace App\Policies;

use App\Models\Listing;
use App\Models\User;
use Illuminate\Auth\Access\Response;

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
     * PRD FR-42 & T-15: Hanya pemilik lapak terverifikasi (tidak suspended),
     * lapak berstatus 'aktif' dan belum mencapai/melewati expires_at,
     * serta listing berstatus 'aktif' yang boleh ditandai terjual.
     */
    public function markAsSold(User $user, Listing $listing): bool
    {
        if (! $user->isApproved() || $user->isSuspended()) {
            return false;
        }

        $lapak = $listing->lapak;
        if (! $lapak || (int) $lapak->user_id !== (int) $user->id) {
            return false;
        }

        if ($lapak->status !== 'aktif' || $lapak->expires_at->lessThanOrEqualTo(now())) {
            return false;
        }

        return $listing->status === 'aktif';
    }

    /**
     * Tentukan apakah pengguna boleh mengganti laptop pada lapak ini.
     * PRD FR-38 & T-27, T-28:
     * - Hanya pemilik lapak yang disetujui dan tidak suspended
     * - Status lapak harus 'aktif' dan belum mencapai/melewati expires_at
     * - Tidak boleh ada listing berstatus 'aktif' atau 'tersembunyi' pada lapak
     * - Listing terakhir di lapak ini harus listing yang dirujuk dan berstatus 'terjual'
     */
    public function replaceLaptop(User $user, Listing $listing): bool
    {
        if (! $user->isApproved() || $user->isSuspended()) {
            return false;
        }

        $lapak = $listing->lapak;
        if (! $lapak || (int) $lapak->user_id !== (int) $user->id) {
            return false;
        }

        if ($lapak->status !== 'aktif' || $lapak->expires_at->lessThanOrEqualTo(now())) {
            return false;
        }

        $hasBlockingListing = $lapak->listings()
            ->whereIn('status', ['aktif', 'tersembunyi'])
            ->exists();

        if ($hasBlockingListing) {
            return false;
        }

        // Ambil listing terbaru pada lapak ini
        $latestListing = $lapak->listings()->latest('id')->first();

        return $latestListing !== null
            && (int) $latestListing->id === (int) $listing->id
            && $latestListing->status === 'terjual';
    }

    /**
     * Tentukan apakah pengguna boleh menghubungi penjual via WhatsApp pada listing ini.
     * PRD FR-40, T-13: Hanya akun disetujui/admin yang aktif, dan penjual dilarang
     * mencatat inquiry pada listing miliknya sendiri.
     */
    public function contact(User $user, Listing $listing): Response
    {
        if (! $user->isAdmin() && ! $user->isApproved()) {
            return Response::deny('Hanya akun mahasiswa yang telah disetujui yang dapat menghubungi penjual.');
        }

        if ($user->isSuspended()) {
            return Response::deny('Akun Anda sedang ditangguhkan.');
        }

        if ($listing->lapak && (int) $listing->lapak->user_id === (int) $user->id) {
            return Response::deny('Anda tidak dapat menghubungi listing milik Anda sendiri.');
        }

        return Response::allow();
    }
}
