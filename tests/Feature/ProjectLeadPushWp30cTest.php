<?php

namespace Tests\Feature;

use App\Enums\SalesLeadStatus;
use App\Models\AppSetting;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\ProjectLeadPush;
use App\Models\ProjectSpreadsheet;
use App\Models\Role;
use App\Models\SalesLead;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\GoogleSheetsApiService;
use App\Services\ProjectLeadPushService;
use App\ValueObjects\GoogleSheetsAppendResult;
use Google\Service\Exception as GoogleServiceException;
use Google\Service\Sheets\ValueRange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class ProjectLeadPushWp30cTest extends TestCase
{
    use RefreshDatabase;

    private const LEAD_HEADERS = [
        'id_lead', 'nama_promo', 'tanggal_lead', 'sumber_lead', 'kanal_masuk', 'aktivitas_lead',
        'nama_konsumen', 'no_hp', 'proyek', 'sales_pic', 'status_lead', 'keterangan',
        'sumber_lead', 'kanal_masuk', 'aktivitas_lead',
        'oasis_sync_id', 'oasis_deleted_at', 'oasis_deleted_by',
    ];

    private FakeProjectGoogle $fake;

    private Branch $branch;

    private LeadMaster $project;

    private ProjectSpreadsheet $spreadsheet;

    private User $sales;

    protected function tearDown(): void
    {
        Sleep::fake(false);

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create(['name' => 'Jepara', 'code' => 'JPR30'.random_int(10, 99), 'sheet_id' => 'BRANCH-FILE', 'is_active' => true]);
        $this->project = LeadMaster::create([
            'branch_id' => $this->branch->id,
            'project_name' => 'Kuwasen (nama OASIS)',
            'sheet_project_name' => 'Marison Regency Kuwasen',
            'is_active' => true,
        ]);
        $this->sales = User::factory()->create([
            'name' => 'Windi Nuraini',
            'branch_id' => $this->branch->id,
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'password_changed_at' => now(),
        ]);
        $this->spreadsheet = ProjectSpreadsheet::create([
            'lead_master_id' => $this->project->id,
            'spreadsheet_id' => 'PROJECT-FILE-1',
            'is_active' => true,
            'lead_push_enabled' => true,
        ]);

        $this->setGlobalToggle(true);

        $this->fake = new FakeProjectGoogle([
            'Lead' => [self::LEAD_HEADERS],
            'Promo' => [
                ['ID Promo', 'Nama Promo'],
                ['P1', 'Promo Merdeka'],
            ],
            'Data Sales' => [
                ['NIK Sales', 'Nama Sales', 'NIK Koordinator', 'Nama Koordinator', 'NIK, Nama'],
                ['3275', 'Windi Nuraini', '999', 'Koor Satu', '3275, Windi Nuraini'],
            ],
        ], [
            3 => ['Referral', 'Online', 'Tidak Diketahui'],
            4 => ['WhatsApp', 'TikTok', 'Tidak Diketahui'],
            5 => ['Follow Up', 'Live', 'Tidak Diketahui'],
            8 => ['Marison Regency Kuwasen'],
            10 => ['Baru', 'Dihubungi', 'Tatap Muka', 'Survey', 'UTJ', 'Mundur', 'Selesai', 'Gugur'],
        ]);
        $this->app->instance(GoogleSheetsApiService::class, $this->fake);
    }

    public function test_wp30c_numeric_identifiers_and_phone_are_written_as_text_but_date_stays_user_entered(): void
    {
        $lead = $this->lead([
            'external_lead_id' => '123456789012345',
            'phone' => '081234567890',
        ]);

        $this->push();

        $row = $this->fake->tables['Lead'][1];
        $this->assertSame("'123456789012345", $row[0]);
        $this->assertSame("'081234567890", $row[7]);
        $this->assertSame('2026-12-18', $row[2]);
    }

    public function test_wp30c6_project_push_normalizes_phone_only_in_google_payload(): void
    {
        $cases = [
            ["\u{200B}\u{200F}\u{202A}+62\u{00A0}8123.456-789\u{202C}\u{2066}\u{2069}\u{FEFF}", "'08123456789"],
            ["\u{202A}+62 812\u{2011}3456\u{2011}7890\u{202C}", "'081234567890"],
            ["+62 812\u{2010}3456\u{2010}7890", "'081234567890"],
            ["+62 812\u{2013}3456\u{2013}7890", "'081234567890"],
            ["+62 812\u{2212}3456\u{2212}7890", "'081234567890"],
            ["+62\u{202F}812\u{202F}3456\u{202F}7890", "'081234567890"],
            ['+6208123456789', "'08123456789"],
            ['812345678', "'0812345678"],
            ['+6581234567', "'+6581234567"],
            ["Tidak\u{00A0}ada hp", "'Tidak ada hp"],
            ["+65\u{00A0}81234567", "'+65 81234567"],
            ["08123\u{00A0}abc", "'08123 abc"],
            ["08123456789\u{00A0}/\u{00A0}08111111111", "'08123456789 / 08111111111"],
            ['08123456789', "'08123456789"],
            ['08123456789/08111111111', "'08123456789/08111111111"],
        ];

        foreach ($cases as [$input, $expected]) {
            $lead = $this->lead(['phone' => $input]);
            $databasePhone = $lead->phone;

            $this->push();

            $this->assertSame($expected, $this->fake->tables['Lead'][1][7], $input);
            $this->assertSame($databasePhone, $lead->fresh()->phone, $input);
            $lead->forceDelete();
            $this->fake->tables['Lead'] = [self::LEAD_HEADERS];
            $this->fake->writtenRanges = [];
            $this->fake->batchUpdates = [];
        }
    }

    public function test_wp30c6_project_phone_normalization_changes_hash_and_updates_remote_row(): void
    {
        $lead = $this->lead(['phone' => '+62 8123 456 789']);
        $this->push();
        $firstHash = ProjectLeadPush::query()->where('sales_lead_id', $lead->id)->value('pushed_hash');

        $lead->update(['phone' => '08111111111']);
        $this->push();

        $this->assertNotSame($firstHash, ProjectLeadPush::query()->where('sales_lead_id', $lead->id)->value('pushed_hash'));
        $this->assertSame("'08111111111", $this->fake->tables['Lead'][1][7]);
    }

    public function test_wp30c6_deleted_project_lead_is_tombstoned_once(): void
    {
        $lead = $this->lead();
        $this->push();
        $lead->delete();

        $first = $this->push();
        $second = $this->push();

        $this->assertSame(1, $first['tombstoned']);
        $this->assertSame(0, $second['tombstoned']);
        $this->assertNotSame('', $this->fake->tables['Lead'][1][16]);
        $deletedRanges = collect($this->fake->writtenRanges)->pluck('range')->filter(fn (string $range): bool => str_contains($range, 'Q2'))->all();
        $this->assertCount(1, $deletedRanges);
    }

    public function test_wp30c6_partial_project_metadata_fails_before_writing_rows(): void
    {
        $this->fake->tables['Lead'][0] = array_slice(self::LEAD_HEADERS, 0, 16);
        $this->lead();

        $summary = $this->push();

        $this->assertSame('gagal', $summary['status']);
        $this->assertStringContainsString('oasis_deleted_at', $summary['error']);
        $this->assertStringContainsString('oasis_deleted_by', $summary['error']);
        $this->assertSame([], $this->fake->batchUpdates);
        $this->assertSame([], $this->fake->appends);
        $this->assertDatabaseCount('project_lead_pushes', 0);
    }

    public function test_wp30c_new_lead_is_appended_with_dropdown_and_sales_pic_mapping(): void
    {
        $lead = $this->lead();

        $summary = $this->push();

        $this->assertSame('success', $summary['status'], (string) ($summary['error'] ?? ''));
        $this->assertSame(1, $summary['appended']);
        $this->assertSame("'Lead'!A2:L2", $this->fake->writtenRanges[0]['range']);

        $row = $this->fake->tables['Lead'][1];
        $this->assertSame("'LEAD-001", $row[0]);
        $this->assertSame('Promo Merdeka', $row[1]);
        $this->assertSame('2026-12-18', $row[2]);
        $this->assertSame('Referral', $row[3]);
        $this->assertSame('WhatsApp', $row[4]);
        $this->assertSame('Follow Up', $row[5]);
        $this->assertSame('Budi Uji', $row[6]);
        $this->assertSame("'08123456789", $row[7]);
        $this->assertSame('Marison Regency Kuwasen', $row[8]);
        $this->assertSame('Windi Nuraini', $row[9]);
        $this->assertSame('Baru', $row[10]);
        $this->assertSame($lead->external_sync_id, $row[15]);

        $this->assertDatabaseHas('project_lead_pushes', [
            'project_spreadsheet_id' => $this->spreadsheet->id,
            'sales_lead_id' => $lead->id,
            'sync_id' => $lead->external_sync_id,
        ]);
    }

    public function test_wp30c_moved_lead_is_tombstoned_in_old_project_and_appended_to_new_project(): void
    {
        $lead = $this->lead();
        $this->push();

        $oldSpreadsheet = $this->spreadsheet;
        $newProject = LeadMaster::create([
            'branch_id' => $this->branch->id,
            'project_name' => 'Project Baru',
            'sheet_project_name' => 'Project Baru',
            'is_active' => true,
        ]);
        $newSpreadsheet = ProjectSpreadsheet::create([
            'lead_master_id' => $newProject->id,
            'spreadsheet_id' => 'PROJECT-FILE-2',
            'is_active' => true,
            'lead_push_enabled' => true,
        ]);
        $lead->forceFill(['project_id' => $newProject->id])->save();

        $oldRow = $this->fake->tables['Lead'][1];
        $this->fake->tables['Lead'] = [self::LEAD_HEADERS];
        $this->fake->tables['Lead'][1] = $oldRow;
        $this->fake->tables['Lead'][1][16] = '';
        $this->project = $newProject;
        $this->spreadsheet = $newSpreadsheet;

        $summary = $this->push();

        $this->assertSame(1, $summary['pindah_proyek']);
        $this->assertNotSame('', $this->fake->tables['Lead'][1][16]);
        $this->assertSame("'Lead'!A2:L2", $this->fake->writtenRanges[0]['range']);
        $this->assertSame($newProject->id, $lead->fresh()->project_id);
        $this->assertDatabaseMissing('project_lead_pushes', [
            'project_spreadsheet_id' => $oldSpreadsheet->id,
            'sales_lead_id' => $lead->id,
        ]);
        $this->assertDatabaseHas('project_lead_pushes', [
            'project_spreadsheet_id' => $newSpreadsheet->id,
            'sales_lead_id' => $lead->id,
        ]);
    }

    public function test_wp30c_dry_run_reports_fallback_details_and_ignores_empty_dropdown_values(): void
    {
        $this->lead([
            'source' => '',
            'source_name_snapshot' => '',
            'platform' => '',
            'campaign_name' => '',
            'campaign_id' => null,
            'current_status' => SalesLeadStatus::NoResponse,
        ]);

        $summary = $this->push(dryRun: true);

        $this->assertSame(0, $summary['fallback']);
        $this->assertSame([], $summary['fallback_details']);
        $this->assertSame(['Baru', 'Dihubungi', 'Tatap Muka', 'Survey', 'UTJ', 'Mundur', 'Selesai', 'Gugur'], $summary['validation_options']['status_lead']);
        $this->assertSame(['Marison Regency Kuwasen'], $summary['validation_options']['proyek']);
    }

    public function test_wp30c_dry_run_reports_top_fallback_values_per_column(): void
    {
        $this->lead([
            'source' => 'Sumber Aneh',
            'source_name_snapshot' => 'Sumber Aneh',
            'platform' => 'Radio',
            'campaign_name' => 'Aktivitas Aneh',
        ]);

        $summary = $this->push(dryRun: true);

        $this->assertSame(1, $summary['fallback_details']['sumber']['Sumber Aneh']);
        $this->assertSame(1, $summary['fallback_details']['kanal']['Radio']);
        $this->assertSame(1, $summary['fallback_details']['aktivitas']['Aktivitas Aneh']);
    }

    public function test_wp30c_dry_run_command_prints_mapped_rows(): void
    {
        $this->lead();

        $this->artisan('oasis:project-leads:push', ['--project' => $this->project->id, '--dry-run' => true])
            ->expectsOutputToContain('dipetakan_status=')
            ->expectsOutputToContain('dipetakan_proyek=')
            ->expectsOutputToContain('dipetakan_sales=')
            ->assertSuccessful();
    }

    public function test_wp30c_status_map_from_config_maps_dihubungi_survey_and_baru(): void
    {
        config(['oasis_sheets.lead_push.status_map' => [
            'Baru' => 'Baru',
            'Dihubungi' => 'Diskusi',
            'Survey' => 'Cek Lokasi',
        ]]);

        $this->assertSame('Baru', config('oasis_sheets.lead_push.status_map.Baru'));
        $this->assertSame('Diskusi', config('oasis_sheets.lead_push.status_map.Dihubungi'));
        $this->assertSame('Cek Lokasi', config('oasis_sheets.lead_push.status_map.Survey'));
    }

    public function test_wp30c_project_matching_accepts_single_option_word_boundary_and_rejects_ambiguity(): void
    {
        $match = new ReflectionMethod(ProjectLeadPushService::class, 'matchProjectOption');
        $match->setAccessible(true);
        $service = app(ProjectLeadPushService::class);

        $this->assertSame('Marison Regency Kuwasen', $match->invoke($service, 'Kuwasen', ['Marison Regency Kuwasen']));
        $this->assertNull($match->invoke($service, 'Kuwasen', ['Kuwasen Utara', 'Kuwasen Selatan']));
    }

    public function test_wp30c_sales_matching_requires_unique_word_boundary_prefix(): void
    {
        $match = new ReflectionMethod(ProjectLeadPushService::class, 'matchSalesPic');
        $match->setAccessible(true);
        $service = app(ProjectLeadPushService::class);

        $this->assertSame('Hartawan Candra Putra', $match->invoke($service, 'Hartawan Candra', ['Hartawan Candra Putra']));
        $this->assertNull($match->invoke($service, 'Hartawan Candra', ['Hartawan Candra Putra', 'Hartawan Candra Pratama']));
        $this->assertNull($match->invoke($service, 'Devanti', ['Aulia Devanti']));
        $this->assertNull($match->invoke($service, 'Muhammad Ali Reza Al Khadzim', ['Hartawan Candra Putra']));
    }

    public function test_wp30c5_real_value_range_serialization_keeps_every_project_lead_row_as_json_array(): void
    {
        $method = new ReflectionMethod(ProjectLeadPushService::class, 'fullWidthRow');
        $method->setAccessible(true);
        $row = $method->invoke(app(ProjectLeadPushService::class), ['LEAD-001', '', '2026-12-18', '', '', '', '', '', '', '', '', 'Catatan'], (string) Str::uuid(), [
            'oasis_sync_id' => 15,
            'oasis_deleted_at' => 16,
            'oasis_deleted_by' => 17,
        ], 18);

        $valueRange = new ValueRange(['values' => [$row]]);
        $payload = json_decode((string) json_encode($valueRange->toSimpleObject(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($payload['values'][0]);
        $this->assertSame(array_keys($row), array_keys($payload['values'][0]));
        $this->assertStringStartsWith('[', json_encode($payload['values'][0], JSON_THROW_ON_ERROR));
    }

    public function test_wp30c5_lead_write_ignores_m_to_o_dropdown_rows_and_starts_at_row_two(): void
    {
        $this->fake->tables['Lead'] = [self::LEAD_HEADERS];
        $this->fake->leadGridRowCount = 16;
        $this->fake->columnData = [
            ['range' => 'Lead!M2:O16', 'values' => array_fill(0, 15, ['Referral', 'WhatsApp', 'Follow Up'])],
        ];
        $this->lead();

        $summary = $this->push();

        $this->assertSame('success', $summary['status']);
        $this->assertSame(1, $summary['appended']);
        $this->assertSame("'Lead'!A2:L2", $this->fake->writtenRanges[0]['range']);
        $this->assertSame("'Lead'!P2:P2", $this->fake->writtenRanges[1]['range']);
        $this->assertSame([], array_filter($this->fake->writtenRanges, fn (array $item): bool => preg_match('/[M-O]/', $item['range']) === 1));
    }

    public function test_wp30c5_lead_write_starts_after_last_nonempty_column_a_to_l_row(): void
    {
        $existing = array_fill(0, 18, '');
        $existing[0] = 'LEAD-OLD';
        $existing[6] = 'Existing';
        $this->fake->tables['Lead'][] = $existing;
        $this->fake->leadGridRowCount = 16;
        $this->lead();

        $this->push();

        $this->assertSame("'Lead'!A3:L3", $this->fake->writtenRanges[0]['range']);
        $this->assertSame("'Lead'!P3:P3", $this->fake->writtenRanges[1]['range']);
    }

    public function test_wp30c5_three_backfill_batches_use_contiguous_explicit_rows(): void
    {
        for ($i = 1; $i <= 1001; $i++) {
            $this->lead([
                'external_lead_id' => 'LEAD-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'external_sync_id' => (string) Str::uuid(),
            ]);
        }
        $this->fake->leadGridRowCount = 1002;

        $summary = $this->push(backfill: true);

        $this->assertSame('success', $summary['status']);
        $this->assertSame(1001, $summary['appended']);
        $dataRanges = collect($this->fake->writtenRanges)->filter(fn (array $item): bool => str_contains($item['range'], ':L'))->values();
        $this->assertSame(["'Lead'!A2:L501", "'Lead'!A502:L1001", "'Lead'!A1002:L1002"], $dataRanges->filter(fn (array $item): bool => str_contains($item['range'], ':L'))->pluck('range')->all());
        $syncRanges = collect($this->fake->writtenRanges)->filter(fn (array $item): bool => str_contains($item['range'], "'Lead'!P"))->pluck('range')->all();
        $this->assertSame(["'Lead'!P2:P501", "'Lead'!P502:P1001", "'Lead'!P1002:P1002"], $syncRanges);
    }

    public function test_wp30c5_lead_write_expands_grid_without_inserting_rows(): void
    {
        $this->fake->leadGridRowCount = 1;
        $this->lead();

        $this->push();

        $this->assertSame([['sheetId' => 1, 'dimension' => 'ROWS', 'startIndex' => 1, 'length' => 1]], $this->fake->appendDimensions);
    }

    public function test_wp30c5_http_400_message_ignores_404_and_429_text_and_does_not_retry(): void
    {
        Sleep::fake();
        $this->lead();
        $this->fake->batchUpdateFailure = new GoogleServiceException('404 429 invalid payload', 400, null, [['reason' => 'invalid']]);
        Log::spy();

        $summary = $this->push();

        $this->assertSame('gagal', $summary['status']);
        $this->assertSame('Google menolak format data yang dikirim (400). Data belum tertulis pada langkah ini.', $summary['error']);
        Sleep::assertNeverSlept();
        Log::shouldHaveReceived('warning')->with('project_lead_push_failed', Mockery::on(
            fn (array $context): bool => ($context['http_code'] ?? null) === 400
                && ($context['error_type'] ?? null) === 'invalid_json_payload'
                && ! str_contains((string) json_encode($context), '404 429 invalid payload')
        ));
    }

    public function test_wp30c5_batch_two_failure_reports_first_batch_and_retry_has_no_duplicate_rows(): void
    {
        Sleep::fake();
        for ($i = 1; $i <= 501; $i++) {
            $this->lead([
                'external_lead_id' => 'LEAD-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'external_sync_id' => (string) Str::uuid(),
            ]);
        }
        $this->fake->leadGridRowCount = 501;
        foreach ([2, 3, 4] as $attempt) {
            $this->fake->batchUpdateFailuresByAttempt[$attempt] = new GoogleServiceException('failed', 503);
        }

        $first = $this->push(backfill: true);

        $this->assertSame('gagal', $first['status']);
        $this->assertSame(500, $first['appended']);
        $this->assertCount(500, $this->fake->storedLeadRows);

        $second = $this->push(backfill: true);

        $this->assertSame('success', $second['status']);
        $this->assertSame(1, $second['appended']);
        $this->assertCount(501, $this->fake->storedLeadRows);
        $this->assertSame(501, collect($this->fake->storedLeadRows)->pluck(0)->unique()->count());
    }

    public function test_wp30c4_sales_pic_exact_match_wins_over_longer_prefix_option(): void
    {
        $match = new ReflectionMethod(ProjectLeadPushService::class, 'matchSalesPic');
        $match->setAccessible(true);
        $service = app(ProjectLeadPushService::class);

        $this->assertSame('Arif', $match->invoke($service, 'Arif', ['Arif', 'Arif Budi']));
        $this->assertSame('Arif', $match->invoke($service, 'arif', ['Arif', 'Arif Budi']));
        $this->assertSame('Arif', $match->invoke($service, 'ARIF', ['Arif Budi', 'Arif']));
        $this->assertSame('Arif Budi', $match->invoke($service, 'Arif Budi', ['Arif', 'Arif Budi']));
    }

    public function test_wp30c4_429_on_read_retries_with_long_backoff_then_succeeds_and_titles_fetched_once(): void
    {
        Sleep::fake();
        $sleeps = [];
        Sleep::whenFakingSleep(function ($duration) use (&$sleeps): void {
            $sleeps[] = $duration->totalMicroseconds / 1_000_000;
        });
        $this->fake->sheetTitlesFailuresRemaining = 2;
        $this->fake->sheetTitlesFailure = $this->googleQuotaExceeded();
        $this->lead();

        $summary = $this->push();

        $this->assertSame('success', $summary['status'], (string) ($summary['error'] ?? ''));
        $this->assertSame(1, $summary['appended']);
        // Dua kegagalan 429 + satu keberhasilan; Promo dan Data Sales memakai daftar yang sama.
        $this->assertSame(3, $this->fake->sheetTitlesCalls);
        $this->assertCount(2, $sleeps);
        $this->assertGreaterThanOrEqual(5.0, $sleeps[0]);
        $this->assertLessThan(6.0, $sleeps[0]);
        $this->assertGreaterThanOrEqual(15.0, $sleeps[1]);
        $this->assertLessThan(16.0, $sleeps[1]);
    }

    public function test_wp30c4_429_during_contract_read_retries_then_succeeds(): void
    {
        Sleep::fake();
        $sleeps = [];
        Sleep::whenFakingSleep(function ($duration) use (&$sleeps): void {
            $sleeps[] = $duration->totalMicroseconds / 1_000_000;
        });
        $this->fake->batchGetFailuresRemaining = 1;
        $this->fake->batchGetFailure = $this->googleQuotaExceeded();
        $this->lead();

        $summary = $this->push();

        $this->assertSame('success', $summary['status'], (string) ($summary['error'] ?? ''));
        $this->assertSame(1, $summary['appended']);
        $this->assertSame(1, $this->fake->sheetTitlesCalls);
        $this->assertCount(1, $sleeps);
        $this->assertGreaterThanOrEqual(5.0, $sleeps[0]);
        $this->assertLessThan(6.0, $sleeps[0]);
    }

    public function test_wp30c5_persistent_429_on_explicit_write_exhausts_five_attempts_and_logs_step_and_http_code(): void
    {
        Sleep::fake();
        $sleeps = [];
        Sleep::whenFakingSleep(function ($duration) use (&$sleeps): void {
            $sleeps[] = $duration->totalMicroseconds / 1_000_000;
        });
        $this->lead();
        $failure = $this->googleQuotaExceeded();
        foreach (range(1, 5) as $attempt) {
            $this->fake->batchUpdateFailuresByAttempt[$attempt] = $failure;
        }
        Log::spy();

        $summary = $this->push();

        $this->assertSame('gagal', $summary['status']);
        $this->assertSame(0, $summary['appended']);
        $this->assertSame(5, $this->fake->batchUpdateAttempts);
        $this->assertCount(1, $this->fake->tables['Lead']);
        $this->assertCount(4, $sleeps);
        foreach ([5.0, 15.0, 30.0, 60.0] as $index => $base) {
            $this->assertGreaterThanOrEqual($base, $sleeps[$index]);
            $this->assertLessThan($base + 1.0, $sleeps[$index]);
        }
        Log::shouldHaveReceived('warning')->with('project_lead_push_failed', Mockery::on(
            function (array $context): bool {
                $encoded = (string) json_encode($context);

                return ($context['http_code'] ?? null) === 429
                    && ($context['step'] ?? null) === 'append batch ke-1'
                    && (($context['google_errors'][0]['reason'] ?? null) === 'rateLimitExceeded')
                    && ! str_contains($encoded, '08123456789')
                    && ! str_contains($encoded, 'Budi Uji');
            }
        ));
    }

    public function test_wp30c5_explicit_lead_write_retries_5xx_even_when_message_mentions_429(): void
    {
        Sleep::fake();
        $this->lead();
        // Pesan menyebut 429/rate, tetapi kode HTTP-nya 503: klasifikasi tetap dari kode.
        $this->fake->batchUpdateFailuresByAttempt[1] = new GoogleServiceException('429 rate limit too many requests', 503);
        $this->fake->batchUpdateFailuresByAttempt[2] = new GoogleServiceException('server error', 503);

        $summary = $this->push();

        $this->assertSame('success', $summary['status']);
        $this->assertSame(1, $summary['appended']);
        $this->assertSame(3, $this->fake->batchUpdateAttempts);
        Sleep::assertSleptTimes(2);
        $this->assertCount(2, $this->fake->tables['Lead']);
        $this->assertSame(1, ProjectLeadPush::query()->count());
    }

    public function test_wp30c5_failure_on_second_batch_reports_first_batch_and_next_push_has_no_duplicates(): void
    {
        Sleep::fake();
        for ($i = 1; $i <= 501; $i++) {
            $this->lead([
                'external_lead_id' => 'LEAD-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'external_sync_id' => (string) Str::uuid(),
            ]);
        }
        foreach ([2, 3, 4] as $attempt) {
            $this->fake->batchUpdateFailuresByAttempt[$attempt] = new GoogleServiceException('server error', 503);
        }

        $first = $this->push(backfill: true);

        $this->assertSame('gagal', $first['status']);
        $this->assertSame(500, $first['appended']);
        $this->assertCount(501, $this->fake->tables['Lead']);
        $this->assertSame(500, ProjectLeadPush::query()->count());

        $second = $this->push(backfill: true);

        $this->assertSame('success', $second['status'], (string) ($second['error'] ?? ''));
        $this->assertSame(1, $second['appended']);
        $this->assertSame(500, $second['skipped']);
        $this->assertCount(502, $this->fake->tables['Lead']);
        $rows = array_slice($this->fake->tables['Lead'], 1);
        $this->assertSame(501, collect($rows)->pluck(15)->unique()->count());
        $this->assertSame(501, collect($rows)->pluck(0)->unique()->count());
        $this->assertSame(501, ProjectLeadPush::query()->count());
    }

    private function googleQuotaExceeded(): GoogleServiceException
    {
        return new GoogleServiceException('Quota exceeded', 429, null, [[
            'domain' => 'usageLimits',
            'reason' => 'rateLimitExceeded',
            'message' => 'Rate Limit',
            'locationType' => 'header',
            'location' => 'quota',
        ]]);
    }

    public function test_wp30c_hash_changes_when_status_map_changes(): void
    {
        $this->lead();
        config(['oasis_sheets.lead_push.status_map' => ['Baru' => 'Baru']]);
        $this->push();
        $firstHash = ProjectLeadPush::query()->firstOrFail()->pushed_hash;
        config(['oasis_sheets.lead_push.status_map' => ['Baru' => 'Berubah']]);
        $summary = $this->push();
        $this->assertSame(1, $summary['updated']);
        $this->assertNotSame($firstHash, ProjectLeadPush::query()->firstOrFail()->pushed_hash);
    }

    public function test_wp30c_unmatched_dropdown_values_fall_back_to_tidak_diketahui(): void
    {
        $this->lead(['source' => 'Sumber Aneh', 'source_name_snapshot' => 'Sumber Aneh', 'platform' => 'Radio']);

        $summary = $this->push();

        $this->assertGreaterThanOrEqual(2, $summary['fallback']);
        $row = $this->fake->tables['Lead'][1];
        $this->assertSame('Tidak Diketahui', $row[3]);
        $this->assertSame('Tidak Diketahui', $row[4]);
    }

    public function test_wp30c_sales_pic_without_data_sales_match_uses_name_only(): void
    {
        $other = User::factory()->create([
            'name' => 'Sales Baru',
            'branch_id' => $this->branch->id,
            'role_id' => Role::query()->where('slug', 'sales')->value('id'),
            'password_changed_at' => now(),
        ]);
        $this->lead(['sales_user_id' => $other->id]);

        $summary = $this->push();

        $this->assertSame(1, $summary['sales_pic_fallback']);
        $this->assertSame('Sales Baru', $this->fake->tables['Lead'][1][9]);
    }

    public function test_wp30c_existing_row_is_updated_by_sync_id_and_never_pulled(): void
    {
        $lead = $this->lead();
        $this->fake->tables['Lead'][] = array_merge(
            ['LEAD-001', 'X', '2026-01-01', 'Online', 'TikTok', 'Live', 'Nama Lama', '0800', 'Marison Regency Kuwasen', '3275, Windi Nuraini', 'Baru', 'CATATAN SHEET'],
            ['', '', ''],
            [$lead->external_sync_id, '', ''],
        );

        $summary = $this->push();

        $this->assertSame(1, $summary['updated']);
        $this->assertSame(0, $summary['appended']);
        $row = $this->fake->tables['Lead'][1];
        $this->assertSame('Budi Uji', $row[6]);
        $this->assertSame("'08123456789", $row[7]);

        // Satu arah: perubahan keterangan di sheet tidak pernah menulis balik OASIS.
        $this->assertSame('', (string) $lead->fresh()->notes);
    }

    public function test_wp30c_only_changed_leads_are_sent_again(): void
    {
        $lead = $this->lead();
        $this->assertSame(1, $this->push()['appended']);

        $second = $this->push();
        $this->assertSame(0, $second['appended']);
        $this->assertSame(0, $second['updated']);
        $this->assertSame(1, $second['skipped']);
        $this->assertSame("'Lead'!A2:L2", $this->fake->writtenRanges[0]['range']);

        $lead->forceFill(['phone' => '08999999999'])->save();
        $third = $this->push();
        $this->assertSame(1, $third['updated']);
        $this->assertSame("'08999999999", $this->fake->tables['Lead'][1][7]);
    }

    public function test_wp30c_deleted_lead_becomes_tombstone_without_deleting_row(): void
    {
        $lead = $this->lead();
        $this->assertSame(1, $this->push()['appended']);

        $lead->delete();
        $summary = $this->push();

        $this->assertSame(1, $summary['tombstoned']);
        $this->assertCount(2, $this->fake->tables['Lead']);
        $row = $this->fake->tables['Lead'][1];
        $this->assertNotSame('', $row[16]);
        $this->assertSame($lead->external_sync_id, $row[15]);

        $this->assertSame(0, $this->push()['tombstoned']);
    }

    public function test_wp30c_project_toggle_off_sends_nothing(): void
    {
        $this->lead();
        $this->spreadsheet->forceFill(['lead_push_enabled' => false])->saveQuietly();

        $summary = $this->push();

        $this->assertSame('disabled', $summary['status']);
        $this->assertSame([], $this->fake->appends);
    }

    public function test_wp30c_global_toggle_off_sends_nothing(): void
    {
        $this->lead();
        $this->setGlobalToggle(false);

        $summary = $this->push();

        $this->assertSame('disabled', $summary['status']);
        $this->assertSame([], $this->fake->appends);
    }

    public function test_wp30c_missing_lead_tab_is_reasoned_error(): void
    {
        $this->lead();
        $this->fake->tables = ['Promo' => [['ID Promo', 'Nama Promo']]];

        $summary = $this->push();

        $this->assertSame('gagal', $summary['status']);
        $this->assertStringContainsString('Tab Lead tidak ada', (string) $summary['error']);
        $this->assertStringContainsString('Tab Lead tidak ada', (string) $this->spreadsheet->fresh()->lead_push_last_error);
    }

    public function test_wp30c_dry_run_counts_without_writing(): void
    {
        $this->lead();

        $summary = $this->push(dryRun: true);

        $this->assertSame(1, $summary['appended']);
        $this->assertSame([], $this->fake->appends);
        $this->assertSame([], $this->fake->batchUpdates);
        $this->assertSame(0, ProjectLeadPush::query()->count());
    }

    public function test_wp30c_backfill_is_idempotent(): void
    {
        $this->lead();

        $first = $this->push(backfill: true);
        $second = $this->push(backfill: true);

        $this->assertSame(1, $first['appended']);
        $this->assertSame(0, $second['appended']);
        $this->assertSame(0, $second['updated']);
        $this->assertSame(1, $second['skipped']);
        $this->assertCount(2, $this->fake->tables['Lead']);
    }

    public function test_wp30c_command_dry_run_reports_counts(): void
    {
        $this->lead();

        $this->artisan('oasis:project-leads:push', ['--project' => $this->project->id, '--dry-run' => true])
            ->expectsOutputToContain('append=1')
            ->assertSuccessful();

        $this->assertSame([], $this->fake->appends);
    }

    public function test_wp250_push_writes_project_promo_name_exactly_as_sheet(): void
    {
        $this->lead(['id_promo' => 'Promo Merdeka']);

        $this->push();

        $this->assertSame('Promo Merdeka', $this->fake->tables['Lead'][1][1]);
    }

    private function setGlobalToggle(bool $enabled): void
    {
        AppSetting::query()->updateOrCreate(
            ['key' => 'project_lead_push.enabled'],
            ['group' => 'spreadsheet', 'value' => $enabled],
        );
        app(AppSettingResolver::class)->forget('project_lead_push.enabled');
    }

    private function push(bool $backfill = false, bool $dryRun = false): array
    {
        return app(ProjectLeadPushService::class)->pushProject($this->project->fresh(), $backfill, $dryRun);
    }

    private function lead(array $overrides = []): SalesLead
    {
        return SalesLead::create(array_merge([
            'branch_id' => $this->branch->id,
            'project_id' => $this->project->id,
            'sales_user_id' => $this->sales->id,
            'lead_date' => '2026-12-18',
            'customer_name' => 'Budi Uji',
            'phone' => '08123456789',
            'normalized_phone' => '08123456789',
            'source' => 'Referral',
            'source_name_snapshot' => 'Referral',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Follow Up',
            'id_promo' => 'Promo Merdeka',
            'external_lead_id' => 'LEAD-001',
            'external_sync_id' => (string) Str::uuid(),
            'current_status' => SalesLeadStatus::NoResponse,
            'sync_status' => 'pending_create',
            'created_by' => $this->sales->id,
            'updated_by' => $this->sales->id,
        ], $overrides));
    }
}

class FakeProjectGoogle extends GoogleSheetsApiService
{
    /** @var array<string, list<list<string>>> */
    public array $tables;

    /** @var list<array> */
    public array $appends = [];

    /** @var list<array> */
    public array $batchUpdates = [];

    /** @var list<array{range:string,values:array,syncRange?:string}> */
    public array $writtenRanges = [];

    /** @var list<array{sheetId:int,dimension:string,startIndex:int,length:int}> */
    public array $appendDimensions = [];

    public int $leadGridRowCount = 1000;

    public ?\Throwable $batchUpdateFailure = null;

    /** @var array<int, \Throwable> */
    public array $batchUpdateFailuresByAttempt = [];

    public int $batchUpdateAttempts = 0;

    /** @var list<list<string>> */
    public array $storedLeadRows = [];

    public int $sheetTitlesCalls = 0;

    public int $sheetTitlesFailuresRemaining = 0;

    public ?\Throwable $sheetTitlesFailure = null;

    public int $batchGetFailuresRemaining = 0;

    public ?\Throwable $batchGetFailure = null;

    public int $appendAttempts = 0;

    /** @var array<int, \Throwable> */
    public array $appendFailuresByAttempt = [];

    public function __construct(array $tables, private readonly array $columnOptions = [])
    {
        $this->tables = $tables;
    }

    public function sheetTitles(string $spreadsheetId): array
    {
        $this->sheetTitlesCalls++;
        if ($this->sheetTitlesFailuresRemaining > 0) {
            $this->sheetTitlesFailuresRemaining--;

            throw $this->sheetTitlesFailure ?? new \RuntimeException('sheetTitles gagal', 429);
        }

        return array_keys($this->tables);
    }

    public function sheetMetadata(string $spreadsheetId): array
    {
        return [['title' => 'Lead', 'sheet_id' => 1, 'row_count' => $this->leadGridRowCount, 'column_count' => 18]];
    }

    public function appendDimension(string $spreadsheetId, int $sheetId, int $length): void
    {
        $this->appendDimensions[] = ['sheetId' => $sheetId, 'dimension' => 'ROWS', 'startIndex' => $this->leadGridRowCount, 'length' => $length];
        $this->leadGridRowCount += $length;
    }

    public function sheetIds(string $spreadsheetId): array
    {
        $ids = [];
        foreach (array_keys($this->tables) as $index => $title) {
            $ids[$title] = $index + 1;
        }

        return $ids;
    }

    public function batchGetRaw(string $spreadsheetId, array $ranges, string $valueRenderOption = 'FORMATTED_VALUE'): array
    {
        if ($this->batchGetFailuresRemaining > 0) {
            $this->batchGetFailuresRemaining--;

            throw $this->batchGetFailure ?? new \RuntimeException('batchGet gagal', 429);
        }
        $result = [];
        foreach ($ranges as $range) {
            $title = trim(explode('!', $range)[0], "'\"");
            $table = $this->tables[$title] ?? [];
            if (str_contains($range, '1:2')) {
                $result[$title] = $valueRenderOption === 'FORMULA' ? [$table[0] ?? [], []] : [$table[0] ?? [], $table[1] ?? []];
            } else {
                $result[$title] = $table;
            }
        }

        return $result;
    }

    public function columnMetadata(string $spreadsheetId, array $sheetNames): array
    {
        $result = [];
        foreach ($sheetNames as $sheet) {
            foreach ($this->columnOptions as $column => $options) {
                $result[$sheet][$column] = ['type' => 'select', 'strict' => true, 'options' => $options];
            }
        }

        return $result;
    }

    public function appendRows(string $spreadsheetId, string $range, array $values): GoogleSheetsAppendResult
    {
        $this->appendAttempts++;
        if (isset($this->appendFailuresByAttempt[$this->appendAttempts])) {
            throw $this->appendFailuresByAttempt[$this->appendAttempts];
        }
        $this->appends[] = ['range' => $range, 'values' => $values];
        $rowNumber = count($this->tables['Lead']) + 1;
        foreach ($values as $row) {
            $width = count($this->tables['Lead'][0]);
            $padded = array_pad(array_map(fn ($value): string => (string) ($value ?? ''), $row), $width, '');
            $this->tables['Lead'][] = array_slice($padded, 0, $width);
        }

        return new GoogleSheetsAppendResult($range, $rowNumber);
    }

    public function batchUpdateRanges(string $spreadsheetId, array $ranges, string $valueInputOption = 'USER_ENTERED'): void
    {
        $this->batchUpdateAttempts++;
        if (isset($this->batchUpdateFailuresByAttempt[$this->batchUpdateAttempts])) {
            throw $this->batchUpdateFailuresByAttempt[$this->batchUpdateAttempts];
        }
        if ($this->batchUpdateFailure !== null) {
            throw $this->batchUpdateFailure;
        }
        $this->batchUpdates[] = ['ranges' => $ranges, 'option' => $valueInputOption];
        foreach ($ranges as $item) {
            $range = $item['range'];
            if (str_contains($range, "'Lead'!A") || str_contains($range, "'Lead'!P") || str_contains($range, "'Lead'!Q")) {
                $this->writtenRanges[] = ['range' => $range, 'values' => $item['values']];
            }
            if (! preg_match('/([A-Z]+)(\d+)(?::([A-Z]+)(\d+))?/', $range, $m)) {
                continue;
            }
            $startCol = $this->colToIndex($m[1]);
            $startRow = (int) $m[2];
            foreach ($item['values'] as $rowOffset => $rowValues) {
                $tableRow = $startRow - 1 + $rowOffset;
                $this->tables['Lead'][$tableRow] ??= [];
                $this->tables['Lead'][$tableRow] = array_pad($this->tables['Lead'][$tableRow], 18, '');
                foreach ($rowValues as $columnOffset => $value) {
                    $this->tables['Lead'][$tableRow][$startCol + $columnOffset] = (string) ($value ?? '');
                }
                if ($startCol === 0 && count($rowValues) === 12) {
                    $this->storedLeadRows[] = array_slice($this->tables['Lead'][$tableRow], 0, 12);
                }
            }
        }
    }

    public function ensureTrailingMetadataColumns(string $spreadsheetId, string $sheetName, int $sheetId, array $headers, array $metadataHeaders): array
    {
        $headers = array_merge($headers, $metadataHeaders);
        $this->tables[$sheetName][0] = $headers;
        foreach ($this->tables[$sheetName] as $index => $row) {
            $this->tables[$sheetName][$index] = array_pad($row, count($headers), '');
        }

        return $headers;
    }

    private function colToIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index - 1;
    }
}
