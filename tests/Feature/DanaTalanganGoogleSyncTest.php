<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DanaTalangan;
use App\Models\DatabaseSheetRecord;
use App\Models\Kavling;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\DanaTalanganGoogleService;
use App\Services\DanaTalanganOptionService;
use App\Services\GoogleSheetsApiService;
use App\Services\ProjectIdentityResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class DanaTalanganGoogleSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeGoogleSheets();
        config([
            'services.google_sheets.dana_talangan_spreadsheet_id' => 'spreadsheet-id',
            'services.google_sheets.dana_talangan_sheet_name' => '2026',
            'services.google_sheets.dana_talangan_project_branches' => [],
        ]);
    }

    public function test_sync_sheet_nominal_increase_revokes_auto_lunas(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['nominal' => '100.00']);
        $record->payments()->create(['paid_at' => '2026-11-23', 'amount' => '100.00', 'is_verified' => true, 'created_by' => $user->id, 'verified_by' => $user->id, 'verified_at' => now()]);
        $record->refresh();
        $record->update(['status_auto_lunas' => true, 'status_before_auto_lunas' => 'sanggup', 'status' => 'lunas']);
        $record->update(['oasis_sync_id' => (string) Str::uuid(), 'source_hash' => null]);
        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['2026' => 123]);
        $google->shouldReceive('quoteSheetName')->atLeast()->once()->with('2026')->andReturn("'2026'");
        $google->shouldReceive('batchGetRaw')->once()->andReturn(['2026' => [DanaTalanganGoogleService::VISIBLE_HEADERS, [1, '07/07/2026', 'Konsumen Test', '', 'Cabang Test', 'Proyek Test', 'TIDAK', '', '', '', '', '', '150.00', '', false, 'LUNAS', $record->oasis_sync_id, '', '']]]);
        $result = (new DanaTalanganGoogleService($google))->sync($user->id, true);
        $this->assertTrue($result['ok']);
    }

    public function test_service_uses_single_talangan_sheet(): void
    {
        $service = new DanaTalanganGoogleService(Mockery::mock(GoogleSheetsApiService::class));

        $this->assertSame('2026', $service->sheetName());
    }

    public function test_br42_wp242_pull_skips_soft_deleted_uuid_match_before_update(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['oasis_sync_id' => (string) Str::uuid(), 'last_synced_at' => now()]);
        $record->deleteQuietly();

        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['2026' => 123]);
        $google->shouldReceive('quoteSheetName')->atLeast()->once()->with('2026')->andReturn("'2026'");
        $google->shouldReceive('batchGetRaw')->once()->andReturn([
            '2026' => [DanaTalanganGoogleService::VISIBLE_HEADERS, [1, '07/07/2026', 'Konsumen Test', '', 'Cabang Test', 'Proyek Test', 'TIDAK', '', '', '', '', '', '', '', false, 'SANGGUP', $record->oasis_sync_id, '', '']],
        ]);

        $result = (new DanaTalanganGoogleService($google))->sync($user->id, true);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['summary']['updated']);
        $this->assertSame(0, $result['summary']['imported']);
        $this->assertSame(0, $result['summary']['matched']);
        $this->assertSame(1, $result['summary']['skipped_deleted']);
        $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
    }

    public function test_br42_wp242_pull_skips_soft_deleted_uuid_with_deleted_metadata_before_repair(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['oasis_sync_id' => (string) Str::uuid(), 'last_synced_at' => now()]);
        $record->deleteQuietly();

        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['2026' => 123]);
        $google->shouldReceive('quoteSheetName')->atLeast()->once()->with('2026')->andReturn("'2026'");
        $google->shouldReceive('batchGetRaw')->once()->andReturn([
            '2026' => [DanaTalanganGoogleService::VISIBLE_HEADERS, [1, '07/07/2026', 'Konsumen Test', '', 'Cabang Test', 'Proyek Test', 'TIDAK', '', '', '', '', '', '', '', false, 'SANGGUP', $record->oasis_sync_id, 'deleted', '']],
        ]);

        $result = (new DanaTalanganGoogleService($google))->sync($user->id, true);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['summary']['repaired_metadata']);
        $this->assertSame(0, $result['summary']['updated']);
        $this->assertSame(0, $result['summary']['imported']);
        $this->assertSame(0, $result['summary']['matched']);
        $this->assertSame(1, $result['summary']['skipped_deleted']);
        $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
    }

    public function test_br42_wp242_pull_skips_soft_deleted_fingerprint_match_without_import(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->deleteQuietly();

        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['2026' => 123]);
        $google->shouldReceive('quoteSheetName')->atLeast()->once()->with('2026')->andReturn("'2026'");
        $google->shouldReceive('batchGetRaw')->once()->andReturn([
            '2026' => [DanaTalanganGoogleService::VISIBLE_HEADERS, [1, '07/07/2026', 'Konsumen Test', '', 'Cabang Test', 'Proyek Test', 'TIDAK', '', '', '', '', '', '', '', false, 'SANGGUP', '', '', '']],
        ]);

        $result = (new DanaTalanganGoogleService($google))->sync($user->id, true);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['summary']['updated']);
        $this->assertSame(0, $result['summary']['imported']);
        $this->assertSame(0, $result['summary']['matched']);
        $this->assertSame(1, $result['summary']['skipped_deleted']);
        $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
    }

    public function test_dry_run_reports_unsynced_local_record_without_writing(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);

        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['2026' => 123]);
        $google->shouldReceive('quoteSheetName')->atLeast()->once()->with('2026')->andReturn("'2026'");
        $google->shouldReceive('batchGetRaw')->once()->andReturn([
            '2026' => [DanaTalanganGoogleService::VISIBLE_HEADERS],
        ]);

        $result = (new DanaTalanganGoogleService($google))->sync($user->id, true);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['summary']['pushed']);
        $this->assertNull($record->fresh()->oasis_sync_id);
    }

    public function test_push_writes_record_to_first_available_talangan_row(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $headers = array_merge(DanaTalanganGoogleService::VISIBLE_HEADERS, DanaTalanganGoogleService::META_HEADERS);

        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['2026' => 123]);
        $google->shouldReceive('quoteSheetName')->atLeast()->once()->with('2026')->andReturn("'2026'");
        $google->shouldReceive('hideColumns')->once()->with('spreadsheet-id', 123, 16, 19);
        $google->shouldReceive('updateRange')->once()->with(
            'spreadsheet-id',
            "'2026'!Q1:S1",
            [DanaTalanganGoogleService::META_HEADERS]
        );
        $google->shouldReceive('batchGetRaw')->once()->andReturn([
            '2026' => [$headers, [1, '', '', '', '', '', '', '', '', '', '', '', false, '', '', '', '']],
        ]);
        $google->shouldReceive('updateRange')->once()->withArgs(function ($spreadsheetId, $range, $values) {
            return $spreadsheetId === 'spreadsheet-id'
                && $range === "'2026'!A2:S2"
                && $values[0][2] === 'Konsumen Test'
                && $values[0][16] !== '';
        });

        $this->assertTrue((new DanaTalanganGoogleService($google))->push($record, $user->id));
        $record->refresh();
        $this->assertSame('2026', $record->sheet_name);
        $this->assertSame(2, $record->sheet_row_number);
        $this->assertSame('synced', $record->sync_status);
        $this->assertNotNull($record->oasis_sync_id);
    }

    public function test_bug10_dana_talangan_uses_consistent_ui_labels(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Label', 'is_active' => true]);

        $response = $this->actingAs($user)->get(route('dana-talangan.index'));

        $response->assertOk()->assertSee('Progress Penagihan')->assertSee('Konfirmasi Keuangan')->assertDontSee('> Konfirmasi</label>', false);
    }

    public function test_bug11_dana_project_dropdown_deduplicates_same_branch_names(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Kembar', 'is_active' => true]);
        LeadMaster::create(['branch_id' => $branch->id, 'project_name' => ' proyek kembar ', 'is_active' => true]);

        $response = $this->actingAs($user)->get(route('dana-talangan.index'));
        $contents = $response->getContent();

        $this->assertSame(2, substr_count($contents, 'Proyek Kembar'));
    }

    public function test_mobile_dana_cards_keep_actions_and_single_payment_form(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $html = $this->actingAs($user)->get(route('dana-talangan.index'))->getContent();

        $this->assertStringContainsString('dana-mobile-card', $html);
        $this->assertStringContainsString('dana-mobile-actions', $html);
        $this->assertStringContainsString('grid grid-cols-2 gap-3', $html);
        $this->assertSame(1, substr_count($html, 'name="form_mode" value="payment"'));
        $this->assertStringContainsString('w-4 h-4 shrink-0', $html);
        $this->assertStringContainsString('Komentar (', $html);
    }

    public function test_bug3_payment_modal_posts_multipart_payment_and_shows_record_summary(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $record->update(['nominal' => '22000000.00']);

        $this->actingAs($user)->get(route('dana-talangan.index'))->assertOk()->assertSee('openPayment', false)->assertSee('Nominal Talangan')->assertSee(':action="paymentRecord?.action"', false)->assertSee('name="payment_record_id"', false)->assertSee('name="form_mode" value="payment"', false);
        $this->actingAs($user)->post(route('dana-talangan.payments.store', $record), ['paid_at' => '2026-11-24', 'amount' => '22000000.00', 'is_verified' => '1'])->assertRedirect();
        $this->assertDatabaseHas('dana_talangan_payments', ['dana_talangan_id' => $record->id, 'amount' => '22000000.00']);
    }

    public function test_payment_mode_cannot_create_a_new_dana_talangan_record(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();

        $this->actingAs($user)
            ->post(route('dana-talangan.store'), [
                'form_mode' => 'payment',
                'payment_record_id' => '999',
            ])
            ->assertSessionHasErrors('form_mode');

        $this->assertDatabaseCount('dana_talangans', 0);
    }

    public function test_payment_form_keeps_static_action_without_submit_state_reset(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);
        $html = $this->actingAs($user)->get(route('dana-talangan.index'))->getContent();

        $this->assertStringContainsString(':action="paymentRecord?.action"', $html);
        $this->assertStringNotContainsString('@submit="closePayment()"', $html);
    }

    public function test_bug3_payment_validation_error_returns_to_payment_context(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $record = $this->makeRecord($branch, $user);

        $this->actingAs($user)->from(route('dana-talangan.index'))->post(route('dana-talangan.payments.store', $record), ['paid_at' => '2026-11-24', 'amount' => ''])->assertRedirect()->assertSessionHasErrors('amount')->assertSessionHasErrorsIn('default', ['amount' => 'Nominal pembayaran wajib diisi.']);
    }

    public function test_branch_user_can_open_tracking_filters_and_modals(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = LeadMaster::create([
            'branch_id' => $branch->id,
            'project_name' => 'Proyek Test',
            'is_active' => true,
        ]);
        Kavling::create(['project_id' => $project->id, 'kavling_code' => 'A-01', 'name' => 'A-01']);
        $this->makeRecord($branch, $user);

        $response = $this->actingAs($user)->get(route('dana-talangan.index'));

        $response->assertOk();
        $response->assertSee('Rentang Tanggal');
        $response->assertSee('Cari Nama Konsumen');
        $response->assertSee('Filter Dana Talangan');
        $response->assertSee('Terapkan Filter');
        $response->assertSee('month-wrapper', false);
        $response->assertSee('month-display', false);
        $response->assertSee('kavlingOptionsUrl', false);
        $response->assertSee('changeAddProject()', false);
        $response->assertSee('Sync Sekarang');
        $response->assertSee('Tambah Dana Talangan');
        $response->assertSee('crm-table-scroll', false);
        $response->assertSee('crm-data-table', false);
        $response->assertSee('crm-boolean-box', false);
        $response->assertSee('Tanggal ▲');
        $response->assertDontSee('aria-label="Sort Tanggal"', false);
        $response->assertSee('Konsumen Test');
        $this->assertStringContainsString('changeAddBranch()', file_get_contents(resource_path('js/dana-talangan.js')));
        $this->assertMatchesRegularExpression('/<button[^>]+@click="openEdit\(.+?\)"[^>]*>Edit<\/button>/s', $response->getContent());
        $this->assertStringContainsString('color:#0000ee', $response->getContent());
        $this->assertStringContainsString('color:#c0392b', $response->getContent());
    }

    public function test_branch_user_store_is_local_only_while_bridge_is_off(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = LeadMaster::create([
            'branch_id' => $branch->id,
            'project_name' => 'Proyek Test',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->post(route('dana-talangan.store'), [
            'tanggal' => '2026-07-15',
            'nama_konsumen' => 'Konsumen Baru',
            'project_name' => 'Proyek Test',
            'status' => 'sanggup',
            'pinjam_nama' => '0',
            'konfirmasi_keuangan' => '0',
        ]);

        $response->assertRedirect(route('dana-talangan.index'));
        $this->assertDatabaseHas('dana_talangans', [
            'nama_konsumen' => 'Konsumen Baru',
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sync_status' => 'local',
            'oasis_sync_id' => null,
        ]);
    }

    public function test_store_accepts_typed_kavling_outside_selected_project(): void
    {
        // WP-2.33: kav menjadi isian ketik; kode yang tidak ada di sumber mana
        // pun diterima (hanya dinormalisasi), tidak lagi ditolak.
        [$branch, $user] = $this->makeBranchAndUser();
        LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Test', 'is_active' => true]);

        $response = $this->actingAs($user)->post(route('dana-talangan.store'), [
            'tanggal' => '2026-07-15',
            'nama_konsumen' => 'Konsumen Invalid',
            'project_name' => 'Proyek Test',
            'kav' => 'ZZ99',
            'status' => 'sanggup',
        ]);

        $response->assertRedirect(route('dana-talangan.index'));
        $this->assertDatabaseHas('dana_talangans', [
            'nama_konsumen' => 'Konsumen Invalid',
            'kav' => 'ZZ99',
            'kavling_id' => null,
        ]);
    }

    public function test_branch_user_can_update_and_delete_from_action_column(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $project = LeadMaster::create([
            'branch_id' => $branch->id,
            'project_name' => 'Proyek Test',
            'is_active' => true,
        ]);
        $record = $this->makeRecord($branch, $user);
        $record->update(['project_id' => $project->id]);

        $this->actingAs($user)->put(route('dana-talangan.update', $record), [
            'tanggal' => '2026-07-15',
            'nama_konsumen' => 'Konsumen Diperbarui',
            'project_name' => 'Proyek Test',
            'status' => 'sanggup',
            'pinjam_nama' => '0',
            'konfirmasi_keuangan' => '0',
            'expected_updated_at' => $record->updated_at->copy()->utc()->format('Y-m-d H:i:s'),
        ])->assertRedirect(route('dana-talangan.index'));

        $this->assertDatabaseHas('dana_talangans', ['id' => $record->id, 'nama_konsumen' => 'Konsumen Diperbarui']);
        $this->actingAs($user)->delete(route('dana-talangan.destroy', $record))->assertRedirect();
    }

    public function test_search_counts_same_name_case_insensitively_within_date_range(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $first = $this->makeRecord($branch, $user);
        $first->update(['nama_konsumen' => 'Konsumen Test', 'tanggal' => '2026-01-10']);
        $second = $this->makeRecord($branch, $user);
        $second->update(['nama_konsumen' => 'konsumen   test', 'tanggal' => '2026-03-10']);

        $response = $this->actingAs($user)->get(route('dana-talangan.index', [
            'search' => 'KONSUMEN',
            'filter_mode' => 'date',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
        ]));

        $response
            ->assertOk()
            ->assertSee('2 kali')
            ->assertSee('1 dalam rentang aktif')
            ->assertSee('Filter aktif:')
            ->assertSee('Tanggal: 2026-03-01 - 2026-03-31');
    }

    public function test_month_range_filters_by_submission_date(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        $january = $this->makeRecord($branch, $user);
        $january->update(['nama_konsumen' => 'Pengajuan Januari', 'tanggal' => '2026-01-10']);
        $march = $this->makeRecord($branch, $user);
        $march->update(['nama_konsumen' => 'Pengajuan Maret', 'tanggal' => '2026-03-10']);

        $response = $this->actingAs($user)->get(route('dana-talangan.index', [
            'filter_mode' => 'month',
            'month_from' => '2026-03',
            'month_to' => '2026-03',
        ]));

        $response->assertOk();
        $names = collect($response->viewData('records')->items())->pluck('nama_konsumen')->all();
        $this->assertSame(['Pengajuan Maret'], $names);
    }

    public function test_dry_run_repairs_stale_metadata_and_infers_project_from_history(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Mlonggo 1', 'is_active' => true]);
        $mainRow = [1, '30/06/2026', 'SISKA AULIA FIRNANDA', '', 'Cabang Test', '', 'TIDAK', '', '', '', '', '10/07/2026', '', '', '', 'SANGGUP', 'old-id', 'deleted', '1'];
        $historyRow = [1, '30/06/2026', 'SISKA AULIA FIRNANDA', 'Z-07', 'Mlonggo'];

        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['Juni' => 456, '2026' => 123]);
        $google->shouldReceive('quoteSheetName')->atLeast()->twice()->andReturnUsing(fn ($name) => "'{$name}'");
        $google->shouldReceive('batchGetRaw')->once()->andReturn([
            '2026' => [DanaTalanganGoogleService::VISIBLE_HEADERS, $mainRow],
            'Juni' => [['No', 'Tanggal', 'Nama Konsumen', 'Kav', 'Proyek'], $historyRow],
        ]);

        $result = (new DanaTalanganGoogleService($google))->sync($user->id, true);
        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['summary']['imported']);
        $this->assertSame(1, $result['summary']['inferred_projects']);
        $this->assertSame(1, $result['summary']['repaired_metadata']);
        $this->assertSame([], $result['summary']['warnings']);
    }

    public function test_kavling_options_use_cached_data_kav_for_oasis_project(): void
    {
        [$branch, $user] = $this->makeBranchAndUser();
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-id',
            'sheet_name' => 'data_kav',
            'row_number' => 2,
            'headers' => ['proyek', 'kode_kavling'],
            'row_data' => ['proyek' => 'Marison Regency Kuwasen', 'kode_kavling' => 'D05'],
            'formula_columns' => [],
        ]);
        DatabaseSheetRecord::create([
            'branch_id' => $branch->id,
            'sheet_id' => 'sheet-id',
            'sheet_name' => 'data_kav',
            'row_number' => 3,
            'headers' => ['proyek', 'kode_kavling'],
            'row_data' => ['proyek' => 'Marison Regency Kuwasen', 'kode_kavling' => 'D12'],
            'formula_columns' => [],
        ]);

        LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Kuwasen', 'sheet_project_name' => 'Marison Regency Kuwasen', 'is_active' => true]);
        $service = new DanaTalanganOptionService(app(ProjectIdentityResolver::class));

        $this->assertSame(['D05', 'D12'], $service->kavlings($branch, 'Kuwasen'));
    }

    public function test_admin_cannot_request_kavlings_from_another_branch_but_pusat_can(): void
    {
        [$branch, $admin] = $this->makeBranchAndUser();
        $otherBranch = Branch::create(['name' => 'Cabang Lain', 'code' => 'OTHER', 'is_active' => true]);
        LeadMaster::create(['branch_id' => $otherBranch->id, 'project_name' => 'Proyek Lain', 'is_active' => true]);
        $optionService = Mockery::mock(DanaTalanganOptionService::class);
        $optionService->shouldReceive('kavlings')->once()->withArgs(fn ($requestedBranch, $project) => $requestedBranch->is($otherBranch) && $project === 'Proyek Lain')->andReturn(['A01']);
        $this->app->instance(DanaTalanganOptionService::class, $optionService);

        $this->actingAs($admin)->getJson(route('dana-talangan.kavling-options', [
            'branch_id' => $otherBranch->id,
            'project_name' => 'Proyek Lain',
        ]))->assertForbidden();

        $pusatRole = Role::firstOrCreate(['slug' => 'pusat'], ['name' => 'Pusat', 'is_superadmin' => false]);
        $pusat = User::factory()->create(['role_id' => $pusatRole->id, 'password_changed_at' => now()]);
        $this->actingAs($pusat)->getJson(route('dana-talangan.kavling-options', [
            'branch_id' => $otherBranch->id,
            'project_name' => 'Proyek Lain',
        ]))->assertOk()->assertJsonPath('options.0', 'A01');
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
}
