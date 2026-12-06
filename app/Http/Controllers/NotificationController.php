<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function __construct(
        protected NotificationService $notificationService
    ) {}

    /**
     * Tampilkan halaman daftar notifikasi pengguna (PRD FR-70).
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        $notifications = $user->notifications()
            ->orderByDesc('id')
            ->paginate(20)
            ->through(function (Notification $notification) {
                $hasSellerDashboardLink = in_array($notification->tipe, [
                    NotificationService::TYPE_LISTING_HIDDEN,
                    NotificationService::TYPE_LISTING_RESTORED,
                    NotificationService::TYPE_APPEAL_RESULT,
                    NotificationService::TYPE_LAPAK_CLOSED,
                    NotificationService::TYPE_LAPAK_EXPIRING,
                ], true);

                return [
                    'id' => $notification->id,
                    'tipe' => $notification->tipe,
                    'ref_id' => $notification->ref_id,
                    'pesan' => $notification->pesan,
                    'dibaca' => (bool) $notification->dibaca,
                    'action_url' => $hasSellerDashboardLink ? route('dashboard', [], false) : null,
                    'action_label' => $hasSellerDashboardLink ? 'Buka Dashboard Penjual' : null,
                    'created_at' => $notification->created_at?->diffForHumans(),
                    'created_at_formatted' => $notification->created_at?->format('d M Y, H:i').' WIB',
                ];
            })
            ->withQueryString();

        $unreadCount = $this->notificationService->getUnreadCount($user);

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
            'unreadCount' => $unreadCount,
        ]);
    }

    /**
     * Tandai satu notifikasi sebagai telah dibaca (Policy: hanya pemilik).
     */
    public function markAsRead(Request $request, Notification $notification): RedirectResponse
    {
        Gate::authorize('update', $notification);

        $this->notificationService->markAsRead($notification);

        return redirect()->back()->with('success', 'Notifikasi berhasil ditandai telah dibaca.');
    }

    /**
     * Tandai semua notifikasi milik pengguna yang sedang login sebagai telah dibaca.
     */
    public function markAllAsRead(Request $request): RedirectResponse
    {
        $user = $request->user();

        $this->notificationService->markAllAsRead($user);

        return redirect()->back()->with('success', 'Semua notifikasi berhasil ditandai telah dibaca.');
    }
}
