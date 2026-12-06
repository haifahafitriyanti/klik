<?php

namespace App\Http\Requests;

use App\Enums\ReportReason;
use App\Models\Listing;
use App\Models\Report;
use App\Services\ListingReportService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreListingReportRequest extends FormRequest
{
    /**
     * Otorisasi awal mengikuti ListingPolicy::report (pembeli disetujui, aktif, bukan admin, bukan pemilik listing).
     */
    public function authorize(): bool
    {
        /** @var Listing|null $listing */
        $listing = $this->route('listing');

        return $listing instanceof Listing && ($this->user()?->can('report', $listing) ?? false);
    }

    /**
     * Hanya alasan resmi dan catatan opsional yang diterima dari client (PRD FR-44).
     * Identitas pelapor, target listing, dan status awal selalu ditetapkan oleh server.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'alasan' => ['required', 'string', Rule::enum(ReportReason::class)],
            'catatan' => ['nullable', 'string', 'max:'.Report::MAX_NOTE_LENGTH],
        ];
    }

    /**
     * Pemeriksaan awal duplikasi laporan aktif sebelum masuk transaksi mutasi.
     * Guard final tetap ditegakkan ulang dengan row lock & UNIQUE index di dalam transaksi.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var Listing|null $listing */
                $listing = $this->route('listing');
                $user = $this->user();

                if (! $listing instanceof Listing || $user === null) {
                    return;
                }

                $hasActiveReport = Report::query()
                    ->where('listing_id', $listing->id)
                    ->where('reporter_id', $user->id)
                    ->whereIn('status', Report::ACTIVE_STATUSES)
                    ->exists();

                if ($hasActiveReport) {
                    $validator->errors()->add('alasan', ListingReportService::DUPLICATE_ACTIVE_REPORT_MESSAGE);
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'alasan.required' => 'Alasan laporan wajib dipilih.',
            'alasan.string' => 'Alasan laporan tidak valid.',
            'alasan.enum' => 'Alasan laporan yang dipilih tidak valid.',
            'catatan.string' => 'Catatan laporan harus berupa teks.',
            'catatan.max' => 'Catatan laporan maksimal '.Report::MAX_NOTE_LENGTH.' karakter.',
        ];
    }

    /**
     * Catatan yang hanya berisi spasi dinormalisasi menjadi null.
     */
    protected function prepareForValidation(): void
    {
        $catatan = $this->input('catatan');

        if (is_string($catatan) && trim($catatan) === '') {
            $this->merge(['catatan' => null]);
        }
    }
}
