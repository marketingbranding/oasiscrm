<?php

namespace App\Http\Requests\Crm;

use App\Services\AnnouncementService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveAnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperadmin() === true
            && $this->user()?->hasPermission('announcements.manage') === true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:5000'],
            'target_roles' => ['required_if:mode,send,save,reshow', 'array', 'min:1'],
            'target_roles.*' => ['string', Rule::in(array_keys(AnnouncementService::TARGET_ROLES))],
            'mode' => ['nullable', Rule::in(['draft', 'send', 'save', 'reshow'])],
        ];
    }

    public function messages(): array
    {
        return [
            'target_roles.required_if' => 'Pilih minimal satu peran penerima.',
            'target_roles.min' => 'Pilih minimal satu peran penerima.',
        ];
    }
}
