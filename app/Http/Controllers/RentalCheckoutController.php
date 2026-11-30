<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCheckoutRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Transaction;
use App\Services\PlanPricingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class RentalCheckoutController extends Controller
{
    public function __construct(
        protected PlanPricingService $pricingService
    ) {}

    /**
     * Tampilkan formulir sewa lapak dan spesifikasi listing laptop (FR-12, FR-30).
     */
    public function create(Request $request): Response
    {
        $plans = Plan::where('is_active', true)->get();
        $categories = Category::orderBy('prioritas')->get(['id', 'nama', 'prioritas', 'kriteria']);
        $brands = Brand::orderBy('nama')->get(['id', 'nama']);

        $firstPlan = $plans->first();
        $selectedPlanId = (int) $request->query('plan_id', $firstPlan instanceof Plan ? $firstPlan->id : 1);
        $initialWeeks = (int) $request->query('minggu', 4);
        if ($initialWeeks < 1 || $initialWeeks > 52) {
            $initialWeeks = 4;
        }

        return Inertia::render('Rental/Checkout', [
            'plans' => $plans,
            'categories' => $categories,
            'brands' => $brands,
            'selectedPlanId' => $selectedPlanId,
            'initialWeeks' => $initialWeeks,
        ]);
    }

    /**
     * Proses checkout: validasi server, kalkulasi ulang tarif, simpan foto sementara,
     * dan buat baris transaksi 'pending' tanpa membuat lapak atau listing (FR-20, FR-23, FR-27).
     */
    public function store(StoreCheckoutRequest $request): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        /** @var Plan $plan */
        $plan = Plan::query()->where('id', $validated['plan_id'])->firstOrFail();
        $weeks = $plan->is_custom ? (int) ($validated['custom_weeks'] ?? 4) : null;

        // Hitung ulang harga dan durasi di server; nilai apapun dari klien tidak dipercaya (FR-20, FR-24)
        $pricing = $this->pricingService->calculate($plan, $weeks);

        // Simpan foto fisik laptop sementara di private storage (FR-20, FR-20a)
        $temporaryPhotos = [];
        if ($request->hasFile('photos')) {
            /** @var list<UploadedFile> $photos */
            $photos = $request->file('photos');
            foreach ($photos as $photo) {
                // Simpan ke disk 'local' (storage/app/private/temp_listing_photos/{user_id})
                $path = $photo->store("temp_listing_photos/{$user->id}", 'local');
                $temporaryPhotos[] = $path;
            }
        }

        // Susun payload form untuk disimpan ke transactions.form_payload
        $formPayload = [
            'judul' => $validated['judul'],
            'category_id' => (int) $validated['category_id'],
            'brand_id' => (int) $validated['brand_id'],
            'model' => $validated['model'],
            'prosesor' => $validated['prosesor'],
            'ram_gb' => (int) $validated['ram_gb'],
            'penyimpanan' => $validated['penyimpanan'],
            'gpu_dedicated' => (bool) $validated['gpu_dedicated'],
            'tipe_2in1' => (bool) $validated['tipe_2in1'],
            'berat_kg' => isset($validated['berat_kg']) && $validated['berat_kg'] !== '' ? (float) $validated['berat_kg'] : null,
            'kondisi' => $validated['kondisi'],
            'harga' => (int) $validated['harga'],
            'deskripsi' => $validated['deskripsi'],
            'no_wa' => $validated['no_wa'],
            'temporary_photos' => $temporaryPhotos,
            'selected_weeks' => $weeks,
        ];

        $expiryMinutes = config('klik.transaction_expiry_minutes', 30);

        // Buat baris transactions berstatus pending (JANGAN buat lapak/listing permanen di sini)
        $transaction = Transaction::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'lapak_id' => null,
            'order_id' => $this->pricingService->generateOrderId(),
            'jumlah' => $pricing['jumlah'],
            'durasi_hari' => $pricing['durasi_hari'],
            'status' => 'pending',
            'form_payload' => $formPayload,
            'expires_at' => now()->addMinutes($expiryMinutes),
            'tc_accepted_at' => now(),
            'perlu_tinjauan' => false,
        ]);

        return redirect()->route('rental.transaction.show', [
            'order_id' => $transaction->order_id,
        ])->with('success', 'Checkout berhasil dibuat. Silakan selesaikan pembayaran sewa lapak.');
    }

    /**
     * Tampilkan detail transaksi pembayaran yang sedang pending (FR-20).
     */
    public function show(Request $request, string $order_id): Response
    {
        $user = $request->user();

        $transaction = Transaction::with(['plan'])
            ->where('order_id', $order_id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        return Inertia::render('Rental/Transaction', [
            'transaction' => [
                'id' => $transaction->id,
                'order_id' => $transaction->order_id,
                'status' => $transaction->status,
                'jumlah' => $transaction->jumlah,
                'jumlah_formatted' => 'Rp'.number_format($transaction->jumlah, 0, ',', '.'),
                'durasi_hari' => $transaction->durasi_hari,
                'expires_at' => $transaction->expires_at->toIso8601String(),
                'tc_accepted_at' => $transaction->tc_accepted_at->toIso8601String(),
                'created_at' => $transaction->created_at?->toIso8601String(),
                'plan' => [
                    'id' => $transaction->plan->id,
                    'nama' => $transaction->plan->nama,
                    'is_custom' => $transaction->plan->is_custom,
                ],
                'form_payload' => $transaction->form_payload,
            ],
        ]);
    }
}
