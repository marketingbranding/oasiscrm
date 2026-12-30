@php
    $value = fn (string $key, mixed $default = null) => old($key, isset($user) ? data_get($user, $key, $default) : $default);
    $currentBranchIds = isset($user) ? $user->branches->where('pivot.is_current', true)->pluck('id')->all() : [];
    $selectedBranchIds = array_map('intval', session()->hasOldInput() ? (array) old('branch_ids', []) : $currentBranchIds);
    $selectedBranchIdsForUi = array_map('strval', $selectedBranchIds);
    $selectedProjectIdsForUi = array_map('strval', array_map('intval', old('assigned_project_ids', isset($user) ? $user->assignedProjects->pluck('id')->all() : [])));
    $primaryProjectForUi = old('primary_project_id', isset($user) ? $user->assignedProjects->first(fn ($project) => (bool) $project->pivot->is_primary)?->id : null);
    $selectedRole = $roles->firstWhere('id', (int) $value('role_id'));
    $rawSalesCategory = $value('sales_category', isset($user) ? $user->sales_category?->value : '');
    $selectedSalesCategory = $rawSalesCategory instanceof \App\Enums\SalesCategory ? $rawSalesCategory->value : (string) ($rawSalesCategory ?? '');
    $selectedStaffType = $value('staff_type', isset($user) ? $user->staff_type : '');
    $selectedScopeLevel = $value('scope_level', isset($user) ? $user->scope_level : '');
    $selectedCoordinatorId = $value('coordinator_user_id', isset($user) ? $user->currentSalesCoordinators->first()?->id : '');
    $historicalCoordinatorName = ($coordinators->firstWhere('id', (int) $selectedCoordinatorId)?->name ?? (isset($user) ? $user->currentSalesCoordinators->first()?->name : null) ?? '');
