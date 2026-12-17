<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCheckoutRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Transaction;
use App\Services\AppealConfigService;
use App\Services\MidtransService;
use App\Services\PaymentActivationService;
use App\Services\PlanPricingService;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RentalCheckoutController extends Controller
{
    public function __construct(
        protected PlanPricingService $pricingService,
        protected MidtransService $midtransService,
        protected PaymentActivationService $activationService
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

        $plan = Plan::query()
            ->where('id', $validated['plan_id'])
            ->where('is_active', true)
            ->first();

        if (! $plan instanceof Plan) {
            throw ValidationException::withMessages([
                'plan_id' => 'Paket sewa lapak yang dipilih tidak ditemukan atau sudah tidak aktif.',
            ]);
        }

        $weeks = $plan->is_custom ? (int) ($validated['custom_weeks'] ?? 4) : null;

        // Hitung ulang harga dan durasi di server; nilai apapun dari klien tidak dipercaya (FR-20, FR-24)
        $pricing = $this->pricingService->calculate($plan, $weeks);

        // Simpan foto fisik laptop sementara di private storage (FR-20, FR-20a)
        /** @var list<string> $temporaryPhotos */
        $temporaryPhotos = [];
        if ($request->hasFile('photos')) {
            /** @var list<UploadedFile> $photos */
            $photos = $request->file('photos');
            foreach ($photos as $photo) {
                // Simpan ke disk 'local' (storage/app/private/temp_listing_photos/{user_id})
                $path = $photo->store("temp_listing_photos/{$user->id}", 'local');
                if (is_string($path)) {
                    $temporaryPhotos[] = $path;
                }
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

        // Verifikasi ulang status aktif paket secara atomik sebelum membuat transaksi pending
        try {
            $transaction = DB::transaction(function () use ($plan, $user, $pricing, $formPayload, $expiryMinutes): Transaction {
                $activePlan = Plan::query()
                    ->where('id', $plan->id)
                    ->where('is_active', true)
                    ->sharedLock()
                    ->first();

                if (! $activePlan instanceof Plan) {
                    throw ValidationException::withMessages([
                        'plan_id' => 'Paket sewa lapak yang dipilih tidak ditemukan atau sudah tidak aktif.',
                    ]);
                }

                // Buat baris transactions berstatus pending (JANGAN buat lapak/listing permanen di sini)
                return Transaction::create([
                    'user_id' => $user->id,
                    'plan_id' => $activePlan->id,
                    'lapak_id' => null,
                    'order_id' => $this->pricingService->generateOrderId(),
                    'jumlah' => $pricing['jumlah'],
                    'durasi_hari' => $pricing['durasi_hari'],
                    'status' => 'pending',
                    'form_payload' => $formPayload,
                    'expires_at' => now()->addMinutes($expiryMinutes),
                    'tc_accepted_at' => now(),
                    'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
                    'tc_version' => AppealConfigService::CURRENT_TC_VERSION,
                    'perlu_tinjauan' => false,
                ]);
            });
        } catch (ValidationException $e) {
            foreach ($temporaryPhotos as $tempPath) {
                Storage::disk('local')->delete($tempPath);
            }

            throw $e;
        }

        return redirect()->route('rental.transaction.show', [
            'order_id' => $transaction->order_id,
        ])->with('success', 'Checkout berhasil dibuat. Silakan selesaikan pembayaran sewa lapak.');
    }

    /**
     * Tampilkan detail transaksi pembayaran yang sedang pending (FR-20, FR-21, FR-28).
     * Server key tidak pernah diteruskan ke props Inertia; hanya client key dan snap token publik.
     */
    public function show(Request $request, string $order_id): Response
    {
        $user = $request->user();

        $transaction = Transaction::with(['plan', 'user'])
            ->where('order_id', $order_id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $snapToken = null;

        // Cek rekonsiliasi gateway & generate Snap Token jika transaksi masih berstatus pending
        if ($transaction->status === 'pending') {
            // Periksa status terkini ke gateway Midtrans (penting saat pengujian di localhost tanpa webhook publik)
            $gatewayData = $this->midtransService->getTransactionStatus($transaction->order_id);
            $gatewayStatus = $gatewayData ? (string) ($gatewayData->transaction_status ?? '') : '';
            $fraudStatus = $gatewayData ? (string) ($gatewayData->fraud_status ?? 'accept') : 'accept';
            $gatewayGrossAmount = $gatewayData && isset($gatewayData->gross_amount)
                ? (int) round((float) $gatewayData->gross_amount)
                : null;
            $isAmountValid = $gatewayGrossAmount === null || $gatewayGrossAmount === (int) $transaction->jumlah;

            if ($gatewayData && ! $isAmountValid) {
                Log::warning('Rekonsiliasi halaman transaksi ditolak: gross_amount tidak sesuai.', [
                    'order_id' => $transaction->order_id,
                    'gateway_gross_amount' => $gatewayData->gross_amount ?? null,
                    'local_jumlah' => $transaction->jumlah,
                ]);
            }

            if (
                $gatewayData
                && in_array($gatewayStatus, ['settlement', 'capture'], true)
                && $fraudStatus === 'accept'
                && $isAmountValid
            ) {
                $paymentType = (string) ($gatewayData->payment_type ?? 'qris');
                $this->activationService->activate($transaction, $paymentType, $gatewayStatus);
                $transaction->refresh();
            } elseif (! $transaction->expires_at->isPast()) {
                $payload = $transaction->form_payload ?? [];
                if (! empty($payload['snap_token'])) {
                    $snapToken = (string) $payload['snap_token'];
                } else {
                    try {
                        $snapToken = $this->midtransService->createSnapToken($transaction);
                        $payload['snap_token'] = $snapToken;
                        $transaction->update(['form_payload' => $payload]);
                    } catch (Exception $e) {
                        Log::warning('Gagal menghasilkan Snap Token Midtrans: '.$e->getMessage());
                    }
                }
            }
        }

        return Inertia::render('Rental/Transaction', [
            'transaction' => [
                'id' => $transaction->id,
                'order_id' => $transaction->order_id,
                'status' => $transaction->status,
                'gateway_status' => $transaction->gateway_status,
                'jumlah' => $transaction->jumlah,
                'jumlah_formatted' => 'Rp'.number_format($transaction->jumlah, 0, ',', '.'),
                'durasi_hari' => $transaction->durasi_hari,
                'expires_at' => $transaction->expires_at->toIso8601String(),
                'tc_accepted_at' => $transaction->tc_accepted_at->toIso8601String(),
                'created_at' => $transaction->created_at?->toIso8601String(),
                'paid_at' => $transaction->paid_at?->toIso8601String(),
                'payment_type' => $transaction->payment_type,
                'plan' => [
                    'id' => $transaction->plan->id,
                    'nama' => $transaction->plan->nama,
                    'is_custom' => $transaction->plan->is_custom,
                ],
                'form_payload' => $transaction->form_payload,
            ],
            // Keamanan: Hanya Client Key dan Snap Token yang dikirim ke frontend
            'snapToken' => $snapToken,
            'snapJsUrl' => $this->midtransService->getSnapJsUrl(),
            'clientKey' => $this->midtransService->getClientKey(),
            'paymentMode' => config('midtrans.payment_mode', 'midtrans'),
            'isProduction' => app()->environment('production'),
        ]);
    }

    /**
     * Simulasi pembayaran lokal untuk cadangan demo (FR-28).
     * Memakai jalur aktivasi yang sama dengan webhook dan tidak aktif di environment production.
     */
    public function simulatePayment(Request $request, string $order_id): RedirectResponse
    {
        if (app()->environment('production')) {
            abort(403, 'Mode simulasi pembayaran dinonaktifkan di environment production.');
        }

        if (config('midtrans.payment_mode') !== 'simulasi') {
            abort(403, 'Mode pembayaran simulasi tidak aktif.');
        }

        $user = $request->user();

        $transaction = Transaction::where('order_id', $order_id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $activated = $this->activationService->activate($transaction, 'simulasi_qris', 'settlement');

        if (! $activated) {
            return redirect()->back()->with('warning', 'Transaksi sudah terkonfirmasi atau tidak dapat diaktivasi.');
        }

        return redirect()->back()->with('success', 'Simulasi pembayaran QRIS berhasil. Transaksi kini berstatus Paid.');
    }

    /**
     * Batalkan transaksi pending milik pengguna (FR-20, FR-20a, FR-20b).
     * Mencoba membatalkan ke Midtrans bila didukung tanpa mengasumsikan gateway otomatis batal.
     */
    public function cancel(Request $request, string $order_id): RedirectResponse
    {
        $user = $request->user();

        $transaction = Transaction::where('order_id', $order_id)->firstOrFail();

        if ((int) $transaction->user_id !== (int) $user->id) {
            abort(403, 'Anda tidak berwenang membatalkan transaksi milik pengguna lain.');
        }

        $result = $this->activationService->cancel($transaction, $this->midtransService);

        if (! $result['cancelled']) {
            return redirect()->route('rental.transaction.show', ['order_id' => $transaction->order_id])
                ->with('warning', 'Transaksi sudah dibayar dan tidak dapat dibatalkan.');
        }

        $message = $result['gateway_cancelled']
            ? 'Checkout berhasil dibatalkan. Silakan buat checkout baru apabila ingin melanjutkan.'
            : 'Alur checkout dibatalkan secara lokal. Jika pembayaran terlanjur masuk di gateway, transaksi akan ditandai untuk tinjauan admin.';

        return redirect()->route('rental.transaction.show', ['order_id' => $transaction->order_id])
            ->with('warning', $message);
    }
}
