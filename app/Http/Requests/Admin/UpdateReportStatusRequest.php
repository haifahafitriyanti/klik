<?php

namespace App\Http\Requests\Admin;

use App\Models\Listing;
use App\Services\ListingReportService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateReportStatusRequest extends FormRequest
{
    /**
     * Otorisasi mengikuti ListingPolicy::moderate (hanya administrator aktif yang tidak ditangguhkan).
     */
    public function authorize(): bool
    {
        return $this->user()?->can('moderate', Listing::class) ?? false;
    }

    /**
     * Hanya status tujuan yang diterima dari client (siklus: menunggu -> ditinjau -> selesai).
     * Konten pelapor, identitas pelapor, dan target listing tidak boleh dimutasi.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in(ListingReportService::ALLOWED_ADMIN_TARGET_STATUSES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.required' => 'Status laporan wajib dipilih.',
            'status.string' => 'Status laporan tidak valid.',
            'status.in' => 'Status tujuan laporan tidak valid.',
        ];
    }
}
