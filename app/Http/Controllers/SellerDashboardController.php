<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReplaceLaptopRequest;
use App\Http\Requests\UpdateListingRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use App\Policies\ListingPolicy;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

class SellerDashboardController extends Controller
{
    /**
     * Tampilkan Dashboard Penjual (FR-32, FR-34, FR-35).
     * Menampilkan daftar lapak, listing aktif, riwayat, sisa masa sewa, dan status lapak.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        // Ambil seluruh lapak milik pengguna beserta relasi listing dan paket
        $lapaks = Lapak::query()
            ->where('user_id', $user->id)
            ->with([
                'plan:id,nama,durasi_hari',
                'listings' => function ($query) {
                    $query->with(['category:id,nama', 'brand:id,nama', 'photos:id,listing_id,path'])
                        ->withCount('inquiries')
                        ->latest('id');
                },
            ])
            ->latest('id')
            ->get()
            ->map(function (Lapak $lapak) {
                $now = Carbon::now();
                $isExpired = $lapak->expires_at->isPast();

                // Hitung sisa hari sewa
                $sisaHari = ! $isExpired ? (int) $now->diffInDays($lapak->expires_at, false) : 0;
                if ($sisaHari === 0 && ! $isExpired) {
                    $sisaHari = 1; // Hari terakhir
                }

                $activeListing = $lapak->listings->firstWhere('status', 'aktif');
                $historyListings = $lapak->listings->where('status', '!=', 'aktif')->values();

                return [
                    'id' => $lapak->id,
                    'status' => $lapak->status,
                    'is_expired' => $isExpired,
                    'sisa_hari' => $sisaHari,
                    'durasi_hari' => $lapak->durasi_hari,
                    'harga_saat_beli' => $lapak->harga_saat_beli,
                    'harga_formatted' => 'Rp'.number_format($lapak->harga_saat_beli, 0, ',', '.'),
                    'started_at' => $lapak->started_at->toISOString(),
                    'expires_at' => $lapak->expires_at->toISOString(),
                    'plan' => [
                        'id' => $lapak->plan->id,
                        'nama' => $lapak->plan->nama ?? 'Paket Sewa',
                    ],
                    'active_listing' => $activeListing ? $this->transformListing($activeListing) : null,
                    'history_listings' => $historyListings->map(fn ($l) => $this->transformListing($l)),
                ];
            });

        $categories = Category::query()->orderBy('prioritas')->get(['id', 'nama', 'prioritas']);
        $brands = Brand::query()->orderBy('nama')->get(['id', 'nama']);

        return Inertia::render('Dashboard', [
            'lapaks' => $lapaks,
            'categories' => $categories,
            'brands' => $brands,
        ]);
    }

    /**
     * Edit listing milik sendiri (FR-33, FR-52).
     * Berjalan dalam DB::transaction dengan urutan row lock kanonik Lapak -> Listing.
     * Menjaga status listing/lapak, kepemilikan, masa sewa, dan keamanan berkas foto.
     */
    public function updateListing(UpdateListingRequest $request, Listing $listing): RedirectResponse
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }

        $validated = $request->validated();
        $policy = app(ListingPolicy::class);

        /** @var list<string> $storedPhotoPaths */
        $storedPhotoPaths = [];
        /** @var list<string> $oldPhotoPathsToDeleteAfterCommit */
        $oldPhotoPathsToDeleteAfterCommit = [];

        try {
            DB::transaction(function () use (
                $user,
                $listing,
                $validated,
                $request,
                $policy,
                &$storedPhotoPaths,
                &$oldPhotoPathsToDeleteAfterCommit
            ): void {
                $now = Carbon::now();

                /** @var Lapak|null $lockedLapak */
                $lockedLapak = Lapak::query()
                    ->where('id', $listing->lapak_id)
                    ->lockForUpdate()
                    ->first();

                /** @var Listing|null $lockedListing */
                $lockedListing = Listing::query()
                    ->where('id', $listing->id)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $lockedLapak instanceof Lapak
                    || ! $lockedListing instanceof Listing
                    || (int) $lockedLapak->user_id !== (int) $user->id
                    || (int) $lockedListing->lapak_id !== (int) $lockedLapak->id
                    || ! $user->isApproved()
                    || $user->isSuspended()
                ) {
                    throw new AuthorizationException('Anda tidak berhak mengedit listing ini.');
                }

                if (! $policy->isEditableState($lockedListing, $lockedLapak, $now)) {
                    throw new DomainException('Listing ini tidak dapat diperbarui karena status listing atau masa berlaku lapak sudah tidak memenuhi syarat.');
                }

                // Daftar atribut eksplisit yang boleh diperbarui (status, lapak_id, sold_at, dll. tidak pernah disentuh)
                $lockedListing->update([
                    'judul' => $validated['judul'],
                    'category_id' => (int) $validated['category_id'],
                    'brand_id' => (int) $validated['brand_id'],
                    'model' => $validated['model'],
                    'prosesor' => $validated['prosesor'],
                    'ram_gb' => (int) $validated['ram_gb'],
                    'penyimpanan' => $validated['penyimpanan'],
                    'gpu_dedicated' => (bool) $validated['gpu_dedicated'],
                    'tipe_2in1' => (bool) $validated['tipe_2in1'],
                    'berat_kg' => isset($validated['berat_kg']) ? (float) $validated['berat_kg'] : null,
                    'kondisi' => $validated['kondisi'],
                    'harga' => (int) $validated['harga'],
                    'deskripsi' => $validated['deskripsi'],
                    'no_wa' => $validated['no_wa'],
                    'terakhir_dikonfirmasi' => $now,
                ]);

                /** @var list<int> $removePhotoIds */
                $removePhotoIds = array_values(array_map('intval', (array) ($validated['remove_photo_ids'] ?? [])));
                $hasNewPhotos = $request->hasFile('photos');
                /** @var list<UploadedFile> $newPhotos */
                $newPhotos = $hasNewPhotos ? (array) $request->file('photos') : [];

                if ($removePhotoIds !== [] || $newPhotos !== []) {
                    $existingPhotos = ListingPhoto::query()
                        ->where('listing_id', $lockedListing->id)
                        ->lockForUpdate()
                        ->get();

                    if ($removePhotoIds !== []) {
                        $ownedPhotoMap = $existingPhotos->keyBy('id');
                        foreach ($removePhotoIds as $photoId) {
                            if (! $ownedPhotoMap->has($photoId)) {
                                throw ValidationException::withMessages([
                                    'remove_photo_ids' => 'Terdapat foto yang tidak valid atau bukan milik listing ini.',
                                ]);
                            }
                        }

                        $remainingCount = $existingPhotos->count() - count($removePhotoIds) + count($newPhotos);
                        if ($existingPhotos->isNotEmpty() && $remainingCount < 1) {
                            throw ValidationException::withMessages([
                                'photos' => 'Listing harus memiliki minimal 1 foto.',
                            ]);
                        }
                        if ($remainingCount > 5) {
                            throw ValidationException::withMessages([
                                'photos' => 'Jumlah total foto listing maksimal 5 berkas.',
                            ]);
                        }

                        $photosToRemove = $existingPhotos->whereIn('id', $removePhotoIds);
                        foreach ($photosToRemove as $oldPhoto) {
                            $oldPhotoPathsToDeleteAfterCommit[] = $oldPhoto->path;
                        }

                        ListingPhoto::query()
                            ->where('listing_id', $lockedListing->id)
                            ->whereIn('id', $removePhotoIds)
                            ->delete();
                    } elseif ($newPhotos !== []) {
                        // Mode penggantian foto listing ketika foto baru diunggah tanpa remove_photo_ids
                        foreach ($existingPhotos as $oldPhoto) {
                            $oldPhotoPathsToDeleteAfterCommit[] = $oldPhoto->path;
                        }

                        if ($existingPhotos->isNotEmpty()) {
                            ListingPhoto::query()
                                ->where('listing_id', $lockedListing->id)
                                ->delete();
                        }
                    }

                    foreach ($newPhotos as $photo) {
                        $path = $photo->store("listing_photos/{$lockedListing->id}", 'public');
                        if (! is_string($path)) {
                            throw new RuntimeException('Gagal menyimpan berkas foto listing baru.');
                        }
                        $storedPhotoPaths[] = $path;

                        ListingPhoto::create([
                            'listing_id' => $lockedListing->id,
                            'path' => $path,
                        ]);
                    }
                }
            });
        } catch (ValidationException $e) {
            $this->cleanupUploadedListingPhotos($storedPhotoPaths, $listing->id);

            throw $e;
        } catch (AuthorizationException $e) {
            $this->cleanupUploadedListingPhotos($storedPhotoPaths, $listing->id);

            throw $e;
        } catch (DomainException $e) {
            $this->cleanupUploadedListingPhotos($storedPhotoPaths, $listing->id);

            return redirect()->back()->with('error', $e->getMessage());
        } catch (Throwable $e) {
            $this->cleanupUploadedListingPhotos($storedPhotoPaths, $listing->id);

            throw $e;
        }

        // Hapus berkas fisik foto lama HANYA setelah transaksi DB berhasil commit & sudah tidak direferensikan
        $this->deleteUnreferencedListingPhotoFiles($oldPhotoPathsToDeleteAfterCommit, $listing->id);

        return redirect()->back()->with('success', 'Spesifikasi listing laptop berhasil diperbarui.');
    }

    /**
     * Tandai listing sebagai terjual (FR-42).
     * Berjalan dalam DB::transaction dengan urutan row lock kanonik Lapak -> Listing.
     * Status listing aktif -> terjual, sold_at tercatat, lapak tetap aktif, dan hilang dari katalog.
     */
    public function markAsSold(Request $request, Listing $listing): RedirectResponse
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }

        // Otorisasi awal melalui ListingPolicy::markAsSold
        Gate::authorize('markAsSold', $listing);

        try {
            DB::transaction(function () use ($user, $listing): void {
                $now = Carbon::now();

                /** @var Lapak|null $lockedLapak */
                $lockedLapak = Lapak::query()
                    ->where('id', $listing->lapak_id)
                    ->lockForUpdate()
                    ->first();

                /** @var Listing|null $lockedListing */
                $lockedListing = Listing::query()
                    ->where('id', $listing->id)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $lockedLapak instanceof Lapak
                    || ! $lockedListing instanceof Listing
                    || (int) $lockedLapak->user_id !== (int) $user->id
                    || (int) $lockedListing->lapak_id !== (int) $lockedLapak->id
                    || ! $user->isApproved()
                    || $user->isSuspended()
                ) {
                    throw new AuthorizationException('Anda tidak berhak menandai listing ini sebagai terjual.');
                }

                if ($lockedLapak->status !== 'aktif' || $lockedLapak->expires_at->lessThanOrEqualTo($now)) {
                    throw new DomainException('Listing tidak dapat ditandai terjual karena lapak sudah tidak aktif atau masa sewanya telah berakhir.');
                }

                if ($lockedListing->status !== 'aktif') {
                    throw new DomainException('Hanya listing berstatus aktif yang dapat ditandai terjual.');
                }

                $lockedListing->update([
                    'status' => 'terjual',
                    'sold_at' => $now,
                ]);
            });
        } catch (DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', 'Listing berhasil ditandai terjual! Anda sekarang dapat memasang laptop lain di lapak ini.');
    }

    /**
     * Ganti laptop baru pada lapak aktif setelah laptop sebelumnya terjual (FR-38, T-26, T-27, T-28).
     * Berjalan di dalam DB::transaction dengan urutan row lock kanonik Lapak -> Listing.
     */
    public function replaceLaptop(ReplaceLaptopRequest $request, Listing $listing): RedirectResponse
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }

        $validated = $request->validated();
        $lapak = $listing->lapak;

        if (! $lapak) {
            abort(404, 'Lapak tidak ditemukan.');
        }

        /** @var list<string> $storedPhotoPaths */
        $storedPhotoPaths = [];

        try {
            DB::transaction(function () use ($user, $lapak, $listing, $validated, $request, &$storedPhotoPaths): void {
                $now = Carbon::now();

                /** @var Lapak|null $lockedLapak */
                $lockedLapak = Lapak::query()
                    ->where('id', $lapak->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedLapak instanceof Lapak) {
                    throw new RuntimeException('Lapak tidak ditemukan.');
                }

                if (
                    (int) $lockedLapak->user_id !== (int) $user->id
                    || ! $user->isApproved()
                    || $user->isSuspended()
                ) {
                    throw new AuthorizationException('Anda tidak berhak mengganti laptop pada lapak ini.');
                }

                // Validasi ulang kondisi lapak dalam kunci transaksi
                if ($lockedLapak->status !== 'aktif' || $lockedLapak->expires_at->lessThanOrEqualTo($now)) {
                    throw new DomainException('Lapak sudah tidak aktif atau masa sewanya telah berakhir.');
                }

                // Pastikan tidak ada listing berstatus aktif maupun tersembunyi pada lapak ini (FR-34, FR-38, T-26, T-28)
                $hasBlockingListing = Listing::query()
                    ->where('lapak_id', $lockedLapak->id)
                    ->whereIn('status', ['aktif', 'tersembunyi'])
                    ->lockForUpdate()
                    ->exists();

                if ($hasBlockingListing) {
                    throw new DomainException('Lapak ini masih memiliki listing aktif atau sedang tersembunyi dalam moderasi.');
                }

                // Pastikan listing terakhir pada lapak ini adalah listing yang dirujuk dan berstatus terjual
                /** @var Listing|null $latestListing */
                $latestListing = Listing::query()
                    ->where('lapak_id', $lockedLapak->id)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $latestListing instanceof Listing
                    || (int) $latestListing->id !== (int) $listing->id
                    || $latestListing->status !== 'terjual'
                ) {
                    throw new DomainException('Penggantian laptop hanya dapat dilakukan setelah listing terakhir berstatus terjual.');
                }

                // Buat listing baru untuk laptop pengganti
                $newListing = Listing::create([
                    'lapak_id' => $lockedLapak->id,
                    'category_id' => (int) $validated['category_id'],
                    'brand_id' => (int) $validated['brand_id'],
                    'judul' => $validated['judul'],
                    'model' => $validated['model'],
                    'prosesor' => $validated['prosesor'],
                    'ram_gb' => (int) $validated['ram_gb'],
                    'penyimpanan' => $validated['penyimpanan'],
                    'gpu_dedicated' => (bool) $validated['gpu_dedicated'],
                    'tipe_2in1' => (bool) $validated['tipe_2in1'],
                    'berat_kg' => isset($validated['berat_kg']) ? (float) $validated['berat_kg'] : null,
                    'harga' => (int) $validated['harga'],
                    'kondisi' => $validated['kondisi'],
                    'deskripsi' => $validated['deskripsi'],
                    'no_wa' => $validated['no_wa'],
                    'status' => 'aktif',
                    'terakhir_dikonfirmasi' => $now,
                ]);

                // Simpan foto fisik laptop
                if ($request->hasFile('photos')) {
                    /** @var list<UploadedFile> $photos */
                    $photos = $request->file('photos');
                    foreach ($photos as $photo) {
                        $path = $photo->store("listing_photos/{$newListing->id}", 'public');
                        if (! is_string($path)) {
                            throw new RuntimeException('Gagal menyimpan berkas foto laptop pengganti.');
                        }
                        $storedPhotoPaths[] = $path;

                        ListingPhoto::create([
                            'listing_id' => $newListing->id,
                            'path' => $path,
                        ]);
                    }
                }
            });
        } catch (AuthorizationException $e) {
            $this->cleanupUploadedListingPhotos($storedPhotoPaths);

            throw $e;
        } catch (DomainException $e) {
            $this->cleanupUploadedListingPhotos($storedPhotoPaths);

            return redirect()->back()->with('error', $e->getMessage());
        } catch (QueryException $e) {
            $this->cleanupUploadedListingPhotos($storedPhotoPaths);

            if ($this->isUniqueActiveLapakViolation($e)) {
                return redirect()->back()->with('error', 'Gagal memasang laptop: Terjadi konflik listing aktif pada lapak ini.');
            }

            throw $e;
        } catch (Throwable $e) {
            $this->cleanupUploadedListingPhotos($storedPhotoPaths);

            throw $e;
        }

        return redirect()->back()->with('success', 'Laptop pengganti berhasil dipasang dan langsung aktif di katalog.');
    }

    /**
     * Bersihkan foto yang terlanjur diunggah apabila transaksi database gagal/di-rollback.
     *
     * @param  list<string>  $paths
     */
    protected function cleanupUploadedListingPhotos(array $paths, ?int $listingId = null): void
    {
        if ($paths === []) {
            return;
        }

        try {
            Storage::disk('public')->delete($paths);
        } catch (Throwable) {
            Log::warning('Gagal membersihkan berkas foto listing baru setelah transaksi dibatalkan.', [
                'listing_id' => $listingId,
                'count' => count($paths),
            ]);
        }
    }

    /**
     * Hapus berkas fisik foto lama milik listing setelah commit berhasil,
     * hanya jika path aman dan sudah tidak direferensikan oleh baris listing_photos mana pun.
     *
     * @param  list<string>  $paths
     */
    protected function deleteUnreferencedListingPhotoFiles(array $paths, int $listingId): void
    {
        $expectedPrefix = "listing_photos/{$listingId}/";

        foreach (array_unique($paths) as $rawPath) {
            $normalized = ltrim(trim($rawPath), '/');

            if (
                $normalized === ''
                || str_contains($normalized, '..')
                || ! str_starts_with($normalized, $expectedPrefix)
            ) {
                continue;
            }

            if (ListingPhoto::query()->where('path', $rawPath)->orWhere('path', $normalized)->exists()) {
                continue;
            }

            try {
                Storage::disk('public')->delete($normalized);
            } catch (Throwable) {
                Log::warning('Gagal menghapus berkas foto listing lama pasca commit.', [
                    'listing_id' => $listingId,
                ]);
            }
        }
    }

    /**
     * Periksa secara spesifik apakah QueryException merupakan pelanggaran UNIQUE active_lapak_id (FR-34).
     */
    protected function isUniqueActiveLapakViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = $exception->getMessage();

        if (! in_array($sqlState, ['23000', '23505'], true) && $driverCode !== 1062) {
            return false;
        }

        return str_contains($message, 'uq_listings_active_lapak_id')
            || str_contains($message, 'listings.active_lapak_id')
            || str_contains($message, 'active_lapak_id');
    }

    /**
     * Transformasi data listing untuk props Inertia.
     *
     * @return array<string, mixed>
     */
    protected function transformListing(Listing $listing): array
    {
        return [
            'id' => $listing->id,
            'lapak_id' => $listing->lapak_id,
            'judul' => $listing->judul,
            'category_id' => $listing->category_id,
            'category_nama' => $listing->category->nama ?? '-',
            'brand_id' => $listing->brand_id,
            'brand_nama' => $listing->brand->nama ?? '-',
            'model' => $listing->model,
            'prosesor' => $listing->prosesor,
            'ram_gb' => $listing->ram_gb,
            'penyimpanan' => $listing->penyimpanan,
            'gpu_dedicated' => (bool) $listing->gpu_dedicated,
            'tipe_2in1' => (bool) $listing->tipe_2in1,
            'berat_kg' => $listing->berat_kg,
            'harga' => $listing->harga,
            'harga_formatted' => 'Rp'.number_format($listing->harga, 0, ',', '.'),
            'kondisi' => $listing->kondisi,
            'deskripsi' => $listing->deskripsi,
            'no_wa' => $listing->no_wa,
            'status' => $listing->status,
            'inquiries_count' => (int) ($listing->inquiries_count ?? 0),
            'sold_at' => $listing->sold_at?->toISOString(),
            'created_at' => $listing->created_at?->toISOString(),
            'photos' => $listing->photos
                ->map(function (ListingPhoto $p): ?array {
                    $url = $p->publicUrl();
                    if ($url === null) {
                        return null;
                    }

                    return [
                        'id' => $p->id,
                        'url' => $url,
                    ];
                })
                ->filter()
                ->values(),
        ];
    }
}
