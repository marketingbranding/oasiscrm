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
                $this->line('Tidak dikembalikan: '.count($result['not_restored'] ?? []).' item; cabang baru dipertahankan, flag dan status migrasi dilaporkan bila tidak dipulihkan.');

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
                if ($result['summary']['already_split']) {
                    $this->info('Proyek sudah dipisah ke '.($result['summary']['destination_branch_name'] ?? $name).'; tidak ada perubahan.');

                    return self::SUCCESS;
                }
                $this->info("Execute selesai. Laporan: {$result['path']}");
                $this->renderSummary($result['summary']);

                return self::SUCCESS;
            }

            $summary = $service->dryRun($projectId, $name, $code);
            if ($summary['already_split']) {
                $this->info('Proyek sudah dipisah ke '.($summary['destination_branch_name'] ?? $name).'; tidak ada perubahan.');

                return self::SUCCESS;
            }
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
        $this->line('Ambigu: '.($summary['ambiguous_count'] ?? count($summary['ambiguous'] ?? [])).' baris tidak dipindah.');
        foreach ($summary['ambiguous'] ?? [] as $ambiguous) {
            $this->line("Ambigu {$ambiguous['table']}: {$ambiguous['count']} baris");
        }
        foreach ($summary['sales_users'] ?? [] as $sales) {
            $this->line("Sales Tegal: {$sales['name']} ({$sales['rows']} baris)");
        }
        foreach ($summary['ambiguous_sales'] ?? [] as $sales) {
            $this->line("Sales ambigu: {$sales['name']} ({$sales['reason']})");
        }
        if (! empty($summary['report_path'])) {
            $this->line('Ringkasan audit: '.($summary['changes'] ?? 0).' perubahan; laporan: '.$summary['report_path']);
        }
    }
}
