<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\BranchMigrationState;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ProjectBranchSplitService
{
    private const PROTECTED_TABLES = [
        'users', 'branch_user', 'project_user', 'organization_assignments', 'organization_units',
        'sales_coordinator_sales', 'sales_sheet_identities',
    ];

    private const PROJECT_TABLES = [
        'consumer_applications', 'consumer_import_batches', 'consumer_migration_reconciliations',
        'consumer_nups', 'dana_talangans', 'expenses', 'sales_leads',
    ];

    private const SALES_LEAD_TABLES = [
        'sales_lead_akad_links', 'sales_lead_consumer_links', 'sales_lead_freelance_links',
        'sales_lead_lifecycle_reconciliation_items', 'sales_lead_site_visits',
        'sales_lead_slik_attempts', 'sales_lead_stage_histories', 'sales_lead_status_histories',
    ];

    private const APPLICATION_TABLES = [
        'consumer_lead_link_decisions', 'consumer_migration_reconciliations',
    ];

    public function dryRun(int $projectId, string $name, string $code): array
    {
        return $this->buildPlan($projectId, $name, $code);
    }

    /** @return array{path:string,summary:array<string,mixed>} */
    public function execute(int $projectId, string $name, string $code, bool $forceOnline = false): array
    {
        if (! $forceOnline && ! app()->isDownForMaintenance() && ! app(OperationalMaintenanceService::class)->isActive()) {
            throw new RuntimeException('Mode pemeliharaan aplikasi (down for maintenance) atau pemeliharaan operasional wajib aktif.');
        }

        return DB::transaction(function () use ($projectId, $name, $code): array {
            $plan = $this->buildPlan($projectId, $name, $code);
            if ($plan['already_split']) {
                $plan['destination_branch_name'] = Branch::query()->whereKey($plan['destination_branch_id'])->value('name');

                return ['path' => $plan['report_path'] ?? '', 'summary' => $plan];
            }

            $destination = Branch::query()->where('code', $code)->orWhere('name', $name)->first();
            if (! $destination) {
                $destination = Branch::query()->create(['name' => $name, 'code' => $code, 'is_active' => true, 'sheet_id' => null]);
            }

            $plan = $this->buildPlan($projectId, $name, $code, $destination->id);
            $changes = [];
            foreach ($plan['move'] as $table => $rows) {
                foreach ($rows as $row) {
                    DB::table($table)->where('id', $row['id'])->update(['branch_id' => $destination->id, 'updated_at' => now()]);
                    $changes[] = [...$row, 'new_branch_id' => $destination->id];
                }
            }

            DB::table('lead_master')->where('id', $projectId)->update(['branch_id' => $destination->id, 'updated_at' => now()]);
            $changes[] = ['table' => 'lead_master', 'id' => $projectId, 'old_branch_id' => (int) $plan['source_branch_id'], 'new_branch_id' => $destination->id, 'basis' => 'project_id'];

            $previousMigrationState = BranchMigrationState::query()->where('branch_id', $destination->id)->first()?->toArray();
            BranchMigrationState::query()->updateOrCreate(
                ['branch_id' => $destination->id],
                ['state' => BranchMigrationState::STATE_SHEET, 'notes' => "Hasil pemisahan proyek {$projectId} dari cabang {$plan['source_branch_id']}.", 'changed_at' => now()],
            );
            $previousFlags = $this->copyScopedFlags((int) $plan['source_branch_id'], $destination->id);
            $summary = [...$plan, 'destination_branch_id' => $destination->id, 'changes' => count($changes)];

            $path = 'branch-splits/'.now()->format('Ymd_His').'_project_'.$projectId.'.json';
            $report = [
                'operation' => 'project_branch_split', 'created_at' => now()->toIso8601String(),
                'project_id' => $projectId, 'project_name' => $name,
                'source_branch_id' => (int) $plan['source_branch_id'], 'destination_branch_id' => $destination->id,
                'changes' => $changes, 'ambiguous' => $this->ambiguousReport($plan['ambiguous'], (int) $plan['source_branch_id']),
                'previous_flags' => $previousFlags, 'previous_migration_state' => $previousMigrationState ? collect($previousMigrationState)->only(['state', 'notes', 'changed_at'])->all() : null,
                'excluded_tables' => self::PROTECTED_TABLES,
            ];
            Storage::disk('local')->put($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $summary['report_path'] = $path;
            $this->writeAudit($projectId, $destination, $summary);

            return ['path' => $path, 'summary' => $summary];
        });
    }

    /** @return array{path:string,summary:array<string,mixed>} */
    public function rollback(string $path): array
    {
        $report = json_decode(Storage::disk('local')->get($path), true, 512, JSON_THROW_ON_ERROR);
        $restored = 0;
        $notRestored = [];
        DB::transaction(function () use ($report, &$restored, &$notRestored): void {
            foreach ($report['changes'] as $change) {
                $updated = DB::table($change['table'])->where('id', $change['id'])->where('branch_id', $change['new_branch_id'])->update(['branch_id' => $change['old_branch_id'], 'updated_at' => now()]);
                if ($updated) {
                    $restored += $updated;
                } else {
                    $notRestored[] = ['table' => $change['table'], 'id' => $change['id'], 'reason' => 'baris sudah berubah atau tidak ditemukan'];
                }
            }
            $alreadyRestored = collect($report['changes'])->contains(fn (array $change): bool => $change['table'] === 'lead_master' && (int) $change['id'] === (int) $report['project_id']);
            if (! $alreadyRestored) {
                $updated = DB::table('lead_master')->where('id', $report['project_id'])->where('branch_id', $report['destination_branch_id'])->update(['branch_id' => $report['source_branch_id'], 'updated_at' => now()]);
                if (! $updated) {
                    $notRestored[] = ['table' => 'lead_master', 'id' => $report['project_id'], 'reason' => 'proyek sudah berubah atau tidak ditemukan'];
                }
            }
            $notRestored[] = ['type' => 'branch', 'id' => $report['destination_branch_id'], 'reason' => 'cabang baru dipertahankan untuk audit dan tidak dihapus oleh rollback'];
            foreach ($report['previous_flags'] ?? [] as $key => $value) {
                $setting = AppSetting::query()->where('key', $key)->first();
                if (! $setting) {
                    $notRestored[] = ['type' => 'flag', 'key' => $key, 'reason' => 'pengaturan tidak ditemukan'];

                    continue;
                }
                $setting->value = $value;
                $setting->save();
            }
            $previous = $report['previous_migration_state'] ?? null;
            if ($previous) {
                BranchMigrationState::query()->where('branch_id', $report['destination_branch_id'])->update(collect($previous)->only(['state', 'notes', 'changed_at'])->all());
            } else {
                BranchMigrationState::query()->where('branch_id', $report['destination_branch_id'])->delete();
            }
        });

        return ['path' => $path, 'restored' => $restored, 'not_restored' => $notRestored, 'destination_branch_id' => $report['destination_branch_id']];
    }

    /** @return array<string,mixed> */
    private function buildPlan(int $projectId, string $name, string $code, ?int $destinationId = null): array
    {
        $project = DB::table('lead_master')->where('id', $projectId)->first();
        if (! $project) {
            throw new RuntimeException("Proyek {$projectId} tidak ditemukan.");
        }
        $destination = $destinationId ?? Branch::query()->where('code', $code)->orWhere('name', $name)->value('id');
        $alreadySplit = $destination && (int) $project->branch_id === (int) $destination;
        $move = [];
        $handled = ['lead_master' => [$projectId]];
        $salesLeadIds = DB::table('sales_leads')->where('project_id', $projectId)->pluck('id');
        $applicationIds = DB::table('consumer_applications')->where('project_id', $projectId)->pluck('id');
        $kavlingIds = DB::table('kavlings')->where('project_id', $projectId)->pluck('id');

        foreach (self::PROJECT_TABLES as $table) {
            $this->collectByColumn($move, $handled, $table, 'project_id', $projectId, 'project_id');
        }
        $this->collectByColumn($move, $handled, 'content_items', 'sales_project_id', $projectId, 'sales_project_id');
        foreach (self::SALES_LEAD_TABLES as $table) {
            $this->collectByValues($move, $handled, $table, 'sales_lead_id', $salesLeadIds, 'sales_lead_id');
        }
        foreach (self::APPLICATION_TABLES as $table) {
            $this->collectByValues($move, $handled, $table, 'consumer_application_id', $applicationIds, 'consumer_application_id');
        }
        $this->collectByValues($move, $handled, 'consumer_kavling_assignments', 'kavling_id', $kavlingIds, 'kavling_id');
        $this->collectByProjectText($move, $handled, 'leads', 'proyek', (string) $project->project_name, (int) $project->branch_id, false, 'project_label');
        $this->collectByProjectText($move, $handled, 'content_items', 'project_name', (string) $project->project_name, (int) $project->branch_id, true, 'project_label_fallback');

        $salesRoleId = DB::table('roles')->where('slug', 'sales')->value('id');
        $projectSales = DB::table('project_user')->where('project_id', $projectId)->where('is_active', true)->pluck('user_id');
        $salesUsers = $salesRoleId
            ? DB::table('users')->whereIn('id', $projectSales)->where('role_id', $salesRoleId)->pluck('id')
            : collect();
        $ambiguousSales = $salesUsers->filter(fn (int $userId): bool => DB::table('project_user')->where('user_id', $userId)->where('is_active', true)->where('project_id', '<>', $projectId)->exists())->values();
        $salesUsers = $salesUsers->diff($ambiguousSales)->values();
        $ambiguousSalesSummary = $ambiguousSales->map(fn (int $userId): array => ['user_id' => $userId, 'name' => (string) DB::table('users')->where('id', $userId)->value('name'), 'reason' => 'Sales aktif memegang proyek lain'])->all();
        $salesSummary = [];
        foreach ($salesUsers as $userId) {
            $rowCount = 0;
            foreach ($this->branchTables() as $table) {
                if (in_array($table, self::PROTECTED_TABLES, true)) {
                    continue;
                }
                $columns = Schema::getColumnListing($table);
                $salesColumn = in_array('sales_user_id', $columns, true) ? 'sales_user_id' : (in_array('owner_user_id', $columns, true) ? 'owner_user_id' : null);
                if ($salesColumn === null) {
                    continue;
                }
                $query = DB::table($table)->where('branch_id', $project->branch_id)->where($salesColumn, $userId);
                $rowCount += $query->count();
                $this->collect($move, $handled, $table, $query, $salesColumn);
            }
            $salesSummary[] = ['user_id' => (int) $userId, 'name' => (string) DB::table('users')->where('id', $userId)->value('name'), 'rows' => $rowCount];
        }
        $this->discoverChildRows($move, $handled, (int) $project->branch_id);

        $knownTables = array_keys($move);
        $ambiguous = [];
        $clueColumns = ['project_id', 'sales_project_id', 'sales_user_id', 'consumer_id', 'consumer_application_id', 'consumer_nup_id', 'sales_lead_id', 'kavling_id'];
        foreach ($this->branchTables() as $table) {
            if (in_array($table, self::PROTECTED_TABLES, true) || in_array($table, $knownTables, true) || $table === 'lead_master') {
                continue;
            }
            $columns = array_values(array_intersect($clueColumns, Schema::getColumnListing($table)));
            if ($columns === []) {
                continue;
            }
            $query = DB::table($table)->where('branch_id', $project->branch_id)->where(function (Builder $q) use ($columns): void {
                foreach ($columns as $column) {
                    $q->orWhereNotNull($column);
                }
            });
            $count = $query->count();
            if ($count) {
                $ambiguous[] = ['table' => $table, 'count' => $count, 'basis' => 'clue_requires_review'];
            }
        }

        return ['project_id' => $projectId, 'source_branch_id' => (int) $project->branch_id, 'destination_branch_id' => $destination, 'destination_branch_name' => $destination ? (string) Branch::query()->whereKey($destination)->value('name') : null, 'already_split' => $alreadySplit, 'move' => $move, 'counts' => collect($move)->mapWithKeys(fn (array $rows, string $table): array => [$table => count($rows)])->all(), 'sales_users' => $salesSummary, 'ambiguous_sales' => $ambiguousSalesSummary, 'ambiguous' => $ambiguous, 'ambiguous_count' => collect($ambiguous)->sum('count'), 'excluded_tables' => self::PROTECTED_TABLES, 'report_path' => null];
    }

    /** @param list<array<string,mixed>> $rows */
    private function ambiguousReport(array $rows, int $sourceBranchId): array
    {
        return collect($rows)->map(function (array $row) use ($sourceBranchId): array {
            $ids = $row['ids'] ?? [];
            unset($row['ids']);

            return [...$row, 'source_branch_id' => $sourceBranchId, 'report_ids' => $ids];
        })->all();
    }

    private function discoverChildRows(array &$move, array &$handled, int $sourceBranchId): void
    {
        foreach ($this->branchTables() as $table) {
            if (in_array($table, self::PROTECTED_TABLES, true)) {
                continue;
            }
            $columns = Schema::getColumnListing($table);
            foreach (array_filter($columns, fn (string $column): bool => str_ends_with($column, '_id') && $column !== 'branch_id') as $column) {
                $parent = str_ends_with($column, '_user_id') ? null : substr($column, 0, -3);
                $parentTable = $parent ? (str_ends_with($parent, 's') ? $parent : $parent.'s') : null;
                if ($parentTable && isset($move[$parentTable])) {
                    $ids = collect($move[$parentTable])->pluck('id');
                    $this->collectByValues($move, $handled, $table, $column, $ids, $column);
                }
            }
        }
    }

    private function collectByColumn(array &$move, array &$handled, string $table, string $column, int $value, string $basis): void
    {
        if (! $this->canCollect($table, $column)) {
            return;
        }
        $this->collect($move, $handled, $table, DB::table($table)->where($column, $value), $basis);
    }

    private function collectByValues(array &$move, array &$handled, string $table, string $column, $values, string $basis): void
    {
        if ($values->isEmpty() || ! $this->canCollect($table, $column)) {
            return;
        }
        $this->collect($move, $handled, $table, DB::table($table)->whereIn($column, $values), $basis);
    }

    private function canCollect(string $table, string $column): bool
    {
        return Schema::hasTable($table) && in_array($column, Schema::getColumnListing($table), true) && in_array('branch_id', Schema::getColumnListing($table), true);
    }

    private function collectByProjectText(array &$move, array &$handled, string $table, string $column, string $projectName, int $sourceBranchId, bool $onlyWithoutProject, string $basis): void
    {
        if (! $this->canCollect($table, $column)) {
            return;
        }
        $query = DB::table($table)->where('branch_id', $sourceBranchId)->where($column, $projectName);
        if ($onlyWithoutProject && in_array('sales_project_id', Schema::getColumnListing($table), true)) {
            $query->whereNull('sales_project_id');
        }
        $this->collect($move, $handled, $table, $query, $basis);
    }

    private function collect(array &$move, array &$handled, string $table, Builder $query, string $basis): void
    {
        foreach ($query->get(['id', 'branch_id']) as $row) {
            if (in_array($row->id, $handled[$table] ?? [], true)) {
                continue;
            }
            $handled[$table][] = $row->id;
            $move[$table][] = ['table' => $table, 'id' => (int) $row->id, 'old_branch_id' => (int) $row->branch_id, 'basis' => $basis];
        }
    }

    /** @return list<string> */
    private function branchTables(): array
    {
        return collect(Schema::getTables())->map(fn (array|string $table): string => is_array($table) ? (string) (array_values($table)[0] ?? '') : $table)->filter(fn (string $table): bool => Schema::hasColumn($table, 'branch_id'))->values()->all();
    }

    /** @return array<string,mixed> */
    private function copyScopedFlags(int $sourceBranchId, int $destinationBranchId): array
    {
        $previous = [];
        foreach (['lead_stages_v3', 'transaction_events_v3', 'dana_talangan_primary_source'] as $key) {
            $setting = AppSetting::query()->where('key', $key)->first();
            if (! $setting || ! is_array($setting->value) || ($setting->value['mode'] ?? null) !== 'branches') {
                continue;
            }
            $ids = collect($setting->value['branch_ids'] ?? [])->map(fn ($id): int => (int) $id);
            if ($ids->contains($sourceBranchId) && ! $ids->contains($destinationBranchId)) {
                $previous[$key] = $setting->value;
                $setting->value = [...$setting->value, 'branch_ids' => $ids->push($destinationBranchId)->unique()->values()->all()];
                $setting->save();
            }
        }

        return $previous;
    }

    private function writeAudit(int $projectId, Branch $destination, array $summary): void
    {
        ActivityLog::query()->create(['causer_id' => null, 'subject_type' => Branch::class, 'subject_id' => $destination->id, 'event' => 'project_branch_split', 'description' => "Proyek {$projectId} dipindahkan ke {$destination->name}.", 'properties' => ['project_id' => $projectId, 'destination_branch_id' => $destination->id, 'counts' => $summary['counts'], 'changes' => $summary['changes'], 'ambiguous_count' => $summary['ambiguous_count'], 'report_path' => $summary['report_path']]]);
    }
}
