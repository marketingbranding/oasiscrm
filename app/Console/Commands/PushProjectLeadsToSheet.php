<?php

namespace App\Console\Commands;

use App\Models\LeadMaster;
use App\Models\SalesLead;
use App\Services\ProjectLeadPushService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('oasis:project-leads:push {--project= : ID proyek (lead_master.id)} {--backfill : Kirim semua lead proyek (dicicil 500 baris per batch)} {--dry-run : Hanya laporkan jumlah tanpa menulis}')]
#[Description('Kirim lead OASIS satu arah ke tab Lead file spreadsheet proyek (WP-3.0c)')]
class PushProjectLeadsToSheet extends Command
{
    public function handle(ProjectLeadPushService $push): int
    {
        $backfill = (bool) $this->option('backfill');
        $dryRun = (bool) $this->option('dry-run');
        $projectOption = $this->option('project');

        if (! $dryRun && ! $push->globalEnabled()) {
            $this->warn('Saklar global kirim lead ke file proyek sedang mati; tidak ada yang dikirim.');

            return self::SUCCESS;
        }

        $projects = LeadMaster::query()
            ->whereHas('spreadsheet', fn ($query) => $query->where('is_active', true))
            ->when(filled($projectOption), fn ($query) => $query->whereKey((int) $projectOption))
            ->orderBy('id')
            ->get();

        if (filled($projectOption) && $projects->isEmpty()) {
            $this->error('Proyek dengan ID tersebut tidak ditemukan atau tidak memiliki file spreadsheet aktif.');

            return self::FAILURE;
        }

        $exit = self::SUCCESS;
        foreach ($projects as $project) {
            $summary = $push->pushProject($project, $backfill, $dryRun);
            $this->line(sprintf(
                '%s: status=%s append=%d update=%d lewati=%d tombstone=%d pindah_proyek=%d fallback=%d%s',
                $project->project_name,
                $summary['status'],
                $summary['appended'],
                $summary['updated'],
                $summary['skipped'],
                $summary['tombstoned'],
                $summary['pindah_proyek'],
                $summary['fallback'],
                $summary['error'] ? ' galat: '.$summary['error'] : '',
            ));
            if ($dryRun) {
                foreach ($summary['fallback_details'] as $field => $values) {
                    $this->line('fallback_'.$field.'='.array_sum($values).' '.json_encode($values, JSON_UNESCAPED_UNICODE));
                }
                foreach (['status', 'proyek', 'sales'] as $field) {
                    $this->line('dipetakan_'.$field.'='.json_encode($summary['mapped_details'][$field] ?? [], JSON_UNESCAPED_UNICODE));
                }
                foreach ($summary['validation_options'] as $field => $options) {
                    $this->line('validasi_'.$field.'='.json_encode($options, JSON_UNESCAPED_UNICODE));
                }
            }
            if ($summary['status'] === 'gagal') {
                $exit = self::FAILURE;
            }
        }

        $withoutProject = SalesLead::query()->whereNull('project_id')->count();
        if ($withoutProject > 0) {
            $this->line("Lead tanpa proyek (dilewati): {$withoutProject}");
        }

        return $exit;
    }
}
