<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class ExportImportComponentTest extends TestCase
{
    public function test_wp2451_label_matches_available_actions(): void
    {
        $render = fn (bool $export, bool $import): string => Blade::render(
            '<x-crm.export-import export-route="dana-talangan.export" import-route="dana-talangan.import" :can-export="$canExport" :can-import="$canImport" />',
            ['canExport' => $export, 'canImport' => $import],
        );

        $both = $render(true, true);
        $this->assertStringContainsString('↓ Export/Import', $both);
        $this->assertStringContainsString('↓ Export XLSX', $both);
        $this->assertStringContainsString('↑ Import XLSX', $both);

        $exportOnly = $render(true, false);
        $this->assertStringContainsString('↓ Export', $exportOnly);
        $this->assertStringNotContainsString('Export/Import', $exportOnly);
        $this->assertStringNotContainsString('Import XLSX', $exportOnly);

        $importOnly = $render(false, true);
        $this->assertStringContainsString('↑ Import', $importOnly);
        $this->assertStringNotContainsString('Export', $importOnly);
        $this->assertStringContainsString('↑ Import XLSX', $importOnly);
    }
}
