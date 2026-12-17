<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DecideAppealRequest;
use App\Models\Appeal;
use App\Models\ModerationAction;
use App\Models\User;
use App\Services\AppealConfigService;
use App\Services\AppealDecisionService;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminAppealController extends Controller
{
    /**
     * Tampilkan antrean banding listing untuk administrator (FR-62 P1, FR-57).
     * Read-only: prioritas status menunggu, filter/search/pagination, tanpa N+1 atau PII berlebih.
     */
    public function index(
        Request $request,
        AppealConfigService $configService
    ): Response {
        /** @var User|null $admin */
        $admin = $request->user();

        if (! $admin instanceof User || ! $admin->isAdmin() || $admin->isSuspended()) {
            abort(403, 'Akses ditolak.');
        }

        $statusFilter = (string) $request->query('status', 'menunggu');
        if (! in_array($statusFilter, ['menunggu', 'diterima', 'ditolak', 'semua'], true)) {
            $statusFilter = 'menunggu';
        }

        $search = trim((string) $request->query('search', ''));

        $counts = Appeal::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stats = [
            'total_menunggu' => (int) ($counts['menunggu'] ?? 0),
            'total_diterima' => (int) ($counts['diterima'] ?? 0),
            'total_ditolak' => (int) ($counts['ditolak'] ?? 0),
        ];

        $hasOtherActiveAdmin = User::query()
            ->where('role', 'admin')
            ->where('is_suspended', false)
            ->where('id', '!=', $admin->id)
            ->exists();

        $query = Appeal::query()
            ->select([
                'id',
                'moderation_action_id',
                'nomor_banding',
                'alasan',
                'bukti_path',
                'submitted_at',
                'status',
                'decided_by',
                'catatan_admin',
                'decided_at',
                'batas_banding_berikutnya',
            ])
            ->with([
                'moderationAction:id,listing_id,admin_id,kode_alasan,alasan,hidden_at,response_deadline,status',
                'moderationAction.admin:id,name',
                'moderationAction.listing:id,lapak_id,judul,harga,status',
                'moderationAction.listing.lapak:id,user_id,status,tc_version',
                'moderationAction.listing.lapak.user:id,name,nim',
                'decidedBy:id,name',
            ]);

        if ($statusFilter !== 'semua') {
            $query->where('status', $statusFilter);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('alasan', 'like', "%{$search}%")
                    ->orWhereHas('moderationAction.listing', function ($lq) use ($search): void {
                        $lq->where('judul', 'like', "%{$search}%");
                    })
                    ->orWhereHas('moderationAction.listing.lapak.user', function ($uq) use ($search): void {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('nim', 'like', "%{$search}%");
                    });
            });
        }

        $appeals = $query
            ->orderByRaw("CASE WHEN status = 'menunggu' THEN 0 ELSE 1 END")
            ->orderBy('submitted_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (Appeal $appeal) use ($admin, $hasOtherActiveAdmin): array {
                $action = $appeal->moderationAction;
                $listing = $action?->listing;
                $lapak = $listing?->lapak;
                $seller = $lapak?->user;
                $isSameAsHideAdmin = $action instanceof ModerationAction && (int) $action->admin_id === (int) $admin->id;

                return [
                    'id' => $appeal->id,
                    'moderation_action_id' => $appeal->moderation_action_id,
                    'nomor_banding' => $appeal->nomor_banding,
                    'status' => $appeal->status,
                    'alasan' => $appeal->alasan,
                    'submitted_at' => $appeal->submitted_at->toISOString(),
                    'submitted_at_formatted' => $this->formatTimestamp($appeal->submitted_at),
                    'decided_at_formatted' => $appeal->decided_at !== null ? $this->formatTimestamp($appeal->decided_at) : null,
                    'decided_by_name' => $appeal->decidedBy?->name,
                    'catatan_admin' => $appeal->catatan_admin,
                    'has_bukti' => ! empty($appeal->bukti_path),
                    'bukti_url' => ! empty($appeal->bukti_path) ? route('appeals.evidence', $appeal) : null,
                    'detail_url' => route('admin.appeals.show', $appeal),
                    'listing' => $listing ? [
                        'id' => $listing->id,
                        'judul' => $listing->judul,
                        'harga_formatted' => 'Rp'.number_format($listing->harga, 0, ',', '.'),
                        'status' => $listing->status,
                        'moderation_url' => route('admin.moderation.show', $listing->id),
                    ] : null,
                    'seller' => $seller ? [
                        'name' => $seller->name,
                        'nim' => $seller->nim,
                    ] : null,
                    'moderation' => $action ? [
                        'kode_alasan' => $action->kode_alasan,
                        'status' => $action->status,
                        'hide_admin_name' => $action->admin?->name,
                    ] : null,
                    'actor_separation' => [
                        'is_same_as_hide_admin' => $isSameAsHideAdmin,
                        'is_preferred_actor' => ! $isSameAsHideAdmin,
                        'is_fallback' => $isSameAsHideAdmin && ! $hasOtherActiveAdmin,
                    ],
                ];
            });

        return Inertia::render('admin/Appeals', [
            'stats' => $stats,
            'appeals' => $appeals,
            'filters' => [
                'status' => $statusFilter,
                'search' => $search,
            ],
            'feature_enabled' => $configService->isEnabled(),
        ]);
    }

    /**
     * Tampilkan detail inspeksi banding, bukti privat, listing yang diedit, dan histori siklus (read-only).
     */
    public function show(
        Request $request,
        Appeal $appeal,
        AppealConfigService $configService,
        AppealDecisionService $decisionService
    ): Response {
        /** @var User|null $admin */
        $admin = $request->user();

        if (! $admin instanceof User || ! $admin->isAdmin() || $admin->isSuspended()) {
            abort(403, 'Akses ditolak.');
        }

        $appeal->load([
            'decidedBy:id,name',
            'moderationAction:id,listing_id,admin_id,kode_alasan,alasan,hidden_at,response_deadline,status,resolved_at,resolved_by',
            'moderationAction.admin:id,name',
            'moderationAction.resolvedBy:id,name',
            'moderationAction.listing:id,lapak_id,category_id,brand_id,judul,model,prosesor,ram_gb,penyimpanan,harga,kondisi,deskripsi,status',
            'moderationAction.listing.category:id,nama',
            'moderationAction.listing.brand:id,nama',
            'moderationAction.listing.lapak:id,user_id,status,paused_at,expires_at,tc_version',
            'moderationAction.listing.lapak.user:id,name,nim',
            'moderationAction.appeals' => function ($q): void {
                $q->select([
                    'id',
                    'moderation_action_id',
                    'nomor_banding',
                    'alasan',
                    'bukti_path',
                    'submitted_at',
                    'status',
                    'decided_by',
                    'catatan_admin',
                    'decided_at',
                    'batas_banding_berikutnya',
                ])
                    ->with('decidedBy:id,name')
                    ->orderBy('nomor_banding');
            },
        ]);

        $action = $appeal->moderationAction;
        $listing = $action?->listing;
        $lapak = $listing?->lapak;
        $seller = $lapak?->user;

        $actorSeparation = $action instanceof ModerationAction
            ? $decisionService->evaluateActorSeparation($admin, $action)
            : null;

        return Inertia::render('admin/AppealShow', [
            'feature_enabled' => $configService->isEnabled(),
            'appeal' => [
                'id' => $appeal->id,
                'moderation_action_id' => $appeal->moderation_action_id,
                'nomor_banding' => $appeal->nomor_banding,
                'status' => $appeal->status,
                'alasan' => $appeal->alasan,
                'submitted_at_formatted' => $this->formatTimestamp($appeal->submitted_at),
                'decided_at_formatted' => $appeal->decided_at !== null ? $this->formatTimestamp($appeal->decided_at) : null,
                'decided_by_name' => $appeal->decidedBy?->name,
                'catatan_admin' => $appeal->catatan_admin,
                'has_bukti' => ! empty($appeal->bukti_path),
                'bukti_url' => ! empty($appeal->bukti_path) ? route('appeals.evidence', $appeal) : null,
            ],
            'moderation' => $action ? [
                'id' => $action->id,
                'kode_alasan' => $action->kode_alasan,
                'alasan' => $action->alasan,
                'status' => $action->status,
                'hidden_at_formatted' => $this->formatTimestamp($action->hidden_at),
                'hide_admin_name' => $action->admin?->name,
                'resolved_at_formatted' => $action->resolved_at !== null ? $this->formatTimestamp($action->resolved_at) : null,
                'resolved_by_name' => $action->resolvedBy?->name,
            ] : null,
            'listing' => $listing ? [
                'id' => $listing->id,
                'judul' => $listing->judul,
                'brand_nama' => $listing->brand->nama ?? '-',
                'category_nama' => $listing->category->nama ?? '-',
                'model' => $listing->model,
                'prosesor' => $listing->prosesor,
                'ram_gb' => $listing->ram_gb,
                'penyimpanan' => $listing->penyimpanan,
                'harga_formatted' => 'Rp'.number_format($listing->harga, 0, ',', '.'),
                'kondisi' => $listing->kondisi,
                'deskripsi' => $listing->deskripsi,
                'status' => $listing->status,
                'updated_at_formatted' => null,
                'moderation_url' => route('admin.moderation.show', $listing->id),
            ] : null,
            'lapak' => $lapak ? [
                'id' => $lapak->id,
                'status' => $lapak->status,
                'has_adequate_tc_version' => $configService->hasAdequateTcVersion($lapak->tc_version),
            ] : null,
            'seller' => $seller ? [
                'name' => $seller->name,
                'nim' => $seller->nim,
            ] : null,
            'actor_separation' => $actorSeparation,
            'history' => $action
                ? $action->appeals->map(fn (Appeal $item): array => [
                    'id' => $item->id,
                    'nomor_banding' => $item->nomor_banding,
                    'status' => $item->status,
                    'alasan' => $item->alasan,
                    'submitted_at_formatted' => $this->formatTimestamp($item->submitted_at),
                    'decided_at_formatted' => $item->decided_at !== null ? $this->formatTimestamp($item->decided_at) : null,
                    'decided_by_name' => $item->decidedBy?->name,
                    'catatan_admin' => $item->catatan_admin,
                    'has_bukti' => ! empty($item->bukti_path),
                    'bukti_url' => ! empty($item->bukti_path) ? route('appeals.evidence', $item) : null,
                ])->values()
                : [],
        ]);
    }

    /**
     * Proses keputusan administrator (terima/tolak) atas pengajuan banding secara atomik (FR-54–57, FR-62, FR-70).
     */
    public function decide(
        DecideAppealRequest $request,
        Appeal $appeal,
        AppealConfigService $configService,
        AppealDecisionService $decisionService
    ): RedirectResponse {
        if (! $configService->isEnabled()) {
            abort(404);
        }

        $appeal->loadMissing('moderationAction');
        $listingId = $appeal->moderationAction?->listing_id;

        if ($listingId === null) {
            return back()
                ->withErrors(['decision' => 'Listing terkait pengajuan banding tidak ditemukan.'])
                ->with('error', 'Listing terkait pengajuan banding tidak ditemukan.');
        }

        $decision = (string) $request->validated('decision');
        $expectedActionId = (int) $request->validated('moderation_action_id');
        $note = $request->validated('catatan_admin');
        $noteString = is_string($note) ? $note : null;

        try {
            if ($decision === AppealDecisionService::DECISION_ACCEPT) {
                $decisionService->accept(
                    $request->user(),
                    $listingId,
                    $expectedActionId,
                    $appeal->id,
                    $noteString
                );

                return back()->with('success', 'Banding diterima. Listing dan masa sewa lapak telah dipulihkan.');
            }

            $decided = $decisionService->reject(
                $request->user(),
                $listingId,
                $expectedActionId,
                $appeal->id,
                (string) $noteString
            );

            $message = $decided->batas_banding_berikutnya === null
                ? 'Banding ketiga ditolak. Lapak ditutup secara permanen sesuai ketentuan FR-27.'
                : 'Banding ditolak. Penjual diberikan tenggat pengajuan banding berikutnya.';

            return back()->with('success', $message);
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (DomainException $e) {
            return back()
                ->withErrors(['decision' => $e->getMessage()])
                ->with('error', $e->getMessage());
        }
    }

    protected function formatTimestamp(CarbonInterface $timestamp): string
    {
        return $timestamp->copy()->locale('id')->translatedFormat('d F Y, H:i').' WIB';
    }
}
