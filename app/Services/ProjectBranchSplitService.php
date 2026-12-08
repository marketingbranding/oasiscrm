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
        if (! $forceOnline && ! app(OperationalMaintenanceService::class)->isActive()) {
            throw new RuntimeException('Mode pemeliharaan operasional wajib aktif. Gunakan --force-online hanya untuk tes.');
        }

        return DB::transaction(function () use ($projectId, $name, $code): array {
            $plan = $this->buildPlan($projectId, $name, $code);
            if ($plan['already_split']) {
                return ['path' => $plan['report_path'] ?? '', 'summary' => $plan];
            }

            $destination = Branch::query()->where('code', $code)->orWhere('name', $name)->first();
            if (! $destination) {
                $destination = Branch::query()->create([
                    'name' => $name,
                    'code' => $code,
                    'is_active' => true,
                    'sheet_id' => null,
                ]);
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

            BranchMigrationState::query()->updateOrCreate(
                ['branch_id' => $destination->id],
                ['state' => BranchMigrationState::STATE_SHEET, 'notes' => "Hasil pemisahan proyek {$projectId} dari cabang {$plan['source_branch_id']}.", 'changed_at' => now()],
            );
            $this->copyScopedFlags((int) $plan['source_branch_id'], $destination->id);
            $this->writeAudit($projectId, $destination, $changes, $plan['ambiguous']);

            $report = [
                'operation' => 'project_branch_split',
                'created_at' => now()->toIso8601String(),
                'project_id' => $projectId,
                'project_name' => $name,
                'source_branch_id' => (int) $plan['source_branch_id'],
                'destination_branch_id' => $destination->id,
                'changes' => $changes,
                'ambiguous' => $plan['ambiguous'],
                'excluded_tables' => self::PROTECTED_TABLES,
            ];
            $path = 'branch-splits/'.now()->format('Ymd_His').'_project_'.$projectId.'.json';
            Storage::disk('local')->put($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return ['path' => $path, 'summary' => [...$plan, 'destination_branch_id' => $destination->id, 'changes' => count($changes)]];
        });
    }

    /** @return array{path:string,summary:array<string,mixed>} */
    public function rollback(string $path): array
    {
        $report = json_decode(Storage::disk('local')->get($path), true, 512, JSON_THROW_ON_ERROR);
        $restored = 0;
        DB::transaction(function () use ($report, &$restored): void {
            foreach ($report['changes'] as $change) {
                if ((int) ($change['new_branch_id'] ?? 0) === 0) {
                    continue;
                }
                $restored += DB::table($change['table'])
                    ->where('id', $change['id'])
                    ->where('branch_id', $change['new_branch_id'])
                    ->update(['branch_id' => $change['old_branch_id'], 'updated_at' => now()]);
            }
            DB::table('lead_master')->where('id', $report['project_id'])->where('branch_id', $report['destination_branch_id'])->update([
                'branch_id' => $report['source_branch_id'],
                'updated_at' => now(),
            ]);
        });

        return ['path' => $path, 'restored' => $restored, 'destination_branch_id' => $report['destination_branch_id']];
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
        $salesLeadIds = DB::table('sales_leads')->where('project_id', $projectId)->pluck('id');
        $applicationIds = DB::table('consumer_applications')->where('project_id', $projectId)->pluck('id');
        $kavlingIds = DB::table('kavlings')->where('project_id', $projectId)->pluck('id');
        $move = [];
        $handled = ['lead_master' => [$projectId]];

        foreach (self::PROJECT_TABLES as $table) {
            $this->collectByColumn($move, $handled, $table, 'project_id', $projectId, 'project_id');
        }
        foreach (self::SALES_LEAD_TABLES as $table) {
            $this->collectByValues($move, $handled, $table, 'sales_lead_id', $salesLeadIds, 'sales_lead_id');
        }
        foreach (self::APPLICATION_TABLES as $table) {
            $this->collectByValues($move, $handled, $table, 'consumer_application_id', $applicationIds, 'consumer_application_id');
        }
        $this->collectByValues($move, $handled, 'consumer_kavling_assignments', 'kavling_id', $kavlingIds, 'kavling_id');
        $this->collectByProjectText($move, $handled, 'leads', 'proyek', (string) $project->project_name, (int) $project->branch_id);
        $this->collectByProjectText($move, $handled, 'content_items', 'project_name', (string) $project->project_name, (int) $project->branch_id);

        $knownTables = array_keys($move);
        $ambiguous = [];
        foreach ($this->branchTables() as $table) {
            if (in_array($table, self::PROTECTED_TABLES, true) || in_array($table, $knownTables, true) || $table === 'lead_master') {
                continue;
            }
            $ids = DB::table($table)->where('branch_id', $project->branch_id)->pluck('id')->all();
            if ($ids !== []) {
                $ambiguous[] = ['table' => $table, 'ids' => $ids, 'basis' => 'branch_id_only', 'reason' => 'Tidak ada relasi pasti ke project_id, sales_lead_id, kavling_id, atau konsumen.'];
            }
        }

        return [
            'project_id' => $projectId,
            'source_branch_id' => (int) $project->branch_id,
            'destination_branch_id' => $destination,
            'already_split' => $alreadySplit,
            'move' => $move,
            'counts' => collect($move)->mapWithKeys(fn (array $rows, string $table): array => [$table => count($rows)])->all(),
            'ambiguous' => $ambiguous,
            'excluded_tables' => self::PROTECTED_TABLES,
            'report_path' => null,
        ];
    }

    private function collectByColumn(array &$move, array &$handled, string $table, string $column, int $value, string $basis): void
    {
        if (! Schema::hasTable($table) || ! in_array($column, Schema::getColumnListing($table), true) || ! in_array('branch_id', Schema::getColumnListing($table), true)) {
            return;
        }
        $this->collect($move, $handled, $table, DB::table($table)->where($column, $value), $basis);
    }

    private function collectByValues(array &$move, array &$handled, string $table, string $column, $values, string $basis): void
    {
        if ($values->isEmpty() || ! Schema::hasTable($table) || ! in_array($column, Schema::getColumnListing($table), true) || ! in_array('branch_id', Schema::getColumnListing($table), true)) {
            return;
        }
        $this->collect($move, $handled, $table, DB::table($table)->whereIn($column, $values), $basis);
    }

    private function collectByProjectText(array &$move, array &$handled, string $table, string $column, string $projectName, int $sourceBranchId): void
    {
        if (! Schema::hasTable($table) || ! in_array($column, Schema::getColumnListing($table), true) || ! in_array('branch_id', Schema::getColumnListing($table), true)) {
            return;
        }
        $this->collect($move, $handled, $table, DB::table($table)->where('branch_id', $sourceBranchId)->where($column, $projectName), 'project_label');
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
        return collect(Schema::getTables())->map(fn (array|string $table): string => is_array($table) ? (string) (array_values($table)[0] ?? '') : $table)
            ->filter(fn (string $table): bool => Schema::hasColumn($table, 'branch_id'))->values()->all();
    }

    private function copyScopedFlags(int $sourceBranchId, int $destinationBranchId): void
    {
        foreach (['lead_stages_v3', 'transaction_events_v3', 'dana_talangan_primary_source'] as $key) {
            $setting = AppSetting::query()->where('key', $key)->first();
            if (! $setting || ! is_array($setting->value) || ($setting->value['mode'] ?? null) !== 'branches') {
                continue;
            }
            $ids = collect($setting->value['branch_ids'] ?? [])->map(fn ($id): int => (int) $id);
            if ($ids->contains($sourceBranchId) && ! $ids->contains($destinationBranchId)) {
                $setting->value = [...$setting->value, 'branch_ids' => $ids->push($destinationBranchId)->unique()->values()->all()];
                $setting->save();
            }
        }
    }

    private function writeAudit(int $projectId, Branch $destination, array $changes, array $ambiguous): void
    {
        ActivityLog::query()->create([
            'causer_id' => null,
            'subject_type' => Branch::class,
            'subject_id' => $destination->id,
            'event' => 'project_branch_split',
            'description' => "Proyek {$projectId} dipindahkan ke {$destination->name}.",
            'properties' => ['project_id' => $projectId, 'destination_branch_id' => $destination->id, 'changes' => count($changes), 'ambiguous' => $ambiguous],
        ]);
    }
}
