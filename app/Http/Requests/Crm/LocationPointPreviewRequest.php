<?php

namespace App\Http\Requests\Crm;

use Illuminate\Foundation\Http\FormRequest;

class LocationPointPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperadmin() === true
            && $this->user()?->hasPermission('system.settings_manage') === true;
    }

    public function rules(): array
    {
        return [
            'location_input' => ['required', 'string', 'max:2048'],
            'location_point_id' => ['nullable', 'integer', 'exists:location_points,id'],
        ];
    }
}
