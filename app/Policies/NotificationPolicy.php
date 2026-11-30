<?php

namespace App\Policies;

use App\Models\Notification;
use App\Models\User;

class NotificationPolicy
{
    /**
     * Tentukan apakah pengguna boleh melihat daftar notifikasi miliknya.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Tentukan apakah pengguna boleh melihat notifikasi spesifik.
     */
    public function view(User $user, Notification $notification): bool
    {
        return (int) $user->id === (int) $notification->user_id;
    }

    /**
     * Tentukan apakah pengguna boleh menandai dibaca notifikasi spesifik.
     */
    public function update(User $user, Notification $notification): bool
    {
        return (int) $user->id === (int) $notification->user_id;
    }
}
