<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\SalesLead;
use App\Models\SalesLeadTarget;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class SalesLeadTargetService
{
    public function __construct(
        private readonly SalesTeamScopeService $salesTeam,
        private readonly WorkspaceAccessService $workspace,
        private readonly ?AppSettingResolver $settings = null,
    ) {}

    public function visibleSales(User $actor): Collection
    {
        $query = User::query()->with('branch:id,name')
            ->where('account_status', AccountStatus::Active->value)
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $role) => $role->where('slug', 'sales'));
        if ($actor->isSales()) {
            $query->whereKey($actor->id);
        } elseif ($actor->hasPrimaryRole('sales_coordinator')) {
            $query->whereIn('id', $this->salesTeam->currentSalesQuery($actor)->pluck('id'));
        } elseif (! $actor->hasPermission('sales_targets.view_all')) {
            $query->whereIn('branch_id', $this->workspace->accessibleBranchIds($actor));
        }

        return $query->orderBy('name')->get();
    }

    public function summary(User $actor, int|CarbonImmutable $yearOrMonth, ?int $month = null, ?int $salesUserId = null, ?int $branchId = null, ?int $projectId = null): Collection|array
    {
        if ($yearOrMonth instanceof CarbonImmutable) {
            return $this->summaryForSales($actor, $yearOrMonth, $branchId, $projectId);
        }

        $sales = $this->visibleSales($actor);
        if ($salesUserId !== null) {
            $sales = $sales->where('id', $salesUserId)->values();
        }
        $ids = $sales->pluck('id');
        $targets = SalesLeadTarget::query()->whereIn('sales_user_id', $ids)
            ->where('period_year', $yearOrMonth)->where('period_month', $month)->get()->keyBy('sales_user_id');
        $actuals = SalesLead::query()->activeForLeadViews()->whereIn('sales_user_id', $ids)
            ->whereYear('lead_date', $yearOrMonth)->whereMonth('lead_date', $month)
            ->selectRaw('sales_user_id, COUNT(*) AS total')->groupBy('sales_user_id')->pluck('total', 'sales_user_id');

        return $sales->map(function (User $sales) use ($targets, $actuals): object {
            $target = $targets->get($sales->id);
            $actual = (int) ($actuals[$sales->id] ?? 0);
            $targetValue = $target?->lead_target ?? $target?->target_leads;

            return (object) [
                'sales' => $sales,
                'target' => $targetValue,
                'actual' => $actual,
                'achievement' => $targetValue && $targetValue > 0 ? round(($actual / $targetValue) * 100, 1) : null,
            ];
        });
    }

    public function upsert(User $first, array|CarbonImmutable $second, ?int $third = null, ?User $fourth = null): SalesLeadTarget
    {
        if (is_array($second)) {
            return $this->upsertScoped($first, $second);
        }

        if (! $fourth?->isSuperadmin()) {
            throw new AccessDeniedHttpException('Hanya Superadmin yang dapat mengatur target Lead.');
        }

        $month = $second->startOfMonth();
        $target = SalesLeadTarget::query()
            ->where('sales_user_id', $first->id)
            ->where(function (Builder $query) use ($month): void {
                $query->whereDate('target_month', $month->toDateString())
                    ->orWhere(function (Builder $legacy) use ($month): void {
                        $legacy->where('period_year', $month->year)->where('period_month', $month->month);
                    });
            })
            ->first() ?? new SalesLeadTarget([
                'sales_user_id' => $first->id,
                'target_month' => $month->toDateString(),
            ]);
        $target->fill([
            'target_month' => $month->toDateString(),
            'target_leads' => $third,
            'period_year' => $month->year,
            'period_month' => $month->month,
            'lead_target' => $third,
            'updated_by' => $fourth->id,
        ]);
        $target->created_by ??= $fourth->id;
        $target->save();

        return $target->refresh();
    }

    private function summaryForSales(User $sales, CarbonImmutable $month, ?int $branchId = null, ?int $projectId = null): array
    {
        $monthStart = $month->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();
        $target = SalesLeadTarget::query()
            ->where('sales_user_id', $sales->id)
            ->where(function (Builder $query) use ($monthStart): void {
                $query->whereDate('target_month', $monthStart->toDateString())
                    ->orWhere(function (Builder $legacy) use ($monthStart): void {
                        $legacy->where('period_year', $monthStart->year)->where('period_month', $monthStart->month);
                    });
            })
            ->first();
        $targetValue = $target?->target_leads ?? $target?->lead_target;
        $actual = SalesLead::query()->activeForLeadViews()
            ->where('sales_user_id', $sales->id)
            ->when($branchId, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when($projectId, fn (Builder $query) => $query->where('project_id', $projectId))
            ->whereDate('lead_date', '>=', $monthStart->toDateString())
            ->whereDate('lead_date', '<=', $monthEnd->toDateString())
            ->count();

        return [
            'month' => $monthStart,
            'target' => $targetValue === null ? null : (int) $targetValue,
            'actual' => $actual,
            'achievement' => $targetValue === null || (int) $targetValue === 0
                ? null
                : round(($actual / (int) $targetValue) * 100, 1),
        ];
    }

    private function upsertScoped(User $actor, array $data): SalesLeadTarget
    {
        $sales = User::query()->with('role')->find((int) $data['sales_user_id']);
        if (! $sales || ! $sales->isAccountActive() || ! $sales->is_active || ! $sales->isSales()) {
            throw new InvalidArgumentException('Target hanya dapat dibuat untuk Sales aktif.');
        }
        $target = SalesLeadTarget::query()->firstOrNew([
            'sales_user_id' => (int) $data['sales_user_id'],
            'period_year' => (int) $data['period_year'],
            'period_month' => (int) $data['period_month'],
        ]);
        $target->fill([
            'lead_target' => (int) $data['lead_target'],
            'target_month' => sprintf('%04d-%02d-01', $data['period_year'], $data['period_month']),
            'target_leads' => (int) $data['lead_target'],
            'updated_by' => $actor->id,
        ]);
        $target->created_by ??= $actor->id;
        $target->save();

        return $target;
    }

    /**
     * @return array{inhouse:int,ojt:int,skipped_unclassified:int,kept_overrides:int,written:int,inhouse_overrides:int,ojt_overrides:int,inhouse_total:int,ojt_total:int,existing_targets:int}
     */
    public function preview(CarbonImmutable $month): array
    {
        $month = $month->startOfMonth();
        $salesUsers = $this->activeSalesUsers();
        $existingTargets = SalesLeadTarget::query()
            ->whereIn('sales_user_id', $salesUsers->pluck('id'))
            ->where(function (Builder $query) use ($month): void {
                $query->whereDate('target_month', $month->toDateString())
                    ->orWhere(fn (Builder $legacy): Builder => $legacy->where('period_year', $month->year)->where('period_month', $month->month));
            })->get()->keyBy('sales_user_id');
        $existingIds = $existingTargets->keys();

        $counts = [
            'inhouse' => 0, 'ojt' => 0, 'skipped_unclassified' => 0, 'kept_overrides' => 0, 'written' => 0,
            'inhouse_overrides' => 0, 'ojt_overrides' => 0, 'inhouse_total' => 0, 'ojt_total' => 0,
            'existing_targets' => $existingIds->count(),
        ];

        foreach ($salesUsers as $sales) {
            $category = $sales->sales_category;
            if ($category === null) {
                $counts['skipped_unclassified']++;

                continue;
            }
            if ($category === SalesCategory::Inhouse) {
                $counts['inhouse_total']++;
            } else {
                $counts['ojt_total']++;
            }
            if ($this->categoryDefault($sales) === null) {
                continue;
            }
            $existing = $existingTargets->get($sales->id);
            if ($existing !== null && $existing->is_override) {
                $counts['kept_overrides']++;
                $category === SalesCategory::Inhouse ? $counts['inhouse_overrides']++ : $counts['ojt_overrides']++;

                continue;
            }
            $category === SalesCategory::Inhouse ? $counts['inhouse']++ : $counts['ojt']++;
        }
        $counts['written'] = $counts['inhouse'] + $counts['ojt'];

        return $counts;
    }

    /**
     * @return array{inhouse:int,ojt:int,skipped_unclassified:int,kept_overrides:int,written:int}
     */
    public function applyCategoryDefaults(User $actor, CarbonImmutable $month): array
    {
        $this->assertTargetManager($actor);
        $month = $month->startOfMonth();

        return DB::transaction(function () use ($actor, $month): array {
            $salesUsers = $this->activeSalesUsers();
            $counts = ['inhouse' => 0, 'ojt' => 0, 'skipped_unclassified' => 0, 'kept_overrides' => 0, 'written' => 0];

            foreach ($salesUsers as $sales) {
                $category = $sales->sales_category;
                if ($category === null) {
                    $counts['skipped_unclassified']++;

                    continue;
                }
                $default = $this->categoryDefault($sales);
                if ($default === null) {
                    continue;
                }
                $existing = $this->findTarget((int) $sales->id, $month);
                if ($existing !== null && $existing->is_override) {
                    $counts['kept_overrides']++;

                    continue;
                }
                $target = $existing ?? new SalesLeadTarget(['sales_user_id' => $sales->id]);
                $target->fill([
                    'target_month' => $month->toDateString(),
                    'target_leads' => $default,
                    'lead_target' => $default,
                    'period_year' => $month->year,
                    'period_month' => $month->month,
                    'is_override' => false,
                    'updated_by' => $actor->id,
                ]);
                $target->created_by ??= $actor->id;
                $target->save();
                $category === SalesCategory::Inhouse ? $counts['inhouse']++ : $counts['ojt']++;
            }
            $counts['written'] = $counts['inhouse'] + $counts['ojt'];

            return $counts;
        });
    }

    public function setOverride(User $actor, User $sales, CarbonImmutable $month, int $target): SalesLeadTarget
    {
        $this->assertTargetManager($actor);
        if ($target < 1) {
            throw new InvalidArgumentException('Target pengecualian minimal 1.');
        }
        $this->assertActiveSales($sales);
        $month = $month->startOfMonth();

        return DB::transaction(function () use ($actor, $sales, $month, $target): SalesLeadTarget {
            $row = $this->findTarget((int) $sales->id, $month) ?? new SalesLeadTarget(['sales_user_id' => $sales->id]);
            $row->fill([
                'target_month' => $month->toDateString(),
                'target_leads' => $target,
                'lead_target' => $target,
                'period_year' => $month->year,
                'period_month' => $month->month,
                'is_override' => true,
                'updated_by' => $actor->id,
            ]);
            $row->created_by ??= $actor->id;
            $row->save();

            return $row->refresh();
        });
    }

    public function clearOverride(User $actor, User $sales, CarbonImmutable $month): ?SalesLeadTarget
    {
        $this->assertTargetManager($actor);
        $this->assertActiveSales($sales);
        $month = $month->startOfMonth();

        return DB::transaction(function () use ($actor, $sales, $month): ?SalesLeadTarget {
            $row = $this->findTarget((int) $sales->id, $month);
            if ($row === null) {
                return null;
            }
            $default = $this->categoryDefault($sales);
            if ($default === null) {
                $row->delete();

                return null;
            }
            $row->fill([
                'target_month' => $month->toDateString(),
                'target_leads' => $default,
                'lead_target' => $default,
                'period_year' => $month->year,
                'period_month' => $month->month,
                'is_override' => false,
                'updated_by' => $actor->id,
            ]);
            $row->save();

            return $row->refresh();
        });
    }

    public function categoryDefault(User $sales): ?int
    {
        $key = match ($sales->sales_category) {
            SalesCategory::Inhouse => 'sales_target.default_inhouse',
            SalesCategory::Ojt => 'sales_target.default_ojt',
            default => null,
        };
        if ($key === null) {
            return null;
        }
        $value = ($this->settings ?? app(AppSettingResolver::class))->value($key);

        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
    }

    private function assertTargetManager(User $actor): void
    {
        if (! $actor->isSuperadmin() || ! $actor->hasPermission('sales_pocketbook.targets_manage')) {
            throw new AccessDeniedHttpException('Hanya Superadmin yang dapat mengatur target Lead.');
        }
    }

    private function assertActiveSales(User $sales): void
    {
        if (! $sales->isAccountActive() || ! $sales->is_active || ! $sales->isSales()) {
            throw new InvalidArgumentException('Target hanya dapat dibuat untuk Sales aktif.');
        }
    }

    /** @return Collection<int, User> */
    private function activeSalesUsers(): Collection
    {
        return User::query()
            ->where('account_status', AccountStatus::Active->value)
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $role): Builder => $role->where('slug', 'sales'))
            ->orderBy('id')->get();
    }

    private function findTarget(int $salesId, CarbonImmutable $month): ?SalesLeadTarget
    {
        return SalesLeadTarget::query()
            ->where('sales_user_id', $salesId)
            ->where(function (Builder $query) use ($month): void {
                $query->whereDate('target_month', $month->toDateString())
                    ->orWhere(fn (Builder $legacy): Builder => $legacy->where('period_year', $month->year)->where('period_month', $month->month));
            })->first();
    }

    public function applyToAllActiveSales(User $actor, CarbonImmutable $month, int $targetLeads): int
    {
        if (! $actor->isSuperadmin()) {
            throw new AccessDeniedHttpException('Hanya Superadmin yang dapat mengatur target Lead.');
        }

        return DB::transaction(function () use ($actor, $month, $targetLeads): int {
            $salesUsers = User::query()
                ->where('account_status', AccountStatus::Active->value)
                ->where('is_active', true)
                ->whereHas('role', fn (Builder $role): Builder => $role->where('slug', 'sales'))
                ->orderBy('id')
                ->get();

            foreach ($salesUsers as $sales) {
                $this->upsert($sales, $month, $targetLeads, $actor);
            }

            return $salesUsers->count();
        });
    }
}
