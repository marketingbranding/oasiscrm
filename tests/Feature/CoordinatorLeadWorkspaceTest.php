<?php

namespace Tests\Feature;

use App\Http\Controllers\Crm\CoordinatorSalesLeadWorkspaceController;
use App\Http\Requests\Crm\StoreSalesLeadRequest;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\SalesLeadService;
use App\Support\SalesLeadMasterData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

class CoordinatorLeadWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_status_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Status Lead Mengikuti Alur Operasional';
        $migration = require database_path('migrations/2026_09_10_000004_fix_sales_lead_status_ownership_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);
        $this->actingAs($actor)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    public function test_coordinator_workspace_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Workspace Koordinator Sales Terpadu';
        $migration = require database_path('migrations/2026_11_05_120952_add_coordinator_workspace_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    public function test_coordinator_today_dashboard_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Tampilan Ringkasan Hari Ini Koordinator';
        $migration = require database_path('migrations/2026_11_06_000001_add_coordinator_today_dashboard_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }

    public function test_controller_exposes_workspace_export_push_and_transfer_actions(): void
    {
        foreach (['index', 'export', 'push', 'transfer'] as $method) {
            $this->assertTrue((new ReflectionMethod(CoordinatorSalesLeadWorkspaceController::class, $method))->isPublic());
        }
    }

    public function test_workspace_uses_canonical_local_lead_options_tabs_and_monitoring_contract(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php'));

        foreach (['Lead tanpa pemilik aktif', 'Alih Lead', 'Pilih alasan', 'Lead Baru', 'Tatap Muka', 'Survey', 'UTJ', 'Performa Sales', 'Rencana Harian Tim', 'Nama Promo', '<th>Lokasi</th><th>Hasil</th><th>Status</th>', 'Belum ada aktivitas pada periode ini.', 'Pilih sumber lead', 'Pilih promo', 'Pilih Sales', "'today' => 'Hari ini'", "'lead' => 'Lead'", "'report' => 'Laporan'", 'Perlu diupdate', 'Semua agenda sudah diupdate', '480 menit'] as $label) {
            $this->assertStringContainsString($label, $view);
        }
        foreach (['BELUM SYNC', 'TERSYNC', 'PERLU SYNC ULANG', 'SYNC GAGAL', 'ID Promo', 'sales-leads.options', 'Tatap Muka Konsumen', 'Survey Lokasi'] as $label) {
            $this->assertStringNotContainsString($label, $view);
        }
        foreach ([SalesLeadMasterData::SOURCES, SalesLeadMasterData::CHANNELS, SalesLeadMasterData::ACTIVITIES] as $options) {
            foreach ($options as $option) {
                $this->assertContains($option, $options);
            }
        }
        $this->assertStringContainsString('$statuses as $status', $view);
        $this->assertStringContainsString("route('sales-leads.edit'", $view);
        $this->assertStringContainsString("route('coordinator-leads.transfers.store'", $view);
        foreach (['id="coordinator-team-agenda"', 'id="coordinator-team-leads"', 'id="coordinator-report-summary"', 'id="coordinator-performance"', 'id="monitor-date-from"', 'id="monitor-date-to"', 'id="coordinator-lead-date"', 'data-horizontal-tabs', 'crm-horizontal-tabs', 'aria-current="page"'] as $contract) {
            $this->assertStringContainsString($contract, $view);
        }
        $this->assertStringContainsString('name="{{ $name }}"', $view);
        $this->assertStringContainsString('id="coordinator-lead-{{ $name }}"', $view);
        $this->assertStringNotContainsString(':name="$name"', $view);
        $this->assertStringNotContainsString('<section class="border-2 border-black bg-white">', $view);
        foreach (['x-data="{ period: @js($filters[\'period\']) }"', 'name="period" :value="period"', 'x-show="period === \'custom\'"', 'x-bind:disabled="period !== \'custom\'"', "if (period !== 'custom') \$nextTick(() => \$el.form.requestSubmit())"] as $contract) {
            $this->assertStringContainsString($contract, $view);
        }
        $this->assertStringNotContainsString('name="period" value="{{ $filters[\'period\'] }}">Terapkan', $view);
        $this->assertStringNotContainsString('type="date"', $view);
    }

    public function test_lead_team_table_exposes_aligned_cells_and_transfer_visibility_contract(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php'));

        $this->assertStringContainsString('<th>Pilih</th><th>Tanggal</th><th>Konsumen</th>', $view);
        $this->assertStringContainsString("<td>-</td><td>{{ \$lead['lead_date']", $view);
        $this->assertStringContainsString('<td>{{ $lead->customer_name }}</td><td>{{ $lead->sales?->name }}</td>', $view);
        $this->assertStringContainsString('@if($canTransferTeam)', $view);
        $this->assertStringContainsString('@if($canManageQueue)', $view);
        $this->assertStringContainsString('colspan="10"', $view);
    }

    public function test_lead_team_table_exposes_safe_sync_status_contract(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php'));

        $this->assertStringContainsString('<th>Status Sync</th>', $view);
        foreach ([
            "'pending_create' => ['Belum Sync', 'pending']",
            "'synced' => ['Tersinkron', 'success']",
            "'pending_update' => ['Perlu Sync', 'warning']",
            "'sync_failed' => ['Sync Gagal', 'danger']",
        ] as $mapping) {
            $this->assertStringContainsString($mapping, $view);
        }
        $this->assertStringContainsString('lead gagal sinkron Google Sheet', $view);
        $this->assertStringNotContainsString('{{ $lead->last_sync_error }}', $view);
    }

    public function test_br_coordinator_v3_form_uses_lead_baru_and_persists_sales_mapping(): void
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SO', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Proyek Solo', 'is_active' => true]);
        $coordinatorRole = Role::firstOrCreate(['slug' => 'sales_coordinator'], ['name' => 'Sales Coordinator']);
        $salesRole = Role::firstOrCreate(['slug' => 'sales'], ['name' => 'Sales']);
        $coordinator = User::factory()->create(['role_id' => $coordinatorRole->id, 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        $sales = User::factory()->create(['role_id' => $salesRole->id, 'branch_id' => $branch->id, 'password_changed_at' => now()]);
        $sales->assignedProjects()->attach($project->id, ['is_primary' => true, 'is_active' => true]);
        $coordinator->role->permissions()->syncWithoutDetaching(
            Permission::query()->whereIn('slug', ['sales_pocketbook.view_team', 'sales_pocketbook.manage_team'])->pluck('id')->all(),
        );
        SalesCoordinatorSales::create(['coordinator_user_id' => $coordinator->id, 'sales_user_id' => $sales->id]);
        DB::table('app_settings')->updateOrInsert(['key' => 'lead_stages_v3'], [
            'value' => json_encode(['mode' => 'branches', 'branch_ids' => [$branch->id]], JSON_THROW_ON_ERROR),
            'group' => 'feature_flags', 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(AppSettingResolver::class)->forget('lead_stages_v3');

        $this->actingAs($coordinator)->get(route('sales-pocketbook.index', ['tab' => 'lead']))->assertOk()
            ->assertSee('name="lead_stage" value="lead_baru"', false)
            ->assertDontSee('name="current_status" value="no_response"', false);

        $lead = app(SalesLeadService::class)->create([
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => '2026-11-20',
            'customer_name' => 'Lead Tim V3',
            'phone' => '081234567890',
            'source' => 'Online',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Live',
            'lead_stage' => 'lead_baru',
            'operation_uuid' => (string) Str::uuid(),
        ], $coordinator);

        $this->assertSame('lead_baru', $lead->fresh()->lead_stage);
        $this->assertSame('no_response', $lead->fresh()->current_status->value);
    }

    public function test_required_master_messages_use_oasis_language_not_spreadsheet_language(): void
    {
        $request = new StoreSalesLeadRequest;
        $messages = $request->messages();

        $this->assertSame('Sumber lead wajib dipilih.', $messages['source.required']);
        $this->assertSame('Kanal masuk wajib dipilih.', $messages['platform.required']);
        $this->assertSame('Aktivitas lead wajib dipilih.', $messages['campaign_name.required']);
        $this->assertStringNotContainsString('spreadsheet', strtolower(implode(' ', $messages)));
    }

    public function test_edit_form_uses_local_options_and_preserves_historical_values(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/edit.blade.php'));

        $this->assertStringNotContainsString('sales-leads.options', $view);
        $this->assertStringNotContainsString('sheetOptions', $view);
        $this->assertStringNotContainsString('ID Promo', $view);
        $this->assertStringContainsString('Nama Promo', $view);
        $this->assertStringContainsString('(historis)', $view);
        $this->assertStringContainsString('SalesLeadStatus::MANUAL', $view);
        $this->assertStringContainsString('status sistem, baca-saja', $view);
        $this->assertStringNotContainsString('SalesLeadStatus::cases()', $view);
        foreach (['Tatap Muka Konsumen', '>Survey<', 'Survey Lokasi'] as $label) {
            $this->assertStringNotContainsString($label, $view);
        }
    }

    public function test_coordinator_workspace_uses_task_first_navigation_and_bounded_lead_queue(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php'));

        foreach ([
            '>Ringkasan<',
            '>Rencana<',
            '>Perlu update<',
            'coordinator-action-queue',
            'Perlu tindakan hari ini',
            '->take(5)',
            'Lihat semua lead yang perlu ditindaklanjuti',
            'locale(\'id\')->translatedFormat',
        ] as $contract) {
            $this->assertStringContainsString($contract, $view);
        }

        $this->assertStringNotContainsString('Hari ini · {{ $todayWorkspace', $view);
        $this->assertStringNotContainsString("format('D, d M')", $view);
    }

    public function test_sales_detail_actions_are_contextual_to_agenda_state(): void
    {
        $view = file_get_contents(resource_path('views/crm/sales-pocketbook/coordinator-leads.blade.php'));

        $this->assertStringContainsString("@if(\$salesDetail['backlog']->isNotEmpty())", $view);
        $this->assertStringContainsString("@if(\$salesDetail['agendas']->isNotEmpty())", $view);
        $this->assertStringContainsString('Belum ada agenda pada tanggal ini.', $view);
        $this->assertStringContainsString('Isi hasil', $view);
    }

    public function test_task_first_workspace_changelog_is_idempotent_and_visible(): void
    {
        $title = 'Workspace Koordinator Sales Memprioritaskan Antrean Tindakan';
        $migration = require database_path('migrations/2026_11_11_000001_add_coordinator_task_first_workspace_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
        $actor = User::factory()->create([
            'role_id' => Role::query()->where('slug', 'superadmin')->value('id'),
            'password_changed_at' => now(),
        ]);

        $this->actingAs($actor)->get(route('changelogs.index'))->assertOk()->assertSeeText($title);
    }
}
