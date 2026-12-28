<?php

namespace App\Http\Requests;

use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\UserAdministrationService;
use App\Services\WorkspaceAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AdminUserStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return ($actor?->can('create', User::class) ?? false)
            && $actor->hasPermission('users.create')
            && (($actor->isSuperadmin() || $actor->hasPrimaryRole('pusat'))
                || ($actor->isAdminCabang() && $actor->hasPermission('users.propose_sales') && $this->input('submit_action') === 'send'))
            && ($this->input('provisioning_mode', 'invitation') !== 'direct' || $actor->isSuperadmin());
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => mb_strtolower(trim((string) $this->email)),
            'primary_project_id' => $this->input('primary_project_id', $this->input('project_id')),
            'provisioning_mode' => $this->input('provisioning_mode', 'invitation'),
            'submit_action' => $this->input('submit_action', $this->user()?->isAdminCabang() && blank($this->input('temporary_password')) ? 'send' : null),
        ]);
    }

    public function rules(): array
    {
        $role = Role::query()->find($this->input('role_id'));
        $requiresBranch = $role?->slug !== 'superadmin';
        $requiresStaffType = $role?->slug === 'staff';
        $requiresSalesCategory = $role?->slug === 'sales';

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'phone' => ['nullable', 'string', 'max:20'],
            'role_id' => ['required', Rule::exists(Role::class, 'id')->where('is_active', true)],
            'staff_type' => [$requiresStaffType ? 'required' : 'nullable', 'string', 'max:50'],
            'scope_level' => ['nullable', Rule::in(['pusat', 'cabang', 'tim', 'khusus'])],
            'sales_category' => [$requiresSalesCategory ? 'required' : 'nullable', Rule::enum(SalesCategory::class)],
            'branch_id' => ['nullable', Rule::exists(Branch::class, 'id')->where('is_active', true)],
            'branch_ids' => [Rule::prohibitedIf(fn (): bool => blank($this->input('branch_id'))), 'nullable', 'array'],
            'branch_ids.*' => ['integer', 'distinct', Rule::exists(Branch::class, 'id')->where('is_active', true)],
            'primary_project_id' => ['nullable', 'integer', Rule::exists(LeadMaster::class, 'id')->where('is_active', true)],
            'assigned_project_ids' => ['nullable', 'array'],
            'assigned_project_ids.*' => ['integer', 'distinct', Rule::exists(LeadMaster::class, 'id')->where('is_active', true)],
            'supervisor_user_id' => ['nullable', 'integer', Rule::exists(User::class, 'id')],
            'coordinator_user_id' => ['nullable', 'integer', Rule::exists(User::class, 'id')],
            'provisioning_mode' => ['required', Rule::in(['invitation', 'direct'])],
            'temporary_password' => ['exclude_unless:provisioning_mode,direct', 'required_if:provisioning_mode,direct', 'nullable', 'confirmed', Password::min(8)->letters()->numbers()],
            'send_immediately' => ['nullable', 'boolean', Rule::prohibitedIf(fn () => $this->input('provisioning_mode') === 'direct')],
            'submit_action' => [
                'required',
                Rule::when($this->input('provisioning_mode') === 'direct', Rule::in(['activate']), Rule::in(['draft', 'send'])),
            ],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nama lengkap', 'role_id' => 'peran', 'sales_category' => 'status Sales', 'branch_id' => 'cabang utama', 'branch_ids' => 'cabang tambahan', 'assigned_project_ids' => 'proyek tambahan', 'primary_project_id' => 'proyek utama', 'supervisor_user_id' => 'atasan langsung'];
    }

    public function after(): array
    {
        return [function ($validator): void {
            $role = Role::query()->find($this->input('role_id'));

            if ($role === null) {
                return;
            }

            $requiresProposalProject = $role->slug === 'sales'
                && $this->user()?->isAdminCabang()
                && $this->input('provisioning_mode') === 'invitation';

            foreach (app(UserAdministrationService::class)->validateRoleAttributes(
                $role,
                $this->input('staff_type'),
                $this->input('scope_level'),
            ) as $field => $message) {
                $validator->errors()->add($field, $message);
            }

            if ($role->slug !== 'superadmin' && blank($this->input('branch_id'))) {
                $validator->errors()->add('branch_id', 'Cabang utama wajib diisi.');
            }

            if ($role->slug === 'sales' && $this->user()?->isAdminCabang() && $this->input('provisioning_mode') === 'invitation' && blank($this->input('coordinator_user_id'))) {
                $validator->errors()->add('coordinator_user_id', 'Admin Cabang harus memilih Koordinator Tim untuk proposal Sales.');
            }

            if ($role->slug === 'sales') {
                $coordinatorSelected = filled($this->input('coordinator_user_id'));
                $supervisorSelected = filled($this->input('supervisor_user_id'));
                $coordinator = $this->validCoordinator();
                $supervisor = $this->validDirectSupervisor();

                if ($coordinatorSelected && $coordinator === null) {
                    $validator->errors()->add('coordinator_user_id', 'Koordinator Tim yang dipilih tidak aktif atau tidak dapat diakses.');
                } elseif ($supervisorSelected && $supervisor === null) {
                    $validator->errors()->add('supervisor_user_id', 'Atasan Langsung yang dipilih tidak aktif, tidak dapat diakses, atau bukan Supervisor, BM, atau Manager pada cabang yang sama.');
                } elseif ($coordinator === null && $supervisor === null) {
                    $validator->errors()->add('coordinator_user_id', 'Sales harus memiliki Koordinator Tim atau Atasan Langsung Supervisor/BM/Manager pada cabang yang sama.');
                }
            }

            if ($requiresProposalProject && blank($this->input('primary_project_id'))) {
                $validator->errors()->add('primary_project_id', 'Proyek utama wajib dipilih untuk pengajuan Sales.');
            }

            if ($role->slug === 'sales' && blank($this->input('sales_category')) && ! $validator->errors()->has('sales_category')) {
                $validator->errors()->add('sales_category', 'Status Sales wajib diisi untuk peran Sales.');
            }

            if ($requiresProposalProject) {
                $projectIds = collect([
                    $this->input('primary_project_id'),
                    ...((array) $this->input('assigned_project_ids', [])),
                ])->filter()->map(fn ($id): int => (int) $id)->unique()->values();

                foreach ($projectIds as $projectId) {
                    $project = LeadMaster::query()->find($projectId);
                    if ($project === null) {
                        continue;
                    }
                    $inProposalBranch = (int) $project->branch_id === (int) $this->input('branch_id');
                    $isAccessible = app(WorkspaceAccessService::class)
                        ->accessibleProjectsQuery($this->user())
                        ->whereKey($project->id)
                        ->exists();
                    if (! $inProposalBranch || ! $isAccessible) {
                        $validator->errors()->add(
                            $projectId === (int) $this->input('primary_project_id') ? 'primary_project_id' : 'assigned_project_ids',
                            "Proyek {$project->project_name} tidak berada pada cabang utama atau berada di luar akses Admin Cabang pengaju.",
                        );
                    }
                }
            }

            if ($role->slug !== 'sales' && filled($this->input('coordinator_user_id'))) {
                $validator->errors()->add('coordinator_user_id', 'Koordinator Tim hanya berlaku untuk user Sales.');
            }
        }];
    }

    private function validCoordinator(): ?User
    {
        $coordinator = app(UserAdministrationService::class)->visibleQuery($this->user())
            ->with('role')
            ->find($this->input('coordinator_user_id'));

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

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'required_if' => ':attribute wajib diisi.',
            'email' => ':attribute harus berupa alamat email yang valid.',
            'unique' => ':attribute sudah digunakan oleh akun lain.',
            'exists' => ':attribute yang dipilih tidak aktif atau tidak ditemukan.',
            'distinct' => ':attribute tidak boleh berisi pilihan ganda.',
        ];
    }
}
