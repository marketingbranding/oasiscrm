<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BranchAssignmentService
{
    public function __construct(private AccountAuditService $audit) {}

    /**
     * @param  array<int, array<string, mixed>|int>  $assignments
     */
    public function assign(User $user, array $assignments, ?int $primaryBranchId, ?User $actor = null): User
    {
        $normalized = $this->normalize($assignments);
        if ($primaryBranchId === null || ! array_key_exists($primaryBranchId, $normalized)) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang utama harus termasuk dalam keanggotaan cabang.',
            ]);
        }

        $activeIds = Branch::query()->whereIn('id', array_keys($normalized))->where('is_active', true)->pluck('id')->all();
        if (count($activeIds) !== count($normalized)) {
            throw ValidationException::withMessages(['branch_ids' => 'Semua cabang yang ditambahkan harus aktif.']);
        }

        return DB::transaction(function () use ($user, $normalized, $primaryBranchId, $actor) {
            $old = $this->snapshot($user);
            $previousPrimaryBranchId = $user->getOriginal('branch_id') ?: $user->branch_id;
            $isTransfer = $previousPrimaryBranchId !== null && (int) $previousPrimaryBranchId !== $primaryBranchId;
            if ($isTransfer && ! $actor?->isSuperadmin()) {
                abort(403, 'Pemindahan pengguna antar cabang hanya dapat dilakukan Superadmin.');
            }

            $existing = $user->branches()->get()->mapWithKeys(fn (Branch $branch) => [
                $branch->id => $this->pivotValues($branch->pivot->getAttributes()),
            ])->all();
            $next = [];

            foreach ($normalized as $branchId => $values) {
                $existingValues = $existing[$branchId] ?? null;
                if (($existingValues !== null && ! $existingValues['is_current']) || ($isTransfer && $branchId !== $primaryBranchId)) {
                    $next[$branchId] = $this->historicalPivot($existingValues ?? $values);

                    continue;
                }

                $next[$branchId] = $this->mergePivotValues(
                    $existingValues,
                    $values,
                    $user,
                    (int) $branchId,
                    $primaryBranchId,
                );
            }

            foreach ($existing as $branchId => $values) {
                $branch = Branch::find($branchId);
                $preserve = ! ($branch?->is_active ?? true) || ! $values['is_current'];
                if ($isTransfer && ! array_key_exists($branchId, $next)) {
                    $preserve = true;
                    $values = $this->historicalPivot($values);
                }
                if ($preserve && ! array_key_exists($branchId, $next)) {
                    $next[$branchId] = $values;
                }
            }

            $user->branches()->sync($next);
            $user->forceFill(['branch_id' => $primaryBranchId])->save();
            $user->refresh()->load('branches');

            $this->audit->log('branch_assignments_changed', $user, $actor, $old, $this->snapshot($user));

            return $user;
        });
    }

    private function normalize(array $assignments): array
    {
        $normalized = [];
        foreach ($assignments as $key => $value) {
            $branchId = is_array($value) ? (int) ($value['branch_id'] ?? $key) : (int) $value;
            $flags = is_array($value) ? $value : [];
            $normalized[$branchId] = $this->requestedPivotValues($flags);
        }

        return array_filter($normalized, fn (array $value, int $key) => $key > 0, ARRAY_FILTER_USE_BOTH);
    }

    private function requestedPivotValues(array $values): array
    {
        $pivot = [];
        foreach (['membership_role', 'is_current', 'can_view', 'can_edit', 'can_sync', 'can_manage_members'] as $key) {
            if (array_key_exists($key, $values)) {
                $pivot[$key] = $key === 'membership_role' ? $values[$key] : (bool) $values[$key];
            }
        }

        return $pivot;
    }

    private function pivotValues(array $values): array
    {
        return [
            'membership_role' => $values['membership_role'] ?? null,
            'is_current' => (bool) ($values['is_current'] ?? true),
            'can_view' => (bool) ($values['can_view'] ?? true),
            'can_edit' => (bool) ($values['can_edit'] ?? false),
            'can_sync' => (bool) ($values['can_sync'] ?? false),
            'can_manage_members' => (bool) ($values['can_manage_members'] ?? false),
        ];
    }

    /** @param array<string, mixed>|null $existing */
    private function mergePivotValues(
        ?array $existing,
        array $requested,
        User $user,
        int $branchId,
        int $primaryBranchId,
    ): array {
        $defaults = [
            'membership_role' => null,
            'is_current' => true,
            'can_view' => true,
            'can_edit' => ($user->isSales() || $user->isAdminCabang()) && $branchId === $primaryBranchId,
            'can_sync' => false,
            'can_manage_members' => false,
        ];

        return [...$defaults, ...($existing ?? []), ...$requested, 'is_current' => true];
    }

    /** @param array<string, mixed> $values */
    private function historicalPivot(array $values): array
    {
        return [
            'membership_role' => $values['membership_role'] ?? null,
            'is_current' => false,
            'can_view' => true,
            'can_edit' => false,
            'can_sync' => false,
            'can_manage_members' => false,
        ];
    }

    private function snapshot(User $user): array
    {
        $branches = $user->branches()->get();

        return [
            'primary_branch_id' => $user->branch_id,
            'branches' => $branches->mapWithKeys(fn (Branch $branch) => [
                $branch->id => $this->pivotValues($branch->pivot->getAttributes()),
            ])->all(),
        ];
    }
}
