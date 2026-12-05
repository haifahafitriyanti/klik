<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Transaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminManagementController extends Controller
{
    /**
     * FR-64: Daftar Transaksi Admin.
     * Status, gateway_status, jumlah, waktu, perlu_tinjauan, review_reason; filter perlu_tinjauan.
     */
    public function transactions(Request $request): Response
    {
        $statusFilter = $request->query('status');
        $perluTinjauanFilter = $request->query('perlu_tinjauan');
        $search = trim((string) $request->query('search', ''));

        $query = Transaction::query()
            ->with(['user:id,name,nim,email', 'plan:id,nama'])
            ->latest('id');

        if ($statusFilter && in_array($statusFilter, ['pending', 'paid', 'expire', 'cancel', 'failed'], true)) {
            $query->where('status', $statusFilter);
        }

        if ($perluTinjauanFilter === 'ya') {
            $query->where('perlu_tinjauan', true);
        } elseif ($perluTinjauanFilter === 'tidak') {
            $query->where('perlu_tinjauan', false);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_id', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('nim', 'like', "%{$search}%");
                    });
            });
        }

        $transactions = $query->paginate(15)
            ->withQueryString()
            ->through(function (Transaction $t) {
                return [
                    'id' => $t->id,
                    'order_id' => $t->order_id,
                    'user_name' => $t->user->name ?? 'Mahasiswa',
                    'user_nim' => $t->user->nim ?? '-',
                    'plan_nama' => $t->plan->nama ?? 'Paket',
                    'jumlah' => $t->jumlah,
                    'jumlah_formatted' => 'Rp'.number_format($t->jumlah, 0, ',', '.'),
                    'durasi_hari' => $t->durasi_hari,
                    'status' => $t->status,
                    'gateway_status' => $t->gateway_status ?? '-',
                    'payment_type' => $t->payment_type ?? '-',
                    'perlu_tinjauan' => (bool) $t->perlu_tinjauan,
                    'review_reason' => $t->review_reason,
                    'created_at' => $t->created_at?->toISOString(),
                    'paid_at' => $t->paid_at?->toISOString(),
                ];
            });

        return Inertia::render('admin/Transactions', [
            'transactions' => $transactions,
            'filters' => [
                'status' => $statusFilter,
                'perlu_tinjauan' => $perluTinjauanFilter,
                'search' => $search,
            ],
            'stats' => [
                'total_perlu_tinjauan' => Transaction::where('perlu_tinjauan', true)->count(),
                'total_paid' => Transaction::where('status', 'paid')->count(),
                'total_pending' => Transaction::where('status', 'pending')->count(),
            ],
        ]);
    }

    /**
     * FR-63: Kelola Paket Sewa.
     * Tampilkan daftar paket.
     */
    public function plans(): Response
    {
        $plans = Plan::query()->orderBy('id')->get();

        return Inertia::render('admin/Plans', [
            'plans' => $plans,
        ]);
    }

    /**
     * FR-63: Perbarui data paket sewa.
     * Perubahan tidak boleh memengaruhi transaksi atau lapak lama.
     */
    public function updatePlan(Request $request, Plan $plan): RedirectResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:50'],
            'harga' => ['required', 'integer', 'min:0'],
            'durasi_hari' => ['required', 'integer', 'min:1'],
            'harga_per_minggu' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['required', 'boolean'],
        ]);

        $plan->update($validated);

        return redirect()->back()->with('success', "Paket {$plan->nama} berhasil diperbarui.");
    }

    /**
     * FR-65: Kelola Kategori dan Merek.
     */
    public function categoriesAndBrands(): Response
    {
        $categories = Category::query()
            ->withCount('listings')
            ->orderBy('prioritas')
            ->get();

        $brands = Brand::query()
            ->withCount('listings')
            ->orderBy('nama')
            ->get();

        return Inertia::render('admin/CategoriesBrands', [
            'categories' => $categories,
            'brands' => $brands,
        ]);
    }

    /**
     * FR-65: Simpan Kategori Baru.
     */
    public function storeCategory(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:50', 'unique:categories,nama'],
            'prioritas' => ['required', 'integer', 'min:1'],
            'kriteria' => ['nullable', 'string'],
        ]);

        Category::create($validated);

        return redirect()->back()->with('success', 'Kategori baru berhasil ditambahkan.');
    }

    /**
     * FR-65: Perbarui Kategori.
     */
    public function updateCategory(Request $request, Category $category): RedirectResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:50', 'unique:categories,nama,'.$category->id],
            'prioritas' => ['required', 'integer', 'min:1'],
            'kriteria' => ['nullable', 'string'],
        ]);

        $category->update($validated);

        return redirect()->back()->with('success', 'Kategori berhasil diperbarui.');
    }

    /**
     * FR-65: Hapus Kategori (Ditolak jika sudah dipakai listing).
     */
    public function destroyCategory(Category $category): RedirectResponse
    {
        if ($category->listings()->exists()) {
            return redirect()->back()->with('error', 'Kategori tidak dapat dihapus karena sedang digunakan oleh listing laptop.');
        }

        $category->delete();

        return redirect()->back()->with('success', 'Kategori berhasil dihapus.');
    }

    /**
     * FR-65: Simpan Merek Baru.
     */
    public function storeBrand(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:50', 'unique:brands,nama'],
        ]);

        Brand::create($validated);

        return redirect()->back()->with('success', 'Merek baru berhasil ditambahkan.');
    }

    /**
     * FR-65: Perbarui Merek.
     */
    public function updateBrand(Request $request, Brand $brand): RedirectResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:50', 'unique:brands,nama,'.$brand->id],
        ]);

        $brand->update($validated);

        return redirect()->back()->with('success', 'Merek berhasil diperbarui.');
    }

    /**
     * FR-65: Hapus Merek (Ditolak jika sudah dipakai listing).
     */
    public function destroyBrand(Brand $brand): RedirectResponse
    {
        if ($brand->listings()->exists()) {
            return redirect()->back()->with('error', 'Merek tidak dapat dihapus karena sedang digunakan oleh listing laptop.');
        }

        $brand->delete();

        return redirect()->back()->with('success', 'Merek berhasil dihapus.');
    }
}
