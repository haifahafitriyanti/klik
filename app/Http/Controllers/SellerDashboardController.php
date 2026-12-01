<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReplaceLaptopRequest;
use App\Http\Requests\UpdateListingRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Lapak;
use App\Models\Listing;
use App\Models\ListingPhoto;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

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
     * Edit listing milik sendiri (FR-32).
     */
    public function updateListing(UpdateListingRequest $request, Listing $listing): RedirectResponse
    {
        $validated = $request->validated();

        $listing->update([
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
            'terakhir_dikonfirmasi' => Carbon::now(),
        ]);

        // Simpan foto tambahan baru jika diunggah
        if ($request->hasFile('photos')) {
            /** @var list<UploadedFile> $photos */
            $photos = $request->file('photos');
            foreach ($photos as $photo) {
                $path = $photo->store("listing_photos/{$listing->id}", 'public');
                ListingPhoto::create([
                    'listing_id' => $listing->id,
                    'path' => $path,
                ]);
            }
        }

        return redirect()->back()->with('success', 'Spesifikasi listing laptop berhasil diperbarui.');
    }

    /**
     * Tandai listing sebagai terjual (FR-33).
     * Status listing aktif -> terjual, sold_at tercatat, dan otomatis hilang dari katalog.
     */
    public function markAsSold(Request $request, Listing $listing): RedirectResponse
    {
        // Otorisasi melalui ListingPolicy::markAsSold
        Gate::authorize('markAsSold', $listing);

        $listing->update([
            'status' => 'terjual',
            'sold_at' => Carbon::now(),
        ]);

        return redirect()->back()->with('success', 'Listing berhasil ditandai terjual! Anda sekarang dapat memasang laptop lain di lapak ini.');
    }

    /**
     * Ganti laptop baru pada lapak aktif setelah laptop sebelumnya terjual (FR-38, T-26, T-27, T-28).
     * Berjalan di dalam DB::transaction dengan lockForUpdate pada baris lapak.
     */
    public function replaceLaptop(ReplaceLaptopRequest $request, Listing $listing): RedirectResponse
    {
        $validated = $request->validated();
        $lapak = $listing->lapak;

        if (! $lapak) {
            abort(404, 'Lapak tidak ditemukan.');
        }

        try {
            DB::transaction(function () use ($lapak, $validated, $request) {
                /** @var Lapak|null $lockedLapak */
                $lockedLapak = Lapak::where('id', $lapak->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedLapak) {
                    throw new \RuntimeException('Lapak tidak ditemukan.');
                }

                // Validasi ulang kondisi lapak dalam kunci transaksi
                if ($lockedLapak->status !== 'aktif' || $lockedLapak->expires_at->isPast()) {
                    throw new \DomainException('Lapak sudah tidak aktif atau masa sewanya telah berakhir.');
                }

                // Pastikan tidak ada listing yang masih aktif di lapak ini (T-26)
                $hasActiveListing = Listing::where('lapak_id', $lockedLapak->id)
                    ->where('status', 'aktif')
                    ->exists();

                if ($hasActiveListing) {
                    throw new \DomainException('Lapak ini masih memiliki listing aktif. Hanya satu laptop yang boleh aktif bersamaan.');
                }

                $now = Carbon::now();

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
                        ListingPhoto::create([
                            'listing_id' => $newListing->id,
                            'path' => $path,
                        ]);
                    }
                }
            });
        } catch (\DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        } catch (QueryException $e) {
            // Tangkap pelanggaran UNIQUE active_lapak_id (FR-34)
            return redirect()->back()->with('error', 'Gagal memasang laptop: Terjadi konflik listing aktif pada lapak ini.');
        }

        return redirect()->back()->with('success', 'Laptop pengganti berhasil dipasang dan langsung aktif di katalog.');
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
