<?php

namespace App\Policies;

use App\Models\Lapak;
use App\Models\Listing;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\Response;

class ListingPolicy
{
    /**
     * Tentukan apakah pengguna boleh mengedit listing.
     * PRD FR-33, FR-52 & T-19:
     * - Hanya pemilik lapak yang disetujui dan tidak suspended (admin tidak otomatis berhak mengedit listing penjual)
     * - Diizinkan hanya untuk:
     *   1) Listing 'aktif' pada lapak 'aktif' yang belum mencapai/melewati expires_at (paused_at null)
     *   2) Listing 'tersembunyi' pada lapak 'jeda' dengan paused_at valid (meskipun expires_at asli telah terlewat)
     * - Seluruh kombinasi lain (terjual, kedaluwarsa, lapak habis/ditutup, atau status tidak sinkron) ditolak.
     */
    public function update(User $user, Listing $listing): bool
    {
        if (! $user->isApproved() || $user->isSuspended()) {
            return false;
        }

        $lapak = $listing->lapak;
        if (! $lapak instanceof Lapak || (int) $lapak->user_id !== (int) $user->id) {
            return false;
        }

        if ((int) $listing->lapak_id !== (int) $lapak->id) {
            return false;
        }

        return $this->isEditableState($listing, $lapak);
    }

    /**
     * Evaluasi matriks kombinasi status listing dan lapak yang diizinkan untuk diedit.
     * Digunakan bersama oleh Policy dan validasi ulang setelah row lock pada Controller.
     */
    public function isEditableState(Listing $listing, Lapak $lapak, ?CarbonInterface $now = null): bool
    {
        $referenceNow = $now ?? now();

        if ($listing->status === 'aktif' && $lapak->status === 'aktif') {
            return $lapak->paused_at === null && $lapak->expires_at->greaterThan($referenceNow);
        }

        if ($listing->status === 'tersembunyi' && $lapak->status === 'jeda') {
            return $lapak->paused_at !== null
                && $lapak->paused_at->lessThanOrEqualTo($referenceNow)
                && $lapak->paused_at->lessThan($lapak->expires_at);
        }

        return false;
    }

    /**
     * Tentukan apakah pengguna memiliki hak moderasi (hide / restore) sebagai administrator aktif.
     * PRD FR-50, FR-59, 10.1: Hanya admin aktif (tidak suspended) yang berhak memoderasi;
     * hak moderasi tidak memberikan hak mengedit atau menghapus listing penjual.
     */
    public function moderate(User $user, ?Listing $listing = null): bool
    {
        return $user->isAdmin() && ! $user->isSuspended();
    }

    /**
     * PRD FR-50: Tidak ada peran (termasuk admin) yang diperbolehkan menghapus listing penjual
     * melalui sistem moderasi agar histori tetap terjaga.
     */
    public function delete(User $user, Listing $listing): bool
    {
        return false;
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

    /**
     * Tentukan apakah pengguna berhak melaporkan listing ke antrean admin (PRD FR-44).
     * Hanya akun mahasiswa pembeli yang telah disetujui, tidak ditangguhkan, bukan admin,
     * dan bukan pemilik listing sendiri yang diperbolehkan membuat laporan.
     */
    public function report(User $user, Listing $listing): bool
    {
        if ($user->isAdmin() || ! $user->isApproved() || $user->isSuspended()) {
            return false;
        }

        $lapak = $listing->lapak;
        if (! $lapak instanceof Lapak || (int) $listing->lapak_id !== (int) $lapak->id) {
            return false;
        }

        return (int) $lapak->user_id !== (int) $user->id;
    }

    /**
     * Evaluasi apakah listing masih sah tayang di katalog publik untuk dapat dilaporkan (PRD FR-04, FR-05, FR-15, FR-44).
     */
    public function isReportablePublicState(
        Listing $listing,
        ?Lapak $lapak = null,
        ?User $seller = null,
        ?CarbonInterface $now = null
    ): bool {
        $referenceNow = $now ?? now();
        $resolvedLapak = $lapak ?? $listing->lapak;

        if (! $resolvedLapak instanceof Lapak || (int) $listing->lapak_id !== (int) $resolvedLapak->id) {
            return false;
        }

        if ($listing->status !== 'aktif' || $resolvedLapak->status !== 'aktif' || $resolvedLapak->paused_at !== null) {
            return false;
        }

        if ($resolvedLapak->expires_at->lessThanOrEqualTo($referenceNow)) {
            return false;
        }

        $resolvedSeller = $seller ?? $resolvedLapak->user;

        return $resolvedSeller instanceof User
            && $resolvedSeller->isApproved()
            && ! $resolvedSeller->isSuspended();
    }
}
