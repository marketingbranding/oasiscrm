<?php

namespace Tests\Feature;

use App\Enums\DanaTalanganBridgeMode;
use App\Models\Branch;
use App\Models\DanaTalangan;
use App\Models\DanaTalanganBridgeSetting;
use App\Models\DanaTalanganReconciliationItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\DanaTalanganBridgeModeService;
use App\Services\DanaTalanganBridgeService;
use App\Services\DanaTalanganService;
use App\Services\DanaTalanganSpreadsheetContract;
use App\Services\DanaTalanganSpreadsheetWriter;
use App\Services\GoogleSheetsApiService;
use App\Services\ProjectIdentityResolver;
use App\Services\SyncLockService;
use App\ValueObjects\DanaTalanganSpreadsheetWriteResult;
use App\ValueObjects\ResolvedDanaTalanganSpreadsheetContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class DanaTalanganBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google_sheets.dana_talangan_bridge_enabled' => true,
            'services.google_sheets.dana_talangan_spreadsheet_id' => 'spreadsheet-id',
            'services.google_sheets.dana_talangan_sheet_name' => '2026',
        ]);
    }

    public function test_br42_wp242_is_bridge_enabled_uses_only_global_bridge_flags(): void
    {
        $modes = app(DanaTalanganBridgeModeService::class);

        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => true]);
        $this->assertTrue($modes->isBridgeEnabled());

        config(['oasis.spreadsheet_sync_enabled' => false]);
        $this->assertFalse($modes->isBridgeEnabled());

        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => false]);
        $this->assertFalse($modes->isBridgeEnabled());
    }

    public function test_mode_defaults_off_and_requires_preflight(): void
    {
        $modes = app(DanaTalanganBridgeModeService::class);

        $this->assertFalse($modes->isPushEnabled());
        $this->assertFalse($modes->isPullEnabled());
        $this->expectException(\DomainException::class);
        $modes->setMode(DanaTalanganBridgeMode::PushOnly);
    }

    public function test_br42_wp242_delivered_record_is_deleted_locally_when_bridge_is_disabled(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => false]);
        [$record, $actor] = $this->record();
        $record->update(['last_synced_at' => now(), 'sync_status' => 'pending_delete']);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldNotReceive('tombstone');
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        (new DanaTalanganService(app(DanaTalanganBridgeModeService::class), app(ProjectIdentityResolver::class)))
            ->delete($record->fresh(), $actor);

        $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => DanaTalangan::class,
            'subject_id' => $record->id,
            'event' => 'deleted_local_without_spreadsheet',
            'description' => 'Dana Talangan dihapus lokal; baris spreadsheet lama tidak ditandai hapus.',
        ]);
    }

    public function test_br42_wp242_primary_source_deletes_delivered_record_locally(): void
    {
        [$record, $actor] = $this->record();
        $record->update(['last_synced_at' => now()]);
        DB::table('app_settings')->insert([
            'key' => 'dana_talangan_primary_source',
            'value' => json_encode(['mode' => 'branches', 'branch_ids' => [$record->branch_id]], JSON_THROW_ON_ERROR),
            'group' => 'feature_flags',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(AppSettingResolver::class)->forget('dana_talangan_primary_source');
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldNotReceive('tombstone');
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        (new DanaTalanganService(app(DanaTalanganBridgeModeService::class), app(ProjectIdentityResolver::class)))
            ->delete($record->fresh(), $actor);

        $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
        $this->assertDatabaseHas('activity_log', ['event' => 'deleted_local_without_spreadsheet', 'subject_id' => $record->id]);
    }

    public function test_preflight_accepts_exact_a_to_s_without_writes(): void
    {
        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->with('spreadsheet-id')->andReturn(['2026' => 7]);
        $google->shouldReceive('quoteSheetName')->once()->with('2026')->andReturn("'2026'");
        $google->shouldReceive('batchGetRaw')->once()->with('spreadsheet-id', ["'2026'!A1:S1"], 'FORMATTED_VALUE')->andReturn(['2026' => [DanaTalanganSpreadsheetContract::HEADERS]]);
        $google->shouldReceive('gridMetadata')->once()->with('spreadsheet-id', '2026', 'A:S')->andReturn(['sheet_id' => 7, 'formulas' => [], 'validations' => []]);
        $google->shouldNotReceive('updateRange');
        $contract = (new DanaTalanganSpreadsheetContract($google))->resolve();

        $this->assertSame('spreadsheet-id', $contract->spreadsheetId);
        $this->assertSame(64, strlen($contract->hash));
    }

    public function test_preflight_rejects_wrong_metadata_and_formulas_without_write(): void
    {
        $headers = DanaTalanganSpreadsheetContract::HEADERS;
        $headers[14] = 'wrong';
        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['2026' => 7]);
        $google->shouldReceive('quoteSheetName')->once()->andReturn("'2026'");
        $google->shouldReceive('batchGetRaw')->once()->andReturn(['2026' => [$headers]]);
        $google->shouldNotReceive('gridMetadata');
        $google->shouldNotReceive('updateRange');
        try {
            (new DanaTalanganSpreadsheetContract($google))->resolve();
            $this->fail('Wrong metadata must fail.');
        } catch (\RuntimeException) {
        }

        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldReceive('sheetIds')->once()->andReturn(['2026' => 7]);
        $google->shouldReceive('quoteSheetName')->once()->andReturn("'2026'");
        $google->shouldReceive('batchGetRaw')->once()->andReturn(['2026' => [DanaTalanganSpreadsheetContract::HEADERS]]);
        $google->shouldReceive('gridMetadata')->once()->andReturn(['sheet_id' => 7, 'formulas' => [['row' => 2, 'column' => 3]], 'validations' => []]);
        $google->shouldNotReceive('updateRange');
        $this->expectException(\RuntimeException::class);
        (new DanaTalanganSpreadsheetContract($google))->resolve();
    }

    public function test_google_display_dates_are_accepted(): void
    {
        $method = new \ReflectionMethod(DanaTalanganBridgeService::class, 'date');
        $method->setAccessible(true);
        $service = new DanaTalanganBridgeService(
            Mockery::mock(DanaTalanganBridgeModeService::class),
            Mockery::mock(DanaTalanganSpreadsheetContract::class),
            Mockery::mock(DanaTalanganSpreadsheetWriter::class),
            Mockery::mock(SyncLockService::class),
            new ProjectIdentityResolver,
        );

        $this->assertSame('2026-06-30', $method->invoke($service, '30 Jun 2026')->format('Y-m-d'));
        $this->assertSame('2026-07-10', $method->invoke($service, '10 Jul 2026')->format('Y-m-d'));
        $this->assertSame('2026-08-26', $method->invoke($service, '26 Agu 2026')->format('Y-m-d'));
        $this->assertSame('2026-09-05', $method->invoke($service, '5 Sep 2026')->format('Y-m-d'));

        $money = new \ReflectionMethod(DanaTalanganBridgeService::class, 'money');
        $money->setAccessible(true);
        $this->assertSame('1100000.00', $money->invoke($service, 'Rp1.100.000,00'));
        $this->assertSame('1100000.00', $money->invoke($service, '1,100,000'));
        $this->assertSame('1072173.00', $money->invoke($service, 'Rp1,072,173'));
        $this->assertSame('9876543210.99', $money->invoke($service, '9876543210.99'));

        $normalize = new \ReflectionMethod(DanaTalanganBridgeService::class, 'normalizeRemote');
        $normalize->setAccessible(true);
        $normalized = $normalize->invoke($service, [
            'Nominal' => '1,100,000',
            'Status Cicilan' => '',
        ]);
        $this->assertSame('1100000.00', $normalized['Nominal']);
        $this->assertSame('belum_ditentukan', $normalized['Status Cicilan']);
    }

    public function test_formula_leading_text_is_escaped(): void
    {
        $contract = new DanaTalanganSpreadsheetContract(Mockery::mock(GoogleSheetsApiService::class));

        foreach (['=', '+', '-', '@'] as $prefix) {
            $this->assertSame("'{$prefix}value", $contract->valueForWrite($prefix.'value'));
        }
        $this->assertSame('2026-08-31', $contract->valueForWrite('2026-08-31'));
    }

    public function test_push_updates_local_change_when_remote_remains_at_baseline(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('push_only');
        $baseline = $this->row($record);
        $this->baseline($record, $baseline);
        $record->update(['penyelesaian' => 'Lokal baru', 'sync_status' => 'pending_update']);
        $sent = $this->row($record->fresh());
        $contracts = $this->contracts([$baseline]);
        $writer = Mockery::mock(DanaTalanganSpreadsheetWriter::class);
        $writer->shouldReceive('update')->once()->withArgs(fn (string $uuid, array $fields, bool $lock) => $uuid === $record->oasis_sync_id && $fields[13] === 'Lokal baru' && ! $lock)->andReturn(new DanaTalanganSpreadsheetWriteResult('spreadsheet-id', '2026', 2, $record->oasis_sync_id, $sent));

        $result = $this->bridge($contracts, $writer)->push($record->fresh(), $actor);

        $this->assertTrue($result['ok']);
        $this->assertSame('synced', $record->fresh()->sync_status);
    }

    public function test_bridge_round_trip_preserves_nominal_and_undetermined_status(): void
    {
        [$record] = $this->record();
        $record->update([
            'nominal' => '1072173.00',
            'status' => 'belum_ditentukan',
        ]);
        $service = $this->bridge($this->contracts([]));

        $payload = $service->canonicalPayload($record->fresh());
        $this->assertSame('1072173.00', $payload['Nominal']);
        $this->assertSame('belum_ditentukan', $payload['Status Cicilan']);

        $normalize = new \ReflectionMethod(DanaTalanganBridgeService::class, 'normalizeRemote');
        $normalize->setAccessible(true);
        $normalized = $normalize->invoke($service, $payload);
        $this->assertSame('1072173.00', $normalized['Nominal']);
        $this->assertSame('belum_ditentukan', $normalized['Status Cicilan']);
    }

    public function test_failed_push_preserves_local_record_and_marks_sync_failure(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('push_only');
        $writer = Mockery::mock(DanaTalanganSpreadsheetWriter::class);
        $writer->shouldReceive('append')->once()->andThrow(new \RuntimeException('remote unavailable'));

        $result = $this->bridge($this->contracts([]), $writer)->push($record->fresh(), $actor);
        $fresh = $record->fresh();

        $this->assertFalse($result['ok']);
        $this->assertSame('sync_failed', $result['status']);
        $this->assertSame('sync_failed', $fresh->sync_status);
        $this->assertSame('Konsumen Test', $fresh->nama_konsumen);
        $this->assertSame('Sinkronisasi spreadsheet gagal.', $fresh->last_sync_error);
    }

    public function test_primary_source_flag_skips_push_and_records_audit(): void
    {
        [$record, $actor] = $this->record();
        DB::table('app_settings')->insert(['key' => 'dana_talangan_primary_source', 'value' => json_encode(['mode' => 'branches', 'branch_ids' => [$record->branch_id]], JSON_THROW_ON_ERROR), 'group' => 'feature_flags', 'created_at' => now(), 'updated_at' => now()]);
        app(AppSettingResolver::class)->forget('dana_talangan_primary_source');
        $result = $this->bridge($this->contracts([]))->push($record, $actor);
        $this->assertSame('skipped_primary_source', $result['status']);
        $this->assertDatabaseHas('activity_log', ['event' => 'bridge_skipped_primary_source', 'subject_id' => $record->id]);
    }

    public function test_primary_source_flag_skips_new_pull_row_by_project_branch_and_records_audit(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('bidirectional');
        $row = $this->row($record);
        $row['_row_number'] = 3;
        $row['oasis_sync_id'] = '';
        DB::table('app_settings')->insert(['key' => 'dana_talangan_primary_source', 'value' => json_encode(['mode' => 'all', 'branch_ids' => []], JSON_THROW_ON_ERROR), 'group' => 'feature_flags', 'created_at' => now(), 'updated_at' => now()]);
        app(AppSettingResolver::class)->forget('dana_talangan_primary_source');
        $result = $this->bridge($this->contracts([$row]))->pull($actor);
        $this->assertSame(1, $result['summary']['skipped_primary_source']);
        $this->assertDatabaseCount('dana_talangans', 1);
        $this->assertDatabaseHas('activity_log', ['event' => 'bridge_skipped_primary_source', 'subject_id' => null]);
    }

    public function test_primary_source_flag_skips_existing_pull_and_records_audit(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('bidirectional');
        $baseline = $this->row($record);
        $this->baseline($record, $baseline);
        DB::table('app_settings')->insert(['key' => 'dana_talangan_primary_source', 'value' => json_encode(['mode' => 'all', 'branch_ids' => []], JSON_THROW_ON_ERROR), 'group' => 'feature_flags', 'created_at' => now(), 'updated_at' => now()]);
        app(AppSettingResolver::class)->forget('dana_talangan_primary_source');
        $result = $this->bridge($this->contracts([$baseline]))->pull($actor);
        $this->assertSame(1, $result['summary']['skipped_primary_source']);
        $this->assertDatabaseHas('activity_log', ['event' => 'bridge_skipped_primary_source', 'subject_id' => $record->id]);
    }

    public function test_pull_status_change_clears_auto_lunas_marker(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('bidirectional');
        $record->update(['status' => 'lunas', 'status_auto_lunas' => true, 'status_before_auto_lunas' => 'sanggup']);
        $baseline = $this->row($record);
        $this->baseline($record, $baseline);
        $remote = $baseline;
        $remote['Status Cicilan'] = 'sanggup';
        $result = $this->bridge($this->contracts([$remote]))->pull($actor);
        $this->assertSame(1, $result['summary']['updated']);
        $this->assertFalse((bool) $record->fresh()->status_auto_lunas);
    }

    public function test_pull_updates_only_clean_shared_fields(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('bidirectional');
        $baseline = $this->row($record);
        $this->baseline($record, $baseline);
        $remote = $baseline;
        $remote['Penyelesaian'] = 'Selesai remote';
        $remote['Status Cicilan'] = 'lunas';
        $contracts = $this->contracts([$remote]);

        $result = $this->bridge($contracts)->pull($actor);

        $fresh = $record->fresh();
        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['summary']['updated']);
        $this->assertSame('Selesai remote', $fresh->penyelesaian);
        $this->assertSame('lunas', $fresh->status);
        $this->assertSame('Konsumen Test', $fresh->nama_konsumen);
    }

    public function test_pull_owned_change_and_divergent_shared_change_reconcile_without_mutation(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('bidirectional');
        $baseline = $this->row($record);
        $this->baseline($record, $baseline);
        $record->update(['penyelesaian' => 'Lokal']);
        $remote = $baseline;
        $remote['Nama Konsumen'] = 'Remote PII';
        $remote['Penyelesaian'] = 'Remote';

        $result = $this->bridge($this->contracts([$remote]))->pull($actor);

        $this->assertSame(1, $result['summary']['unresolved']);
        $this->assertSame('Konsumen Test', $record->fresh()->nama_konsumen);
        $this->assertSame('Lokal', $record->fresh()->penyelesaian);
        $item = DanaTalanganReconciliationItem::firstOrFail();
        $this->assertSame('remote_conflict', $item->issue_code);
        $this->assertSame(['Nama Konsumen', 'Penyelesaian'], $item->field_names);
        $this->assertStringNotContainsString('Remote PII', json_encode($item->safe_metadata));
    }

    public function test_remote_create_missing_and_tombstone_only_reconcile(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('bidirectional');
        $baseline = $this->row($record);
        $this->baseline($record, $baseline);
        $new = $this->row($record);
        $new['_row_number'] = 3;
        $new['oasis_sync_id'] = '';
        $new['Nama Konsumen'] = 'Remote New';
        $tombstone = $baseline;
        $tombstone['oasis_deleted_at'] = now()->toIso8601String();

        $result = $this->bridge($this->contracts([$new, $tombstone]))->pull($actor);

        $this->assertSame(2, $result['summary']['unresolved']);
        $this->assertDatabaseCount('dana_talangans', 1);
        $this->assertDatabaseHas('dana_talangan_reconciliation_items', ['issue_code' => 'remote_create_pending_review']);
        $this->assertDatabaseHas('dana_talangan_reconciliation_items', ['issue_code' => 'remote_tombstone']);
        $this->assertNull($record->fresh()->deleted_at);
    }

    public function test_dry_run_does_not_mutate_status_or_reconciliation(): void
    {
        [$record, $actor] = $this->record();
        $this->enable('bidirectional');
        $baseline = $this->row($record);
        $this->baseline($record, $baseline);
        $remote = $baseline;
        $remote['Penyelesaian'] = 'Would update';

        $result = $this->bridge($this->contracts([$remote]))->pull($actor, true);

        $this->assertSame(1, $result['summary']['updated']);
        $this->assertNull($record->fresh()->penyelesaian);
        $this->assertDatabaseCount('dana_talangan_reconciliation_items', 0);
        $this->assertDatabaseCount('dana_talangan_sync_statuses', 0);
    }

    public function test_approval_requires_unchanged_row_and_exact_unique_project(): void
    {
        [$existing, $actor] = $this->record();
        $existing->project->update(['project_name' => 'Canonical Remote Project', 'sheet_project_name' => 'Remote Sheet Alias']);
        $this->enable('bidirectional');
        $row = $this->row($existing);
        $row['Proyek'] = 'Remote Sheet Alias';
        $row['_row_number'] = 3;
        $row['oasis_sync_id'] = '';
        $row['Nama Konsumen'] = 'Remote Approved';
        $item = DanaTalanganReconciliationItem::create([
            'spreadsheet_id' => 'spreadsheet-id',
            'remote_row_number' => 3,
            'issue_code' => 'remote_create_pending_review',
            'safe_metadata' => ['payload_hash' => $this->payloadHash($row)],
            'identity_key' => hash('sha256', 'approval'),
            'status' => 'open',
        ]);
        $writer = Mockery::mock(DanaTalanganSpreadsheetWriter::class);
        $writer->shouldReceive('setSyncId')->once()->withArgs(fn (int $number, string $uuid, bool $lock) => $number === 3 && Str::isUuid($uuid) && ! $lock)->andReturnUsing(fn (int $number, string $uuid) => new DanaTalanganSpreadsheetWriteResult('spreadsheet-id', '2026', $number, $uuid, $row + ['oasis_sync_id' => $uuid]));
        $record = $this->bridge($this->contracts([$row]), $writer)->approveRemoteCreate($item, $actor);

        $this->assertSame('Remote Approved', $record->nama_konsumen);
        $this->assertNotNull($record->project_id);
        $this->assertDatabaseHas('dana_talangan_reconciliation_items', ['id' => $item->id, 'status' => 'resolved']);

        $changed = $row;
        $changed['Penyelesaian'] = 'Changed after review';
        $other = DanaTalanganReconciliationItem::create([
            'spreadsheet_id' => 'spreadsheet-id',
            'remote_row_number' => 3,
            'issue_code' => 'remote_create_pending_review',
            'safe_metadata' => ['payload_hash' => $this->payloadHash($row)],
            'identity_key' => hash('sha256', 'changed'),
            'status' => 'open',
        ]);
        $this->expectException(\DomainException::class);
        $this->bridge($this->contracts([$changed]))->approveRemoteCreate($other, $actor);
    }

    public function test_remote_create_approval_maps_ambiguous_project_message(): void
    {
        [$existing, $actor] = $this->record();
        $other = Branch::create(['name' => 'Ambiguous Dana Branch', 'code' => 'ADB'.Str::random(4), 'is_active' => true]);
        LeadMaster::create(['branch_id' => $other->id, 'project_name' => $existing->project_name, 'is_active' => true]);
        $this->enable('bidirectional');
        $row = $this->row($existing);
        $row['_row_number'] = 3;
        $row['oasis_sync_id'] = '';
        $row['Nama Konsumen'] = 'Remote Ambiguous';
        $row['Cabang'] = '';
        $item = DanaTalanganReconciliationItem::create([
            'spreadsheet_id' => 'spreadsheet-id',
            'remote_row_number' => 3,
            'issue_code' => 'remote_create_pending_review',
            'safe_metadata' => ['payload_hash' => $this->payloadHash($row)],
            'identity_key' => hash('sha256', 'ambiguous'),
            'status' => 'open',
        ]);

        try {
            $this->bridge($this->contracts([$row]))->approveRemoteCreate($item, $actor);
            $this->fail('Ambiguous project must block approval.');
        } catch (\DomainException $exception) {
            $this->assertSame('Proyek remote cocok dengan lebih dari satu proyek aktif.', $exception->getMessage());
        }
        $this->assertDatabaseHas('dana_talangan_reconciliation_items', ['id' => $item->id, 'status' => 'open']);
    }

    public function test_dana_service_resolves_normalized_sheet_alias_within_branch_only(): void
    {
        [$record] = $this->record();
        $record->project->update(['project_name' => 'Canonical Dana', 'sheet_project_name' => 'Dana Sheet Alias']);
        $other = Branch::create(['name' => 'Other Dana', 'code' => 'OD'.Str::random(4), 'is_active' => true]);
        LeadMaster::create(['branch_id' => $other->id, 'project_name' => 'Other Project', 'sheet_project_name' => 'Dana Sheet Alias', 'is_active' => true]);
        $service = new DanaTalanganService(app(DanaTalanganBridgeModeService::class), app(ProjectIdentityResolver::class));

        $this->assertSame($record->project_id, $service->resolveProject(' dana   sheet alias ', $record->branch_id)?->id);
    }

    public function test_dana_service_reports_project_ambiguity_issue_code(): void
    {
        [$record] = $this->record();
        LeadMaster::create(['branch_id' => $record->branch_id, 'project_name' => $record->project_name, 'is_active' => true]);
        $service = new DanaTalanganService(app(DanaTalanganBridgeModeService::class), app(ProjectIdentityResolver::class));

        [$project, $issue] = $service->resolveProjectWithIssue($record->project_name, $record->branch_id);

        $this->assertNull($project);
        $this->assertSame('project_ambiguous', $issue);
        $this->assertSame([null, 'project_not_found'], $service->resolveProjectWithIssue('Missing Dana Project', $record->branch_id));
    }

    public function test_br42_wp242_retry_pending_delete_repeats_deletion_not_push(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => true]);
        [$record, $actor] = $this->record();
        $record->update(['sync_status' => 'pending_delete', 'delete_pending_at' => now(), 'last_synced_at' => now()]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('tombstone')->once();
        $bridge->shouldNotReceive('push');
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        $result = (new DanaTalanganService(app(DanaTalanganBridgeModeService::class), app(ProjectIdentityResolver::class)))
            ->retry($record->fresh(), $actor);

        $this->assertTrue($result['ok']);
        $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
    }

    public function test_br42_wp242_pending_delete_can_be_retried_and_deleted_when_bridge_recovers(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => true, 'services.google_sheets.dana_talangan_bridge_enabled' => true]);
        [$record, $actor] = $this->record();
        $record->update(['sync_status' => 'pending_delete', 'delete_pending_at' => now(), 'last_synced_at' => now()]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('tombstone')->once();
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);

        (new DanaTalanganService(app(DanaTalanganBridgeModeService::class), app(ProjectIdentityResolver::class)))
            ->delete($record->fresh(), $actor);

        $this->assertSoftDeleted('dana_talangans', ['id' => $record->id]);
    }

    public function test_delivered_delete_failure_and_concurrent_edit_preserve_local_record(): void
    {
        [$record, $actor] = $this->record();
        $record->update(['last_synced_at' => now()]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('canonicalPayload')->andReturnUsing(fn (DanaTalangan $item) => ['Nama Konsumen' => $item->nama_konsumen]);
        $bridge->shouldReceive('payloadHash')->andReturnUsing(fn (array $payload) => hash('sha256', json_encode($payload)));
        $bridge->shouldReceive('tombstone')->once()->andThrow(new \RuntimeException('remote down'));
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);
        $service = new DanaTalanganService(app(DanaTalanganBridgeModeService::class), app(ProjectIdentityResolver::class));
        try {
            $service->delete($record, $actor);
            $this->fail('Delete must fail.');
        } catch (\DomainException) {
        }
        $this->assertDatabaseHas('dana_talangans', ['id' => $record->id, 'deleted_at' => null, 'sync_status' => 'pending_delete']);

        $record->update(['sync_status' => 'synced', 'delete_pending_at' => null]);
        $bridge = Mockery::mock(DanaTalanganBridgeService::class);
        $bridge->shouldReceive('canonicalPayload')->andReturnUsing(fn (DanaTalangan $item) => ['Nama Konsumen' => $item->nama_konsumen]);
        $bridge->shouldReceive('payloadHash')->andReturnUsing(fn (array $payload) => hash('sha256', json_encode($payload)));
        $bridge->shouldReceive('tombstone')->once()->andReturnUsing(function () use ($record): void {
            DanaTalangan::whereKey($record->id)->update(['nama_konsumen' => 'Concurrent']);
        });
        $this->app->instance(DanaTalanganBridgeService::class, $bridge);
        $service = new DanaTalanganService(app(DanaTalanganBridgeModeService::class), app(ProjectIdentityResolver::class));
        try {
            $service->delete($record->fresh(), $actor);
            $this->fail('Concurrent edit must block delete.');
        } catch (\DomainException $exception) {
            $this->assertSame(409, $exception->getCode());
        }
        $this->assertDatabaseHas('dana_talangans', ['id' => $record->id, 'deleted_at' => null, 'nama_konsumen' => 'Concurrent', 'sync_status' => 'pending_delete']);
    }

    public function test_configured_spreadsheet_id_stays_in_environment_configuration(): void
    {
        $env = file_get_contents(base_path('.env.example'));
        $config = file_get_contents(config_path('services.php'));

        $this->assertStringContainsString('DANA_TALANGAN_SHEET_ID=1A7ISvfvvuDr5u9qAsNfi_CSehKNu7nwvJCaVWDU4jjM', $env);
        $this->assertStringNotContainsString('1A7ISvfvvuDr5u9qAsNfi_CSehKNu7nwvJCaVWDU4jjM', $config);
    }

    public function test_reconciliation_page_requires_manage_all(): void
    {
        [$record] = $this->record();
        DanaTalanganReconciliationItem::create([
            'dana_talangan_id' => $record->id,
            'spreadsheet_id' => 'spreadsheet-id',
            'remote_row_number' => 2,
            'issue_code' => 'remote_conflict',
            'identity_key' => hash('sha256', 'item'),
            'status' => 'open',
        ]);
        $admin = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'password_changed_at' => now()]);
        $superadmin = User::factory()->create(['role_id' => Role::where('slug', 'superadmin')->value('id'), 'password_changed_at' => now()]);

        $this->actingAs($admin)->get(route('dana-talangan.reconciliation'))->assertForbidden();
        $this->actingAs($superadmin)->get(route('dana-talangan.reconciliation'))->assertOk()->assertSee('remote conflict');
    }

    public function test_dormant_spreadsheet_sync_blocks_dana_reconciliation_routes_and_controls(): void
    {
        config(['oasis.spreadsheet_sync_enabled' => false]);
        [$record, $actor] = $this->record();
        $item = DanaTalanganReconciliationItem::create([
            'dana_talangan_id' => $record->id,
            'spreadsheet_id' => 'spreadsheet-id',
            'remote_row_number' => 2,
            'issue_code' => 'remote_create_pending_review',
            'identity_key' => hash('sha256', 'dormant-item'),
            'status' => 'open',
        ]);

        $this->actingAs($actor)->get(route('dana-talangan.reconciliation'))->assertNotFound();
        $this->actingAs($actor)->postJson(route('dana-talangan.reconciliation.approve', $item))->assertNotFound();

        $source = file_get_contents(resource_path('views/crm/dana-talangan/reconciliation.blade.php'));
        $this->assertStringContainsString("config('oasis.spreadsheet_sync_enabled')", $source);
    }

    private function record(): array
    {
        $branch = Branch::create(['name' => 'Cabang Test', 'code' => 'TEST'.Str::random(4), 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Test', 'sheet_project_name' => 'Proyek Test', 'is_active' => true]);
        $actor = User::factory()->create(['role_id' => Role::where('slug', 'superadmin')->value('id'), 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        $record = DanaTalangan::create([
            'oasis_sync_id' => (string) Str::uuid(),
            'remote_target_spreadsheet_id' => 'spreadsheet-id',
            'tanggal' => '2026-08-31',
            'nama_konsumen' => 'Konsumen Test',
            'project_id' => $project->id,
            'project_name' => $project->project_name,
            'pinjam_nama' => false,
            'konfirmasi_keuangan' => false,
            'branch_id' => $branch->id,
            'status' => 'sanggup',
            'sync_status' => 'synced',
            'created_by' => $actor->id,
        ]);

        return [$record, $actor];
    }

    private function enable(string $mode): void
    {
        DanaTalanganBridgeSetting::create([
            'spreadsheet_id' => 'spreadsheet-id',
            'mode' => $mode,
            'status' => 'active',
            'preflight_at' => now(),
            'preflight_hash' => str_repeat('a', 64),
            'enabled_at' => now(),
        ]);
    }

    private function row(DanaTalangan $record): array
    {
        return [
            '_row_number' => 2,
            'No' => '1',
            'Tanggal' => $record->tanggal->format('Y-m-d'),
            'Nama Konsumen' => $record->nama_konsumen,
            'Kav' => $record->kav ?? '',
            'Proyek' => $record->project_name,
            'Pinjam Nama' => $record->pinjam_nama ? '1' : '0',
            'Pekerjaan' => $record->pekerjaan ?? '',
            'Status Kawin' => $record->status_perkawinan ?? '',
            'Umur' => $record->umur === null ? '' : (string) $record->umur,
            'Marketing' => $record->nama_marketing ?? '',
            'TGL Komitmen' => $record->tgl_komitmen?->format('Y-m-d') ?? '',
            'Nominal' => $record->nominal ?? '',
            'Penyelesaian' => $record->penyelesaian ?? '',
            'Konfirmasi' => $record->konfirmasi_keuangan ? '1' : '0',
            'Status Cicilan' => $record->status,
            'Cabang' => $record->branch?->name ?? '',
            'oasis_sync_id' => $record->oasis_sync_id,
            'oasis_deleted_at' => '',
            'oasis_deleted_by' => '',
        ];
    }

    private function baseline(DanaTalangan $record, array $row): void
    {
        $fields = array_diff(DanaTalanganSpreadsheetContract::BUSINESS_HEADERS, ['No']);
        $record->update([
            'last_synced_payload_hash' => $this->payloadHash($row),
            'last_remote_payload_hash' => $this->payloadHash($row),
            'last_synced_field_hashes' => collect($fields)->mapWithKeys(fn (string $field) => [$field => hash('sha256', (string) $row[$field])])->all(),
            'last_synced_at' => now(),
            'sheet_name' => '2026',
            'sheet_row_number' => 2,
        ]);
    }

    private function payloadHash(array $row): string
    {
        $payload = collect(array_diff(DanaTalanganSpreadsheetContract::BUSINESS_HEADERS, ['No']))->mapWithKeys(fn (string $field) => [$field => (string) ($row[$field] ?? '')])->all();

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function contracts(array $rows): DanaTalanganSpreadsheetContract
    {
        $contract = new ResolvedDanaTalanganSpreadsheetContract('spreadsheet-id', '2026', 7, DanaTalanganSpreadsheetContract::HEADERS, [], str_repeat('a', 64));
        $contracts = Mockery::mock(DanaTalanganSpreadsheetContract::class);
        $contracts->shouldReceive('resolve')->andReturn($contract);
        $contracts->shouldReceive('rows')->andReturn($rows);

        return $contracts;
    }

    private function bridge(DanaTalanganSpreadsheetContract $contracts, ?DanaTalanganSpreadsheetWriter $writer = null): DanaTalanganBridgeService
    {
        return new DanaTalanganBridgeService(
            app(DanaTalanganBridgeModeService::class),
            $contracts,
            $writer ?? Mockery::mock(DanaTalanganSpreadsheetWriter::class),
            app(SyncLockService::class),
            app(ProjectIdentityResolver::class),
        );
    }
}
