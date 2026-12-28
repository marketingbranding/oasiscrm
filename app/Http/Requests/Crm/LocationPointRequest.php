<?php

namespace App\Http\Requests\Crm;

use Illuminate\Foundation\Http\FormRequest;

class LocationPointRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperadmin() === true
            && $this->user()?->hasPermission('system.settings_manage') === true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'radius_meter' => $this->input('radius_meter', 150),
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'location_input' => ['required', 'string', 'max:2048'],
            'radius_meter' => ['required', 'integer', 'min:30', 'max:1000'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', 'distinct', 'exists:branches,id'],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['integer', 'distinct', 'exists:lead_master,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'location_input.required' => 'Isi koordinat dengan format "lat, lng" atau tautan Google Maps.',
            'radius_meter.min' => 'Radius minimal 30 meter.',
            'radius_meter.max' => 'Radius maksimal 1.000 meter.',
        ];
    }
}
