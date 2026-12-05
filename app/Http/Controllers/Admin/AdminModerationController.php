<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ModerationReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\HideListingRequest;
use App\Http\Requests\Admin\RestoreListingRequest;
use App\Models\Category;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\ModerationAction;
use App\Models\User;
use App\Services\ModerationService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class AdminModerationController extends Controller
{
    /**
     * Daftar status listing yang diizinkan pada filter moderasi.
     *
     * @var list<string>
     */
    private const ALLOWED_STATUSES = ['aktif', 'tersembunyi', 'terjual', 'kedaluwarsa'];

    public function __construct(private ModerationService $moderationService) {}

    /**
     * Tampilkan halaman antrean moderasi listing admin (read-only pada Phase 3.1).
     * Mengutamakan listing tersembunyi dan aktif tanpa mengubah scope katalog publik.
     */
    public function index(Request $request): Response
    {
        Gate::authorize('moderate', Listing::class);

        /** @var User $actor */
        $actor = $request->user();
        $now = Carbon::now();

        $rawSearch = trim((string) $request->query('q', ''));
        $search = $rawSearch !== '' ? Str::limit($rawSearch, 100, '') : '';

        $rawStatus = trim((string) $request->query('status', ''));
        $statusFilter = in_array($rawStatus, self::ALLOWED_STATUSES, true) ? $rawStatus : '';

        $rawCategory = $request->query('category_id');
        $categoryId = (is_scalar($rawCategory) && ctype_digit((string) $rawCategory) && (int) $rawCategory > 0)
            ? (int) $rawCategory
            : null;

        $query = $this->baseListingQuery();

        if ($statusFilter !== '') {
            $query->where('status', $statusFilter);
        }

        if ($categoryId !== null) {
            $query->where('category_id', $categoryId);
        }

        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('judul', 'like', $like)
                    ->orWhere('model', 'like', $like)
                    ->orWhereHas('brand', function (Builder $brandQuery) use ($like): void {
                        $brandQuery->where('nama', 'like', $like);
                    })
                    ->orWhereHas('lapak.user', function (Builder $userQuery) use ($like): void {
                        $userQuery->where('name', 'like', $like);
                    });
            });
        }

        $listings = $query
            ->orderByRaw(
                "CASE status WHEN 'tersembunyi' THEN 1 WHEN 'aktif' THEN 2 WHEN 'terjual' THEN 3 ELSE 4 END"
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Listing $listing): array => $this->transformListingItem($listing, $actor, $now));

        $summary = [
            'listing_aktif' => Listing::query()
                ->where('status', 'aktif')
                ->whereHas('lapak', function (Builder $lapakQuery) use ($now): void {
                    $lapakQuery->where('status', 'aktif')
                        ->where('expires_at', '>', $now);
                })
                ->count(),
            'listing_tersembunyi' => Listing::query()->where('status', 'tersembunyi')->count(),
            'moderasi_terbuka' => ModerationAction::query()
                ->whereIn('status', ModerationService::OPEN_ACTION_STATUSES)
                ->count(),
        ];

        $categories = Category::query()
            ->orderBy('prioritas')
            ->orderBy('nama')
            ->get(['id', 'nama'])
            ->map(fn (Category $category): array => [
                'id' => $category->id,
                'nama' => $category->nama,
            ])
            ->values()
            ->all();

        return Inertia::render('admin/Moderation', [
            'listings' => $listings,
            'filters' => [
                'q' => $search,
                'status' => $statusFilter,
                'category_id' => $categoryId,
            ],
            'categories' => $categories,
            'summary' => $summary,
            'reasonOptions' => ModerationReason::options(),
            'permissions' => [
                'can_moderate' => $this->moderationService->canModerate($actor),
            ],
        ]);
    }

    /**
     * Tampilkan detail read-only listing untuk kebutuhan inspeksi administratif (termasuk listing tersembunyi).
     */
    public function show(Request $request, Listing $listing): Response
    {
        Gate::authorize('moderate', Listing::class);

        /** @var User $actor */
        $actor = $request->user();
        $now = Carbon::now();

        /** @var Listing $loadedListing */
        $loadedListing = $this->baseListingQuery()->findOrFail($listing->id);

        $history = ModerationAction::query()
            ->where('listing_id', $loadedListing->id)
            ->with(['admin:id,name', 'resolvedBy:id,name'])
            ->orderByDesc('hidden_at')
            ->orderByDesc('id')
            ->paginate(10, [
                'id',
                'listing_id',
                'admin_id',
                'kode_alasan',
                'alasan',
                'hidden_at',
                'status',
                'resolved_at',
                'resolved_by',
            ], 'riwayat_page')
            ->withQueryString()
            ->through(fn (ModerationAction $action): array => [
                'id' => $action->id,
                'kode_alasan' => $action->kode_alasan,
                'alasan' => $action->alasan,
                'status' => $action->status,
                'hidden_at' => $action->hidden_at->toISOString(),
                'hidden_by_name' => $action->admin?->name,
                'resolved_at' => $action->resolved_at?->toISOString(),
                'resolved_by_name' => $action->resolvedBy?->name,
            ]);

        return Inertia::render('admin/ModerationShow', [
            'listing' => $this->transformListingItem($loadedListing, $actor, $now, includeFullDetail: true),
            'moderationHistory' => $history,
            'reasonOptions' => ModerationReason::options(),
            'permissions' => [
                'can_moderate' => $this->moderationService->canModerate($actor),
            ],
        ]);
    }

    /**
     * Sembunyikan listing aktif (FR-50). Seluruh mutasi, locking, dan validasi ulang
     * kelayakan dilakukan oleh ModerationService::hide di dalam transaksinya.
     */
    public function hide(HideListingRequest $request, Listing $listing): RedirectResponse
    {
        Gate::authorize('moderate', Listing::class);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $this->moderationService->hide(
                $actor,
                $listing,
                (string) $request->validated('kode_alasan'),
                $request->validated('catatan')
            );
        } catch (DomainException $exception) {
            return redirect()
                ->back(302, [], route('admin.moderation.show', $listing))
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->back(302, [], route('admin.moderation.show', $listing))
            ->with('success', 'Listing berhasil disembunyikan dan masa sewa lapak dijeda.');
    }

    /**
     * Pulihkan listing tersembunyi (FR-52, FR-57, FR-59). Aksi hanya merujuk siklus moderasi
     * yang dikonfirmasi admin; seluruh mutasi dan validasi ulang dilakukan ModerationService::restore.
     */
    public function restore(RestoreListingRequest $request, Listing $listing): RedirectResponse
    {
        Gate::authorize('moderate', Listing::class);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $this->moderationService->restore(
                $actor,
                $listing,
                (int) $request->validated('moderation_action_id')
            );
        } catch (DomainException $exception) {
            return redirect()
                ->back(302, [], route('admin.moderation.show', $listing))
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->back(302, [], route('admin.moderation.show', $listing))
            ->with('success', 'Listing berhasil dipulihkan dan masa sewa lapak dilanjutkan.');
    }

    /**
     * Query dasar administratif yang memuat relasi minimum tanpa membocorkan data pribadi sensitif.
     *
     * @return Builder<Listing>
     */
    private function baseListingQuery(): Builder
    {
        return Listing::query()
            ->withCount('inquiries')
            ->with([
                'photos' => function ($photoQuery): void {
                    $photoQuery->select(['id', 'listing_id', 'path'])
                        ->orderBy('id');
                },
                'brand:id,nama',
                'category:id,nama',
                'lapak:id,user_id,plan_id,status,durasi_hari,started_at,expires_at,paused_at',
                'lapak.user:id,name,nim,status_mahasiswa,status_verifikasi',
                'lapak.activeListing:id,lapak_id,status',
                'moderationActions' => function ($actionQuery): void {
                    $actionQuery->select([
                        'id',
                        'listing_id',
                        'admin_id',
                        'kode_alasan',
                        'alasan',
                        'hidden_at',
                        'response_deadline',
                        'status',
                        'resolved_at',
                        'resolved_by',
                    ])
                        ->whereIn('status', ModerationService::OPEN_ACTION_STATUSES)
                        ->orderByDesc('id')
                        ->with(['admin:id,name', 'resolvedBy:id,name']);
                },
            ]);
    }

    /**
     * Transformasikan satu listing menjadi payload Inertia read-only yang aman dan eksplisit.
     *
     * @return array<string, mixed>
     */
    private function transformListingItem(
        Listing $listing,
        User $actor,
        Carbon $now,
        bool $includeFullDetail = false
    ): array {
        $lapak = $listing->lapak;
        $seller = $lapak?->user;

        $photos = $listing->photos
            ->map(function (ListingPhoto $photo): ?array {
                $url = $photo->publicUrl();
                if ($url === null) {
                    return null;
                }

                return [
                    'id' => $photo->id,
                    'url' => $url,
                ];
            })
            ->filter()
            ->values()
            ->all();

        $thumbnailUrl = $photos[0]['url'] ?? null;

        /** @var ModerationAction|null $openAction */
        $openAction = $listing->moderationActions->first();

        $hideEval = $this->moderationService->evaluateHideEligibility($actor, $listing, $lapak, 'M1', $now);
        $restoreEval = $this->moderationService->evaluateRestoreEligibility($actor, $listing, $lapak, $now);

        $data = [
            'id' => $listing->id,
            'judul' => $listing->judul,
            'model' => $listing->model,
            'harga' => $listing->harga,
            'harga_formatted' => 'Rp'.number_format($listing->harga, 0, ',', '.'),
            'kondisi' => $listing->kondisi,
            'prosesor' => $listing->prosesor,
            'ram_gb' => $listing->ram_gb,
            'penyimpanan' => $listing->penyimpanan,
            'gpu_dedicated' => (bool) $listing->gpu_dedicated,
            'tipe_2in1' => (bool) $listing->tipe_2in1,
            'berat_kg' => $listing->berat_kg !== null ? (string) $listing->berat_kg : null,
            'deskripsi' => $listing->deskripsi,
            'status' => $listing->status,
            'thumbnail_url' => $thumbnailUrl,
            'photos' => $includeFullDetail ? $photos : array_slice($photos, 0, 5),
            'brand_name' => $listing->brand->nama ?? '-',
            'category_name' => $listing->category->nama ?? '-',
            'inquiries_count' => (int) ($listing->inquiries_count ?? 0),
            'created_at' => $listing->created_at?->toISOString(),
            'updated_at' => $listing->created_at?->toISOString(),
            'sold_at' => $listing->sold_at?->toISOString(),
            'seller' => [
                'id' => $seller?->id,
                'name' => $seller->name ?? 'Penjual',
                'nim' => $seller->nim ?? '-',
                'status_mahasiswa' => $seller->status_mahasiswa ?? 'aktif',
                'status_verifikasi' => $seller->status_verifikasi ?? 'disetujui',
            ],
            'lapak' => $lapak ? [
                'id' => $lapak->id,
                'status' => $lapak->status,
                'durasi_hari' => $lapak->durasi_hari,
                'started_at' => $lapak->started_at->toISOString(),
                'expires_at' => $lapak->expires_at->toISOString(),
                'paused_at' => $lapak->paused_at?->toISOString(),
            ] : null,
            'open_moderation_action' => $openAction ? [
                'id' => $openAction->id,
                'kode_alasan' => $openAction->kode_alasan,
                'alasan' => $openAction->alasan,
                'status' => $openAction->status,
                'hidden_at' => $openAction->hidden_at->toISOString(),
                'admin_name' => $openAction->admin->name ?? 'Administrator',
            ] : null,
            'eligibility' => [
                'can_hide' => $hideEval['eligible'],
                'hide_reason' => $hideEval['reason'],
                'can_restore' => $restoreEval['eligible'],
                'restore_reason' => $restoreEval['reason'],
            ],
        ];

        return $data;
    }

    /**
     * Escape karakter wildcard LIKE untuk pencarian parameterized yang aman.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
