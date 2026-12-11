<?php

namespace App\Http\Requests\Crm;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class SalesFeeReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && ($user->isAdminCabang() || $user->isSuperadmin())
            && $user->hasPermission('sales_pocketbook.export')
            && $user->hasScopedPermission('sales_pocketbook', 'export');
    }

    protected function prepareForValidation(): void
    {
        $timezone = 'Asia/Jakarta';
        $today = CarbonImmutable::now($timezone);
        $previousWeek = $today->subWeek();

        $period = $this->input('period');
        [$dateFrom, $dateTo] = match ($period) {
            'current_week' => [$today->startOfWeek(CarbonImmutable::MONDAY), $today->endOfWeek(CarbonImmutable::SUNDAY)],
            'current_month' => [$today->startOfMonth(), $today->endOfMonth()],
            default => [$previousWeek->startOfWeek(CarbonImmutable::MONDAY), $previousWeek->endOfWeek(CarbonImmutable::SUNDAY)],
        };

        $this->merge([
            'date_from' => $this->input('date_from', $dateFrom->toDateString()),
            'date_to' => $this->input('date_to', $dateTo->toDateString()),
        ]);
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'project_id' => ['nullable', 'integer', 'exists:lead_master,id'],
            'coordinator_id' => ['nullable', 'integer', 'exists:users,id'],
            'sales_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ];
    }
}
