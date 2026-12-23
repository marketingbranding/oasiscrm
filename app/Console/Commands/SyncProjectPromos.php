<?php

namespace App\Console\Commands;

use App\Services\ProjectPromoSheetSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('oasis:project-promos:sync {--project= : ID proyek (lead_master.id)} {--dry-run : Hanya laporkan tanpa menulis}')]
#[Description('Baca daftar promo per proyek dari tab Promo file spreadsheet proyek (WP-2.49)')]
class SyncProjectPromos extends Command
{
    public function handle(ProjectPromoSheetSyncService $sync): int
    {
        $projectOption = $this->option('project');
        $projectId = filled($projectOption) ? (int) $projectOption : null;
        $dryRun = (bool) $this->option('dry-run');

        $result = $sync->sync($projectId, $dryRun);
        $projects = $result['projects'];

        if ($projects === []) {
            $this->warn($projectId === null
                ? 'Tidak ada file spreadsheet proyek aktif.'
                : "Proyek {$projectId} tidak punya file spreadsheet aktif.");

            return self::SUCCESS;
        }

        $this->table(
            ['Proyek', 'Baru', 'Berubah', 'Tetap', 'Hilang', 'Gabung', 'Peringatan', 'Status'],
            array_map(fn (array $project): array => [
                $project['project_name'],
                $project['created'],
                $project['updated'],
                $project['unchanged'],
                $project['removed'],
                count($project['merges']),
                count($project['warnings']),
                $project['error'] === null ? 'OK' : $project['error'],
            ], $projects),
        );

        foreach ($projects as $project) {
            foreach ($project['warnings'] as $warning) {
                $this->line("  {$project['project_name']}: {$warning}");
            }
            foreach ($project['merges'] as $merge) {
                $this->line("  {$project['project_name']}: [gabung] {$merge}");
            }
        }

        $totals = $result['totals'];
        $this->info(sprintf(
            '%s%d proyek, %d baru, %d berubah, %d tetap, %d hilang, %d peringatan, %d gagal.',
            $dryRun ? '[dry-run] ' : '',
            $totals['projects'],
            $totals['created'],
            $totals['updated'],
            $totals['unchanged'],
            $totals['removed'],
            $totals['warnings'],
            $totals['failed'],
        ));

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
