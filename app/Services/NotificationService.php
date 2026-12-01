<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;

class NotificationService
{
    public const TYPE_LISTING_HIDDEN = 'listing_hidden';

    public const TYPE_LISTING_RESTORED = 'listing_restored';

    public const TYPE_APPEAL_RESULT = 'appeal_result';

    public const TYPE_LAPAK_CLOSED = 'lapak_closed';

    public const TYPE_LAPAK_EXPIRING = 'lapak_expiring';

    /**
     * Buat notifikasi baru untuk pengguna di dalam website (PRD FR-51, FR-70).
     *
     * Catatan: Metode ini dipanggil dari dalam DB::transaction milik pemanggil (caller)
     * agar terjamin atomik dan tidak ada notifikasi tanpa aksi atau sebaliknya.
     */
    public function create(
        User|int $user,
        string $tipe,
        ?int $refId,
        string $pesan
    ): Notification {
        $userId = $user instanceof User ? $user->id : $user;

        return Notification::create([
            'user_id' => $userId,
            'tipe' => $tipe,
            'ref_id' => $refId,
            'pesan' => $pesan,
            'dibaca' => false,
        ]);
    }

    /**
     * Hitung jumlah notifikasi belum dibaca milik pengguna tertentu.
     */
    public function getUnreadCount(User|int $user): int
    {
        $userId = $user instanceof User ? $user->id : $user;

        return Notification::where('user_id', $userId)
            ->where('dibaca', false)
            ->count();
    }

    /**
     * Tandai satu baris notifikasi sebagai telah dibaca.
     */
    public function markAsRead(Notification $notification): bool
    {
        return $notification->update([
            'dibaca' => true,
        ]);
    }

    /**
     * Tandai seluruh notifikasi milik pengguna sebagai telah dibaca.
     */
    public function markAllAsRead(User|int $user): int
    {
        $userId = $user instanceof User ? $user->id : $user;

        return Notification::where('user_id', $userId)
            ->where('dibaca', false)
            ->update([
                'dibaca' => true,
            ]);
    }
}
