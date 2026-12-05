<?php

namespace App\Http\Requests\Admin;

use App\Enums\ModerationReason;
use App\Models\Listing;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HideListingRequest extends FormRequest
{
    /**
     * Otorisasi mengikuti ListingPolicy::moderate (admin aktif, tidak ditangguhkan).
     */
    public function authorize(): bool
    {
        return $this->user()?->can('moderate', Listing::class) ?? false;
    }

    /**
     * Hanya kode alasan dan catatan yang diterima dari client (FR-50).
     * Aktor, status, waktu, dan label alasan selalu ditentukan oleh backend.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'kode_alasan' => ['required', 'string', Rule::enum(ModerationReason::class)],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'kode_alasan.required' => 'Alasan moderasi wajib dipilih.',
            'kode_alasan.string' => 'Alasan moderasi tidak valid.',
            'kode_alasan.enum' => 'Alasan moderasi yang dipilih tidak valid.',
            'catatan.string' => 'Catatan tambahan harus berupa teks.',
            'catatan.max' => 'Catatan tambahan maksimal 1.000 karakter.',
        ];
    }

    /**
     * Catatan yang hanya berisi spasi dianggap kosong.
     */
    protected function prepareForValidation(): void
    {
        $catatan = $this->input('catatan');

        if (is_string($catatan) && trim($catatan) === '') {
            $this->merge(['catatan' => null]);
        }
    }
}
