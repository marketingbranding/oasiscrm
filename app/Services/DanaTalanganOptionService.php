<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ConsumerApplication;
use App\Models\DanaTalangan;
use App\Models\DatabaseSheetRecord;
use App\Models\Kavling;
use App\Models\LeadMaster;

class DanaTalanganOptionService
{
    public function __construct(
        private readonly ProjectIdentityResolver $projects,
    ) {}

    /**
     * Saran kode kav dari data yang sudah ada di OASIS untuk proyek ini:
     * tabel kavlings, aplikasi konsumen, dana talangan lama, dan salinan
     * data_kav di database_sheet_records. Tidak membaca Google sama sekali.
     *
     * @return array<int, string>
     */
    public function kavlings(Branch $branch, string $projectName): array
    {
        $project = $this->projects->resolveExactOrNull($branch, $projectName);
        if ($project === null) {
            return [];
        }

        $options = [];

        $add = function (?string $code) use (&$options): void {
            $display = trim((string) preg_replace('/\s+/u', ' ', trim((string) $code)));
            $key = $this->normalizeCode($display);
            if ($key !== '' && ! isset($options[$key])) {
                $options[$key] = $display;
            }
        };

        foreach (Kavling::query()->where('project_id', $project->id)->orderBy('kavling_code')->pluck('kavling_code') as $code) {
            $add((string) $code);
        }

        foreach (ConsumerApplication::query()->with('kavling:id,kavling_code')->where('project_id', $project->id)->get(['id', 'kavling_id', 'id_kavling']) as $application) {
            $add($application->kavling?->kavling_code ?? $application->id_kavling);
        }

        foreach (DanaTalangan::query()->where('project_id', $project->id)->whereNotNull('kav')->where('kav', '!=', '')->pluck('kav') as $code) {
            $add((string) $code);
        }

        foreach ($this->dataKavCodes($branch, $project) as $code) {
            $add($code);
        }

        uasort($options, 'strnatcasecmp');

        return array_values($options);
    }

    /**
     * @return array<int, string>
     */
    private function dataKavCodes(Branch $branch, LeadMaster $project): array
    {
        $projectKeys = array_map(fn (string $label): string => $this->normalizeProject($label), $this->projects->labels($project));

        $rows = DatabaseSheetRecord::query()
            ->where('branch_id', $branch->id)
            ->where('sheet_name', 'data_kav')
            ->orderBy('row_number')
            ->pluck('row_data')
            ->all();

        $codes = [];
        foreach ($rows as $row) {
            $rowProject = trim((string) ($row['proyek'] ?? ''));
            $code = trim((string) ($row['kode_kavling'] ?? ''));
            if ($code !== '' && $rowProject !== '' && in_array($this->normalizeProject($rowProject), $projectKeys, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    private function normalizeProject(string $value): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
    }

    private function normalizeCode(string $value): string
    {
        return mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', trim($value)));
    }
}
