<?php

namespace Tests\Feature;

use App\Imports\DanaTalanganImport;
use App\Models\Branch;
use App\Models\DanaTalangan;
use App\Models\DanaTalanganBridgeSetting;
use App\Models\DanaTalanganPayment;
use App\Models\LeadMaster;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\DanaTalanganBridgeService;
use App\Services\OptimisticLockService;
use App\Support\DanaTalanganMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DanaTalanganInteractionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeGoogleSheets();
        config([
            'services.google_sheets.dana_talangan_spreadsheet_id' => 'spreadsheet-id',
            'services.google_sheets.dana_talangan_sheet_name' => 'Talangan',
            'services.google_sheets.dana_talangan_project_branches' => [],
        ]);
    }

    private function makeBranchAndUser(): array
    {
        $branch = Branch::create(['name' => 'Cabang Test', 'code' => 'TEST', 'is_active' => true]);
        $user = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'admin')->value('id'),
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);

        return [$branch, $user];
    }

    private function makeProject(Branch $branch, string $name = 'Proyek Test'): LeadMaster
    {
        return LeadMaster::create(['branch_id' => $branch->id, 'project_name' => $name, 'is_active' => true]);
    }

    private function makeRecord(Branch $branch, User $user): DanaTalangan
    {
        return DanaTalangan::create([
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Konsumen Test',
            'project_name' => 'Proyek Test',
            'pinjam_nama' => false,
            'konfirmasi_keuangan' => false,
            'branch_id' => $branch->id,
            'status' => 'sanggup',
            'created_by' => $user->id,
        ]);
    }

    public function test_dormant_spreadsheet_sync_hides_and_blocks_dana_retry(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => false]);
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['sync_status' => 'sync_failed']);

        $this->actingAs($user)
            ->get(route('dana-talangan.index'))
            ->assertOk()
            ->assertDontSee('Kirim Ulang');

        $this->actingAs($user)
            ->postJson(route('dana-talangan.retry', $record))
            ->assertNotFound();
    }

    public function test_import_rejects_unknown_status_without_mutation(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek', 'Pinjam Nama', 'Pekerjaan', 'Status Kawin', 'Umur', 'Marketing', 'TGL Komitmen', 'Penyelesaian', 'Konfirmasi', 'Status Cicilan'],
            [1, '2026-08-31', 'Status Tidak Valid', '', 'Proyek Test', 'TIDAK', '', '', '', '', '', '', 'TIDAK', 'unknown'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'dana-import-');
        (new Xlsx($spreadsheet))->save($path);

        $this->actingAs($user);
        $result = DanaTalanganImport::import($path, $branch->id, [], [$branch->id], [$project->id]);
        unlink($path);

        $this->assertSame(0, $result['imported']);
        $this->assertSame(["Baris 2: Status cicilan tidak valid ('unknown')."], $result['errors']);
        $this->assertDatabaseCount('dana_talangans', 0);
    }

    public function test_import_requires_exact_authorized_project_without_mutation(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $otherBranch = Branch::create(['name' => 'Cabang Lain Dana', 'code' => 'CLD', 'is_active' => true]);
        $otherProject = $this->makeProject($otherBranch, 'Proyek Lain');
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek', 'Pinjam Nama', 'Pekerjaan', 'Status Kawin', 'Umur', 'Marketing', 'TGL Komitmen', 'Penyelesaian', 'Konfirmasi', 'Status Cicilan'],
            [1, '2026-08-31', 'Tanpa Proyek', '', '', 'TIDAK', '', '', '', '', '', '', 'TIDAK', 'sanggup'],
            [2, '2026-08-31', 'Proyek Asing', '', 'Proyek Tak Ada', 'TIDAK', '', '', '', '', '', '', 'TIDAK', 'sanggup'],
            [3, '2026-08-31', 'Proyek Cabang Lain', '', 'Proyek Lain', 'TIDAK', '', '', '', '', '', '', 'TIDAK', 'sanggup'],
            [4, '2026-08-31', 'Proyek Di Luar Cakupan', '', 'Proyek Test', 'TIDAK', '', '', '', '', '', '', 'TIDAK', 'sanggup'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'dana-import-');
        (new Xlsx($spreadsheet))->save($path);

        $this->actingAs($user);
        $result = DanaTalanganImport::import($path, $branch->id, [], [$branch->id], [$otherProject->id]);
        unlink($path);

        $this->assertSame(0, $result['imported']);
        $this->assertSame('Baris 2: Proyek wajib diisi.', $result['errors'][0]);
        $this->assertSame('Baris 3: Proyek harus cocok tepat dengan satu proyek aktif pada cabang.', $result['errors'][1]);
        $this->assertSame('Baris 4: Proyek harus cocok tepat dengan satu proyek aktif pada cabang.', $result['errors'][2]);
        $this->assertSame('Baris 5: Proyek tidak termasuk cakupan pengelolaan Anda.', $result['errors'][3]);
        $this->assertDatabaseCount('dana_talangans', 0);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek', 'Pinjam Nama', 'Pekerjaan', 'Status Kawin', 'Umur', 'Marketing', 'TGL Komitmen', 'Penyelesaian', 'Konfirmasi', 'Status Cicilan'],
            [1, '2026-08-31', 'Proyek Diizinkan', '', 'proyek   test', 'YA', '', '', '', '', '', '', 'TIDAK', 'lunas'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'dana-import-');
        (new Xlsx($spreadsheet))->save($path);

        $result = DanaTalanganImport::import($path, $branch->id, [], [$branch->id], [$project->id]);
        unlink($path);

        $this->assertSame(1, $result['imported'], implode('; ', $result['errors']));
        $record = DanaTalangan::query()->sole();
        $this->assertSame($project->id, $record->project_id);
        $this->assertSame('Proyek Test', $record->project_name);
        $this->assertSame($branch->id, $record->branch_id);
    }

    public function test_import_validates_age_booleans_and_commitment_date_without_mutation(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek', 'Pinjam Nama', 'Pekerjaan', 'Status Kawin', 'Umur', 'Marketing', 'TGL Komitmen', 'Penyelesaian', 'Konfirmasi', 'Status Cicilan'],
            [1, '2026-08-31', 'Umur Huruf', '', 'Proyek Test', 'TIDAK', '', '', 'abc', '', '', '', 'TIDAK', 'sanggup'],
            [2, '2026-08-31', 'Umur Terlalu Besar', '', 'Proyek Test', 'TIDAK', '', '', 200, '', '', '', 'TIDAK', 'sanggup'],
            [3, '2026-08-31', 'Pinjam Asing', '', 'Proyek Test', 'MUNGKIN', '', '', '', '', '', '', 'TIDAK', 'sanggup'],
            [4, '2026-08-31', 'Konfirmasi Asing', '', 'Proyek Test', 'TIDAK', '', '', '', '', '', '', 'MUNGKIN', 'sanggup'],
            [5, '2026-08-31', 'Komitmen Rusak', '', 'Proyek Test', 'TIDAK', '', '', '', '', 'segera', '', 'TIDAK', 'sanggup'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'dana-import-');
        (new Xlsx($spreadsheet))->save($path);

        $this->actingAs($user);
        $result = DanaTalanganImport::import($path, $branch->id, [], [$branch->id], [$project->id]);
        unlink($path);

        $this->assertSame(0, $result['imported']);
        $this->assertSame("Baris 2: Umur harus berupa angka ('abc').", $result['errors'][0]);
        $this->assertSame("Baris 3: Umur harus antara 0 dan 150 ('200').", $result['errors'][1]);
        $this->assertSame("Baris 4: Pinjam Nama hanya boleh YA atau TIDAK ('MUNGKIN').", $result['errors'][2]);
        $this->assertSame("Baris 5: Konfirmasi hanya boleh YA atau TIDAK ('MUNGKIN').", $result['errors'][3]);
        $this->assertSame("Baris 6: TGL Komitmen tidak valid ('segera').", $result['errors'][4]);
        $this->assertDatabaseCount('dana_talangans', 0);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek', 'Pinjam Nama', 'Pekerjaan', 'Status Kawin', 'Umur', 'Marketing', 'TGL Komitmen', 'Penyelesaian', 'Konfirmasi', 'Status Cicilan'],
            [1, '2026-08-31', 'Baris Valid', '', 'Proyek Test', 'YA', '', '', 45, '', '2026-08-30', '', 'TIDAK', 'sanggup'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'dana-import-');
        (new Xlsx($spreadsheet))->save($path);

        $result = DanaTalanganImport::import($path, $branch->id, [], [$branch->id], [$project->id]);
        unlink($path);

        $this->assertSame(1, $result['imported'], implode('; ', $result['errors']));
        $record = DanaTalangan::query()->sole();
        $this->assertSame(45, $record->umur);
        $this->assertTrue($record->pinjam_nama);
        $this->assertFalse($record->konfirmasi_keuangan);
        $this->assertSame('2026-08-30', $record->tgl_komitmen->format('Y-m-d'));
    }

    public function test_import_normalizes_current_workbook_money_age_and_blank_status(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek', 'Pinjam Nama', 'Pekerjaan', 'Status Kawin', 'Umur', 'Marketing', 'TGL Komitmen', 'Nominal', 'Penyelesaian', 'Konfirmasi', 'Status Cicilan'],
            [1, '2026-08-31', 'Nominal Plain', '', 'Proyek Test', 'TIDAK', '', '', 25, '', '', '1100000', '', 'TIDAK', ''],
            [2, '2026-08-31', 'Nominal Comma', '', 'Proyek Test', 'TIDAK', '', '', '25 th', '', '', '1,100,000', '', 'TIDAK', 'Sanggup'],
            [3, '2026-08-31', 'Nominal Currency', '', 'Proyek Test', 'TIDAK', '', '', 30, '', '', 'Rp1,072,173', '', 'YA', 'Lunas'],
            [4, '2026-08-31', 'Nominal Decimal', '', 'Proyek Test', 'TIDAK', '', '', 31, '', '', '9876543210.99', '', 'YA', 'Tidak Sanggup'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'dana-import-');
        (new Xlsx($spreadsheet))->save($path);

        $this->actingAs($user);
        $result = DanaTalanganImport::import($path, $branch->id, [], [$branch->id], [$project->id]);
        unlink($path);

        $this->assertSame(4, $result['imported'], implode('; ', $result['errors']));
        $this->assertSame([], $result['errors']);
        $this->assertSame('1100000.00', (string) DanaTalangan::where('nama_konsumen', 'Nominal Plain')->sole()->nominal);
        $this->assertSame('1100000.00', (string) DanaTalangan::where('nama_konsumen', 'Nominal Comma')->sole()->nominal);
        $this->assertSame('1072173.00', (string) DanaTalangan::where('nama_konsumen', 'Nominal Currency')->sole()->nominal);
        $this->assertSame('9876543210.99', (string) DanaTalangan::where('nama_konsumen', 'Nominal Decimal')->sole()->nominal);
        $this->assertSame(25, DanaTalangan::where('nama_konsumen', 'Nominal Comma')->sole()->umur);
        $this->assertSame('belum_ditentukan', DanaTalangan::where('nama_konsumen', 'Nominal Plain')->sole()->status);
        $this->assertSame('sanggup', DanaTalangan::where('nama_konsumen', 'Nominal Comma')->sole()->status);
        $this->assertSame('lunas', DanaTalangan::where('nama_konsumen', 'Nominal Currency')->sole()->status);
        $this->assertSame('tidak_sanggup', DanaTalangan::where('nama_konsumen', 'Nominal Decimal')->sole()->status);
    }

    public function test_import_rejects_decimal_and_scientific_age_without_mutation(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek', 'Pinjam Nama', 'Pekerjaan', 'Status Kawin', 'Umur', 'Marketing', 'TGL Komitmen', 'Penyelesaian', 'Konfirmasi', 'Status Cicilan'],
            [1, '2026-08-31', 'Umur Desimal', '', 'Proyek Test', 'TIDAK', '', '', 45.9, '', '', '', 'TIDAK', 'sanggup'],
            [2, '2026-08-31', 'Umur Ilmiah', '', 'Proyek Test', 'TIDAK', '', '', '1e2', '', '', '', 'TIDAK', 'sanggup'],
        ]);
        $spreadsheet->getActiveSheet()->getCell('I3')->setValueExplicit('1e2', DataType::TYPE_STRING);
        $path = tempnam(sys_get_temp_dir(), 'dana-import-');
        (new Xlsx($spreadsheet))->save($path);

        $this->actingAs($user);
        $result = DanaTalanganImport::import($path, $branch->id, [], [$branch->id], [$project->id]);
        unlink($path);

        $this->assertSame(0, $result['imported']);
        $this->assertSame([
            "Baris 2: Umur harus berupa angka ('45.9').",
            "Baris 3: Umur harus berupa angka ('1e2').",
        ], $result['errors']);
        $this->assertDatabaseCount('dana_talangans', 0);
    }

    public function test_import_accepts_integer_and_blank_age(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek', 'Pinjam Nama', 'Pekerjaan', 'Status Kawin', 'Umur', 'Marketing', 'TGL Komitmen', 'Penyelesaian', 'Konfirmasi', 'Status Cicilan'],
            [1, '2026-08-31', 'Umur Bulat', '', 'Proyek Test', 'TIDAK', '', '', 45, '', '', '', 'TIDAK', 'sanggup'],
            [2, '2026-08-31', 'Umur Kosong', '', 'Proyek Test', 'TIDAK', '', '', '', '', '', '', 'TIDAK', 'sanggup'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'dana-import-');
        (new Xlsx($spreadsheet))->save($path);

        $this->actingAs($user);
        $result = DanaTalanganImport::import($path, $branch->id, [], [$branch->id], [$project->id]);
        unlink($path);

        $this->assertSame(2, $result['imported'], implode('; ', $result['errors']));
        $this->assertSame([], $result['errors']);
        $this->assertSame(45, DanaTalangan::query()->where('nama_konsumen', 'Umur Bulat')->value('umur'));
        $this->assertNull(DanaTalangan::query()->where('nama_konsumen', 'Umur Kosong')->value('umur'));
    }

    public function test_page_alpine_attribute_is_complete_and_does_not_render_javascript_as_text(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $this->makeRecord($branch, $user);

        $response = $this->actingAs($user)->get(route('dana-talangan.index'));
        $html = $response->getContent();

        $response->assertOk();
        $this->assertMatchesRegularExpression('/<h1 class="crm-page-header-title">\s*Dana Talangan\s*<\/h1>/', $html);
        $this->assertMatchesRegularExpression('/<div x-data="danaTalanganPage\(crmDetailModal\([^\"]+\)\)">/', $html);
        $this->assertStringContainsString('"modalFocusSelector"', $html);

        $visibleHtml = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $html);
        $visibleText = html_entity_decode(strip_tags($visibleHtml));
        $this->assertStringNotContainsString('modalFocusSelector:', $visibleText);
        $this->assertStringNotContainsString('lockModalScroll()', $visibleText);
        $this->assertStringNotContainsString('async loadEditKavlings', $visibleText);
    }

    public function test_nominal_is_available_in_forms_list_detail_export_and_template(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $record = $this->makeRecord($branch, $user);
        $record->update([
            'project_id' => $project->id,
            'nominal' => '9876543210.99',
        ]);

        $this->assertSame('Rp9.876.543.210,99', $record->fresh()->formattedNominal());

        $create = $this->actingAs($user)->get(route('dana-talangan.create'));
        // WP-2.35: nominal tampil terformat Rp dengan hidden angka murni.
        $create->assertOk()->assertSee('name="nominal"', false)->assertSee('id="nominal-display"', false)->assertSee('Rp', false);

        $edit = $this->actingAs($user)->get(route('dana-talangan.edit', $record));
        $edit->assertOk()->assertSee('name="nominal"', false)->assertSee('9876543210.99', false);

        $index = $this->actingAs($user)->get(route('dana-talangan.index'));
        $index->assertOk()->assertSee('Nominal')->assertSee('Rp9.876.543.210,99');

        $detail = $this->actingAs($user)->getJson(route('dana-talangan.detail', $record));
        $detail->assertOk()->assertJsonPath('nominal', '9876543210.99');

        $export = $this->actingAs($user)->get(route('dana-talangan.export'));
        $sheet = IOFactory::load($export->baseResponse->getFile()->getPathname())->getActiveSheet();
        $headers = $sheet->rangeToArray('A1:Z1')[0];
        $nominalColumn = array_search('Nominal', $headers, true);
        $this->assertNotFalse($nominalColumn);
        $nominalCell = Coordinate::stringFromColumnIndex($nominalColumn + 1).'2';
        $this->assertSame('9876543210.99', (string) $sheet->getCell($nominalCell)->getValue());

        $template = $this->actingAs($user)->get(route('dana-talangan.export-template'));
        $templateSheet = IOFactory::load($template->baseResponse->getFile()->getPathname())->getActiveSheet();
        $templateHeaders = $templateSheet->rangeToArray('A1:Z1')[0];
        $this->assertContains('Nominal', $templateHeaders);
        $this->assertSame('"belum_ditentukan,sanggup,tidak_sanggup,lunas"', $templateSheet->getCell('P2')->getDataValidation()->getFormula1());
    }

    public function test_marketing_and_date_filters_drive_summary_and_export(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        $sanggup = $this->makeRecord($branch, $user);
        $sanggup->update([
            'project_id' => $project->id,
            'tanggal' => $today,
            'nama_konsumen' => 'Marketing Ardo Sanggup',
            'nama_marketing' => 'Ardo',
            'nominal' => '1100000.00',
            'tgl_komitmen' => $today,
            'status' => 'sanggup',
        ]);

        $blankStatus = $this->makeRecord($branch, $user);
        $blankStatus->update([
            'project_id' => $project->id,
            'tanggal' => $yesterday,
            'nama_konsumen' => 'Marketing Ardo Belum Ditentukan',
            'nama_marketing' => 'Ardo',
            'nominal' => '300.00',
            'tgl_komitmen' => $yesterday,
            'status' => 'belum_ditentukan',
        ]);

        $otherMarketing = $this->makeRecord($branch, $user);
        $otherMarketing->update([
            'project_id' => $project->id,
            'tanggal' => $today,
            'nama_konsumen' => 'Marketing Budi Lunas',
            'nama_marketing' => 'Budi',
            'nominal' => '200.00',
            'tgl_komitmen' => now()->addDay()->toDateString(),
            'status' => 'lunas',
        ]);

        $query = [
            'marketing' => 'Ardo',
            'filter_mode' => 'date',
            'date_from' => $yesterday,
            'date_to' => $today,
        ];
        $response = $this->actingAs($user)->get(route('dana-talangan.index', $query));

        $response->assertOk()->assertSee('Marketing: Ardo');
        $this->assertSame(
            ['Marketing Ardo Sanggup', 'Marketing Ardo Belum Ditentukan'],
            collect($response->viewData('records')->items())->pluck('nama_konsumen')->all(),
        );
        $this->assertSame([
            'total' => 2,
            'nominal' => '1100300.00',
            'sanggup' => 1,
            'tidak_sanggup' => 0,
            'lunas' => 0,
            'belum_ditentukan' => 1,
            'upcoming_commitments' => 1,
            'overdue_commitments' => 1,
        ], $response->viewData('summary'));

        $export = $this->actingAs($user)->get(route('dana-talangan.export', $query));
        $sheet = IOFactory::load($export->baseResponse->getFile()->getPathname())->getActiveSheet();
        $names = array_column($sheet->rangeToArray('C2:C'.$sheet->getHighestRow()), 0);
        $this->assertSame(['Marketing Ardo Sanggup', 'Marketing Ardo Belum Ditentukan'], $names);

        $blankStatus = $this->actingAs($user)->get(route('dana-talangan.index', [...$query, 'status' => 'belum_ditentukan']));
        $blankStatus->assertOk()->assertSee('Status: Belum Ditentukan');
        $this->assertSame(['Marketing Ardo Belum Ditentukan'], collect($blankStatus->viewData('records')->items())->pluck('nama_konsumen')->all());
        $this->assertSame('9876543211.00', DanaTalanganMoney::sum(['9876543210.99', '0.01']));
    }

    public function test_rendering_fix_changelog_is_unique_and_visible(): void
    {
        [, $user] = $this->makeBranchAndUser();

        $this->assertSame(1, app('db')->table('changelogs')
            ->whereNull('version')
            ->where('title', 'Tampilan Dana Talangan Kembali Normal')
            ->count());

        $this->actingAs($user)->get(route('changelogs.index'))
            ->assertOk()
            ->assertSeeText('Tampilan Dana Talangan Kembali Normal');
    }

    public function test_import_validation_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Validasi Impor Lebih Ketat';
        $migration = require database_path('migrations/2026_09_10_000006_fix_import_validation_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        [, $user] = $this->makeBranchAndUser();
        $this->actingAs($user)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    public function test_add_modal_wires_focus_trap_and_escape_close(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $this->makeRecord($branch, $user);

        $html = $this->actingAs($user)->get(route('dana-talangan.index'))->getContent();

        $this->assertStringContainsString('x-ref="addModalPanel"', $html);
        $this->assertStringContainsString('@keydown.tab="trapModalFocus($event, \'addModalPanel\')"', $html);
        $this->assertStringContainsString('@keydown.escape.window="closeAddModal()"', $html);
        $this->assertStringContainsString("openModal('addModalPanel', \$refs.addTrigger)", $html);
    }

    public function test_edit_modal_wires_focus_trap_and_escape_close(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $this->makeRecord($branch, $user);

        $html = $this->actingAs($user)->get(route('dana-talangan.index'))->getContent();

        $this->assertStringContainsString('x-ref="editModalPanel"', $html);
        $this->assertStringContainsString('@keydown.tab="trapModalFocus($event, \'editModalPanel\')"', $html);
        $this->assertStringContainsString('@keydown.escape.window="closeEditModal()"', $html);
        $this->assertMatchesRegularExpression('/@click="openEdit\(.+?\$event\.currentTarget\)"/', $html);
    }

    public function test_filter_modal_wires_focus_trap_and_escape_close(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $this->makeRecord($branch, $user);

        $html = $this->actingAs($user)->get(route('dana-talangan.index'))->getContent();

        $this->assertStringContainsString('x-ref="filterModalPanel"', $html);
        $this->assertStringContainsString('@keydown.tab="trapModalFocus($event, \'filterModalPanel\')"', $html);
        $this->assertStringContainsString('@keydown.escape.window="closeFilterModal()"', $html);
        $this->assertStringContainsString("openModal('filterModalPanel', \$refs.filterTrigger)", $html);
    }

    public function test_shared_scroll_lock_and_trigger_focus_restoration_contracts(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $this->makeRecord($branch, $user);

        $html = $this->actingAs($user)->get(route('dana-talangan.index'))->getContent();
        $source = file_get_contents(resource_path('js/dana-talangan.js'));

        $this->assertStringContainsString('danaTalanganPage', $html);
        $this->assertStringContainsString('window.oasisBodyScroll?.lock(this.modalScrollOwner)', $source);
        $this->assertStringContainsString('window.oasisBodyScroll?.unlock(this.modalScrollOwner)', $source);
        $this->assertStringContainsString('modalTriggers', $source);
        $this->assertStringContainsString('trigger?.focus()', $source);
        $this->assertStringContainsString('firstFocusable(panel)', $source);
        $this->assertStringContainsString('if (!this.filterOpen) return;', $source);
        $this->assertStringContainsString('if (!this.adding) return;', $source);
        $this->assertSame(1, substr_count($source, 'openEdit(record, trigger)'));
        $this->assertSame(1, substr_count($source, 'async loadEditKavlings(preserve = false)'));
        $this->assertSame(1, substr_count($source, 'closeEditModal()'));
    }

    public function test_detail_fetch_failure_uses_oasis_feedback_without_native_alert(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $this->makeRecord($branch, $user);

        $html = $this->actingAs($user)->get(route('dana-talangan.index'))->getContent();

        $this->assertStringNotContainsString("alert('Gagal memuat detail.')", $html);
        $this->assertStringContainsString("window.oasisToast?.('Gagal memuat detail. Silakan coba lagi.', 'error')", $html);
        $this->assertStringContainsString('x-show="error"', $html);
        $this->assertStringContainsString('Coba Lagi', $html);
        $this->assertStringContainsString('retry()', $html);
    }

    public function test_bulk_confirmation_modal_replaces_native_confirm(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $this->makeRecord($branch, $user);

        $html = $this->actingAs($user)->get(route('dana-talangan.index'))->getContent();

        $this->assertStringContainsString("crmModal('bulk-confirm', false)", $html);
        $this->assertStringContainsString('id="bulk-confirm-message"', $html);
        $this->assertStringContainsString('id="bulk-confirm-ok"', $html);
        $this->assertStringContainsString('window.CrmBulk.confirmPending()', $html);
        $this->assertStringContainsString('window.CrmBulk.cancelConfirm()', $html);
        $this->assertStringContainsString('onclick="CrmBulk.destroy(', $html);

        $bulkSource = file_get_contents(resource_path('js/crm-bulk.js'));
        $this->assertStringNotContainsString('confirm(', $bulkSource);
        $this->assertStringContainsString('confirmModalName: \'bulk-confirm\'', $bulkSource);
        $this->assertStringContainsString('oasis:modal-open', $bulkSource);
        $this->assertStringContainsString('this.pendingConfirm = null;', $bulkSource);
    }

    public function test_bulk_update_endpoint_payload_unchanged(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $record = $this->makeRecord($branch, $user);

        $this->actingAs($user)->post(route('dana-talangan.bulk-update'), [
            'selected_ids' => (string) $record->id,
            'new_status' => 'lunas',
        ])->assertRedirect();

        $this->assertDatabaseHas('dana_talangans', ['id' => $record->id, 'status' => 'lunas']);
    }

    public function test_bulk_destroy_endpoint_payload_unchanged(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $this->makeProject($branch);
        $record = $this->makeRecord($branch, $user);

        $this->actingAs($user)->post(route('dana-talangan.bulk-destroy'), [
            'selected_ids' => (string) $record->id,
        ])->assertRedirect();

        $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
    }

    public function test_br42_wp242_pending_delete_record_keeps_retry_action_visible(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => true]);
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['sync_status' => 'pending_delete', 'last_synced_at' => now()]);

        $this->actingAs($user)
            ->get(route('dana-talangan.index'))
            ->assertOk()
            ->assertSee(route('dana-talangan.retry', $record));
    }

    public function test_br42_wp242_single_delete_uses_exact_local_success_message(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => false]);
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['last_synced_at' => now()]);

        $this->actingAs($user)
            ->delete(route('dana-talangan.destroy', $record))
            ->assertSessionHas('success', 'Data dana talangan berhasil dihapus.');
    }

    public function test_br42_wp242_single_delete_conflict_does_not_claim_spreadsheet_unreachable(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => true]);
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['last_synced_at' => now()]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('tombstone')->once()->andThrow(new \DomainException('Baris spreadsheet berubah.'));
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        $response = $this->actingAs($user)->delete(route('dana-talangan.destroy', $record));

        $response->assertSessionHas('error', 'Data belum bisa dihapus karena data spreadsheet berubah atau tidak valid. Periksa rekonsiliasi.');
        $this->assertStringNotContainsString('spreadsheet tidak dapat dihubungi', session('error'));
    }

    public function test_br42_wp242_single_delete_active_bridge_failure_uses_spreadsheet_message(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => true]);
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['last_synced_at' => now()]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('tombstone')->once()->andThrow(new \RuntimeException('spreadsheet down'));
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        $response = $this->actingAs($user)->delete(route('dana-talangan.destroy', $record));

        $response->assertSessionHas('error', 'Data belum bisa dihapus karena spreadsheet tidak dapat dihubungi. Coba lagi nanti.');
        $this->assertStringNotContainsString('tombstone', session('error'));
        $this->assertStringNotContainsString('remote', session('error'));
    }

    public function test_br42_wp242_bulk_destroy_reports_exact_five_record_success_message(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => false]);
        [$branch, $user] = $this->makeBranchAndUser();
        $records = collect(range(1, 5))->map(fn (): DanaTalangan => $this->makeRecord($branch, $user));

        $response = $this->actingAs($user)->post(route('dana-talangan.bulk-destroy'), [
            'selected_ids' => $records->pluck('id')->implode(','),
        ]);

        $response->assertSessionHas('success', '5 data berhasil dihapus.');
        foreach ($records as $record) {
            $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
        }
    }

    public function test_br42_wp242_bulk_destroy_does_not_call_conflict_unreachable(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => true]);
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['last_synced_at' => now()]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('tombstone')->once()->andThrow(new \DomainException('Baris spreadsheet berubah.'));
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        $response = $this->actingAs($user)->post(route('dana-talangan.bulk-destroy'), [
            'selected_ids' => (string) $record->id,
        ]);

        $response->assertSessionHas('error', 'Data belum bisa dihapus karena data spreadsheet berubah atau tidak valid. Periksa rekonsiliasi.');
        $this->assertStringNotContainsString('spreadsheet tidak dapat dihubungi', session('error'));
    }

    public function test_br42_wp242_bulk_destroy_reports_exact_mixed_failure_message(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => true]);
        [$branch, $user] = $this->makeBranchAndUser();
        $first = $this->makeRecord($branch, $user);
        $second = $this->makeRecord($branch, $user);
        $first->update(['last_synced_at' => null]);
        $second->update(['last_synced_at' => now()]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('tombstone')->once()->andThrow(new \RuntimeException('spreadsheet down'));
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        $response = $this->actingAs($user)->post(route('dana-talangan.bulk-destroy'), [
            'selected_ids' => $first->id.','.$second->id,
        ]);

        $response->assertSessionHas('warning', '1 data dihapus. 1 data belum bisa dihapus karena spreadsheet tidak dapat dihubungi. Coba lagi nanti.');
        $this->assertSoftDeleted('dana_talangans', ['id' => $first->id]);
        $this->assertDatabaseHas('dana_talangans', ['id' => $second->id, 'deleted_at' => null, 'sync_status' => 'pending_delete']);
    }

    public function test_unauthorized_roles_still_denied_index(): void
    {
        [$branch] = $this->makeBranchAndUser();
        $this->makeProject($branch);

        foreach (['sales', 'sales_coordinator'] as $roleSlug) {
            $role = Role::query()->where('slug', $roleSlug)->firstOrFail();
            $user = User::factory()->create([
                'role_id' => $role->id,
                'branch_id' => $branch->id,
                'password_changed_at' => now(),
            ]);

            $this->actingAs($user)->get(route('dana-talangan.index'))->assertForbidden();
        }
    }

    public function test_bulk_endpoint_rejects_unauthorized_branch(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $otherBranch = Branch::create(['name' => 'Cabang Lain', 'code' => 'OTHER', 'is_active' => true]);
        $record = $this->makeRecord($otherBranch, $user);

        $this->actingAs($user)->post(route('dana-talangan.bulk-update'), [
            'selected_ids' => (string) $record->id,
            'new_status' => 'lunas',
        ])->assertForbidden();
    }

    public function test_br42_wp242_bulk_destroy_rejects_record_outside_branch_scope(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $otherBranch = Branch::create(['name' => 'Cabang Lain Hapus', 'code' => 'OTHDEL', 'is_active' => true]);
        $record = $this->makeRecord($otherBranch, $user);

        $this->actingAs($user)->post(route('dana-talangan.bulk-destroy'), [
            'selected_ids' => (string) $record->id,
        ])->assertForbidden();
    }

    public function test_br42_wp242_direct_destroy_keeps_unauthorized_role_forbidden(): void
    {
        [$branch, $admin] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $admin);
        $role = Role::query()->where('slug', 'sales')->firstOrFail();
        $sales = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);

        $this->actingAs($sales)->delete(route('dana-talangan.destroy', $record))->assertForbidden();
    }

    public function test_wp245_supervisor_dana_view_hides_mutation_controls_and_action_column(): void
    {
        [$branch, $admin] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $supervisor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'supervisor')->value('id'),
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $supervisor->assignedProjects()->attach($project->id, ['is_primary' => true, 'is_active' => true]);
        $record = $this->makeRecord($branch, $admin);
        $record->update(['project_id' => $project->id, 'project_name' => $project->project_name]);

        $html = $this->actingAs($supervisor)->get(route('dana-talangan.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Pilih data', $html);
        $this->assertStringNotContainsString('bulk-destroy', $html);
        $this->assertStringNotContainsString(route('dana-talangan.payments.store', $record), $html);
        $this->assertStringNotContainsString(route('dana-talangan.update', $record), $html);
        $this->assertStringNotContainsString(route('dana-talangan.destroy', $record), $html);
    }

    public function test_wp245_read_only_supervisor_cannot_mutate_dana_talangan_endpoints(): void
    {
        [$branch, $admin] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $supervisor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'supervisor')->value('id'),
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $supervisor->assignedProjects()->attach($project->id, ['is_primary' => true, 'is_active' => true]);
        $supervisor->roles()->attach(Role::query()->where('slug', 'admin')->firstOrFail());
        $this->assertFalse($supervisor->hasPermission('bridge_fund.manage'));
        $record = $this->makeRecord($branch, $admin);
        $record->update(['project_id' => $project->id, 'project_name' => $project->project_name]);

        $payload = [
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Supervisor Tidak Berhak',
            'project_name' => $project->project_name,
            'status' => 'sanggup',
            'expected_updated_at' => app(OptimisticLockService::class)->token($record),
        ];

        $this->actingAs($supervisor)->post(route('dana-talangan.store'), $payload)->assertForbidden();
        $this->actingAs($supervisor)->put(route('dana-talangan.update', $record), $payload)->assertForbidden();
        $this->actingAs($supervisor)->delete(route('dana-talangan.destroy', $record))->assertForbidden();
        $this->actingAs($supervisor)->post(route('dana-talangan.bulk-update'), ['selected_ids' => (string) $record->id])->assertForbidden();
        $this->actingAs($supervisor)->post(route('dana-talangan.bulk-destroy'), ['selected_ids' => (string) $record->id])->assertForbidden();
        $this->actingAs($supervisor)->post(route('dana-talangan.retry', $record))->assertForbidden();

        $import = $this->makeImportFile();
        $this->actingAs($supervisor)->get(route('dana-talangan.import'))->assertForbidden();
        $this->actingAs($supervisor)->post(route('dana-talangan.import-store'), ['file' => $import])->assertForbidden();

        $paymentPayload = ['paid_at' => '2026-07-07', 'amount' => '10.00', 'is_verified' => '1'];
        $payment = DanaTalanganPayment::create([
            'dana_talangan_id' => $record->id,
            'paid_at' => '2026-07-07',
            'amount' => '10.00',
            'is_verified' => true,
            'created_by' => $admin->id,
            'evidence_path' => 'dana-talangan/test-proof.pdf',
        ]);
        Storage::fake('local');
        Storage::disk('local')->put('dana-talangan/test-proof.pdf', 'proof');
        $this->actingAs($supervisor)->post(route('dana-talangan.payments.store', $record), $paymentPayload)->assertForbidden();
        $this->actingAs($supervisor)->put(route('dana-talangan.payments.update', [$record, $payment]), $paymentPayload)->assertForbidden();
        $this->actingAs($supervisor)->delete(route('dana-talangan.payments.destroy', [$record, $payment]))->assertForbidden();
        $this->actingAs($supervisor)->get(route('dana-talangan.payments.evidence', [$record, $payment]))->assertOk();
        $this->actingAs($supervisor)->getJson(route('dana-talangan.detail', $record))->assertOk();
        $this->actingAs($supervisor)->get(route('dana-talangan.show', $record))->assertRedirect(route('dana-talangan.edit', $record));
    }

    public function test_wp2451_detail_can_update_and_frozen_offsets_follow_edit_rights(): void
    {
        [$branch, $admin] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        $record = $this->makeRecord($branch, $admin);
        $record->update(['project_id' => $project->id, 'project_name' => $project->project_name]);
        $branchManager = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'branch_manager')->value('id'),
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $supervisor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'supervisor')->value('id'),
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
        $supervisor->assignedProjects()->attach($project->id, ['is_primary' => true, 'is_active' => true]);

        foreach ([$branchManager, $supervisor] as $viewer) {
            $this->actingAs($viewer)->getJson(route('dana-talangan.detail', $record))
                ->assertOk()->assertJsonPath('can_update', false);
            $html = $this->actingAs($viewer)->get(route('dana-talangan.index'))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<table class="[^"]*no-select-col/', $html);
        }

        $this->actingAs($admin)->getJson(route('dana-talangan.detail', $record))
            ->assertOk()->assertJsonPath('can_update', true);
        $adminHtml = $this->actingAs($admin)->get(route('dana-talangan.index'))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<table class="[^"]*no-select-col/', $adminHtml);
    }

    public function test_wp2421_store_with_bridge_enabled_but_mode_off_redirects_with_single_record(): void
    {
        config([
            'services.google_sheets.dana_talangan_bridge_enabled' => true,
            'oasis.spreadsheet_sync_enabled' => true,
        ]);
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);

        $this->actingAs($user)->post(route('dana-talangan.store'), [
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Konsumen Bridge Mati',
            'project_name' => $project->project_name,
            'branch_id' => $branch->id,
            'status' => 'sanggup',
        ])->assertRedirect(route('dana-talangan.index'))
            ->assertSessionHas('success', 'Data dana talangan berhasil ditambahkan.');

        $this->assertSame(1, DanaTalangan::query()->where('nama_konsumen', 'Konsumen Bridge Mati')->count());
    }

    public function test_wp2421_store_with_bridge_enabled_and_push_mode_redirects_with_single_record(): void
    {
        config([
            'services.google_sheets.dana_talangan_bridge_enabled' => true,
            'oasis.spreadsheet_sync_enabled' => true,
        ]);
        [$branch, $user] = $this->makeBranchAndUser();
        $project = $this->makeProject($branch);
        DanaTalanganBridgeSetting::create([
            'spreadsheet_id' => 'spreadsheet-id',
            'mode' => 'push_only',
            'status' => 'active',
            'preflight_at' => now(),
            'preflight_hash' => str_repeat('a', 64),
            'enabled_at' => now(),
        ]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('push')->zeroOrMoreTimes()->andReturn(['ok' => true]);
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        $this->actingAs($user)->post(route('dana-talangan.store'), [
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Konsumen Bridge Aktif',
            'project_name' => $project->project_name,
            'branch_id' => $branch->id,
            'status' => 'sanggup',
        ])->assertRedirect(route('dana-talangan.index'))
            ->assertSessionHas('success', 'Data dana talangan berhasil ditambahkan.');

        $this->assertSame(1, DanaTalangan::query()->where('nama_konsumen', 'Konsumen Bridge Aktif')->count());
    }

    private function makeImportFile(): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Tanggal', 'Nama Konsumen'], ['2026-07-07', 'Import Ditolak']]);
        $path = tempnam(sys_get_temp_dir(), 'dana-talangan-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'dana-talangan.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_assigned_scope_blocks_same_branch_other_project_dana_talangan_everywhere(): void
    {
        $branch = Branch::create(['name' => 'Assigned Dana Branch', 'code' => 'ADN', 'is_active' => true]);
        $assignedProject = $this->makeProject($branch, 'Assigned Dana Project');
        $otherProject = $this->makeProject($branch, 'Other Dana Project');
        $role = Role::create(['name' => 'Dana Assigned Test', 'slug' => 'dana_assigned_test', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'bridge_fund.view', 'bridge_fund.manage', 'bridge_fund.export',
            'bridge_fund.view_assigned', 'bridge_fund.manage_assigned', 'bridge_fund.export_assigned',
        ])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        DB::table('project_user')->insert([
            'user_id' => $user->id, 'project_id' => $assignedProject->id, 'is_primary' => true,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $allowed = $this->makeRecord($branch, $user);
        $allowed->update(['project_id' => $assignedProject->id, 'project_name' => $assignedProject->project_name, 'nama_konsumen' => 'Dana Assigned Visible']);
        $blocked = $this->makeRecord($branch, $user);
        $blocked->update(['project_id' => $otherProject->id, 'project_name' => $otherProject->project_name, 'nama_konsumen' => 'Dana Other Hidden']);
        $historical = $this->makeRecord($branch, $user);
        $historical->update(['project_id' => null, 'nama_konsumen' => 'Dana Historical Hidden']);
        $this->actingAs($user)->get(route('dana-talangan.index', ['month_from' => '2026-07', 'month_to' => '2026-07', 'filter_mode' => 'month']))
            ->assertOk()->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === [$allowed->id]);
        $this->actingAs($user)->getJson(route('dana-talangan.detail', $blocked))->assertForbidden();
        $response = $this->actingAs($user)->get(route('dana-talangan.export'))->assertOk();
        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        $names = array_column($sheet->rangeToArray('C2:C'.$sheet->getHighestRow()), 0);
        $this->assertContains($allowed->nama_konsumen, $names);
        $this->assertNotContains($blocked->nama_konsumen, $names);
        $this->actingAs($user)->put(route('dana-talangan.update', $blocked), [
            'tanggal' => '2026-07-07', 'nama_konsumen' => $blocked->nama_konsumen,
            'project_name' => $blocked->project_name, 'status' => 'sanggup',
            'expected_updated_at' => app(OptimisticLockService::class)->token($blocked),
        ])->assertForbidden();
    }
}
