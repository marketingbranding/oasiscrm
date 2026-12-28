<?php

namespace App\Http\Requests;

use App\Enums\SalesCategory;
use App\Models\SalesCategoryUpgradeProposal;
use App\Models\User;
use App\Services\WorkspaceAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SalesCategoryUpgradeProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdminCabang() === true
            && $this->user()->hasPermission('users.propose_sales');
    }

    public function rules(): array
    {
        return [
            'sales_user_id' => ['required', 'integer', Rule::exists(User::class, 'id')],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['sales_user_id', 'effective_date'])) {
                return;
            }

            $sales = User::query()->with(['role', 'branch'])->find((int) $this->input('sales_user_id'));
            if ($sales === null || ! $sales->isAccountActive() || ! $sales->is_active || ! $sales->isSales()) {
                $validator->errors()->add('sales_user_id', 'Pilih Sales aktif yang masih berstatus OJT.');

                return;
            }

            if ($sales->sales_category !== SalesCategory::Ojt) {
                $validator->errors()->add('sales_user_id', 'Perubahan status hanya dapat diajukan dari OJT ke Inhouse.');
            }

            if (! in_array((int) $sales->branch_id, app(WorkspaceAccessService::class)->accessibleBranchIds($this->user()), true)) {
                $validator->errors()->add('sales_user_id', 'Sales harus berada pada cabang yang menjadi lingkup Anda.');
            }

            if (SalesCategoryUpgradeProposal::query()
                ->where('sales_user_id', $sales->id)
                ->where('status', SalesCategoryUpgradeProposal::STATUS_PENDING)
                ->exists()) {
                $validator->errors()->add('sales_user_id', 'Sales tersebut sudah memiliki pengajuan perubahan status yang masih menunggu.');
            }

            $effectiveDate = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->input('effective_date'), 'Asia/Jakarta');
            if ($effectiveDate === false || $effectiveDate->isAfter(CarbonImmutable::today('Asia/Jakarta'))) {
                $validator->errors()->add('effective_date', 'Tanggal mulai Inhouse tidak boleh lebih dari hari ini (Asia/Jakarta).');
            }
        }];
    }
}
