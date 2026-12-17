<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Services\AppealDecisionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecideAppealRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user instanceof User
            && $user->isAdmin()
            && ! $user->isSuspended();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $isReject = $this->input('decision') === AppealDecisionService::DECISION_REJECT;

        return [
            'decision' => ['required', 'string', Rule::in(AppealDecisionService::ALLOWED_DECISIONS)],
            'moderation_action_id' => ['required', 'integer', 'min:1'],
            'catatan_admin' => $isReject
                ? ['required', 'string', 'min:'.AppealDecisionService::MIN_REJECTION_NOTE_LENGTH, 'max:'.AppealDecisionService::MAX_NOTE_LENGTH]
                : ['nullable', 'string', 'max:'.AppealDecisionService::MAX_NOTE_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'decision.required' => 'Keputusan banding wajib dipilih.',
            'decision.in' => 'Keputusan banding hanya boleh diterima atau ditolak.',
            'moderation_action_id.required' => 'ID tindakan moderasi wajib disertakan.',
            'catatan_admin.required' => 'Alasan penolakan banding wajib diisi.',
            'catatan_admin.min' => 'Alasan penolakan banding minimal '.AppealDecisionService::MIN_REJECTION_NOTE_LENGTH.' karakter.',
            'catatan_admin.max' => 'Catatan keputusan maksimal '.AppealDecisionService::MAX_NOTE_LENGTH.' karakter.',
        ];
    }
}
