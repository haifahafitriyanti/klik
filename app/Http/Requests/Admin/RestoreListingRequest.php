<?php

namespace App\Http\Requests\Admin;

use App\Models\Listing;
use App\Models\ModerationAction;
use App\Services\ModerationService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RestoreListingRequest extends FormRequest
{
    /**
     * Otorisasi mengikuti ListingPolicy::moderate (admin aktif, tidak ditangguhkan).
     */
    public function authorize(): bool
    {
        return $this->user()?->can('moderate', Listing::class) ?? false;
    }

    /**
     * Hanya moderation_action_id (siklus moderasi yang dikonfirmasi admin) yang diterima dari client.
     * Aktor, status, waktu, dan perpanjangan masa sewa selalu ditentukan oleh backend.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'moderation_action_id' => ['required', 'integer', 'min:1', Rule::exists('moderation_actions', 'id')],
        ];
    }

    /**
     * Action harus milik listing pada route dan masih berada pada siklus moderasi terbuka.
     * Pemeriksaan final tetap dilakukan ulang oleh ModerationService di dalam transaksi.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('moderation_action_id')) {
                    return;
                }

                $listing = $this->route('listing');
                $listingId = $listing instanceof Listing ? $listing->id : (int) $listing;

                $action = ModerationAction::query()
                    ->select(['id', 'listing_id', 'status'])
                    ->find((int) $this->input('moderation_action_id'));

                if ($action === null || (int) $action->listing_id !== (int) $listingId) {
                    $validator->errors()->add('moderation_action_id', 'Tindakan moderasi tidak sesuai dengan listing ini.');

                    return;
                }

                if (! in_array($action->status, ModerationService::OPEN_ACTION_STATUSES, true)) {
                    $validator->errors()->add(
                        'moderation_action_id',
                        'Siklus moderasi ini sudah tidak aktif. Muat ulang halaman untuk melihat data terbaru.'
                    );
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
            'moderation_action_id.required' => 'Tindakan moderasi yang akan dipulihkan wajib dirujuk.',
            'moderation_action_id.integer' => 'Tindakan moderasi tidak valid.',
            'moderation_action_id.min' => 'Tindakan moderasi tidak valid.',
            'moderation_action_id.exists' => 'Tindakan moderasi tidak ditemukan.',
        ];
    }
}
