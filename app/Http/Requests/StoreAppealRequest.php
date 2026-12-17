<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Services\AppealService;
use Illuminate\Foundation\Http\FormRequest;

class StoreAppealRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user instanceof User
            && $user->isApproved()
            && ! $user->isSuspended();
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'moderation_action_id' => ['required', 'integer', 'min:1'],
            'alasan' => [
                'required',
                'string',
                'min:'.AppealService::MIN_REASON_LENGTH,
                'max:'.AppealService::MAX_REASON_LENGTH,
            ],
            'bukti' => [
                'nullable',
                'file',
                'mimetypes:image/jpeg,image/png,image/webp,application/pdf',
                'mimes:jpg,jpeg,png,webp,pdf',
                'max:5120',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'moderation_action_id.required' => 'ID tindakan moderasi wajib disertakan.',
            'alasan.required' => 'Alasan pengajuan banding wajib diisi.',
            'alasan.min' => 'Alasan pengajuan banding minimal '.AppealService::MIN_REASON_LENGTH.' karakter.',
            'alasan.max' => 'Alasan pengajuan banding maksimal '.AppealService::MAX_REASON_LENGTH.' karakter.',
            'bukti.mimetypes' => 'Bukti banding harus berupa file JPG, PNG, WebP, atau PDF.',
            'bukti.mimes' => 'Bukti banding harus berekstensi JPG, PNG, WebP, atau PDF.',
            'bukti.max' => 'Ukuran file bukti banding maksimal 5 MB.',
        ];
    }
}
