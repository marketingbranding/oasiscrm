<?php

namespace App\Http\Requests;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\UserAdministrationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AdminUserUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('admin_user')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['email' => mb_strtolower(trim((string) $this->email))]);
    }

    public function rules(): array
    {
        $target = $this->route('admin_user');
        $role = Role::query()->find($this->input('role_id'));
        $requiresStaffType = $role?->slug === 'staff';

        return [
            'expected_updated_at' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')->ignore($target)],
            'phone' => ['nullable', 'string', 'max:20'],
            'role_id' => ['required', Rule::exists(Role::class, 'id')->where('is_active', true)],
            'staff_type' => [$requiresStaffType ? 'required' : 'nullable', 'string', 'max:50'],
            'scope_level' => ['nullable', Rule::in(['pusat', 'cabang', 'tim', 'khusus'])],
            'sales_category' => ['nullable', Rule::enum(SalesCategory::class)],
            'branch_id' => ['required', Rule::exists(Branch::class, 'id')->where('is_active', true)],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', 'distinct', Rule::exists(Branch::class, 'id')->where('is_active', true)],
            'primary_project_id' => ['nullable', 'integer', Rule::exists(LeadMaster::class, 'id')->where('is_active', true)],
            'assigned_project_ids' => ['nullable', 'array'],
            'assigned_project_ids.*' => ['integer', 'distinct', Rule::exists(LeadMaster::class, 'id')->where('is_active', true)],
            'supervisor_user_id' => ['nullable', 'integer', Rule::exists(User::class, 'id')],
            'coordinator_user_id' => ['nullable', 'integer', Rule::exists(User::class, 'id')],
            'coordinator_sales_ids' => ['nullable', 'array'],
            'coordinator_sales_ids.*' => ['integer', 'distinct', Rule::exists(User::class, 'id')],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $role = Role::find($this->input('role_id'));
            if ($role !== null) {
                foreach (app(UserAdministrationService::class)->validateRoleAttributes(
                    $role,
                    $this->input('staff_type'),
                    $this->input('scope_level'),
                    in_array(Role::query()->whereKey($this->route('admin_user')?->role_id)->value('slug'), ['admin', 'sas', 'sam'], true),
                ) as $field => $message) {
                    $validator->errors()->add($field, $message);
                }
            }

            $target = $this->route('admin_user');
            $targetIsAlreadySales = $target?->hasPrimaryRole('sales') ?? false;
            if ($role?->slug !== 'sales' && $this->filled('coordinator_user_id')) {
                $validator->errors()->add('coordinator_user_id', 'Koordinator Tim hanya dapat dipilih untuk Sales.');
            }
            if ($role?->slug === 'sales' && ($this->has('coordinator_user_id') || $this->has('supervisor_user_id') || ! $targetIsAlreadySales)) {
                $coordinatorSelected = filled($this->input('coordinator_user_id'));
                $supervisorSelected = filled($this->input('supervisor_user_id'));
                $existingCoordinator = $target?->currentSalesCoordinators()->first();
                $branchUnchanged = (int) $this->input('branch_id') === (int) ($target?->branch_id ?? 0);
                $coordinatorUnchanged = $coordinatorSelected
                    && $branchUnchanged
                    && $existingCoordinator !== null
                    && (int) $this->input('coordinator_user_id') === (int) $existingCoordinator->id;
                $coordinator = $coordinatorUnchanged ? $existingCoordinator : $this->validCoordinator();
                $supervisor = $supervisorSelected ? $this->validDirectSupervisor() : null;
                $effectiveCoordinator = $coordinatorSelected ? $coordinator : ($this->has('coordinator_user_id') ? null : $existingCoordinator);
                $effectiveSupervisor = $supervisorSelected ? $supervisor : ($this->has('supervisor_user_id') ? null : $target?->supervisor);

                if ($coordinatorSelected && $coordinator === null) {
                    $validator->errors()->add('coordinator_user_id', $branchUnchanged
                        ? 'Koordinator Tim yang dipilih tidak aktif atau tidak dapat diakses.'
                        : 'Cabang berubah. Pilih Koordinator Tim di cabang baru atau Atasan Langsung.');
                } elseif ($supervisorSelected && $supervisor === null) {
                    $validator->errors()->add('supervisor_user_id', 'Atasan Langsung yang dipilih tidak aktif, tidak dapat diakses, atau bukan Supervisor, BM, atau Manager pada cabang yang sama.');
                } elseif ($effectiveCoordinator === null && $effectiveSupervisor === null) {
                    $validator->errors()->add('coordinator_user_id', 'Sales harus memiliki Koordinator Tim atau Atasan Langsung Supervisor/BM/Manager pada cabang yang sama.');
                }
            }

            if ($validator->errors()->has('coordinator_sales_ids')) {
                return;
            }

            $target = $this->route('admin_user');
            $role = Role::find($this->input('role_id'));
            $ids = collect($this->input('coordinator_sales_ids', []))->map(fn ($id) => (int) $id)->unique();
            if ($ids->isNotEmpty() && $role?->slug !== 'sales_coordinator') {
                $validator->errors()->add('coordinator_sales_ids', 'Tim Sales hanya dapat dipilih untuk Koordinator Sales.');

                return;
            }

            if ($role?->slug !== 'sales_coordinator') {
                return;
            }

            $allowed = app(UserAdministrationService::class)->visibleQuery($this->user())
                ->where('account_status', AccountStatus::Active->value)
                ->whereHas('role', fn ($query) => $query->where('slug', 'sales'))
                ->whereIn('users.id', $ids)
                ->count();
            if ($allowed !== $ids->count()) {
                $validator->errors()->add('coordinator_sales_ids', 'Pilihan Sales tidak aktif, bukan Sales utama, atau di luar akses Anda.');
            }
        }];
    }

    private function validCoordinator(): ?User
    {
        $coordinatorId = $this->input('coordinator_user_id');
        if (blank($coordinatorId)) {
            return null;
        }

        $coordinator = app(UserAdministrationService::class)->visibleQuery($this->user())
            ->with('role')
            ->find($coordinatorId);

        return $coordinator?->is_active && $coordinator->isAccountActive()
            && $coordinator->hasPrimaryRole('sales_coordinator')
            && (int) $coordinator->branch_id === (int) $this->input('branch_id')
            ? $coordinator
            : null;
    }

    private function validDirectSupervisor(): ?User
    {
        $supervisor = app(UserAdministrationService::class)->visibleQuery($this->user())
            ->with('role')
            ->find($this->input('supervisor_user_id'));
        $allowedRoles = ['supervisor', 'branch_manager', 'manager'];

        return $supervisor?->is_active && $supervisor->isAccountActive()
            && in_array($supervisor->role?->slug, $allowedRoles, true)
            && (int) $supervisor->branch_id === (int) $this->input('branch_id')
            ? $supervisor
            : null;
    }

    public function attributes(): array
    {
        return (new AdminUserStoreRequest)->attributes();
    }

    public function messages(): array
    {
        return (new AdminUserStoreRequest)->messages();
    }
}
