<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ConsumerApplication;
use App\Models\Customer;
use App\Models\DanaTalangan;
use App\Models\DatabaseSheetRecord;
use App\Models\Kavling;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\DanaTalanganOptionService;
use App\Services\GoogleSheetsApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DanaTalanganKavWp233Test extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private LeadMaster $project;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create(['name' => 'Cabang Test', 'code' => 'TEST', 'is_active' => true]);
        $this->project = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Test', 'is_active' => true]);
        $this->user = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'admin')->value('id'),
            'branch_id' => $this->branch->id,
            'password_changed_at' => now(),
        ]);
    }

    public function test_wp233_store_accepts_typed_kav_unknown_to_all_sources_and_normalizes_it(): void
    {
        $this->actingAs($this->user)->post(route('dana-talangan.store'), [
            'tanggal' => '2026-07-15',
            'nama_konsumen' => 'Konsumen Kav Baru',
            'project_name' => 'Proyek Test',
            'kav' => '  a12  baru ',
            'status' => 'sanggup',
        ])->assertRedirect(route('dana-talangan.index'));

        $record = DanaTalangan::query()->where('nama_konsumen', 'Konsumen Kav Baru')->firstOrFail();
        $this->assertSame('A12 BARU', $record->kav);
        $this->assertNull($record->kavling_id);
        $this->assertSame(0, Kavling::query()->where('project_id', $this->project->id)->count());
    }

    public function test_wp233_store_matching_kavling_code_links_kavling_id(): void
    {
        $kavling = Kavling::create(['project_id' => $this->project->id, 'kavling_code' => 'B07', 'name' => 'Blok B07']);

        $this->actingAs($this->user)->post(route('dana-talangan.store'), [
            'tanggal' => '2026-07-15',
            'nama_konsumen' => 'Konsumen Kav Cocok',
            'project_name' => 'Proyek Test',
            'kav' => ' b-07 ',
            'status' => 'sanggup',
        ])->assertRedirect(route('dana-talangan.index'));

        $record = DanaTalangan::query()->where('nama_konsumen', 'Konsumen Kav Cocok')->firstOrFail();
        $this->assertSame('B-07', $record->kav);
        $this->assertSame($kavling->id, $record->kavling_id);
    }

    public function test_wp233_update_can_change_kav_to_a_new_code(): void
    {
        $record = DanaTalangan::create([
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Konsumen Ubah Kav',
            'project_name' => 'Proyek Test',
            'branch_id' => $this->branch->id,
            'project_id' => $this->project->id,
            'kav' => 'LAMA1',
            'status' => 'sanggup',
            'created_by' => $this->user->id,
        ]);

        $this->actingAs($this->user)->put(route('dana-talangan.update', $record), [
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Konsumen Ubah Kav',
            'project_name' => 'Proyek Test',
            'kav' => 'z99 baru',
            'status' => 'sanggup',
            'pinjam_nama' => '0',
            'konfirmasi_keuangan' => '0',
            'expected_updated_at' => $record->updated_at->copy()->utc()->format('Y-m-d H:i:s'),
        ])->assertRedirect(route('dana-talangan.index'));

        $record->refresh();
        $this->assertSame('Z99 BARU', $record->kav);
        $this->assertNull($record->kavling_id);
    }

    public function test_wp233_kavling_options_union_all_sources_deduped_without_google(): void
    {
        Kavling::create(['project_id' => $this->project->id, 'kavling_code' => 'A12', 'name' => 'A12']);

        $customer = Customer::create(['name' => 'Konsumen Sumber']);
        ConsumerApplication::create([
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'project_id' => $this->project->id,
            'id_kavling' => ' b7 ',
            'application_status' => 'draft',
        ]);

        DanaTalangan::create([
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Konsumen Lama',
            'project_name' => 'Proyek Test',
            'branch_id' => $this->branch->id,
            'project_id' => $this->project->id,
            'kav' => 'a 12',
            'status' => 'sanggup',
            'created_by' => $this->user->id,
        ]);

        DatabaseSheetRecord::create([
            'branch_id' => $this->branch->id,
            'sheet_id' => 'sheet-id',
            'sheet_name' => 'data_kav',
            'row_number' => 2,
            'headers' => ['proyek', 'kode_kavling'],
            'row_data' => ['proyek' => 'Proyek Test', 'kode_kavling' => 'D05'],
            'formula_columns' => [],
        ]);

        $google = Mockery::mock(GoogleSheetsApiService::class);
        $google->shouldNotReceive('batchGetRaw');
        $google->shouldNotReceive('sheetTitles');
        $google->shouldNotReceive('sheetIds');
        $this->app->instance(GoogleSheetsApiService::class, $google);

        $response = $this->actingAs($this->user)->getJson(route('dana-talangan.kavling-options', [
            'branch_id' => $this->branch->id,
            'project_name' => 'Proyek Test',
        ]))->assertOk();

        $options = $response->json('options');
        $normalized = array_map(fn (string $code): string => strtolower(preg_replace('/[^a-z0-9]+/i', '', $code)), $options);
        $this->assertSame(['a12', 'b7', 'd05'], $normalized);
        $this->assertCount(3, $options);
    }

    public function test_wp233_kavlings_service_returns_empty_for_unknown_project(): void
    {
        $service = app(DanaTalanganOptionService::class);

        $this->assertSame([], $service->kavlings($this->branch, 'Proyek Tidak Ada'));
    }

    public function test_wp2332_index_defaults_add_form_branch_for_single_branch_user(): void
    {
        $this->user->branches()->syncWithoutDetaching([$this->branch->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false]]);

        $response = $this->actingAs($this->user)->get(route('dana-talangan.index'))->assertOk();

        $content = $response->getContent();
        $start = strpos($content, 'data-dana-talangan-config>');
        $this->assertNotFalse($start);
        $start += strlen('data-dana-talangan-config>');
        $config = json_decode(substr($content, $start, strpos($content, '</script>', $start) - $start), true);
        $this->assertSame((string) $this->branch->id, (string) ($config['addForm']['branch_id'] ?? ''));
    }

    public function test_wp2332_index_leaves_branch_empty_for_multi_branch_user(): void
    {
        $otherBranch = Branch::create(['name' => 'Cabang Lain', 'code' => 'LAIN', 'is_active' => true]);
        $this->user->branches()->syncWithoutDetaching([
            $this->branch->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false],
            $otherBranch->id => ['can_view' => true, 'can_edit' => true, 'can_sync' => false],
        ]);

        $response = $this->actingAs($this->user)->get(route('dana-talangan.index'))->assertOk();

        $content = $response->getContent();
        $start = strpos($content, 'data-dana-talangan-config>');
        $this->assertNotFalse($start);
        $start += strlen('data-dana-talangan-config>');
        $config = json_decode(substr($content, $start, strpos($content, '</script>', $start) - $start), true);
        $this->assertSame('', (string) ($config['addForm']['branch_id'] ?? ''));
    }

    public function test_wp2331_update_without_changing_project_keeps_the_record_project(): void
    {
        $secondProject = LeadMaster::create(['branch_id' => $this->branch->id, 'project_name' => 'Proyek Kedua', 'is_active' => true]);
        $record = DanaTalangan::create([
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Konsumen Tetap Proyek',
            'project_name' => $secondProject->project_name,
            'branch_id' => $this->branch->id,
            'project_id' => $secondProject->id,
            'kav' => 'A12',
            'status' => 'sanggup',
            'created_by' => $this->user->id,
        ]);

        $this->actingAs($this->user)->put(route('dana-talangan.update', $record), [
            'tanggal' => '2026-07-07',
            'nama_konsumen' => 'Konsumen Tetap Proyek',
            'project_name' => $secondProject->project_name,
            'kav' => 'A12',
            'status' => 'sanggup',
            'pinjam_nama' => '0',
            'konfirmasi_keuangan' => '0',
            'expected_updated_at' => $record->updated_at->copy()->utc()->format('Y-m-d H:i:s'),
        ])->assertRedirect(route('dana-talangan.index'));

        $record->refresh();
        $this->assertSame($secondProject->id, $record->project_id);
        $this->assertSame($secondProject->project_name, $record->project_name);
    }
}