@endphp
<div x-data="{
    roleSlug: @js($selectedRole?->slug),
    primaryBranchId: @js((string) $value('branch_id', '')),
    branchSearch: '',
    projectSearch: '',
    selectedBranchIds: @js($selectedBranchIdsForUi),
    selectedProjectIds: @js($selectedProjectIdsForUi),
    primaryProjectId: @js((string) ($primaryProjectForUi ?? '')),
    coordinatorId: @js((string) ($selectedCoordinatorId ?? '')),
    historicalCoordinatorName: @js($historicalCoordinatorName),
    projectBranchMap: @js($projects->mapWithKeys(fn ($project) => [(string) $project->id => (string) $project->branch_id])->all()),
    matchesOption(label, query) { return !query.trim() || label.toLowerCase().includes(query.toLowerCase()); },
    projectMatchesBranch(branchId) { return [this.primaryBranchId, ...this.selectedBranchIds].filter(Boolean).includes(String(branchId)); },
    syncProjectSelection() {
        this.selectedProjectIds = this.selectedProjectIds.filter((id) => this.projectMatchesBranch(this.projectBranchMap[String(id)]));
        if (this.primaryProjectId && !this.projectMatchesBranch(this.projectBranchMap[String(this.primaryProjectId)])) {
            this.primaryProjectId = '';
        }
    },
    isSalesWorkspace() { return ['sales', 'sales_coordinator'].includes(this.roleSlug); },
    workspaceLabel() { return this.isSalesWorkspace() ? 'Workspace Sales' : 'Workspace Organisasi'; },
    workspaceHint() { return this.isSalesWorkspace() ? 'Sales menggunakan cabang dan proyek untuk menentukan ruang kerja operasional.' : 'Cabang dan proyek menentukan konteks organisasi yang dapat dikelola pengguna.'; },
    get visibleCoordinators() { return @js($coordinators->map(fn ($coordinator) => ['id' => $coordinator->id, 'name' => $coordinator->name, 'branch_id' => $coordinator->branch_id])->values()).filter((coordinator) => !this.primaryBranchId || String(coordinator.branch_id) === String(this.primaryBranchId)); }
}" x-init="syncProjectSelection()">
<div class="grid gap-4 md:grid-cols-2">
    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Nama Lengkap</label><input name="name" value="{{ $value('name') }}" required class="w-full border-2 border-black px-3 py-2 text-sm rounded-none">@error('name')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Email</label><input type="email" name="email" value="{{ $value('email') }}" required class="w-full border-2 border-black px-3 py-2 text-sm rounded-none">@error('email')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Telepon</label><input name="phone" value="{{ $value('phone') }}" class="w-full border-2 border-black px-3 py-2 text-sm rounded-none">@error('phone')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Peran</label><select name="role_id" required @change="roleSlug = $event.target.selectedOptions[0]?.dataset.slug || ''" class="w-full border-2 border-black px-3 py-2 text-sm bg-white rounded-none"><option value="">Pilih peran</option>@foreach($roles as $role)<option value="{{ $role->id }}" data-slug="{{ $role->slug }}" @selected((int) $value('role_id') === (int) $role->id)>{{ $role->name }}</option>@endforeach</select>@error('role_id')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div x-cloak x-show="roleSlug === 'staff'"><label for="staff_type" class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Tipe Staff Admin</label><select id="staff_type" name="staff_type" class="w-full border-2 border-black px-3 py-2 text-sm bg-white rounded-none" :required="roleSlug === 'staff'"><option value="">Pilih tipe</option>@foreach(['admin_cabang' => 'Admin Cabang', 'sales' => 'Sales', 'marketing' => 'Marketing', 'umum' => 'Umum'] as $type => $label)<option value="{{ $type }}" @selected($selectedStaffType === $type)>{{ $label }}</option>@endforeach</select>@error('staff_type')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div><label for="scope_level" class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Scope Level</label><select id="scope_level" name="scope_level" class="w-full border-2 border-black px-3 py-2 text-sm bg-white rounded-none"><option value="">Otomatis</option>@foreach(['cabang', 'tim', 'khusus'] as $scope)<option value="{{ $scope }}" @selected($selectedScopeLevel === $scope)>{{ ucfirst($scope) }}</option>@endforeach<option value="pusat" @selected($selectedScopeLevel === 'pusat') x-show="['manager', 'ass_manager', 'supervisor'].includes(roleSlug)">Pusat</option></select>@error('scope_level')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div x-cloak x-show="roleSlug === 'sales'"><label for="sales_category" class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Kategori Sales</label><select id="sales_category" name="sales_category" class="w-full border-2 border-black px-3 py-2 text-sm bg-white rounded-none"><option value="" @selected(blank($selectedSalesCategory))>Belum Ditentukan</option>@foreach(\App\Enums\SalesCategory::cases() as $category)<option value="{{ $category->value }}" @selected($selectedSalesCategory === $category->value)>{{ $category->label() }}</option>@endforeach</select>@error('sales_category')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Cabang Utama</label><select name="branch_id" required x-model="primaryBranchId" @change="syncProjectSelection()" class="w-full border-2 border-black px-3 py-2 text-sm bg-white rounded-none"><option value="">Pilih cabang</option>@foreach($branches as $branch)<option value="{{ $branch->id }}" @selected((int) $value('branch_id') === (int) $branch->id)>{{ $branch->name }} ({{ $branch->code }})</option>@endforeach</select>@error('branch_id')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div x-cloak x-show="['sales', 'supervisor', 'sales_coordinator', 'sas', 'sam'].includes(roleSlug)"><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Atasan Langsung</label><select name="supervisor_user_id" class="w-full border-2 border-black px-3 py-2 text-sm bg-white rounded-none"><option value="">Tidak ada</option>@foreach($supervisors as $supervisor)@if(!isset($user) || !$supervisor->is($user))<option value="{{ $supervisor->id }}" @selected((int) $value('supervisor_user_id') === (int) $supervisor->id)>{{ $supervisor->name }} - {{ $supervisor->role?->name }}</option>@endif @endforeach</select>@error('supervisor_user_id')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
    <div x-cloak x-show="roleSlug === 'sales'"><label class="font-[Helvetica] font-bold text-xs uppercase block mb-1">Koordinator Tim</label><select name="coordinator_user_id" x-model="coordinatorId" class="w-full border-2 border-black px-3 py-2 text-sm bg-white rounded-none"><option value="">Tidak ada</option><template x-if="coordinatorId && !visibleCoordinators.some(coordinator => String(coordinator.id) === String(coordinatorId))"><option :value="coordinatorId" selected x-text="historicalCoordinatorName || String(coordinatorId)"></option></template><template x-for="coordinator in visibleCoordinators" :key="`coordinator-${coordinator.id}`"><option :value="coordinator.id" :selected="String(coordinator.id) === String(coordinatorId)" x-text="coordinator.name"></option></template></select>@error('coordinator_user_id')<p class="text-[#e91d2a] text-xs mt-1 font-bold">{{ $message }}</p>@enderror</div>
</div>
<div class="mt-4 flex items-start gap-3 border-2 border-black bg-[#f5f0df] p-3 text-sm"><span class="mt-0.5 border-2 border-black bg-[var(--oasis-yellow)] px-2 py-1 font-[Helvetica] text-[10px] font-bold uppercase" x-text="workspaceLabel()"></span><p class="font-['Times_New_Roman']" x-text="workspaceHint()"></p></div>
@include('crm.admin-users._memberships')
@include('crm.admin-users._project-assignments')
</div>
