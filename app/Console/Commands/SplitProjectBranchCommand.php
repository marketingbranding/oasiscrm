<?php

namespace App\Console\Commands;

use App\Services\ProjectBranchSplitService;
use Illuminate\Console\Command;
use Throwable;

class SplitProjectBranchCommand extends Command
{
    protected $signature = 'oasis:split-project-branch
        {--project= : ID proyek}
        {--name= : Nama cabang tujuan}
        {--code= : Kode cabang tujuan}
        {--dry-run : Pratinjau tanpa perubahan (bawaan)}
        {--execute : Jalankan pemisahan transaksional}
        {--rollback= : Kembalikan dari file laporan}
        {--force-online : Izinkan execute tanpa maintenance, hanya untuk tes}';

    protected $description = 'Memisahkan proyek dan data turunannya ke cabang baru secara aman';

    public function handle(ProjectBranchSplitService $service): int
    {
        try {
            if ($path = $this->option('rollback')) {
                $result = $service->rollback($path);
                $this->info("Rollback selesai: {$result['restored']} baris dipulihkan.");

                return self::SUCCESS;
            }

            $projectId = (int) $this->option('project');
            $name = trim((string) $this->option('name'));
            $code = trim((string) $this->option('code'));
            if ($projectId < 1 || $name === '' || $code === '') {
                $this->error('Opsi --project, --name, dan --code wajib diisi.');

                return self::INVALID;
            }

            if ($this->option('execute')) {
                $result = $service->execute($projectId, $name, $code, (bool) $this->option('force-online'));
                $this->info($result['summary']['already_split'] ? 'Proyek sudah dipisah; tidak ada perubahan.' : "Execute selesai. Laporan: {$result['path']}");
                $this->renderSummary($result['summary']);

                return self::SUCCESS;
            }

            $summary = $service->dryRun($projectId, $name, $code);
            $this->info('DRY-RUN: tidak ada perubahan data atau file.');
            $this->renderSummary($summary);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /** @param array<string,mixed> $summary */
    private function renderSummary(array $summary): void
    {
        $this->table(['Tabel', 'Jumlah', 'Dasar'], collect($summary['move'] ?? [])->map(fn (array $rows, string $table): array => [$table, count($rows), collect($rows)->pluck('basis')->unique()->implode(', ')])->values()->all());
        $this->line('Ambigu: '.count($summary['ambiguous'] ?? []).' tabel/baris tidak dipindah.');
    }
}
