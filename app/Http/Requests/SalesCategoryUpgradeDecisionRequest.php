<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SalesCategoryUpgradeDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperadmin() === true
            && $this->user()->hasPermission('users.approve_sales');
    }

    public function rules(): array
    {
        return [
            'decision_token' => ['required', 'string', 'uuid'],
            'reason' => [$this->routeIs('admin-users.sales-proposals.category-upgrade.reject') ? 'required' : 'nullable', 'string', 'min:10', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan penolakan wajib diisi.',
            'reason.min' => 'Alasan penolakan minimal 10 karakter.',
        ];
    }
}
