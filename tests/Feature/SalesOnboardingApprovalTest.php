<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesOnboardingProposal;
use App\Models\User;
use App\Services\SalesOnboardingProposalService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SalesOnboardingApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_in_scope_admin_creates_pending_sales_proposal_without_account_or_invitation(): void
    {
        Notification::fake();
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();

        $response = $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'proposed.sales@example.test',
        ]);

        $response->assertRedirect(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertSessionHas('success');
        $proposal = SalesOnboardingProposal::where('email', 'proposed.sales@example.test')->firstOrFail();

        $this->assertSame(SalesOnboardingProposal::STATUS_PENDING, $proposal->status);
        $this->assertSame($admin->id, $proposal->submitted_by);
        $this->assertDatabaseMissing('users', ['email' => $proposal->email]);
        $this->assertDatabaseCount('user_invitations', 0);
        Notification::assertNothingSent();
    }

    public function test_br71_admin_cabang_uses_shared_wizard_to_submit_sales_proposal(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();

        $this->actingAs($admin)->get(route('admin-users.create'))
            ->assertOk()
            ->assertSee('Identitas &amp; Peran', false)
            ->assertSee("label: proposalMode ? 'Review & Ajukan' : 'Review & Aktivasi'", false)
            ->assertSee('Review & Ajukan', false)
            ->assertSee('Ajukan ke Superadmin')
            ->assertDontSee('Aktifkan Langsung');

        $this->actingAs($admin)->post(route('admin-users.store'), [
            'name' => 'Wizard Sales',
            'email' => 'wizard.sales@example.test',
            'phone' => '08123456789',
            'role_id' => Role::where('slug', 'sales')->value('id'),
            'branch_id' => $branch->id,
            'primary_project_id' => $project->id,
            'assigned_project_ids' => [$project->id],
            'coordinator_user_id' => $coordinator->id,
            'sales_category' => SalesCategory::Inhouse->value,
            'provisioning_mode' => 'invitation',
            'submit_action' => 'send',
        ])->assertRedirect(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('sales_onboarding_proposals', [
            'email' => 'wizard.sales@example.test',
            'submitted_by' => $admin->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'status' => SalesOnboardingProposal::STATUS_PENDING,
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'wizard.sales@example.test']);
    }

    public function test_br71_admin_cabang_can_cancel_own_pending_proposal_and_resubmit_rejected_proposal(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $payload = $this->proposalPayload($branch, $project, $coordinator);
        $payload['email'] = 'lifecycle.sales@example.test';

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();

        $this->actingAs($admin)->patch(route('admin-users.sales-proposals.cancel', $proposal))
            ->assertRedirect(route('admin-users.sales-proposals.index'));
        $this->assertSame(SalesOnboardingProposal::STATUS_CANCELLED, $proposal->fresh()->status);

        $payload['email'] = 'resubmit.sales@example.test';
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)->assertRedirect();
        $rejected = SalesOnboardingProposal::query()->where('email', $payload['email'])->firstOrFail();
        $superadmin = $this->user('superadmin', null, 'Lifecycle Superadmin');
        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.reject', $rejected), [
            'decision_token' => $rejected->decision_token,
            'reason' => 'Data perlu dilengkapi.',
        ])->assertRedirect();

        $this->actingAs($admin)->get(route('admin-users.create', ['proposal' => $rejected->id]))
            ->assertOk()
            ->assertSee('resubmit.sales@example.test');

        $this->actingAs($admin)->post(route('admin-users.store'), [
            ...$payload,
            'name' => 'Resubmitted Sales',
        ])->assertRedirect(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertSessionHas('success');

        $this->assertSame(1, SalesOnboardingProposal::where('email', $payload['email'])->where('status', SalesOnboardingProposal::STATUS_REJECTED)->count());
        $this->assertSame(1, SalesOnboardingProposal::where('email', $payload['email'])->where('status', SalesOnboardingProposal::STATUS_PENDING)->count());
    }

    public function test_br71_approver_pending_tab_excludes_decided_proposals_and_exposes_pending_count(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'pending-visible@example.test',
        ])->assertRedirect();
        $pending = SalesOnboardingProposal::query()->where('email', 'pending-visible@example.test')->firstOrFail();
        $this->actingAs($this->user('superadmin', null, 'Pending Isolation Superadmin'))
            ->post(route('admin-users.sales-proposals.reject', $pending), [
                'decision_token' => $pending->decision_token,
                'reason' => 'Data belum lengkap untuk diproses.',
            ])->assertRedirect();

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'pending-still-visible@example.test',
        ])->assertRedirect();
        $approver = $this->user('superadmin', null, 'Pending Isolation Viewer');

        $this->actingAs($approver)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertOk()
            ->assertSee('pending-still-visible@example.test')
            ->assertDontSee('pending-visible@example.test')
            ->assertViewHas('pendingCount', 1);
    }

    public function test_br71_approver_scope_excludes_foreign_branch_and_pending_badge(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'local-scope.sales@example.test',
        ])->assertRedirect();

        $foreignBranch = $this->branch('FOREIGN');
        $foreignProject = $this->project($foreignBranch, 'Foreign Project');
        $foreignCoordinator = $this->user('sales_coordinator', $foreignBranch, 'Foreign Coordinator');
        SalesOnboardingProposal::create([
            ...$this->proposalPayload($foreignBranch, $foreignProject, $foreignCoordinator),
            'email' => 'foreign-scope.sales@example.test',
            'submitted_by' => $admin->id,
            'submitted_scope' => ['branch_id' => $foreignBranch->id],
            'submitted_at' => now(),
        ]);

        $approver = $this->user('branch_manager', $branch, 'Scoped Approver');
        $approver->role->permissions()->attach(Permission::where('slug', 'users.approve_sales')->value('id'));
        $approver->branches()->sync([$branch->id => ['is_current' => true, 'can_view' => true]]);

        $this->actingAs($approver)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertSee('local-scope.sales@example.test')
            ->assertDontSee('foreign-scope.sales@example.test')
            ->assertViewHas('pendingCount', 1);
        $this->actingAs($approver)->get(route('admin-users.sales-proposals.index', ['tab' => 'history']))
            ->assertViewHas('pendingCount', 1);
        $this->actingAs($approver)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending', 'branch_id' => $foreignBranch->id]))
            ->assertNotFound();
    }

    public function test_br71_approver_without_submit_permission_cannot_use_mine_tab(): void
    {
        [$admin, $branch] = $this->proposalContext();
        $approver = $this->user('branch_manager', $branch, 'Approver Without Submit');
        $approver->role->permissions()->attach(Permission::where('slug', 'users.approve_sales')->value('id'));
        $approver->branches()->sync([$branch->id => ['is_current' => true, 'can_view' => true]]);

        $this->actingAs($approver)->get(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertOk()
            ->assertViewHas('tab', 'pending')
            ->assertViewHas('mine', false);
    }

    public function test_br71_users_create_only_pusat_does_not_see_sales_proposal_controls(): void
    {
        $pusat = $this->user('pusat', null, 'Pusat User Creation');

        $this->actingAs($pusat)->get(route('admin-users.index'))
            ->assertOk()
            ->assertSee('>+ TAMBAH<', false)
            ->assertDontSee('PROPOSAL SALES')
            ->assertDontSee('PENGAJUAN SAYA')
            ->assertDontSee('+ AJUKAN SALES');
    }

    public function test_br71_superadmin_and_pusat_do_not_see_submitter_controls(): void
    {
        foreach (['superadmin', 'pusat'] as $role) {
            $user = $this->user($role, null, ucfirst($role).' Create User');

            $this->actingAs($user)->get(route('admin-users.index'))
                ->assertOk()
                ->assertDontSee('PENGAJUAN SAYA')
                ->assertDontSee('+ AJUKAN SALES');
        }
    }

    public function test_br71_rejected_proposal_does_not_offer_resubmit_when_same_email_is_pending(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $payload = [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'resubmit-pending@example.test',
        ];

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)->assertRedirect();
        $rejected = SalesOnboardingProposal::query()->firstOrFail();
        $rejected->update([
            'status' => SalesOnboardingProposal::STATUS_REJECTED,
            'decided_by' => $this->user('superadmin', null, 'Resubmit Pending Decider')->id,
            'decided_at' => now(),
            'decision_reason' => 'Data perlu diperbaiki.',
        ]);
        SalesOnboardingProposal::create($payload + [
            'submitted_by' => $admin->id,
            'submitted_scope' => ['branch_id' => $branch->id],
            'submitted_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertOk()
            ->assertSee('Data perlu diperbaiki.')
            ->assertDontSee('Perbaiki &amp; Ajukan Ulang', false);
    }

    public function test_br71_rejected_proposal_shows_already_resubmitted_when_same_email_is_approved(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $email = 'resubmit-approved@example.test';
        $payload = [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => $email,
        ];

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)->assertRedirect();
        $rejected = SalesOnboardingProposal::query()->firstOrFail();
        $decider = $this->user('superadmin', null, 'Resubmit Approved Decider');
        $rejected->update([
            'status' => SalesOnboardingProposal::STATUS_REJECTED,
            'decided_by' => $decider->id,
            'decided_at' => now(),
            'decision_reason' => 'Data perlu diperbaiki.',
        ]);
        SalesOnboardingProposal::create($payload + [
            'status' => SalesOnboardingProposal::STATUS_APPROVED,
            'submitted_by' => $admin->id,
            'submitted_scope' => ['branch_id' => $branch->id],
            'submitted_at' => now(),
            'decided_by' => $decider->id,
            'decided_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertOk()
            ->assertSee('Sudah diajukan ulang')
            ->assertDontSee('Perbaiki &amp; Ajukan Ulang', false);
    }

    public function test_br71_rejected_proposal_shows_already_resubmitted_when_user_email_exists(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $email = 'existing-user-resubmit@example.test';
        $payload = [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => $email,
        ];

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)->assertRedirect();
        $rejected = SalesOnboardingProposal::query()->firstOrFail();
        $decider = $this->user('superadmin', null, 'Existing User Decider');
        $rejected->update([
            'status' => SalesOnboardingProposal::STATUS_REJECTED,
            'decided_by' => $decider->id,
            'decided_at' => now(),
            'decision_reason' => 'Data perlu diperbaiki.',
        ]);
        User::factory()->create(['email' => $email]);

        $this->actingAs($admin)->get(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertOk()
            ->assertSee('Sudah diajukan ulang')
            ->assertDontSee('Perbaiki &amp; Ajukan Ulang', false);
    }

    public function test_br71_history_shows_decider_decision_date_and_reason(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'history-fields@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::query()->firstOrFail();
        $decider = $this->user('superadmin', null, 'History Decider');

        $this->actingAs($decider)->post(route('admin-users.sales-proposals.reject', $proposal), [
            'decision_token' => $proposal->decision_token,
            'reason' => 'Alasan riwayat cukup.',
        ])->assertRedirect();

        $this->actingAs($decider)->get(route('admin-users.sales-proposals.index', ['tab' => 'history']))
            ->assertOk()
            ->assertSee('Diputuskan oleh')
            ->assertSee('Tanggal keputusan')
            ->assertSee('Alasan')
            ->assertSee('History Decider')
            ->assertSee('Alasan riwayat cukup.');
    }

    public function test_br71_approved_sales_whatsapp_contains_app_url_credentials_expiry_and_password_reminder(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'whatsapp-fields@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::query()->firstOrFail();
        $decider = $this->user('superadmin', null, 'WhatsApp Decider');

        $this->actingAs($decider)->post(route('admin-users.sales-proposals.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertRedirect();

        $this->actingAs($decider)->get(route('admin-users.sales-proposals.index'))
            ->assertOk()
            ->assertSee(config('app.url'))
            ->assertSee('whatsapp-fields@example.test')
            ->assertSee('Password awal')
            ->assertSee('Wajib mengganti password');
    }

    public function test_br71_approver_proposal_view_renders_summary_columns(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'summary.sales@example.test',
        ])->assertRedirect();

        $this->actingAs($this->user('superadmin', null, 'Summary Superadmin'))
            ->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertOk()
            ->assertSee('Nama')
            ->assertSee('Email')
            ->assertSee('KC/KCP')
            ->assertSee('Proyek')
            ->assertSee('Koordinator')
            ->assertSee('Pengaju')
            ->assertSee('Diajukan')
            ->assertSee('Nama:')
            ->assertSee('Email:');
    }

    public function test_br71_sales_proposal_requires_at_least_one_project(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();

        $this->actingAs($admin)->post(route('admin-users.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'missing-project@example.test',
            'primary_project_id' => null,
            'project_id' => null,
            'assigned_project_ids' => [],
        ])->assertSessionHasErrors('primary_project_id');

        $this->assertDatabaseMissing('sales_onboarding_proposals', ['email' => 'missing-project@example.test']);
    }

    public function test_wp248_sales_proposal_requires_primary_project_even_with_additional_project(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();

        $this->actingAs($admin)->post(route('admin-users.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'additional-project@example.test',
            'primary_project_id' => null,
            'project_id' => null,
            'assigned_project_ids' => [$project->id],
        ])->assertSessionHasErrors('primary_project_id');

        $this->assertDatabaseMissing('sales_onboarding_proposals', ['email' => 'additional-project@example.test']);
    }

    public function test_br71_rejected_proposal_shows_reason_and_resubmit_action_only_to_submitter(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'rejected-reason@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::query()->where('email', 'rejected-reason@example.test')->firstOrFail();
        $this->actingAs($this->user('superadmin', null, 'Reason Superadmin'))
            ->post(route('admin-users.sales-proposals.reject', $proposal), [
                'decision_token' => $proposal->decision_token,
                'reason' => 'Nomor telepon perlu diperbaiki.',
            ])->assertRedirect();

        $this->actingAs($admin)->get(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertSee('Nomor telepon perlu diperbaiki.')
            ->assertSee('Perbaiki &amp; Ajukan Ulang', false)
            ->assertDontSee('Salin password');
    }

    public function test_br71_proposal_wizard_uses_compact_review_and_password_after_approval_copy(): void
    {
        [$admin] = $this->proposalContext();

        $this->actingAs($admin)->get(route('admin-users.create'))
            ->assertSee('Review & Ajukan', false)
            ->assertSee('Ajukan ke Superadmin')
            ->assertSee('password awal akan tampil satu kali', false)
            ->assertSee('Proyek utama', false)
            ->assertSee('required', false);
    }

    public function test_br71_sales_proposal_list_has_tabs_scope_and_approval_confirmation_contract(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'tab.sales@example.test',
        ])->assertRedirect();

        $this->actingAs($admin)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertOk()
            ->assertSee('PENGAJUAN SAYA')
            ->assertSee('Menunggu')
            ->assertSee('Batalkan Pengajuan');

        $this->actingAs($this->user('superadmin', null, 'Approval UI Superadmin'))
            ->get(route('admin-users.sales-proposals.index'))
            ->assertOk()
            ->assertSee('Konfirmasi persetujuan')
            ->assertSee('Salin password')
            ->assertSee('wa.me');
    }

    public function test_br71_cancelled_proposal_is_not_approved_or_rejected_again(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'cancelled.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();
        $this->actingAs($admin)->patch(route('admin-users.sales-proposals.cancel', $proposal))->assertRedirect();

        $this->actingAs($this->user('superadmin', null, 'Cancelled Superadmin'))
            ->post(route('admin-users.sales-proposals.approve', $proposal), ['decision_token' => $proposal->decision_token])
            ->assertStatus(409);
        $this->assertDatabaseMissing('users', ['email' => 'cancelled.sales@example.test']);
    }

    public function test_br71_admin_cabang_cannot_tamper_proposal_branch_to_another_visible_branch(): void
    {
        [$admin, , , $coordinator] = $this->proposalContext();
        $foreignBranch = $this->branch('FOREIGN');
        $foreignProject = $this->project($foreignBranch, 'Foreign Project');

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($foreignBranch, $foreignProject, $coordinator),
            'email' => 'tampered-branch@example.test',
        ])->assertSessionHasErrors('project_ids');

        $this->assertDatabaseCount('sales_onboarding_proposals', 0);
    }

    public function test_admin_cannot_propose_sales_for_another_branch(): void
    {
        [$admin, , , $coordinator] = $this->proposalContext();
        $foreignBranch = $this->branch('FOREIGN');
        $foreignProject = $this->project($foreignBranch, 'Foreign Project');

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $this->proposalPayload($foreignBranch, $foreignProject, $coordinator))
            ->assertSessionHasErrors('project_ids');

        $this->assertDatabaseCount('sales_onboarding_proposals', 0);
    }

    public function test_admin_cannot_propose_sales_for_a_project_or_coordinator_outside_scope(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $foreignBranch = $this->branch('OTHER');
        $foreignProject = $this->project($foreignBranch, 'Other Project');
        $foreignCoordinator = $this->user('sales_coordinator', $foreignBranch, 'Other Coordinator');

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $foreignProject, $coordinator),
            'email' => 'foreign-project@example.test',
        ])->assertSessionHasErrors('project_ids');
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $foreignCoordinator),
            'email' => 'foreign-coordinator@example.test',
        ])->assertForbidden();
    }

    public function test_proposal_rejects_non_sales_role_even_when_the_request_is_tampered(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $staff = Role::where('slug', 'staff')->firstOrFail();

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'role_id' => $staff->id,
            'email' => 'tampered-role@example.test',
        ])->assertSessionHasErrors('role_id');

        $this->assertDatabaseCount('sales_onboarding_proposals', 0);
    }

    public function test_pending_sales_proposal_has_no_login_account_before_approval(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'pending.sales@example.test',
        ])->assertRedirect();

        $this->post('/logout');
        $this->post('/login', ['email' => 'pending.sales@example.test', 'password' => 'Marison123'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'pending.sales@example.test']);
    }

    public function test_non_superadmin_cannot_approve_a_pending_sales_proposal(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'denied.approval@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'denied.approval@example.test']);
        $this->assertSame(SalesOnboardingProposal::STATUS_PENDING, $proposal->fresh()->status);
    }

    public function test_admin_cannot_use_general_user_creation_to_bypass_sales_proposal_approval(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $sales = Role::where('slug', 'sales')->firstOrFail();

        $this->actingAs($admin)->post(route('admin-users.store'), [
            'name' => 'Bypassed Sales',
            'email' => 'bypassed.sales@example.test',
            'role_id' => $sales->id,
            'branch_id' => $branch->id,
            'branch_ids' => [$branch->id],
            'primary_project_id' => $project->id,
            'assigned_project_ids' => [$project->id],
            'supervisor_user_id' => $coordinator->id,
            'temporary_password' => 'Initial123',
            'temporary_password_confirmation' => 'Initial123',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'bypassed.sales@example.test']);
    }

    public function test_pending_sales_proposal_cannot_be_duplicated_for_the_same_email(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $payload = [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'duplicate.sales@example.test',
        ];

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)->assertRedirect();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)
            ->assertSessionHasErrors('proposal');

        $this->assertSame(1, SalesOnboardingProposal::where('email', $payload['email'])->where('status', SalesOnboardingProposal::STATUS_PENDING)->count());
        $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
    }

    public function test_rejected_sales_proposal_email_can_be_submitted_again(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $payload = [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'reusable.sales@example.test',
        ];

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();
        $superadmin = $this->user('superadmin', null, 'Superadmin');

        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.reject', $proposal), [
            'decision_token' => $proposal->decision_token,
            'reason' => 'Data belum lengkap.',
        ])->assertRedirect();

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)->assertRedirect();

        $this->assertSame(1, SalesOnboardingProposal::where('email', $payload['email'])->where('status', SalesOnboardingProposal::STATUS_REJECTED)->count());
        $this->assertSame(1, SalesOnboardingProposal::where('email', $payload['email'])->where('status', SalesOnboardingProposal::STATUS_PENDING)->count());
    }

    public function test_database_pending_email_constraint_rejects_a_competing_pending_row(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'concurrent.sales@example.test',
        ])->assertRedirect();

        $this->expectException(QueryException::class);
        SalesOnboardingProposal::create([
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'concurrent.sales@example.test',
            'role_id' => Role::where('slug', 'sales')->value('id'),
            'submitted_by' => $admin->id,
            'submitted_scope' => [
                'branch_id' => $branch->id,
                'project_id' => $project->id,
                'coordinator_user_id' => $coordinator->id,
            ],
            'submitted_at' => now(),
        ]);
    }

    public function test_approval_rejects_when_the_canonical_sales_role_is_deactivated(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'stale.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();
        Role::where('slug', 'sales')->update(['is_active' => false]);

        $this->actingAs($this->user('superadmin', null, 'Stale Role Superadmin'))
            ->post(route('admin-users.sales-proposals.approve', $proposal), ['decision_token' => $proposal->decision_token])
            ->assertSessionHasErrors('proposal');

        $this->assertDatabaseMissing('users', ['email' => 'stale.sales@example.test']);
        $this->assertSame(SalesOnboardingProposal::STATUS_PENDING, $proposal->fresh()->status);
    }

    public function test_approval_rejects_when_the_stored_proposal_role_is_changed(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'changed.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();
        $proposal->update(['role_id' => Role::where('slug', 'manager')->value('id')]);

        $this->actingAs($this->user('superadmin', null, 'Changed Role Superadmin'))
            ->post(route('admin-users.sales-proposals.approve', $proposal), ['decision_token' => $proposal->decision_token])
            ->assertSessionHasErrors('proposal');

        $this->assertDatabaseMissing('users', ['email' => 'changed.sales@example.test']);
        $this->assertSame(SalesOnboardingProposal::STATUS_PENDING, $proposal->fresh()->status);
    }

    public function test_approval_requires_a_decision_token_at_the_http_boundary(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'missing-token.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();

        $this->actingAs($this->user('superadmin', null, 'Missing Token Superadmin'))
            ->post(route('admin-users.sales-proposals.approve', $proposal), [])
            ->assertSessionHasErrors('decision_token');

        $this->assertSame(SalesOnboardingProposal::STATUS_PENDING, $proposal->fresh()->status);
    }

    public function test_stale_decision_token_cannot_approve_a_pending_sales_proposal(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'stale-token.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();

        $this->actingAs($this->user('superadmin', null, 'Stale Token Superadmin'))
            ->post(route('admin-users.sales-proposals.approve', $proposal), ['decision_token' => str()->uuid()->toString()])
            ->assertStatus(409);

        $this->assertDatabaseMissing('users', ['email' => 'stale-token.sales@example.test']);
        $this->assertSame(SalesOnboardingProposal::STATUS_PENDING, $proposal->fresh()->status);
    }

    public function test_service_rejects_a_null_decision_token(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'service-token.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();
        $superadmin = $this->user('superadmin', null, 'Service Token Superadmin');

        $this->expectException(\TypeError::class);
        app(SalesOnboardingProposalService::class)->approve($proposal, $superadmin, null);
    }

    public function test_br71_approved_sales_receives_generated_initial_password_once_and_no_plaintext_audit(): void
    {
        Notification::fake();
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'approved.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();
        $superadmin = $this->user('superadmin', null, 'Superadmin');

        $response = $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ]);

        $response->assertRedirect(route('admin-users.sales-proposals.index', ['tab' => 'pending']));
        $user = User::where('email', 'approved.sales@example.test')->firstOrFail();
        $proposal->refresh();

        $this->assertSame(SalesOnboardingProposal::STATUS_APPROVED, $proposal->status);
        $this->assertSame(AccountStatus::Active, $user->account_status);
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->must_change_password);
        $this->assertNull($user->password_changed_at);
        $this->assertNotNull($user->temporary_password_expires_at);
        $this->assertEqualsWithDelta(now()->addDay()->timestamp, $user->temporary_password_expires_at->timestamp, 5);
        $temporaryPassword = $response->getSession()->get('temporary_password_reset.password');
        $this->assertIsString($temporaryPassword);
        $this->assertMatchesRegularExpression('/^[A-Z][a-z]+\d{4}$/', $temporaryPassword);
        $this->assertSame('628123456789', $response->getSession()->get('temporary_password_reset.phone'));
        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index'))
            ->assertSee('https://wa.me/628123456789', false)
            ->assertSee('?text=', false)
            ->assertSee('approved.sales@example.test', false)
            ->assertSee('Wajib mengganti password saat login pertama.', false);
        $this->assertTrue(Hash::check($temporaryPassword, $user->password));
        $this->assertTrue($user->branches()->whereKey($branch->id)->exists());
        $this->assertTrue($user->assignedProjects()->whereKey($project->id)->wherePivot('is_primary', true)->wherePivot('is_active', true)->exists());
        $this->assertDatabaseHas('sales_coordinator_sales', [
            'sales_user_id' => $user->id,
            'coordinator_user_id' => $coordinator->id,
            'is_active' => true,
        ]);
        $this->assertDatabaseCount('user_invitations', 0);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $admin->id,
            'type' => 'sales_onboarding_approved',
        ]);
        $this->assertStringNotContainsString($temporaryPassword, $user->activityLogs()->get()->toJson());
        $this->assertStringNotContainsString($temporaryPassword, $proposal->toJson());
    }

    public function test_br71_approval_without_phone_renders_copy_only_password_state(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'no-phone.sales@example.test',
            'phone' => null,
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();

        $superadmin = $this->user('superadmin', null, 'No Phone Superadmin');
        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertRedirect();

        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index'))
            ->assertDontSee('href="https://wa.me/', false)
            ->assertSee('Salin password');

        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index', ['tab' => 'history']))
            ->assertDontSee('Salin password');
    }

    public function test_br71_approval_is_idempotent_and_replays_existing_account_without_new_password(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'idempotent.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();
        $superadmin = $this->user('superadmin', null, 'Superadmin');
        $payload = ['decision_token' => $proposal->decision_token];

        $first = $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.approve', $proposal), $payload)->assertRedirect();
        $firstPassword = $first->getSession()->get('temporary_password_reset.password');
        $userId = User::where('email', 'idempotent.sales@example.test')->value('id');

        $second = $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.approve', $proposal), $payload)->assertRedirect();

        $this->assertSame($userId, User::where('email', 'idempotent.sales@example.test')->value('id'));
        $this->assertNull($second->getSession()->get('temporary_password_reset.password'));
        $this->assertSame(1, User::where('email', 'idempotent.sales@example.test')->count());
    }

    public function test_br71_rejection_requires_reason_of_at_least_ten_characters(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'reject-reason.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();

        $this->actingAs($this->user('superadmin', null, 'Superadmin'))
            ->post(route('admin-users.sales-proposals.reject', $proposal), [
                'decision_token' => $proposal->decision_token,
                'reason' => 'singkat',
            ])
            ->assertSessionHasErrors(['reason' => 'Alasan penolakan minimal 10 karakter.']);

        $this->assertSame(SalesOnboardingProposal::STATUS_PENDING, $proposal->fresh()->status);
    }

    public function test_br71_onboarding_activity_labels_are_indonesian(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'activity-label.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::query()->where('email', 'activity-label.sales@example.test')->firstOrFail();
        $superadmin = $this->user('superadmin', null, 'Activity Label Superadmin');

        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.reject', $proposal), [
            'decision_token' => $proposal->decision_token,
            'reason' => 'Data proposal perlu dilengkapi.',
        ])->assertRedirect();

        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $proposal->id,
            'event' => 'sales_onboarding_rejected',
            'description' => 'Proposal onboarding Sales ditolak: activity-label.sales@example.test',
        ]);
    }

    public function test_br71_onboarding_proposal_changelog_migration_is_idempotent(): void
    {
        $title = 'Onboarding Sales memiliki wizard ringkas dan alur persetujuan yang jelas';
        DB::table('changelogs')->whereNull('version')->where('title', $title)->delete();
        $migration = require database_path('migrations/2026_12_01_120000_add_onboarding_proposal_ui_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();
        $this->assertSame(0, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());
    }

    public function test_br71_proposal_and_decision_notifications_never_include_plaintext_password(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $superadmin = $this->user('superadmin', null, 'Superadmin');
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'notification.sales@example.test',
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::firstOrFail();

        $response = $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ]);
        $password = $response->getSession()->get('temporary_password_reset.password');

        $this->assertDatabaseHas('user_notifications', ['user_id' => $superadmin->id, 'type' => 'sales_onboarding_proposed']);
        $notifications = DB::table('user_notifications')->whereIn('type', ['sales_onboarding_proposed', 'sales_onboarding_approved'])->get()->toJson();
        $this->assertStringNotContainsString($password, $notifications);
    }

    public function test_sales_onboarding_changelog_is_deployed_once(): void
    {
        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', 'Persetujuan onboarding Sales')->count());
    }

    public function test_br71_sales_proposal_view_requires_rejection_reason_and_renders_one_time_password_contract(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $superadmin = $this->user('superadmin', null, 'Superadmin');

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'view-contract.sales@example.test',
        ])->assertRedirect();

        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index'))
            ->assertSee('name="reason"', false)
            ->assertSee('minlength="10"', false)
            ->assertDontSee('Marison123');

        $this->actingAs($superadmin)->get(route('admin-users.index'))
            ->assertOk();
    }

    public function test_br71_sales_onboarding_hardening_changelog_is_idempotent_and_reversible(): void
    {
        $title = 'Onboarding Sales memakai password awal aman';
        $migration = require database_path('migrations/2026_12_01_093611_add_sales_onboarding_hardening_changelog.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('changelogs')->whereNull('version')->where('title', $title)->count());

        $migration->down();

        $this->assertDatabaseMissing('changelogs', ['version' => null, 'title' => $title]);
    }

    public function test_wp248_sales_without_status_rejected_in_all_creation_paths_and_non_sales_allowed(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $superadmin = $this->user('superadmin', null, 'WP248 Superadmin');
        $salesRole = Role::where('slug', 'sales')->value('id');
        $base = [
            'name' => 'WP248 Sales',
            'role_id' => $salesRole,
            'branch_id' => $branch->id,
            'primary_project_id' => $project->id,
            'assigned_project_ids' => [$project->id],
            'coordinator_user_id' => $coordinator->id,
            'provisioning_mode' => 'invitation',
            'submit_action' => 'draft',
        ];

        // Draft akun (undangan/draf).
        $this->actingAs($superadmin)->post(route('admin-users.store'), [...$base, 'email' => 'wp248-draft@example.test'])
            ->assertSessionHasErrors('sales_category');
        $this->assertDatabaseMissing('users', ['email' => 'wp248-draft@example.test']);

        // Aktivasi langsung.
        $this->actingAs($superadmin)->post(route('admin-users.store'), [
            ...$base, 'email' => 'wp248-direct@example.test', 'provisioning_mode' => 'direct', 'submit_action' => 'activate',
            'temporary_password' => 'Initial123', 'temporary_password_confirmation' => 'Initial123',
        ])->assertSessionHasErrors('sales_category');
        $this->assertDatabaseMissing('users', ['email' => 'wp248-direct@example.test']);

        // Pengajuan admin cabang lewat wizard.
        $this->actingAs($admin)->post(route('admin-users.store'), [
            ...$base, 'email' => 'wp248-wizard@example.test', 'submit_action' => 'send',
        ])->assertSessionHasErrors('sales_category');
        $this->assertDatabaseMissing('sales_onboarding_proposals', ['email' => 'wp248-wizard@example.test']);

        // Jalur proposal langsung.
        $directPayload = $this->proposalPayload($branch, $project, $coordinator);
        unset($directPayload['sales_category']);
        $directPayload['email'] = 'wp248-direct-proposal@example.test';
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $directPayload)
            ->assertSessionHasErrors('sales_category');
        $this->assertDatabaseMissing('sales_onboarding_proposals', ['email' => 'wp248-direct-proposal@example.test']);

        // Peran selain Sales tetap bisa dibuat tanpa status.
        $supervisorRole = Role::where('slug', 'supervisor')->value('id');
        $this->actingAs($superadmin)->post(route('admin-users.store'), [
            'name' => 'WP248 Supervisor', 'email' => 'wp248-supervisor@example.test', 'role_id' => $supervisorRole,
            'branch_id' => $branch->id, 'provisioning_mode' => 'invitation', 'submit_action' => 'draft',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'wp248-supervisor@example.test', 'sales_category' => null]);
    }

    public function test_wp248_proposal_with_multiple_projects_stored_approved_and_listed(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $additional = $this->project($branch, 'Proyek Tambahan WP248');
        $superadmin = $this->user('superadmin', null, 'WP248 Approver');

        $this->actingAs($admin)->post(route('admin-users.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'wp248-multi@example.test',
            'sales_category' => SalesCategory::Inhouse->value,
            'primary_project_id' => $project->id,
            'assigned_project_ids' => [$additional->id],
            'submit_action' => 'send',
        ])->assertRedirect(route('admin-users.sales-proposals.index', ['tab' => 'mine']));

        $proposal = SalesOnboardingProposal::query()->where('email', 'wp248-multi@example.test')->firstOrFail();
        $this->assertSame(SalesCategory::Inhouse, $proposal->sales_category);
        $this->assertSame($project->id, $proposal->project_id);
        $this->assertSame([$project->id, $additional->id], $proposal->project_ids);

        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertOk()
            ->assertSee('Inhouse')
            ->assertSee('Local Project')
            ->assertSee('Proyek Tambahan WP248');

        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertRedirect();

        $user = User::query()->where('email', 'wp248-multi@example.test')->firstOrFail();
        $this->assertSame(SalesCategory::Inhouse, $user->sales_category);
        $this->assertEqualsCanonicalizing([$project->id, $additional->id], $user->assignedProjects->pluck('id')->all());
        $primary = $user->assignedProjects->first(fn (LeadMaster $item): bool => (bool) $item->pivot->is_primary);
        $this->assertSame($project->id, $primary?->id);
    }

    public function test_wp248_proposal_rejects_project_from_other_branch_or_outside_admin_access(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $foreignBranch = $this->branch('WP248F');
        $foreignProject = $this->project($foreignBranch, 'Proyek Asing WP248');

        $this->actingAs($admin)->post(route('admin-users.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'wp248-foreign@example.test',
            'primary_project_id' => $project->id,
            'assigned_project_ids' => [$foreignProject->id],
            'submit_action' => 'send',
        ])->assertSessionHasErrors('assigned_project_ids');
        $this->assertDatabaseMissing('sales_onboarding_proposals', ['email' => 'wp248-foreign@example.test']);

        $payload = $this->proposalPayload($branch, $project, $coordinator);
        $payload['email'] = 'wp248-foreign-direct@example.test';
        $payload['project_ids'] = [$project->id, $foreignProject->id];
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), $payload)
            ->assertSessionHasErrors('project_ids');
        $this->assertDatabaseMissing('sales_onboarding_proposals', ['email' => 'wp248-foreign-direct@example.test']);
    }

    public function test_wp248_approval_fails_when_a_project_was_deactivated_before_approval(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $additional = $this->project($branch, 'Proyek Dinonaktifkan WP248');
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'wp248-deactivated@example.test',
            'project_ids' => [$project->id, $additional->id],
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::query()->where('email', 'wp248-deactivated@example.test')->firstOrFail();
        $additional->update(['is_active' => false]);
        $superadmin = $this->user('superadmin', null, 'WP248 Deactivated Approver');

        $response = $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ]);

        $response->assertSessionHasErrors('proposal');
        $this->assertStringContainsString('Proyek Dinonaktifkan WP248', session('errors')->first('proposal'));
        $this->assertDatabaseMissing('users', ['email' => 'wp248-deactivated@example.test']);
        $this->assertSame(SalesOnboardingProposal::STATUS_PENDING, $proposal->fresh()->status);
    }

    public function test_wp248_legacy_proposal_without_status_or_project_ids_can_be_approved_and_shows_belum_ditentukan(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $payload = $this->proposalPayload($branch, $project, $coordinator);
        unset($payload['sales_category'], $payload['project_ids']);
        $payload['email'] = 'wp248-legacy@example.test';
        $proposal = SalesOnboardingProposal::create([
            ...$payload,
            'submitted_by' => $admin->id,
            'submitted_scope' => ['branch_id' => $branch->id, 'project_id' => $project->id, 'coordinator_user_id' => $coordinator->id],
            'submitted_at' => now(),
        ]);
        $this->assertNull($proposal->sales_category);
        $this->assertNull($proposal->project_ids);

        $superadmin = $this->user('superadmin', null, 'WP248 Legacy Approver');
        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertOk()->assertSee('Belum ditentukan');

        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertRedirect();

        $user = User::query()->where('email', 'wp248-legacy@example.test')->firstOrFail();
        $this->assertNull($user->sales_category);
        $this->assertSame([$project->id], $user->assignedProjects->pluck('id')->all());
    }

    public function test_wp248_resubmit_prefills_status_and_all_projects(): void
    {
        [$admin, $branch, $project, $coordinator] = $this->proposalContext();
        $additional = $this->project($branch, 'Proyek Resubmit WP248');
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.store'), [
            ...$this->proposalPayload($branch, $project, $coordinator),
            'email' => 'wp248-resubmit@example.test',
            'sales_category' => SalesCategory::Ojt->value,
            'project_ids' => [$project->id, $additional->id],
        ])->assertRedirect();
        $proposal = SalesOnboardingProposal::query()->where('email', 'wp248-resubmit@example.test')->firstOrFail();
        $superadmin = $this->user('superadmin', null, 'WP248 Resubmit Approver');
        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.reject', $proposal), [
            'decision_token' => $proposal->decision_token,
            'reason' => 'Perbaiki status dan proyek.',
        ])->assertRedirect();

        $response = $this->actingAs($admin)->get(route('admin-users.create', ['proposal' => $proposal->id]))->assertOk();
        $content = $response->getContent();
        $this->assertMatchesRegularExpression('/salesCategory[^,]*OJT/', $content);
        $this->assertMatchesRegularExpression('/additionalProjectIds[^]]*'.preg_quote((string) $additional->id, '/').'/', $content);
        $response->assertSee('Status Sales');
    }

    /** @return array{0: User, 1: Branch, 2: LeadMaster, 3: User} */
    private function proposalContext(): array
    {
        $branch = $this->branch('LOCAL');
        $project = $this->project($branch, 'Local Project');
        $admin = $this->user('admin', $branch, 'Local Admin');
        $coordinator = $this->user('sales_coordinator', $branch, 'Local Coordinator');

        return [$admin, $branch, $project, $coordinator];
    }

    private function proposalPayload(Branch $branch, LeadMaster $project, User $coordinator): array
    {
        return [
            'name' => 'Proposed Sales',
            'email' => 'proposed.sales@example.test',
            'phone' => '08123456789',
            'role_id' => Role::where('slug', 'sales')->value('id'),
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'project_ids' => [$project->id],
            'sales_category' => SalesCategory::Ojt->value,
            'coordinator_user_id' => $coordinator->id,
        ];
    }

    private function user(string $roleSlug, ?Branch $branch, string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => str($name)->slug('-').'@example.test',
            'role_id' => Role::where('slug', $roleSlug)->value('id'),
            'branch_id' => $branch?->id,
            'account_status' => AccountStatus::Active,
            'password_changed_at' => now(),
        ]);
    }

    private function branch(string $code): Branch
    {
        return Branch::create(['name' => "Cabang {$code}", 'code' => $code, 'is_active' => true]);
    }

    private function project(Branch $branch, string $name): LeadMaster
    {
        return LeadMaster::create(['branch_id' => $branch->id, 'project_name' => $name, 'is_active' => true]);
    }
}
