<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ContentItem;
use App\Models\LeadMaster;
use App\Models\Role;
use App\Models\SalesCoordinatorSales;
use App\Models\SalesLead;
use App\Models\SalesLeadUnownedQueue;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\OptimisticLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SalesPocketbookScopeMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_cannot_open_work_planner_direct_url(): void
    {
        $context = $this->context();

        $this->actingAs($context['sales'])
            ->get(route('content-calendar.index'))
            ->assertForbidden();
    }

    public function test_sales_cannot_edit_another_sales_lead_by_direct_url(): void
    {
        $context = $this->context();

        $this->actingAs($context['sales'])
            ->get(route('sales-leads.edit', $context['foreignLead']))
            ->assertForbidden();
    }

    public function test_coordinator_can_create_update_and_export_current_team_scope(): void
    {
        $context = $this->context();

        $this->actingAs($context['coordinator'])
            ->post(route('sales-leads.store'), [
                'branch_id' => $context['branch']->id,
                'project_id' => $context['project']->id,
                'sales_user_id' => $context['sales']->id,
                'lead_date' => today()->toDateString(),
                'customer_name' => 'Lead Tim Baru',
                'phone' => '081234567890',
                'source' => 'Online',
                'platform' => 'Instagram',
                'campaign_name' => 'Live',
                'current_status' => 'no_response',
                'operation_uuid' => fake()->uuid(),
            ])
            ->assertRedirect();

        $teamLead = SalesLead::query()->where('customer_name', 'Lead Tim Baru')->sole();

        $this->actingAs($context['coordinator'])
            ->get(route('sales-leads.edit', $teamLead))
            ->assertOk();

        $this->actingAs($context['coordinator'])
            ->put(route('sales-leads.update', $teamLead), [
                'branch_id' => $context['branch']->id,
                'project_id' => $context['project']->id,
                'sales_user_id' => $context['sales']->id,
                'lead_date' => today()->toDateString(),
                'customer_name' => 'Lead Tim Diperbarui',
                'phone' => '081234567890',
                'source' => 'Online',
                'platform' => 'Instagram',
                'campaign_name' => 'Live',
                'current_status' => 'no_response',
                'expected_updated_at' => app(OptimisticLockService::class)->token($teamLead),
            ])
            ->assertRedirect();

        $this->actingAs($context['coordinator'])
            ->get(route('coordinator-leads.export', ['period' => 'month']))
            ->assertOk();
    }

    public function test_coordinator_invalid_lead_date_can_render_validation_feedback(): void
    {
        $context = $this->context();

        $response = $this->actingAs($context['coordinator'])
            ->from(route('sales-pocketbook.index'))
            ->post(route('sales-leads.store'), [
                'branch_id' => $context['branch']->id,
                'project_id' => $context['project']->id,
                'sales_user_id' => $context['sales']->id,
                'lead_date' => ['invalid'],
                'customer_name' => 'Lead Tanggal Array Koordinator',
                'phone' => '081234567890',
                'source' => 'Online',
                'platform' => 'Instagram',
                'campaign_name' => 'Live',
                'current_status' => 'no_response',
                'operation_uuid' => fake()->uuid(),
            ]);

        $response->assertRedirect()->assertSessionHasErrors('lead_date');
        $this->followRedirects($response)
            ->assertOk()
            ->assertViewIs('crm.sales-pocketbook.coordinator-leads');
    }

    public function test_coordinator_can_create_and_complete_a_current_team_agenda_but_not_an_out_of_team_agenda(): void
    {
        Storage::fake('agenda_evidence');
        $context = $this->context();

        $createdResponse = $this->actingAs($context['coordinator'])
            ->post(route('sales-agendas.store'), [
                'sales_user_id' => $context['sales']->id,
                'project_id' => $context['project']->id,
                'scheduled_date' => today()->toDateString(),
                'start_time' => '09:00',
                'end_time' => '10:00',
                'sales_activity_category' => 'Cek Lokasi',
                'title' => 'Agenda Tim Baru',
                'location' => 'Lokasi Tim',
            ]);

        $createdResponse->assertRedirect(route('sales-pocketbook.index', [
            'tab' => 'today',
            'view' => 'detail',
            'sales_id' => $context['sales']->id,
            'detail_date' => today()->toDateString(),
        ]));

        $this->actingAs($context['coordinator'])
            ->get(route('sales-pocketbook.index', [
                'tab' => 'today',
                'view' => 'detail',
                'sales_id' => $context['sales']->id,
                'detail_date' => today()->toDateString(),
            ]))
            ->assertOk()
            ->assertViewHas('tab', 'today')
            ->assertViewHas('salesDetail.agendas', fn ($agendas): bool => $agendas->contains('title', 'Agenda Tim Baru'))
            ->assertSee('Agenda Tim Baru');

        $agenda = ContentItem::query()->where('title', 'Agenda Tim Baru')->sole();
        $this->assertSame($context['sales']->id, $agenda->owner_user_id);
        $this->assertSame($context['project']->id, $agenda->sales_project_id);

        $this->actingAs($context['coordinator'])
            ->post(route('sales-agendas.store'), [
                'sales_user_id' => $context['foreignSales']->id,
                'project_id' => $context['project']->id,
                'scheduled_date' => today()->toDateString(),
                'start_time' => '09:00',
                'end_time' => '10:00',
                'sales_activity_category' => 'Cek Lokasi',
                'title' => 'Agenda Luar Tim',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('content_items', ['title' => 'Agenda Luar Tim']);

        // WP-2.27 G7: koordinator tidak pernah mengisi hasil agenda, termasuk
        // agenda buatannya sendiri. Sales yang menyelesaikan.
        $this->actingAs($context['coordinator'])
            ->patch(route('sales-agendas.update', $agenda), [
                'activity_result' => 'Belum ada foto',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertForbidden();
        $this->assertSame('planned', $agenda->fresh()->status);

        $this->actingAs($context['sales'])->post(route('sales-agendas.evidence.store', $agenda), [
            'photo' => UploadedFile::fake()->image('team-scope.jpg'),
        ])->assertRedirect();

        $this->actingAs($context['coordinator'])
            ->patch(route('sales-agendas.update', $agenda), [
                'activity_result' => 'Hasil agenda tim',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertForbidden();

        $this->actingAs($context['sales'])
            ->patch(route('sales-agendas.update', $agenda), [
                'activity_result' => 'Hasil agenda tim',
                'expected_updated_at' => app(OptimisticLockService::class)->token($agenda),
            ])
            ->assertRedirect(route('sales-agendas.index', ['work_date' => today()->toDateString()]));

        $this->actingAs($context['coordinator'])
            ->get(route('sales-pocketbook.index', [
                'tab' => 'today',
                'view' => 'detail',
                'sales_id' => $context['sales']->id,
                'detail_date' => today()->toDateString(),
            ]))
            ->assertOk()
            ->assertViewHas('tab', 'today')
            ->assertViewHas('salesDetail.agendas', fn ($agendas): bool => $agendas->contains('activity_result', 'Hasil agenda tim'))
            ->assertSee('Hasil agenda tim');

        $this->assertSame('done', $agenda->fresh()->status);
        $this->assertSame('Hasil agenda tim', $agenda->fresh()->activity_result);

        $this->actingAs($context['coordinator'])
            ->patch(route('sales-agendas.update', $context['foreignAgenda']), [
                'activity_result' => 'Tidak boleh',
                'expected_updated_at' => app(OptimisticLockService::class)->token($context['foreignAgenda']),
            ])
            ->assertForbidden();

        $this->assertSame('planned', $context['foreignAgenda']->fresh()->status);
    }

    public function test_buku_saku_does_not_render_manual_spreadsheet_sync_controls(): void
    {
        $context = $this->context();

        $this->actingAs($context['coordinator'])
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertDontSee('SYNC KE SPREADSHEET')
            ->assertDontSee('Sinkronisasi Lead')
            ->assertDontSee('Rekonsiliasi');
    }

    public function test_coordinator_supervisor_admin_and_branch_manager_have_monitoring_views_without_sync_controls(): void
    {
        $context = $this->context();

        foreach ([$context['coordinator'], $context['supervisor'], $context['admin']] as $actor) {
            $this->actingAs($actor)
                ->get(route('sales-pocketbook.index', ['tab' => 'agenda']))
                ->assertOk()
                ->assertSee('Buku Saku Sales')
                ->assertDontSee('SYNC KE SPREADSHEET')
                ->assertDontSee('Sinkronisasi Lead')
                ->assertDontSee('Rekonsiliasi');
        }

        $this->actingAs($context['branchManager'])
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertSee('Buku Saku Cabang')
            ->assertDontSee('SYNC KE SPREADSHEET')
            ->assertDontSee('Sinkronisasi Lead')
            ->assertDontSee('Rekonsiliasi');
    }

    public function test_coordinator_cannot_edit_a_lead_outside_current_team(): void
    {
        $context = $this->context();

        $this->actingAs($context['coordinator'])
            ->get(route('sales-leads.edit', $context['foreignLead']))
            ->assertForbidden();
    }

    public function test_coordinator_cannot_export_a_forged_sales_user_outside_current_team(): void
    {
        $context = $this->context();

        $this->actingAs($context['coordinator'])
            ->get(route('coordinator-leads.export', [
                'period' => 'month',
                'sales_id' => $context['foreignSales']->id,
            ]))
            ->assertForbidden();
    }

    public function test_supervisor_cannot_mutate_buku_saku_leads(): void
    {
        $context = $this->context();

        $this->actingAs($context['supervisor'])
            ->get(route('sales-leads.edit', $context['lead']))
            ->assertForbidden();

        $this->actingAs($context['supervisor'])
            ->patch(route('sales-leads.lifecycle-status.update', $context['lead']), [
                'status' => 'discussion',
                'operation_uuid' => fake()->uuid(),
            ])
            ->assertForbidden();
    }

    public function test_admin_and_branch_manager_cannot_mutate_buku_saku_leads(): void
    {
        $context = $this->context();

        foreach ([$context['admin'], $context['branchManager']] as $actor) {
            $this->actingAs($actor)
                ->get(route('sales-leads.edit', $context['lead']))
                ->assertForbidden();

            $this->actingAs($actor)
                ->patch(route('sales-leads.lifecycle-status.update', $context['lead']), [
                    'status' => 'discussion',
                    'operation_uuid' => fake()->uuid(),
                ])
                ->assertForbidden();
        }
    }

    public function test_sales_search_lead_by_name_stays_within_sales_scope_and_preserves_query(): void
    {
        $context = $this->context();
        $ownLead = $this->lead($context['sales'], $context['project'], 'Nama Lead Dicari');
        $this->lead($context['foreignSales'], $context['project'], 'Nama Lead Lain');

        $this->actingAs($context['sales'])
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => 'Nama Lead', 'lead_status' => 'open']))
            ->assertOk()
            ->assertSee('Nama Lead Dicari')
            ->assertDontSee('Nama Lead Lain')
            ->assertSee('q=Nama%20Lead', false)
            ->assertViewHas('leads', fn ($leads): bool => $leads->contains('id', $ownLead->id));
    }

    public function test_coordinator_search_lead_stays_within_team_scope(): void
    {
        $context = $this->context();
        $teamLead = $this->lead($context['sales'], $context['project'], 'Lead Tim Dicari');
        $this->lead($context['foreignSales'], $context['project'], 'Lead Luar Tim');

        $this->actingAs($context['coordinator'])
            ->get(route('sales-pocketbook.index', ['tab' => 'lead', 'lead_chip' => 'all', 'q' => 'Lead']))
            ->assertOk()
            ->assertSee('Lead Tim Dicari')
            ->assertDontSee('Lead Luar Tim')
            ->assertViewHas('leads', fn ($leads): bool => $leads->contains('id', $teamLead->id));
    }

    public function test_search_lead_phone_matches_08_62_plus62_and_last_digits(): void
    {
        $context = $this->context();
        $lead = $this->lead($context['sales'], $context['project'], 'Lead Nomor Dicari');
        $lead->forceFill([
            'phone' => '+62 812-1234-5678',
            'normalized_phone' => '6281212345678',
        ])->save();

        foreach (['081212345678', '6281212345678', '+6281212345678', '5678'] as $phone) {
            $this->actingAs($context['sales'])
                ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => $phone]))
                ->assertOk()
                ->assertSee('Lead Nomor Dicari');
        }

        foreach (['0001', '00001'] as $phoneSuffix) {
            $this->actingAs($context['sales'])
                ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => $phoneSuffix]))
                ->assertOk()
                ->assertSee('Tidak ada lead dengan nama atau nomor itu.')
                ->assertDontSee('Lead Nomor Dicari');
        }

        $this->actingAs($context['sales'])
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => '812']))
            ->assertOk()
            ->assertSee('Tidak ada lead dengan nama atau nomor itu.')
            ->assertSee('Hapus pencarian', false)
            ->assertDontSee('Lead Nomor Dicari');
    }

    public function test_search_lead_name_matches_any_word_and_escapes_like_wildcards(): void
    {
        $context = $this->context();
        $this->lead($context['sales'], $context['project'], 'Rina Puspita');
        $this->lead($context['sales'], $context['project'], 'Sri Rina');
        $wildcardCandidate = $this->lead($context['sales'], $context['project'], 'Wildcard Candidate');
        $literalWildcardLead = $this->lead($context['sales'], $context['project'], '100% Aman');

        $this->actingAs($context['sales'])
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => 'Puspita']))
            ->assertOk()
            ->assertSee('Rina Puspita')
            ->assertDontSee('Sri Rina');

        $this->actingAs($context['sales'])
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => 'rin']))
            ->assertOk()
            ->assertSee('Rina Puspita')
            ->assertSee('Sri Rina');

        $this->actingAs($context['sales'])
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => '100%']))
            ->assertOk()
            ->assertSee($literalWildcardLead->customer_name)
            ->assertDontSee($wildcardCandidate->customer_name);

        $this->actingAs($context['sales'])
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => '%']))
            ->assertOk()
            ->assertSee('Tidak ada lead dengan nama atau nomor itu.')
            ->assertDontSee($wildcardCandidate->customer_name);

        $this->actingAs($context['sales'])
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => '_']))
            ->assertOk()
            ->assertSee('Tidak ada lead dengan nama atau nomor itu.')
            ->assertDontSee($wildcardCandidate->customer_name);
    }

    public function test_sales_search_cannot_find_foreign_lead_by_name_suffix_or_phone(): void
    {
        $context = $this->context();
        $foreignLead = $this->lead($context['foreignSales'], $context['project'], 'Rina Puspita Rahasia');
        $foreignLead->forceFill(['normalized_phone' => '6281212345678'])->save();

        foreach (['Puspita', '5678', '%'] as $term) {
            $this->actingAs($context['sales'])
                ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => $term]))
                ->assertOk()
                ->assertDontSee($foreignLead->customer_name);
        }
    }

    public function test_search_lead_empty_state_does_not_leak_out_of_scope_matches(): void
    {
        $context = $this->context();
        $this->lead($context['foreignSales'], $context['project'], 'Lead Rahasia');

        $this->actingAs($context['sales'])
            ->get(route('sales-agendas.index', ['tab' => 'leads', 'q' => 'Rahasia']))
            ->assertOk()
            ->assertSee('Tidak ada lead dengan nama atau nomor itu.')
            ->assertDontSee('Lead Rahasia');
    }

    public function test_br54_coordinator_sees_transfer_form_and_checkbox_on_lead_workspace_http(): void
    {
        $context = $this->context();

        $this->actingAs($context['coordinator'])
            ->get(route('sales-pocketbook.index', ['tab' => 'lead', 'lead_chip' => 'all']))
            ->assertOk()
            ->assertSee('Alihkan ke')
            ->assertSee('name="target_user_id"', false)
            ->assertSee('type="checkbox"', false);
    }

    public function test_br54_non_coordinator_roles_see_no_transfer_or_queue_forms_on_lead_workspace_http(): void
    {
        $context = $this->context();
        $queue = SalesLeadUnownedQueue::create([
            'sales_lead_id' => $context['lead']->id,
            'former_sales_user_id' => $context['sales']->id,
            'queue_coordinator_user_id' => $context['coordinator']->id,
            'last_active_coordinator_user_id' => $context['coordinator']->id,
            'status' => 'open',
        ]);

        foreach ([$context['supervisor'], $context['admin']] as $actor) {
            $response = $this->actingAs($actor)->get(route('sales-pocketbook.index', ['tab' => 'leads']));

            $response->assertOk()
                ->assertDontSee('Alih Lead')
                ->assertDontSee('Lead tanpa pemilik aktif')
                ->assertDontSee('name="queue_id"', false);
        }

        $this->actingAs($context['branchManager'])
            ->get(route('sales-pocketbook.index'))
            ->assertOk()
            ->assertDontSee('Alih Lead')
            ->assertDontSee('Lead tanpa pemilik aktif')
            ->assertDontSee('name="queue_id"', false);
    }

    public function test_br55_superadmin_queue_page_is_read_only_for_assigned_entries_http(): void
    {
        $context = $this->context();
        SalesLeadUnownedQueue::create([
            'sales_lead_id' => $context['lead']->id,
            'former_sales_user_id' => $context['sales']->id,
            'queue_coordinator_user_id' => $context['coordinator']->id,
            'last_active_coordinator_user_id' => $context['coordinator']->id,
            'status' => 'open',
        ]);
        $superadmin = $this->user('superadmin', $context['branch'], 'Superadmin');

        $response = $this->actingAs($superadmin)->get(route('sales-leads.unowned-queue'))->assertOk();
        $content = html_entity_decode($response->getContent());
        $this->assertStringContainsString('Ditangani Koordinator Tim', $content);
        $this->assertStringNotContainsString('name="queue_id"', $content);
    }

    public function test_br55_coordinator_sees_only_own_queue_and_form_http(): void
    {
        $context = $this->context();
        $ownLead = $context['lead'];
        $outsiderCoordinator = $this->user('sales_coordinator', $context['branch'], 'Koordinator B');
        $foreignLead = $this->lead($context['foreignSales'], $context['project'], 'Lead Koordinator B');
        $unassignedLead = $this->lead($context['sales'], $context['project'], 'Lead Tanpa Koordinator');
        SalesLeadUnownedQueue::create(['sales_lead_id' => $ownLead->id, 'former_sales_user_id' => $context['sales']->id, 'queue_coordinator_user_id' => $context['coordinator']->id, 'last_active_coordinator_user_id' => $context['coordinator']->id, 'status' => 'open']);
        SalesLeadUnownedQueue::create(['sales_lead_id' => $foreignLead->id, 'former_sales_user_id' => $context['foreignSales']->id, 'queue_coordinator_user_id' => $outsiderCoordinator->id, 'last_active_coordinator_user_id' => $outsiderCoordinator->id, 'status' => 'open']);
        SalesLeadUnownedQueue::create(['sales_lead_id' => $unassignedLead->id, 'former_sales_user_id' => $context['sales']->id, 'queue_coordinator_user_id' => null, 'last_active_coordinator_user_id' => $context['coordinator']->id, 'status' => 'open']);

        $response = $this->actingAs($context['coordinator'])->get(route('sales-leads.unowned-queue'))->assertOk();
        $content = html_entity_decode($response->getContent());
        $this->assertStringContainsString('Lead Tim', $content);
        $this->assertStringContainsString('name="queue_id"', $content);
        $this->assertStringNotContainsString('Lead Koordinator B', $content);
        $this->assertStringNotContainsString('Lead Tanpa Koordinator', $content);
    }

    public function test_br55_coordinator_transfers_own_queue_entry_through_page_form_http(): void
    {
        $context = $this->context();
        SalesCoordinatorSales::create(['coordinator_user_id' => $context['coordinator']->id, 'sales_user_id' => $context['foreignSales']->id]);
        $queue = SalesLeadUnownedQueue::create(['sales_lead_id' => $context['lead']->id, 'former_sales_user_id' => $context['sales']->id, 'queue_coordinator_user_id' => $context['coordinator']->id, 'last_active_coordinator_user_id' => $context['coordinator']->id, 'status' => 'open']);
        $reason = app(AppSettingResolver::class)->value('sales_lead.transfer_reasons')[0];

        $this->actingAs($context['coordinator'])->post(route('coordinator-leads.transfers.store'), ['queue_id' => $queue->id, 'lead_ids' => [$context['lead']->id], 'target_user_id' => $context['foreignSales']->id, 'reason' => $reason])
            ->assertRedirect();
        $this->assertSame('closed', $queue->fresh()->status);
        $this->assertSame($context['foreignSales']->id, $context['lead']->fresh()->sales_user_id);
    }

    public function test_br55_non_coordinator_roles_cannot_open_queue_page_http(): void
    {
        $context = $this->context();

        // WP-2.31: SPV/BM membuka halaman antrean yang sama dalam scope
        // cabang/proyeknya (tautan dari beranda); peran lain tetap ditolak.
        foreach ([$context['branchManager'], $context['supervisor']] as $actor) {
            $this->actingAs($actor)->get(route('sales-leads.unowned-queue'))->assertOk();
        }

        $this->actingAs($context['sales'])->get(route('sales-leads.unowned-queue'))->assertForbidden();
    }

    public function test_superadmin_sales_pocketbook_keeps_original_monitoring_view_http(): void
    {
        $context = $this->context();
        $superadmin = $this->user('superadmin', $context['branch'], 'Superadmin');

        $this->actingAs($superadmin)->get(route('sales-pocketbook.index', ['tab' => 'leads']))
            ->assertOk()->assertViewIs('crm.sales-pocketbook.index');
    }

    public function test_supervisor_admin_and_branch_manager_cannot_update_sales_agendas(): void
    {
        $context = $this->context();

        foreach ([$context['supervisor'], $context['admin'], $context['branchManager']] as $actor) {
            $this->actingAs($actor)
                ->patch(route('sales-agendas.update', $context['foreignAgenda']), [
                    'activity_result' => 'Tidak boleh',
                    'expected_updated_at' => app(OptimisticLockService::class)->token($context['foreignAgenda']),
                ])
                ->assertForbidden();
        }

        $this->assertSame('planned', $context['foreignAgenda']->fresh()->status);
    }

    /** @return array<string, mixed> */
    private function context(): array
    {
        $branch = Branch::create(['name' => 'Solo', 'code' => 'SLO', 'is_active' => true]);
        $project = LeadMaster::create(['branch_id' => $branch->id, 'project_name' => 'Solo Project', 'is_active' => true]);
        $sales = $this->user('sales', $branch, 'Sales Tim');
        $foreignSales = $this->user('sales', $branch, 'Sales Lain');
        $coordinator = $this->user('sales_coordinator', $branch, 'Tim');
        $outsiderCoordinator = $this->user('sales_coordinator', $branch, 'Koordinator Lain');
        $supervisor = $this->user('supervisor', $branch, 'Supervisor Tim');
        $admin = $this->user('admin', $branch, 'Admin Cabang');
        $branchManager = $this->user('branch_manager', $branch, 'Branch Manager');

        foreach ([$sales, $foreignSales] as $salesUser) {
            $salesUser->assignedProjects()->attach($project, ['is_primary' => true, 'is_active' => true]);
        }
        SalesCoordinatorSales::create([
            'coordinator_user_id' => $coordinator->id,
            'sales_user_id' => $sales->id,
        ]);

        $foreignAgenda = $this->agenda($foreignSales, $project, 'Agenda Sales Lain');

        return [
            'branch' => $branch,
            'project' => $project,
            'sales' => $sales,
            'foreignSales' => $foreignSales,
            'coordinator' => $coordinator,
            'supervisor' => $supervisor,
            'admin' => $admin,
            'branchManager' => $branchManager,
            'lead' => $this->lead($sales, $project, 'Lead Tim'),
            'foreignLead' => $this->lead($foreignSales, $project, 'Lead Sales Lain'),
            'foreignAgenda' => $foreignAgenda,
        ];
    }

    private function user(string $roleSlug, Branch $branch, string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role_id' => Role::query()->where('slug', $roleSlug)->value('id'),
            'branch_id' => $branch->id,
            'password_changed_at' => now(),
        ]);
    }

    private function lead(User $sales, LeadMaster $project, string $name): SalesLead
    {
        return SalesLead::create([
            'branch_id' => $project->branch_id,
            'project_id' => $project->id,
            'sales_user_id' => $sales->id,
            'lead_date' => today(),
            'customer_name' => $name,
            'phone' => '081234567890',
            'source' => 'Instagram',
            'platform' => 'WhatsApp',
            'campaign_name' => 'Follow-up',
            'current_status' => 'no_response',
            'created_by' => $sales->id,
        ]);
    }

    private function agenda(User $sales, LeadMaster $project, string $title): ContentItem
    {
        return ContentItem::create([
            'branch_id' => $project->branch_id,
            'project_name' => $project->project_name,
            'sales_project_id' => $project->id,
            'item_type' => 'agenda',
            'agenda_type' => ContentItem::SALES_AGENDA_TYPE,
            'visibility' => 'personal',
            'title' => $title,
            'scheduled_date' => today(),
            'status' => 'planned',
            'owner_user_id' => $sales->id,
            'created_by' => $sales->id,
        ]);
    }
}
