<?php

namespace App\Http\Requests;

use App\Models\Listing;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ReplaceLaptopRequest extends FormRequest
{
    /**
     * Tentukan apakah pengguna diotorisasi untuk request ini.
     * Menggunakan ListingPolicy replaceLaptop (FR-38).
     */
    public function authorize(): bool
    {
        /** @var Listing|null $listing */
        $listing = $this->route('listing');

        return $listing !== null && $this->user()?->can('replaceLaptop', $listing);
    }

    /**
     * Aturan validasi pengisian laptop pengganti (FR-38, FR-30).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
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
            'photos' => ['required', 'array', 'min:1', 'max:5'],
            'photos.*' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
        ];
    }
}
