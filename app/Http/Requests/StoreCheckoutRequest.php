<?php

namespace App\Http\Requests;

use App\Models\Plan;
use App\Services\AppealConfigService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreCheckoutRequest extends FormRequest
{
    /**
     * Tentukan apakah pengguna diotorisasi untuk mengajukan request ini.
     * Hanya pengguna login yang telah disetujui yang dapat checkout (FR-10, FR-20).
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->isAdmin() || $user->isApproved());
    }

    /**
     * Aturan validasi server untuk checkout paket dan form listing (FR-30, FR-27, FR-20).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Pilihan Paket (hanya paket aktif yang boleh dipilih, FR-20 & FR-63)
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')->where('is_active', true)],
            'custom_weeks' => ['nullable', 'integer', 'min:1', 'max:52'],

            // Spesifikasi Laptop (FR-30)
            'judul' => ['required', 'string', 'min:5', 'max:150'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'brand_id' => ['required', 'integer', 'exists:brands,id'],
            'model' => ['required', 'string', 'max:100'],
            'prosesor' => ['required', 'string', 'max:100'],
            'ram_gb' => ['required', 'integer', 'min:1', 'max:128'],
            'penyimpanan' => ['required', 'string', 'max:50'],
            'gpu_dedicated' => ['required', 'boolean'],
            'tipe_2in1' => ['required', 'boolean'],
            'berat_kg' => ['nullable', 'numeric', 'min:0.1', 'max:9.99'],
            'kondisi' => ['required', 'string', 'max:50'],
            'harga' => ['required', 'integer', 'min:100000', 'max:100000000'],
            'deskripsi' => ['required', 'string', 'min:10', 'max:3000'],
            'no_wa' => ['required', 'string', 'regex:/^(\+62|62|0)8[1-9][0-9]{6,11}$/'],

            // Foto Laptop (Maksimal 5 foto, ukuran maksimal 2MB per foto)
            'photos' => ['required', 'array', 'min:1', 'max:5'],
            'photos.*' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048'],

            // Checkbox Syarat & Ketentuan Wajib (FR-27) + verifikasi versi T&C aktif (anti tab lama / manipulasi)
            'syarat_ketentuan' => ['accepted'],
            'tc_version' => ['required', 'string', Rule::in([AppealConfigService::CURRENT_TC_VERSION])],
        ];
    }

    /**
     * Validasi lanjutan setelah aturan dasar terpenuhi.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($this->filled('plan_id')) {
                    $plan = Plan::query()
                        ->where('id', $this->input('plan_id'))
                        ->where('is_active', true)
                        ->first();
                    if ($plan instanceof Plan && $plan->is_custom) {
                        $weeks = $this->input('custom_weeks');
                        if ($weeks === null || ! is_numeric($weeks) || (int) $weeks < 1 || (int) $weeks > 52) {
                            $validator->errors()->add('custom_weeks', 'Paket custom membutuhkan durasi antara 1 sampai 52 minggu.');
                        }
                    }
                }
            },
        ];
    }

    /**
     * Pesan kustom dalam Bahasa Indonesia yang informatif dan ramah pengguna.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'plan_id.required' => 'Pilih paket sewa lapak yang diinginkan.',
            'plan_id.exists' => 'Paket sewa lapak yang dipilih tidak ditemukan atau sudah tidak aktif.',
            'custom_weeks.min' => 'Durasi paket custom minimal 1 minggu.',
            'custom_weeks.max' => 'Durasi paket custom maksimal 52 minggu.',
            'judul.required' => 'Judul listing laptop wajib diisi.',
            'category_id.required' => 'Pilih kategori laptop yang sesuai.',
            'brand_id.required' => 'Pilih merek laptop.',
            'model.required' => 'Model/tipe laptop wajib diisi.',
            'prosesor.required' => 'Spesifikasi prosesor wajib diisi.',
            'ram_gb.required' => 'Kapasitas RAM wajib diisi.',
            'penyimpanan.required' => 'Kapasitas penyimpanan wajib diisi.',
            'kondisi.required' => 'Kondisi fisik laptop wajib diisi.',
            'harga.required' => 'Harga jual laptop wajib diisi.',
            'harga.min' => 'Harga jual laptop minimal Rp100.000.',
            'deskripsi.required' => 'Deskripsi kelengkapan dan kondisi laptop wajib diisi.',
            'no_wa.required' => 'Nomor WhatsApp penjual wajib diisi.',
            'no_wa.regex' => 'Format nomor WhatsApp tidak valid (contoh: 081234567890).',
            'photos.required' => 'Minimal unggah 1 foto fisik laptop.',
            'photos.min' => 'Minimal unggah 1 foto fisik laptop.',
            'photos.max' => 'Maksimal unggah 5 foto fisik laptop.',
            'photos.*.image' => 'Berkas yang diunggah harus berupa gambar.',
            'photos.*.mimes' => 'Format foto hanya boleh JPG, JPEG, PNG, atau WebP.',
            'photos.*.max' => 'Ukuran berkas foto maksimal 2MB per gambar.',
            'syarat_ketentuan.accepted' => 'Anda wajib menyetujui Syarat dan Ketentuan sewa lapak sebelum melanjutkan.',
        ];
    }
}
