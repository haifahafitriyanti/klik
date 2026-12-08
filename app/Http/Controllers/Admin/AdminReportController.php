<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ReportReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateReportStatusRequest;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Models\Report;
use App\Models\User;
use App\Services\ListingReportService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class AdminReportController extends Controller
{
    /**
     * Daftar status laporan yang diizinkan pada filter antrean admin.
     *
     * @var list<string>
     */
    private const ALLOWED_STATUSES = ['menunggu', 'ditinjau', 'selesai'];

    public function __construct(
        private ListingReportService $listingReportService
    ) {}

    /**
     * Tampilkan halaman antrean laporan listing untuk peninjauan administrator (PRD FR-44, FR-62 P1).
     */
    public function index(Request $request): Response
    {
        Gate::authorize('moderate', Listing::class);

        /** @var User $actor */
        $actor = $request->user();

        $rawSearch = trim((string) $request->query('q', ''));
        $search = $rawSearch !== '' ? Str::limit($rawSearch, 100, '') : '';

        $rawStatus = trim((string) $request->query('status', ''));
        $statusFilter = in_array($rawStatus, self::ALLOWED_STATUSES, true) ? $rawStatus : '';

        $rawReason = trim((string) $request->query('alasan', ''));
        $reasonFilter = in_array($rawReason, ReportReason::values(), true) ? $rawReason : '';

        $query = $this->baseReportQuery();

        if ($statusFilter !== '') {
            $query->where('status', $statusFilter);
        }

        if ($reasonFilter !== '') {
            $query->where('alasan', $reasonFilter);
        }

        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw("catatan LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('reporter', function (Builder $reporterQuery) use ($like): void {
                        $reporterQuery->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("nim LIKE ? ESCAPE '!'", [$like]);
                    })
                    ->orWhereHas('listing', function (Builder $listingQuery) use ($like): void {
                        $listingQuery->whereRaw("judul LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("model LIKE ? ESCAPE '!'", [$like])
                            ->orWhereHas('brand', function (Builder $brandQuery) use ($like): void {
                                $brandQuery->whereRaw("nama LIKE ? ESCAPE '!'", [$like]);
                            })
                            ->orWhereHas('lapak.user', function (Builder $sellerQuery) use ($like): void {
                                $sellerQuery->whereRaw("name LIKE ? ESCAPE '!'", [$like]);
                            });
                    });
            });
        }

        $reports = $query
            ->orderByRaw("CASE status WHEN 'menunggu' THEN 1 WHEN 'ditinjau' THEN 2 ELSE 3 END")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Report $report): array => $this->transformReportItem($report));

        /** @var array<string, int|string> $statusCounts */
        $statusCounts = Report::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->all();

        $summary = [
            'menunggu' => (int) ($statusCounts['menunggu'] ?? 0),
            'ditinjau' => (int) ($statusCounts['ditinjau'] ?? 0),
            'selesai' => (int) ($statusCounts['selesai'] ?? 0),
        ];

        return Inertia::render('admin/Reports', [
            'reports' => $reports,
            'filters' => [
                'q' => $search,
                'status' => $statusFilter,
                'alasan' => $reasonFilter,
            ],
            'summary' => $summary,
            'reasonOptions' => ReportReason::options(),
            'permissions' => [
                'can_manage' => $actor->can('moderate', Listing::class),
            ],
        ]);
    }

    /**
     * Perbarui status laporan secara berurutan (menunggu -> ditinjau -> selesai) tanpa mengubah
     * status listing/lapak dan tanpa memicu hide/restore otomatis (PRD FR-44, FR-62 P1, T-35).
     */
    public function updateStatus(UpdateReportStatusRequest $request, Report $report): RedirectResponse
    {
        Gate::authorize('moderate', Listing::class);

        /** @var User $actor */
        $actor = $request->user();
        $nextStatus = (string) $request->validated('status');

        try {
            $updatedReport = $this->listingReportService->updateStatus($actor, $report, $nextStatus);
        } catch (DomainException $exception) {
            return redirect()
                ->back(302, [], route('admin.reports.index'))
                ->with('error', $exception->getMessage());
        }

        $message = $updatedReport->status === 'ditinjau'
            ? 'Laporan berhasil ditandai sedang ditinjau.'
            : 'Laporan berhasil ditandai selesai.';

        return redirect()
            ->back(302, [], route('admin.reports.index'))
            ->with('success', $message);
    }

    /**
     * Query dasar antrean laporan dengan eager loading kolom eksplisit minimal (bebas N+1 & aman privasi).
     *
     * @return Builder<Report>
     */
    private function baseReportQuery(): Builder
    {
        return Report::query()
            ->select(['id', 'listing_id', 'reporter_id', 'alasan', 'catatan', 'status', 'created_at'])
            ->with([
                'reporter:id,name,nim,status_mahasiswa',
                'listing:id,lapak_id,category_id,brand_id,judul,model,harga,kondisi,status,sold_at,created_at',
                'listing.brand:id,nama',
                'listing.category:id,nama',
                'listing.photos' => function ($photoQuery): void {
                    $photoQuery->select(['id', 'listing_id', 'path'])
                        ->orderBy('id');
                },
                'listing.lapak:id,user_id,status,expires_at,paused_at',
                'listing.lapak.user:id,name',
            ]);
    }

    /**
     * Transformasikan satu baris laporan beserta target listing (termasuk hidden/sold/expired historis)
     * menjadi payload Inertia eksplisit.
     *
     * @return array<string, mixed>
     */
    private function transformReportItem(Report $report): array
    {
        $listing = $report->listing;
        $reporter = $report->reporter;
        $lapak = $listing?->lapak;
        $seller = $lapak?->user;
        $reasonEnum = ReportReason::tryFrom($report->alasan);

        $thumbnailUrl = null;
        if ($listing instanceof Listing) {
            /** @var ListingPhoto|null $firstValidPhoto */
            $firstValidPhoto = $listing->photos->first(
                static fn (ListingPhoto $photo): bool => $photo->publicUrl() !== null
            );
            $thumbnailUrl = $firstValidPhoto?->publicUrl();
        }

        $allowedNextStatus = match ($report->status) {
            'menunggu' => 'ditinjau',
            'ditinjau' => 'selesai',
            default => null,
        };

        return [
            'id' => $report->id,
            'alasan' => $report->alasan,
            'alasan_label' => $reasonEnum?->label() ?? $report->alasan,
            'catatan' => $report->catatan,
            'status' => $report->status,
            'created_at' => $report->created_at?->toISOString(),
            'allowed_next_status' => $allowedNextStatus,
            'reporter' => [
                'id' => $reporter?->id,
                'name' => $reporter->name ?? 'Mahasiswa',
                'nim' => $reporter->nim ?? '-',
                'status_mahasiswa' => $reporter->status_mahasiswa ?? 'aktif',
            ],
            'listing' => $listing instanceof Listing ? [
                'id' => $listing->id,
                'judul' => $listing->judul,
                'model' => $listing->model,
                'harga' => $listing->harga,
                'harga_formatted' => 'Rp'.number_format($listing->harga, 0, ',', '.'),
                'kondisi' => $listing->kondisi,
                'status' => $listing->status,
                'brand_name' => $listing->brand->nama ?? '-',
                'category_name' => $listing->category->nama ?? '-',
                'thumbnail_url' => $thumbnailUrl,
                'sold_at' => $listing->sold_at?->toISOString(),
                'created_at' => $listing->created_at?->toISOString(),
                'seller_name' => $seller->name ?? 'Penjual',
                'lapak_status' => $lapak?->status,
                'lapak_expires_at' => $lapak?->expires_at?->toISOString(),
            ] : null,
        ];
    }

    /**
     * Escape karakter wildcard LIKE menggunakan karakter escape '!' yang kompatibel lintas MariaDB & SQLite.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
