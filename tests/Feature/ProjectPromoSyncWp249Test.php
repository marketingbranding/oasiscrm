<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\ProjectPromo;
use App\Models\ProjectSpreadsheet;
use App\Models\Promo;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\GoogleSheetsApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ProjectPromoSyncWp249Test extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ["[AUTO]\nID Promo", 'Nama Promo', 'Tanggal Mulai', 'Tanggal Selesai', 'Keterangan'];

    public function test_sync_creates_updates_restores_and_marks_missing_promos(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $spreadsheet = $this->spreadsheet($project, 'SHEET-1');

        $changed = $this->promo($project, 'Promo Ubah', '2026-01-01', '2026-06-30');
        $missing = $this->promo($project, 'Promo Hilang', '2026-01-01', '2026-06-30');
        $archived = $this->promo($project, 'Promo Arsip', '2026-01-01', '2026-02-01', now()->subDay());

        $this->fakeGoogle(['SHEET-1' => ['Promo' => [
            self::HEADERS,
            ['260811-(--01', 'Promo Baru', 46245, '', 'DP baru'],
            ['A-2', 'Promo Ubah', '', '2026-12-31', ''],
            ['A-3', 'Promo Arsip', '', '', ''],
        ]]]);

        $this->artisan('oasis:project-promos:sync')
            ->expectsOutputToContain('1 baru, 2 berubah, 0 tetap, 1 hilang')
            ->assertExitCode(0);

        $created = $this->promoNamed($project, 'Promo Baru');
        $this->assertSame('260811-(--01', $created->code);
        $this->assertSame('2026-08-11', $created->start_date->toDateString());
        $this->assertNull($created->end_date);
        $this->assertSame('DP baru', $created->description);

        $this->assertSame('2026-12-31', $changed->fresh()->end_date->toDateString());
        $this->assertNotNull($missing->fresh()->removed_at);
        $this->assertNull($archived->fresh()->removed_at);

        $this->assertNotNull($spreadsheet->fresh()->promo_synced_at);
        $this->assertNull($spreadsheet->fresh()->promo_sync_error);
        $this->assertSame(4, ProjectPromo::where('lead_master_id', $project->id)->count());
    }

    public function test_promo_that_reappears_in_sheet_clears_removed_at(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $this->spreadsheet($project, 'SHEET-1');
        $removed = $this->promo($project, 'Promo Kembali', '2026-01-01', null, now()->subDay());

        $this->fakeGoogle(['SHEET-1' => ['Promo' => [
            self::HEADERS,
            ['A-1', 'Promo Kembali', '', '', ''],
        ]]]);

        $this->artisan('oasis:project-promos:sync')->assertExitCode(0);

        $this->assertNull($removed->fresh()->removed_at);
    }

    public function test_missing_tab_missing_header_and_google_failure_keep_saved_promos_and_do_not_stop_other_projects(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $noTab = $this->project($branch, 'Tanpa Tab');
        $noHeader = $this->project($branch, 'Tanpa Judul');
        $denied = $this->project($branch, 'Ditolak');
        $healthy = $this->project($branch, 'Sehat');

        $this->spreadsheet($noTab, 'SHEET-NOTAB');
        $this->spreadsheet($noHeader, 'SHEET-NOHEADER');
        $this->spreadsheet($denied, 'SHEET-DENIED');
        $this->spreadsheet($healthy, 'SHEET-OK');

        $saved = [
            $this->promo($noTab, 'Promo Tanpa Tab'),
            $this->promo($noHeader, 'Promo Tanpa Judul'),
            $this->promo($denied, 'Promo Ditolak'),
        ];

        $this->fakeGoogle(
            [
                'SHEET-NOTAB' => ['Lead' => [['Nama']]],
                'SHEET-NOHEADER' => ['Promo' => [['[AUTO] ID Promo', 'Kode'], ['A-1', 'X']]],
                'SHEET-OK' => ['Promo' => [self::HEADERS, ['A-9', 'Promo Sehat', '', '', '']]],
            ],
            ['SHEET-DENIED' => new \RuntimeException('akses ditolak', 403)],
        );

        $this->artisan('oasis:project-promos:sync')
            ->expectsOutputToContain('1 baru')
            ->assertExitCode(1);

        foreach ($saved as $promo) {
            $this->assertNull($promo->fresh()->removed_at, 'Promo tersimpan tidak boleh dihapus saat baca gagal.');
        }
        $this->assertStringContainsString('Tab Promo tidak ada', $this->spreadsheetRow($noTab)->promo_sync_error);
        $this->assertStringContainsString('Nama Promo', $this->spreadsheetRow($noHeader)->promo_sync_error);
        $this->assertStringContainsString('Izin ditolak (403)', $this->spreadsheetRow($denied)->promo_sync_error);
        $this->assertNull($this->spreadsheetRow($noTab)->promo_synced_at);
        $this->assertNotNull($this->promoNamed($healthy, 'Promo Sehat')->id);
    }

    public function test_empty_tab_warns_without_removing_saved_promos(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $spreadsheet = $this->spreadsheet($project, 'SHEET-1');
        $saved = $this->promo($project, 'Promo Lama');

        $this->fakeGoogle(['SHEET-1' => ['Promo' => [self::HEADERS]]]);

        $this->artisan('oasis:project-promos:sync')->assertExitCode(0);

        $this->assertNull($saved->fresh()->removed_at);
        $this->assertStringContainsString('belum berisi promo', $spreadsheet->fresh()->promo_sync_error);
    }

    public function test_dry_run_reports_changes_without_writing_anything(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $spreadsheet = $this->spreadsheet($project, 'SHEET-1');
        $saved = $this->promo($project, 'Promo Lama');

        $this->fakeGoogle(['SHEET-1' => ['Promo' => [
            self::HEADERS,
            ['A-1', 'Promo Baru', '', '', ''],
        ]]]);

        $this->artisan('oasis:project-promos:sync', ['--dry-run' => true])
            ->expectsOutputToContain('[dry-run]')
            ->assertExitCode(0);

        $this->assertSame(1, ProjectPromo::query()->count());
        $this->assertNull($saved->fresh()->removed_at);
        $this->assertNull($spreadsheet->fresh()->promo_synced_at);
        $this->assertNull($spreadsheet->fresh()->promo_sync_error);
    }

    public function test_project_tab_is_limited_to_allowed_branches_and_project_access(): void
    {
        [$first, $second] = [$this->branch('Solo', 'SLO'), $this->branch('Jogja', 'JOG')];
        $own = $this->project($first, 'Proyek Solo');
        $foreign = $this->project($second, 'Proyek Jogja');
        $this->spreadsheet($own, 'SHEET-OWN');
        $this->spreadsheet($foreign, 'SHEET-FOREIGN');
        $this->promo($own, 'Promo Proyek Solo', '2026-01-01', null);
        $this->promo($foreign, 'Promo Proyek Jogja', '2026-01-01', null);

        foreach (['admin', 'branch_manager'] as $role) {
            $user = $this->user($role, $first, true);
            $this->actingAs($user)->get(route('promos.index'))
                ->assertOk()
                ->assertSee('Promo Proyek Solo')
                ->assertDontSee('Promo Proyek Jogja');
            $this->actingAs($user)->get(route('promos.index', ['project_id' => $foreign->id]))->assertForbidden();
        }

        $superadmin = $this->user('superadmin', $first);
        $this->actingAs($superadmin)->get(route('promos.index', ['project_id' => $foreign->id]))
            ->assertOk()
            ->assertSee('Promo Proyek Jogja');

        $coordinator = $this->coordinator($first, $own);
        $this->actingAs($coordinator)->get(route('promos.index'))
            ->assertOk()
            ->assertSee('Promo Proyek Solo')
            ->assertDontSee('Promo Proyek Jogja');
        $this->actingAs($coordinator)->get(route('promos.index', ['project_id' => $foreign->id]))->assertForbidden();

        foreach (['sales', 'staff', 'supervisor'] as $role) {
            $this->actingAs($this->user($role, $first, true))->get(route('promos.index'))->assertForbidden();
        }
    }

    public function test_old_branch_tab_still_lists_branch_promos(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $user = $this->user('admin', $branch, true);
        Promo::create(['branch_id' => $branch->id, 'code' => 'BR-1', 'name' => 'Promo Cabang', 'is_active' => true]);

        $this->actingAs($user)->get(route('promos.index', ['tab' => 'branch']))
            ->assertOk()
            ->assertSee('Promo Cabang')
            ->assertSee('Tambah Promo');
    }

    public function test_project_option_limits_sync_to_one_project(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $first = $this->project($branch, 'Proyek Satu');
        $second = $this->project($branch, 'Proyek Dua');
        $this->spreadsheet($first, 'SHEET-1');
        $this->spreadsheet($second, 'SHEET-2');

        $this->fakeGoogle([
            'SHEET-1' => ['Promo' => [self::HEADERS, ['A-1', 'Promo Satu', '', '', '']]],
            'SHEET-2' => ['Promo' => [self::HEADERS, ['A-2', 'Promo Dua', '', '', '']]],
        ]);

        $this->artisan('oasis:project-promos:sync', ['--project' => $first->id])->assertExitCode(0);

        $this->assertNotNull($this->promoNamed($first, 'Promo Satu')->id);
        $this->assertSame(0, ProjectPromo::where('lead_master_id', $second->id)->count());
    }

    public function test_name_column_error_keeps_saved_promos_and_skips_removal(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $spreadsheet = $this->spreadsheet($project, 'SHEET-1');
        $saved = $this->promo($project, 'Promo Lama');

        $this->fakeGoogle(['SHEET-1' => ['Promo' => [
            self::HEADERS,
            ['#REF!', '#N/A', '', '', ''],
            ['A-2', 'Promo Baru', '', '', ''],
        ]]]);

        $this->artisan('oasis:project-promos:sync')->assertExitCode(0);

        $this->assertNull($saved->fresh()->removed_at, 'Nama error tidak boleh membuat promo lama dianggap hilang.');
        $this->assertNotNull($this->promoNamed($project, 'Promo Baru')->id);
        $this->assertStringContainsString('Nama Promo berisi nilai error', $spreadsheet->fresh()->promo_sync_error);
    }

    public function test_id_column_error_keeps_promo_with_blank_code(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $spreadsheet = $this->spreadsheet($project, 'SHEET-1');

        $this->fakeGoogle(['SHEET-1' => ['Promo' => [
            self::HEADERS,
            ['#N/A', 'Promo Tanpa Kode', '', '', ''],
        ]]]);

        $this->artisan('oasis:project-promos:sync')->assertExitCode(0);

        $promo = $this->promoNamed($project, 'Promo Tanpa Kode');
        $this->assertNull($promo->code);
        $this->assertStringContainsString('ID Promo berisi nilai error', $spreadsheet->fresh()->promo_sync_error);
    }

    public function test_save_failure_only_aborts_that_project_and_the_next_project_still_syncs(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $failing = $this->project($branch, 'Proyek Gagal');
        $healthy = $this->project($branch, 'Proyek Sehat');
        $failingSheet = $this->spreadsheet($failing, 'SHEET-FAIL');
        $this->spreadsheet($healthy, 'SHEET-OK');

        $this->fakeGoogle([
            'SHEET-FAIL' => ['Promo' => [self::HEADERS, ['A-1', 'Promo Gagal', '', '', '']]],
            'SHEET-OK' => ['Promo' => [self::HEADERS, ['A-2', 'Promo Sehat', '', '', '']]],
        ]);

        ProjectPromo::creating(function (ProjectPromo $promo) use ($failing): void {
            if ((int) $promo->lead_master_id === $failing->id) {
                throw new \RuntimeException('simulasi gagal simpan');
            }
        });

        try {
            $this->artisan('oasis:project-promos:sync')->assertExitCode(1);
        } finally {
            ProjectPromo::flushEventListeners();
        }

        $this->assertSame(0, ProjectPromo::where('lead_master_id', $failing->id)->count());
        $this->assertStringContainsString('Gagal menyimpan promo', $failingSheet->fresh()->promo_sync_error);
        $this->assertNotNull($this->promoNamed($healthy, 'Promo Sehat')->id, 'Proyek berikutnya harus tetap berhasil.');
    }

    public function test_duplicate_merges_appear_only_in_command_output_not_page_warning(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $spreadsheet = $this->spreadsheet($project, 'SHEET-1');

        $this->fakeGoogle(['SHEET-1' => ['Promo' => [
            self::HEADERS,
            ['A-1', 'Promo Kembar', '11 Agustus 2026', '31 Desember 2026', 'Keterangan lama'],
            ['A-2', 'promo kembar', '1 Juli 2026', '', 'Keterangan baru'],
        ]]]);

        $this->artisan('oasis:project-promos:sync')
            ->expectsOutputToContain('[gabung]')
            ->assertExitCode(0);

        $promo = $this->promoNamed($project, 'Promo Kembar');
        $this->assertSame('2026-07-01', $promo->start_date->toDateString());
        $this->assertNull($promo->end_date);
        $this->assertSame('Keterangan baru', $promo->description);
        $this->assertNull($spreadsheet->fresh()->promo_sync_error);

        $this->actingAs($this->user('superadmin', $branch))->get(route('promos.index'))
            ->assertOk()
            ->assertDontSee('kembar, digabung')
            ->assertDontSee('kembar dengan baris');
    }

    public function test_multi_line_description_is_rendered_with_line_breaks(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $this->spreadsheet($project, 'SHEET-1');
        $promo = $this->promo($project, 'Promo Multi Baris');
        $promo->update(['description' => "Baris satu\nBaris dua"]);

        $this->actingAs($this->user('superadmin', $branch))->get(route('promos.index'))
            ->assertOk()
            ->assertSee('crm-cell-wrap', false)
            ->assertSee("Baris satu\nBaris dua", false);
    }

    public function test_legacy_filter_urls_open_the_branch_tab_and_plain_url_opens_the_project_tab(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $user = $this->user('admin', $branch, true);

        foreach ([['branch_id' => $branch->id], ['status' => 'active'], ['validity' => 'current'], ['search' => 'x']] as $filters) {
            $html = $this->actingAs($user)->get(route('promos.index', $filters))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/tab=branch"[^>]*aria-current="page"/', $html);
            $this->assertDoesNotMatchRegularExpression('/tab=project"[^>]*aria-current="page"/', $html);
        }

        $html = $this->actingAs($user)->get(route('promos.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/tab=project"[^>]*aria-current="page"/', $html);
        $this->assertDoesNotMatchRegularExpression('/tab=branch"[^>]*aria-current="page"/', $html);
    }

    public function test_branch_promo_actions_return_to_branch_tab(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $this->spreadsheet($project, 'SHEET-1');
        $user = $this->user('admin', $branch, true);
        $promo = Promo::create(['branch_id' => $branch->id, 'code' => 'BR-1', 'name' => 'Promo Cabang', 'is_active' => true]);
        $payload = ['branch_id' => $branch->id, 'name' => 'Promo Baru', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true];
        $expected = route('promos.index', ['tab' => 'branch']);

        $this->actingAs($user)->post(route('promos.store'), $payload)->assertRedirect($expected);
        $this->actingAs($user)->put(route('promos.update', $promo), $payload)->assertRedirect($expected);
        $this->actingAs($user)->get(route('promos.create'))->assertOk()->assertSee('tab=branch', false);
        $this->actingAs($user)->get(route('promos.edit', $promo))->assertOk()->assertSee('tab=branch', false);
        $this->actingAs($user)->get(route('promos.import.create'))->assertOk()->assertSee('tab=branch', false);
    }

    public function test_project_list_only_includes_projects_with_active_spreadsheet(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $withSheet = $this->project($branch, 'Proyek Berfile');
        $inactiveSheet = $this->project($branch, 'Proyek File Mati');
        $withoutSheet = $this->project($branch, 'Proyek Tanpa File');
        $this->spreadsheet($withSheet, 'SHEET-1');
        $this->spreadsheet($inactiveSheet, 'SHEET-2')->update(['is_active' => false]);

        $user = $this->user('superadmin', $branch);
        $this->actingAs($user)->get(route('promos.index'))
            ->assertOk()
            ->assertSee('Tampilkan juga yang akan datang dan sudah berakhir')
            ->assertSee('Proyek Berfile')
            ->assertDontSee('Proyek File Mati')
            ->assertDontSee('Proyek Tanpa File');

        ProjectSpreadsheet::query()->update(['is_active' => false]);
        $this->actingAs($user)->get(route('promos.index'))
            ->assertOk()
            ->assertSee('masih memakai promo per cabang');
    }

    public function test_project_tab_wraps_long_name_and_description_for_desktop_and_mobile(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $this->spreadsheet($project, 'SHEET-1');
        $longName = '(1 - 31 Des 26) PERPANJANGAN PROMO DP RP 1,5JT UTJ 500RB (FREE SHM DAN FREE 1X ANGSURAN) PROYEK KUWASEN';
        $promo = $this->promo($project, $longName);
        $promo->update(['description' => "Baris satu\nBaris dua"]);

        $this->actingAs($this->user('superadmin', $branch))->get(route('promos.index', ['semua' => 1]))
            ->assertOk()
            ->assertSee($longName)
            ->assertSee('Baris satu')
            ->assertSee('Baris dua')
            ->assertSee('crm-cell-wrap', false)
            ->assertSee('md:hidden', false)
            ->assertDontSee('style="white-space: pre-line"', false);
    }

    public function test_branch_tab_wraps_long_name_without_changing_its_actions(): void
    {
        $branch = $this->branch('Solo', 'SLO');
        $project = $this->project($branch, 'Proyek Satu');
        $this->spreadsheet($project, 'SHEET-1');
        $longName = '(1 - 31 Des 26) PERPANJANGAN PROMO DP RP 1,5JT UTJ 500RB (FREE SHM DAN FREE 1X ANGSURAN) PROYEK KUWASEN';
        Promo::create(['branch_id' => $branch->id, 'code' => 'BR-9', 'name' => $longName, 'is_active' => true]);

        $this->actingAs($this->user('admin', $branch, true))->get(route('promos.index', ['tab' => 'branch']))
            ->assertOk()
            ->assertSee($longName)
            ->assertSee('crm-cell-wrap', false)
            ->assertSee(route('promos.import.create'), false);
    }

    private function fakeGoogle(array $tablesBySpreadsheet, array $failures = []): void
    {
        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetTitles')->andReturnUsing(function (string $id) use ($tablesBySpreadsheet, $failures): array {
            if (isset($failures[$id])) {
                throw $failures[$id];
            }

            return array_keys($tablesBySpreadsheet[$id] ?? []);
        });
        $google->shouldReceive('batchGetRaw')->andReturnUsing(function (string $id, array $ranges) use ($tablesBySpreadsheet): array {
            $result = [];
            foreach ($ranges as $range) {
                $title = trim(explode('!', $range)[0], "'");
                $result[$title] = $tablesBySpreadsheet[$id][$title] ?? [];
            }

            return $result;
        });

        $google->shouldNotReceive('updateRange', 'batchUpdateRanges', 'appendRows', 'appendRange');

        $this->app->instance(GoogleSheetsApiService::class, $google);
    }

    private function branch(string $name, string $code): Branch
    {
        return Branch::create(['name' => $name, 'code' => $code, 'is_active' => true]);
    }

    private function project(Branch $branch, string $name): LeadMaster
    {
        return LeadMaster::create(['branch_id' => $branch->id, 'project_name' => $name, 'is_active' => true]);
    }

    private function spreadsheet(LeadMaster $project, string $id): ProjectSpreadsheet
    {
        return ProjectSpreadsheet::create(['lead_master_id' => $project->id, 'spreadsheet_id' => $id, 'is_active' => true]);
    }

    private function spreadsheetRow(LeadMaster $project): ProjectSpreadsheet
    {
        return ProjectSpreadsheet::where('lead_master_id', $project->id)->sole();
    }

    private function promo(LeadMaster $project, string $name, ?string $start = null, ?string $end = null, mixed $removedAt = null): ProjectPromo
    {
        return ProjectPromo::create([
            'lead_master_id' => $project->id,
            'code' => 'A-1',
            'name' => $name,
            'name_normalized' => mb_strtolower(trim($name)),
            'start_date' => $start,
            'end_date' => $end,
            'row_number' => 2,
            'removed_at' => $removedAt,
        ]);
    }

    private function promoNamed(LeadMaster $project, string $name): ProjectPromo
    {
        return ProjectPromo::where('lead_master_id', $project->id)->where('name', $name)->sole();
    }

    private function user(string $role, Branch $branch, bool $editable = false): User
    {
        $user = User::factory()->create([
            'role_id' => Role::where('slug', $role)->value('id'),
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $user->branches()->syncWithoutDetaching([$branch->id => ['membership_role' => 'primary', 'can_view' => true, 'can_edit' => $editable]]);

        return $user;
    }

    private function coordinator(Branch $branch, LeadMaster $project): User
    {
        $coordinator = $this->user('sales_coordinator', $branch, true);
        $sales = $this->user('sales', $branch);
        $sales->assignedProjects()->attach($project->id, ['is_primary' => true]);
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);

        return $coordinator;
    }
}
