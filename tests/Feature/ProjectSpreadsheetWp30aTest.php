<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\ProjectSpreadsheet;
use App\Models\Role;
use App\Models\User;
use App\Services\GoogleSheetsApiService;
use App\Services\ProjectSpreadsheetInspector;
use App\Services\ProjectSpreadsheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProjectSpreadsheetWp30aTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp30a_url_is_accepted_and_only_the_id_is_stored(): void
    {
        $project = $this->project($this->branch());
        $actor = $this->user('superadmin');

        $this->actingAs($actor)->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => 'https://docs.google.com/spreadsheets/d/1AbC_def-123XYZ/edit?usp=sharing#gid=0',
        ])->assertRedirect(route('projects.edit', $project));

        $this->assertDatabaseHas('project_spreadsheets', [
            'lead_master_id' => $project->id,
            'spreadsheet_id' => '1AbC_def-123XYZ',
            'is_active' => true,
        ]);
        $this->assertSame(
            '1AbC_def-123XYZ',
            app(ProjectSpreadsheetService::class)->extractSpreadsheetId('1AbC_def-123XYZ')
        );
        $this->assertGreaterThanOrEqual(1, ActivityLog::query()
            ->where('subject_type', ProjectSpreadsheet::class)
            ->where('subject_id', ProjectSpreadsheet::query()->value('id'))
            ->count());
    }

    public function test_wp30a_clearing_the_field_removes_the_mapping_and_invalid_input_is_rejected(): void
    {
        $project = $this->project($this->branch());
        $actor = $this->user('superadmin');
        ProjectSpreadsheet::create(['lead_master_id' => $project->id, 'spreadsheet_id' => 'FILE1']);

        $this->actingAs($actor)->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => 'bukan url spreadsheet',
        ])->assertSessionHasErrors('spreadsheet_input');
        $this->assertDatabaseHas('project_spreadsheets', ['spreadsheet_id' => 'FILE1']);

        $this->actingAs($actor)->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => '',
        ])->assertRedirect(route('projects.edit', $project));
        $this->assertDatabaseCount('project_spreadsheets', 0);
    }

    public function test_wp30a_non_superadmin_cannot_set_project_spreadsheet(): void
    {
        $project = $this->project($this->branch());

        $this->actingAs($this->user('sales'))->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => 'FILE1',
        ])->assertForbidden();

        $this->assertDatabaseCount('project_spreadsheets', 0);
    }

    public function test_wp30a_project_edit_page_shows_spreadsheet_field(): void
    {
        $project = $this->project($this->branch());

        $this->actingAs($this->user('superadmin'))
            ->get(route('projects.edit', $project))
            ->assertOk()
            ->assertSee('ID spreadsheet proyek')
            ->assertSee('sebagai Editor agar bisa diperiksa dan diisi')
            ->assertDontSee('sebagai Viewer agar bisa diperiksa')
            ->assertSee('Simpan data proyek')
            ->assertSee('Simpan file dan pengiriman lead')
            ->assertSee('name="spreadsheet_input"', false);
    }

    public function test_wp30a_inspect_reads_only_header_row_from_metadata_and_saves_json(): void
    {
        Storage::fake('local');
        $this->useFakeCredentials('kavling-bot@proj.iam.gserviceaccount.com');
        $this->bindFakeGoogle([
            ['title' => 'Akad', 'sheet_id' => 1, 'row_count' => 120, 'column_count' => 9],
            ['title' => 'PSJB', 'sheet_id' => 2, 'row_count' => 50, 'column_count' => 7],
            ['title' => 'trx_master', 'sheet_id' => 3, 'row_count' => 3, 'column_count' => 5],
            ['title' => 'project_registry', 'sheet_id' => 4, 'row_count' => 2, 'column_count' => 4],
            ['title' => 'Data Sales', 'sheet_id' => 5, 'row_count' => 4, 'column_count' => 4],
            ['title' => 'Lead', 'sheet_id' => 6, 'row_count' => 3, 'column_count' => 12],
        ], [
            'Akad' => ['ID Transaksi', 'Nama Konsumen', 'Status'],
            'PSJB' => ['No PSJB', 'Blok'],
            'trx_master' => ['id_transaksi'],
            'project_registry' => ['project_id'],
            'Data Sales' => ['NIK Sales', 'Nama Sales', 'NIK Koordinator', 'Nama Koordinator'],
            'Lead' => ['id_lead', 'nama_promo', 'tanggal_lead', 'sumber_lead', 'kanal_masuk', 'aktivitas_lead', 'nama_konsumen', 'no_hp', 'proyek', 'sales_pic', 'status_lead', 'keterangan'],
        ]);
        $project = $this->project($this->branch(), 'Proyek Periksa');
        $row = ProjectSpreadsheet::create(['lead_master_id' => $project->id, 'spreadsheet_id' => 'FILE1']);

        $this->artisan('oasis:sheets:inspect', ['project_id' => $project->id])->assertSuccessful();

        $row->refresh();
        $this->assertSame('ok', $row->last_status);
        $this->assertNotNull($row->last_checked_at);
        $this->assertNull($row->last_error);

        $path = 'sheet-inspect/'.now()->format('Y-m-d')."/{$project->id}.json";
        Storage::disk('local')->assertExists($path);
        $payload = json_decode(Storage::disk('local')->get($path), true);
        $this->assertSame(6, $payload['tab_count']);
        $this->assertSame([], $payload['required_missing']);
        $this->assertSame(['ID Transaksi', 'Nama Konsumen', 'Status'], $payload['tabs'][0]['headers']);
        $this->assertSame(120, $payload['tabs'][0]['row_count']);

        $fake = app(GoogleSheetsApiService::class);
        $this->assertCount(6, $fake->ranges);
        foreach ($fake->ranges as $range) {
            $this->assertStringEndsWith('!1:1', $range);
            $this->assertStringNotContainsString('2:', $range);
            $this->assertStringNotContainsString('ZZ', $range);
        }
    }

    public function test_wp30a_access_denied_is_recorded_as_gagal_with_share_hint_and_all_continues(): void
    {
        Storage::fake('local');
        $this->useFakeCredentials('kavling-bot@proj.iam.gserviceaccount.com');
        $denied = $this->project($this->branch(), 'Proyek Ditolak');
        $deniedRow = ProjectSpreadsheet::create(['lead_master_id' => $denied->id, 'spreadsheet_id' => 'DENIED']);
        $ok = $this->project($this->branch(), 'Proyek Lolos');
        $okRow = ProjectSpreadsheet::create(['lead_master_id' => $ok->id, 'spreadsheet_id' => 'FILEOK']);

        $this->bindFakeGoogle(
            [
                ['title' => 'Akad', 'sheet_id' => 1, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'PSJB', 'sheet_id' => 2, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'trx_master', 'sheet_id' => 3, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'project_registry', 'sheet_id' => 4, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'Data Sales', 'sheet_id' => 5, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'Lead', 'sheet_id' => 6, 'row_count' => 1, 'column_count' => 12],
            ],
            [
                'Akad' => ['ID'], 'PSJB' => ['ID'], 'trx_master' => ['ID'], 'project_registry' => ['ID'],
                'Data Sales' => ['ID'],
                'Lead' => ['id_lead', 'nama_promo', 'tanggal_lead', 'sumber_lead', 'kanal_masuk', 'aktivitas_lead', 'nama_konsumen', 'no_hp', 'proyek', 'sales_pic', 'status_lead', 'keterangan'],
            ],
            'DENIED',
        );

        $this->artisan('oasis:sheets:inspect', ['--all' => true])->assertSuccessful();

        $deniedRow->refresh();
        $okRow->refresh();
        $this->assertSame('gagal', $deniedRow->last_status);
        $this->assertStringContainsString('403', (string) $deniedRow->last_error);
        $this->assertSame('ok', $okRow->last_status);

        $summary = app(ProjectSpreadsheetInspector::class)->inspectProject($denied->fresh());
        $this->assertSame('gagal', $summary['status']);
        $this->assertStringContainsString('Bagikan file ke kavling-bot@proj.iam.gserviceaccount.com sebagai Editor', (string) $summary['share_hint']);
    }

    public function test_wp30a_projects_without_file_are_skipped(): void
    {
        Storage::fake('local');
        $this->bindFakeGoogle([], []);
        $noFile = $this->project($this->branch(), 'Tanpa File');
        $inactive = $this->project($this->branch(), 'Proyek Nonaktif');
        $inactive->forceFill(['is_active' => false])->saveQuietly();
        $inactiveRow = ProjectSpreadsheet::create(['lead_master_id' => $inactive->id, 'spreadsheet_id' => 'FILEX']);

        $this->artisan('oasis:sheets:inspect', ['--all' => true])->assertSuccessful();
        $this->artisan('oasis:sheets:inspect', ['project_id' => $noFile->id])->assertSuccessful();

        $inactiveRow->refresh();
        $this->assertNull($inactiveRow->last_status);
        $this->assertDatabaseMissing('project_spreadsheets', ['lead_master_id' => $noFile->id]);
    }

    public function test_wp30a_inspect_button_runs_for_superadmin_and_shows_service_account_email(): void
    {
        Storage::fake('local');
        $this->useFakeCredentials('kavling-bot@proj.iam.gserviceaccount.com');
        $this->bindFakeGoogle(
            [
                ['title' => 'Akad', 'sheet_id' => 1, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'PSJB', 'sheet_id' => 2, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'trx_master', 'sheet_id' => 3, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'project_registry', 'sheet_id' => 4, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'Data Sales', 'sheet_id' => 9, 'row_count' => 4, 'column_count' => 3],
                ['title' => 'Lead', 'sheet_id' => 10, 'row_count' => 1, 'column_count' => 12],
            ],
            [
                'Akad' => ['ID'],
                'PSJB' => ['ID'],
                'trx_master' => ['ID'],
                'project_registry' => ['ID'],
                'Data Sales' => ['Nama Sales', 'Cabang', 'Kategori'],
                'Lead' => ['id_lead', 'nama_promo', 'tanggal_lead', 'sumber_lead', 'kanal_masuk', 'aktivitas_lead', 'nama_konsumen', 'no_hp', 'proyek', 'sales_pic', 'status_lead', 'keterangan'],
            ],
        );
        $project = $this->project($this->branch(), 'Proyek Tombol');
        ProjectSpreadsheet::create(['lead_master_id' => $project->id, 'spreadsheet_id' => 'FILEBTN']);
        $actor = $this->user('superadmin');

        $this->actingAs($actor)->get(route('projects.edit', $project))
            ->assertOk()
            ->assertSee('kavling-bot@proj.iam.gserviceaccount.com')
            ->assertSee('Periksa file');

        $this->actingAs($actor)->post(route('projects.spreadsheet.inspect', $project))
            ->assertRedirect(route('projects.edit', $project));

        $this->assertDatabaseHas('project_spreadsheets', ['lead_master_id' => $project->id, 'last_status' => 'ok']);

        $this->actingAs($this->user('sales'))->post(route('projects.spreadsheet.inspect', $project))
            ->assertForbidden();
    }

    public function test_wp30a_branch_level_sheet_id_is_untouched_by_project_spreadsheet_save(): void
    {
        $branch = $this->branch();
        $project = $this->project($branch);
        $actor = $this->user('superadmin');

        $this->actingAs($actor)->put(route('projects.spreadsheet.update', $project), [
            'spreadsheet_input' => 'PROJECT-FILE-1',
        ])->assertRedirect(route('projects.edit', $project));

        $this->assertSame('BRANCH-OLD-FILE', $branch->fresh()->sheet_id);
        $this->assertDatabaseHas('project_spreadsheets', ['lead_master_id' => $project->id, 'spreadsheet_id' => 'PROJECT-FILE-1']);
    }

    public function test_wp30a_missing_lead_tab_is_gagal_with_reason(): void
    {
        Storage::fake('local');
        $this->bindFakeGoogle(
            [
                ['title' => 'Akad', 'sheet_id' => 1, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'PSJB', 'sheet_id' => 2, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'trx_master', 'sheet_id' => 3, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'project_registry', 'sheet_id' => 4, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'Data Sales', 'sheet_id' => 9, 'row_count' => 4, 'column_count' => 3],
            ],
            ['Akad' => ['ID'], 'PSJB' => ['ID'], 'trx_master' => ['ID'], 'project_registry' => ['ID'], 'Data Sales' => ['Nama Sales', 'Cabang', 'Kategori']],
        );
        $project = $this->project($this->branch(), 'Tanpa Tab Lead');
        $row = ProjectSpreadsheet::create(['lead_master_id' => $project->id, 'spreadsheet_id' => 'FILE-NOLEAD']);

        $summary = app(ProjectSpreadsheetInspector::class)->inspectProject($project->fresh());

        $this->assertSame('gagal', $summary['status']);
        $this->assertStringContainsString('Tab wajib tidak ada: Lead', (string) $summary['error']);
        $row->refresh();
        $this->assertSame('gagal', $row->last_status);
        $this->assertStringContainsString('Tab wajib tidak ada', (string) $row->last_error);
    }

    public function test_wp30a_missing_lead_column_is_gagal_with_reason(): void
    {
        Storage::fake('local');
        $this->bindFakeGoogle(
            [
                ['title' => 'Akad', 'sheet_id' => 1, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'PSJB', 'sheet_id' => 2, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'trx_master', 'sheet_id' => 3, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'project_registry', 'sheet_id' => 4, 'row_count' => 1, 'column_count' => 1],
                ['title' => 'Data Sales', 'sheet_id' => 9, 'row_count' => 4, 'column_count' => 3],
                ['title' => 'Lead', 'sheet_id' => 10, 'row_count' => 1, 'column_count' => 11],
            ],
            [
                'Akad' => ['ID'], 'PSJB' => ['ID'], 'trx_master' => ['ID'], 'project_registry' => ['ID'],
                'Data Sales' => ['Nama Sales', 'Cabang', 'Kategori'],
                'Lead' => ['id_lead', 'nama_promo', 'tanggal_lead', 'sumber_lead', 'kanal_masuk', 'aktivitas_lead', 'nama_konsumen', 'proyek', 'sales_pic', 'status_lead', 'keterangan'],
            ],
        );
        $project = $this->project($this->branch(), 'Kolom Hilang');
        $row = ProjectSpreadsheet::create(['lead_master_id' => $project->id, 'spreadsheet_id' => 'FILE-NOCOL']);

        $summary = app(ProjectSpreadsheetInspector::class)->inspectProject($project->fresh());

        $this->assertSame('gagal', $summary['status']);
        $this->assertStringContainsString('Kolom wajib hilang pada tab Lead: no_hp', (string) $summary['error']);
        $this->assertStringContainsString('Kolom wajib hilang', (string) $row->fresh()->last_error);
    }

    public function test_wp30a_not_found_is_gagal_with_reason(): void
    {
        Storage::fake('local');
        $this->bindFakeGoogle([], [], null, 'MISSING-FILE');
        $project = $this->project($this->branch(), 'File Hilang');
        $row = ProjectSpreadsheet::create(['lead_master_id' => $project->id, 'spreadsheet_id' => 'MISSING-FILE']);

        $summary = app(ProjectSpreadsheetInspector::class)->inspectProject($project->fresh());

        $this->assertSame('gagal', $summary['status']);
        $this->assertStringContainsString('File tidak ditemukan (404)', (string) $summary['error']);
        $this->assertStringContainsString('File tidak ditemukan', (string) $row->fresh()->last_error);
    }

    private function bindFakeGoogle(array $metadata, array $headers, ?string $deniedSpreadsheetId = null, ?string $notFoundSpreadsheetId = null): object
    {
        $fake = new class($metadata, $headers, $deniedSpreadsheetId, $notFoundSpreadsheetId) extends GoogleSheetsApiService
        {
            /** @var list<string> */
            public array $ranges = [];

            public function __construct(private readonly array $metadata, private readonly array $headers, private readonly ?string $deniedId = null, private readonly ?string $notFoundId = null) {}

            public function sheetMetadata(string $spreadsheetId): array
            {
                if ($this->deniedId !== null && $spreadsheetId === $this->deniedId) {
                    throw new \RuntimeException('403 The caller does not have permission');
                }
                if ($this->notFoundId !== null && $spreadsheetId === $this->notFoundId) {
                    throw new \RuntimeException('404 Requested entity was not found');
                }

                return $this->metadata;
            }

            public function batchGetRaw(string $spreadsheetId, array $ranges, string $valueRenderOption = 'FORMATTED_VALUE'): array
            {
                $this->ranges = $ranges;
                $result = [];
                foreach ($this->metadata as $sheet) {
                    $result[$sheet['title']] = [$this->headers[$sheet['title']] ?? []];
                }

                return $result;
            }
        };
        $this->app->instance(GoogleSheetsApiService::class, $fake);

        return $fake;
    }

    private function useFakeCredentials(string $email): void
    {
        $path = sys_get_temp_dir().'/wp30a-service-account.json';
        file_put_contents($path, json_encode(['type' => 'service_account', 'client_email' => $email]));
        config(['services.google_sheets.credentials_path' => $path]);
    }

    private function branch(): Branch
    {
        return Branch::query()->create([
            'name' => 'Solo',
            'code' => 'SLO30'.random_int(100, 999),
            'sheet_id' => 'BRANCH-OLD-FILE',
            'is_active' => true,
        ]);
    }

    private function project(Branch $branch, string $name = 'Proyek Tiga Puluh'): LeadMaster
    {
        return LeadMaster::query()->create([
            'branch_id' => $branch->id,
            'project_name' => $name,
            'is_active' => true,
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('slug', $role)->value('id'),
            'password_changed_at' => now(),
            'account_status' => 'active',
        ]);
    }
}
