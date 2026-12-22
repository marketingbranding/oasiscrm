<?php

namespace App\Console\Commands;

use App\Models\LeadMaster;
use App\Services\ProjectSpreadsheetInspector;
use Illuminate\Console\Command;

class InspectProjectSheets extends Command
{
    protected $signature = 'oasis:sheets:inspect {project_id? : ID proyek di lead_master} {--all : Periksa semua proyek aktif yang memiliki file spreadsheet}';

    protected $description = 'Periksa hanya nama tab dan baris judul file spreadsheet per proyek (tanpa membaca data, tanpa menulis)';

    public function handle(ProjectSpreadsheetInspector $inspector): int
    {
        $projectId = $this->argument('project_id');

        if ($projectId !== null && $projectId !== '') {
            $project = LeadMaster::query()->with('spreadsheet')->find($projectId);
            if ($project === null) {
                $this->error('Proyek '.$projectId.' tidak ditemukan.');

                return self::FAILURE;
            }
            $this->inspectOne($inspector, $project);

            return self::SUCCESS;
        }

        $projects = LeadMaster::query()->with('spreadsheet')
            ->where('is_active', true)
            ->whereHas('spreadsheet', fn ($query) => $query->where('is_active', true)->whereNotNull('spreadsheet_id')->where('spreadsheet_id', '!=', ''))
            ->orderBy('id')->get();

        if ($projects->isEmpty()) {
            $this->warn('Tidak ada proyek aktif dengan file spreadsheet.');

            return self::SUCCESS;
        }

        foreach ($projects as $project) {
            $this->inspectOne($inspector, $project);
        }

        return self::SUCCESS;
    }

    private function inspectOne(ProjectSpreadsheetInspector $inspector, LeadMaster $project): void
    {
        if (blank($project->spreadsheet?->spreadsheet_id)) {
            $this->warn($project->project_name.': dilewati (belum ada ID spreadsheet proyek).');

            return;
        }

        $result = $inspector->inspectProject($project);
        if ($result['status'] === 'ok') {
            $missing = $result['required_missing'] === [] ? 'tidak ada' : implode(', ', $result['required_missing']);
            $this->info($project->project_name.': ok, '.$result['tab_count'].' tab, tab wajib hilang: '.$missing.'.');
        } else {
            $this->error($project->project_name.': gagal — '.$result['error']);
            if ($result['share_hint'] !== null) {
                $this->line($result['share_hint']);
            }
        }
    }
}
