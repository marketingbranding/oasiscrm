<?php

namespace App\Http\Requests\Crm;

use App\Models\ContentItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DeleteSalesAgendaPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('deleteSalesAgendaPlan', $this->route('agenda')) === true;
    }

    public function rules(): array
    {
        return [
            'expected_updated_at' => ['required', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:500', 'min:10'],
        ];
    }

    /**
     * Get custom validation messages for cancellation reasons.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.min' => 'Alasan pembatalan minimal 10 karakter.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $agenda = $this->route('agenda');

            if (! $agenda instanceof ContentItem || ! $this->requiresCancellationReason($agenda)) {
                return;
            }

            if (blank($this->input('reason'))) {
                $validator->errors()->add('reason', 'Alasan pembatalan wajib diisi.');
            }
        });
    }

    private function requiresCancellationReason(ContentItem $agenda): bool
    {
        return $agenda->status === 'done'
            || filled($agenda->activity_result)
            || $agenda->hasActiveEvidence();
    }
}
