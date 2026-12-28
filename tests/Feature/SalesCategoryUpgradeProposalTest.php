<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\SalesCategory;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Role;
use App\Models\SalesCategoryUpgradeProposal;
use App\Models\SalesLeadTarget;
use App\Models\User;
use App\Services\SalesLeadTargetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SalesCategoryUpgradeProposalTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_wp254_admin_cabang_proposes_ojt_sales_and_superadmin_approves_to_inhouse(): void
    {
        Carbon::setTestNow('2026-12-28 03:00:00');
        [$admin, $branch, $sales] = $this->context();

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.category-upgrade.store'), [
            'sales_user_id' => $sales->id,
            'effective_date' => '2026-12-28',
            'notes' => 'Sudah memenuhi syarat inhouse.',
        ])->assertRedirect(route('admin-users.sales-proposals.index', ['tab' => 'mine']))->assertSessionHasNoErrors();

        $proposal = SalesCategoryUpgradeProposal::query()->firstOrFail();
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_PENDING, $proposal->status);
        $this->assertSame($sales->id, $proposal->sales_user_id);
        $this->assertSame($branch->id, $proposal->branch_id);
        $this->assertSame($admin->id, $proposal->submitted_by);
        $this->assertSame('2026-12-28', $proposal->effective_date->toDateString());
        $this->assertSame(SalesCategory::Ojt, $sales->fresh()->sales_category);

        $superadmin = $this->user('superadmin', null, 'WP254 Approver');
        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertOk()
            ->assertSee($sales->name)
            ->assertSee($branch->name);

        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.category-upgrade.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(SalesCategory::Inhouse, $sales->fresh()->sales_category);
        $proposal->refresh();
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_APPROVED, $proposal->status);
        $this->assertSame($superadmin->id, $proposal->decided_by);
        $this->assertNotNull($proposal->decided_at);

        $audit = ActivityLog::query()
            ->where('subject_type', User::class)
            ->where('subject_id', $sales->id)
            ->where('event', 'sales_category_upgraded')
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('OJT', $audit->properties['old']['sales_category'] ?? null);
        $this->assertSame('INHOUSE', $audit->properties['new']['sales_category'] ?? null);
        $this->assertSame('2026-12-28', $audit->properties['new']['effective_date'] ?? null);
    }

    public function test_wp254_double_approval_does_not_change_data_twice(): void
    {
        [$admin, $branch, $sales] = $this->context();
        $proposal = $this->createProposal($admin, $sales);
        $firstApprover = $this->user('superadmin', null, 'WP254 First Approver');
        $secondApprover = $this->user('superadmin', null, 'WP254 Second Approver');

        $this->actingAs($firstApprover)->post(route('admin-users.sales-proposals.category-upgrade.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $decidedAt = $proposal->fresh()->decided_at;

        $this->actingAs($secondApprover)->post(route('admin-users.sales-proposals.category-upgrade.approve', $proposal->refresh()), [
            'decision_token' => $proposal->decision_token,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(SalesCategory::Inhouse, $sales->fresh()->sales_category);
        $this->assertSame($firstApprover->id, $proposal->fresh()->decided_by);
        $this->assertTrue($proposal->fresh()->decided_at->equalTo($decidedAt));
        $this->assertSame(1, ActivityLog::query()
            ->where('subject_type', User::class)
            ->where('subject_id', $sales->id)
            ->where('event', 'sales_category_upgraded')
            ->count());
    }

    public function test_wp254_reject_requires_reason_and_rejected_proposal_can_be_resubmitted(): void
    {
        [$admin, $branch, $sales] = $this->context();
        $proposal = $this->createProposal($admin, $sales);
        $superadmin = $this->user('superadmin', null, 'WP254 Rejecter');

        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.category-upgrade.reject', $proposal), [
            'decision_token' => $proposal->decision_token,
            'reason' => '',
        ])->assertSessionHasErrors('reason');
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_PENDING, $proposal->fresh()->status);

        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.category-upgrade.reject', $proposal), [
            'decision_token' => $proposal->decision_token,
            'reason' => 'Masa observasi belum cukup.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_REJECTED, $proposal->fresh()->status);
        $this->assertSame(SalesCategory::Ojt, $sales->fresh()->sales_category);

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.category-upgrade.store'), [
            'sales_user_id' => $sales->id,
            'effective_date' => now('Asia/Jakarta')->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, SalesCategoryUpgradeProposal::query()->where('sales_user_id', $sales->id)->where('status', SalesCategoryUpgradeProposal::STATUS_PENDING)->count());
        $this->assertSame(1, SalesCategoryUpgradeProposal::query()->where('sales_user_id', $sales->id)->where('status', SalesCategoryUpgradeProposal::STATUS_REJECTED)->count());
    }

    public function test_wp254_only_one_pending_proposal_per_sales_and_submitter_can_cancel(): void
    {
        [$admin, $branch, $sales] = $this->context();
        $proposal = $this->createProposal($admin, $sales);

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.category-upgrade.store'), [
            'sales_user_id' => $sales->id,
            'effective_date' => now('Asia/Jakarta')->toDateString(),
        ])->assertSessionHasErrors('sales_user_id');

        $otherAdmin = $this->user('admin', $branch, 'WP254 Other Admin');
        $this->actingAs($otherAdmin)->patch(route('admin-users.sales-proposals.category-upgrade.cancel', $proposal))
            ->assertForbidden();
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_PENDING, $proposal->fresh()->status);

        $this->actingAs($admin)->patch(route('admin-users.sales-proposals.category-upgrade.cancel', $proposal))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_CANCELLED, $proposal->fresh()->status);

        // Setelah dibatalkan boleh diajukan lagi.
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.category-upgrade.store'), [
            'sales_user_id' => $sales->id,
            'effective_date' => now('Asia/Jakarta')->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_wp254_admin_cabang_cannot_propose_sales_from_other_branch_or_non_ojt_or_inactive(): void
    {
        [$admin, $branch, $sales] = $this->context();
        $foreignBranch = Branch::create(['name' => 'Cabang Asing WP254', 'code' => 'W254F', 'is_active' => true]);
        $foreignSales = $this->salesUser($foreignBranch, SalesCategory::Ojt, 'Sales Asing WP254');
        $inhouseSales = $this->salesUser($branch, SalesCategory::Inhouse, 'Sales Inhouse WP254');
        $unclassifiedSales = $this->salesUser($branch, null, 'Sales Belum WP254');
        $inactiveSales = $this->salesUser($branch, SalesCategory::Ojt, 'Sales Nonaktif WP254');
        $inactiveSales->update(['is_active' => false]);

        foreach ([$foreignSales, $inhouseSales, $unclassifiedSales, $inactiveSales] as $candidate) {
            $this->actingAs($admin)->post(route('admin-users.sales-proposals.category-upgrade.store'), [
                'sales_user_id' => $candidate->id,
                'effective_date' => now('Asia/Jakarta')->toDateString(),
            ])->assertSessionHasErrors('sales_user_id');
        }

        $this->assertSame(0, SalesCategoryUpgradeProposal::query()->count());
    }

    public function test_wp254_future_effective_date_is_rejected(): void
    {
        [$admin, $branch, $sales] = $this->context();
        $tomorrow = now('Asia/Jakarta')->addDay()->toDateString();

        $this->actingAs($admin)->post(route('admin-users.sales-proposals.category-upgrade.store'), [
            'sales_user_id' => $sales->id,
            'effective_date' => $tomorrow,
        ])->assertSessionHasErrors('effective_date');

        $this->assertSame(0, SalesCategoryUpgradeProposal::query()->count());
    }

    public function test_wp254_approval_rechecks_sales_still_active_ojt_and_in_submitter_branch(): void
    {
        [$admin, $branch, $sales] = $this->context();
        $proposal = $this->createProposal($admin, $sales);
        $superadmin = $this->user('superadmin', null, 'WP254 Recheck Approver');

        // Sales dinonaktifkan setelah pengajuan.
        $sales->update(['is_active' => false]);
        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.category-upgrade.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertSessionHasErrors('proposal');
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_PENDING, $proposal->fresh()->status);
        $sales->update(['is_active' => true]);

        // Sales sudah tidak OJT.
        $sales->update(['sales_category' => SalesCategory::Inhouse]);
        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.category-upgrade.approve', $proposal->refresh()), [
            'decision_token' => $proposal->decision_token,
        ])->assertSessionHasErrors('proposal');
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_PENDING, $proposal->fresh()->status);
        $sales->update(['sales_category' => SalesCategory::Ojt]);

        // Sales pindah cabang setelah pengajuan.
        $otherBranch = Branch::create(['name' => 'Cabang Pindah WP254', 'code' => 'W254P', 'is_active' => true]);
        $sales->forceFill(['branch_id' => $otherBranch->id])->save();
        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.category-upgrade.approve', $proposal->refresh()), [
            'decision_token' => $proposal->decision_token,
        ])->assertSessionHasErrors('proposal');
        $this->assertSame(SalesCategoryUpgradeProposal::STATUS_PENDING, $proposal->fresh()->status);
        $this->assertSame(SalesCategory::Ojt, $sales->fresh()->sales_category);
    }

    public function test_wp254_past_month_target_does_not_change_after_upgrade_approval(): void
    {
        Carbon::setTestNow('2026-12-28 03:00:00');
        [$admin, $branch, $sales] = $this->context();
        SalesLeadTarget::query()->create([
            'sales_user_id' => $sales->id,
            'target_month' => '2026-11-01',
            'target_leads' => 10,
            'lead_target' => 10,
            'period_year' => 2026,
            'period_month' => 11,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $service = app(SalesLeadTargetService::class);
        $before = $service->summary($this->user('superadmin', null, 'WP254 Target Viewer'), 2026, 11);
        $this->assertSame(10, $before->firstWhere(fn ($row) => $row->sales->id === $sales->id)?->target);

        $proposal = $this->createProposal($admin, $sales);
        $superadmin = $this->user('superadmin', null, 'WP254 Target Approver');
        $this->actingAs($superadmin)->post(route('admin-users.sales-proposals.category-upgrade.approve', $proposal), [
            'decision_token' => $proposal->decision_token,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(SalesCategory::Inhouse, $sales->fresh()->sales_category);

        $after = $service->summary($superadmin, 2026, 11);
        $this->assertSame(10, $after->firstWhere(fn ($row) => $row->sales->id === $sales->id)?->target);
        $this->assertSame(10, (int) SalesLeadTarget::query()->where('sales_user_id', $sales->id)->where('period_month', 11)->value('target_leads'));
    }

    public function test_wp254_sales_user_without_propose_permission_cannot_submit(): void
    {
        [$admin, $branch, $sales] = $this->context();

        $this->actingAs($sales)->post(route('admin-users.sales-proposals.category-upgrade.store'), [
            'sales_user_id' => $sales->id,
            'effective_date' => now('Asia/Jakarta')->toDateString(),
        ])->assertForbidden();

        $this->assertSame(0, SalesCategoryUpgradeProposal::query()->count());
    }

    public function test_wp2541_pending_upgrade_badge_is_consistent_on_pending_history_and_user_page(): void
    {
        Carbon::setTestNow('2026-12-28 03:00:00');
        [$admin, , $sales] = $this->context();
        $this->createProposal($admin, $sales);
        $superadmin = $this->user('superadmin', null, 'WP2541 Badge Approver');
        $tabBadge = '<span class="ml-1 border border-black bg-[#c0392b] px-1 text-white">1</span>';
        $upgradeBadge = '<span class="border border-black bg-[#c0392b] px-1 text-white">1</span>';

        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertSee($tabBadge, false)
            ->assertSee($upgradeBadge, false);

        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index', ['tab' => 'history']))
            ->assertSee($tabBadge, false)
            ->assertSee($upgradeBadge, false);

        $this->actingAs($superadmin)->get(route('admin-users.index'))
            ->assertSee($tabBadge, false);

        $this->actingAs($admin)->get(route('admin-users.sales-proposals.index', ['tab' => 'mine']))
            ->assertDontSee($upgradeBadge, false);

        $this->actingAs($admin)->get(route('admin-users.index'))
            ->assertDontSee($tabBadge, false);
    }

    public function test_wp2541_upgrade_approval_renders_confirmation_modal_details(): void
    {
        Carbon::setTestNow('2026-12-28 03:00:00');
        [$admin, $branch, $sales] = $this->context();
        $this->createProposal($admin, $sales);
        $superadmin = $this->user('superadmin', null, 'WP2541 Modal Approver');

        $this->actingAs($superadmin)->get(route('admin-users.sales-proposals.index', ['tab' => 'pending']))
            ->assertSee('category-upgrade-approval-confirm', false)
            ->assertSee($sales->name)
            ->assertSee($branch->name)
            ->assertSee('28/12/2026')
            ->assertSee($admin->name)
            ->assertSee('Status Sales akan menjadi Inhouse');
    }

    private function createProposal(User $admin, User $sales): SalesCategoryUpgradeProposal
    {
        $this->actingAs($admin)->post(route('admin-users.sales-proposals.category-upgrade.store'), [
            'sales_user_id' => $sales->id,
            'effective_date' => now('Asia/Jakarta')->toDateString(),
            'notes' => 'Pengajuan uji WP-2.54.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        return SalesCategoryUpgradeProposal::query()->where('sales_user_id', $sales->id)->latest('id')->firstOrFail();
    }

    /** @return array{0: User, 1: Branch, 2: User} */
    private function context(): array
    {
        $branch = Branch::create(['name' => 'Cabang WP254', 'code' => 'W254', 'is_active' => true]);
        $admin = $this->user('admin', $branch, 'Admin Cabang WP254');
        $sales = $this->salesUser($branch, SalesCategory::Ojt, 'Sales OJT WP254');

        return [$admin, $branch, $sales];
    }

    private function salesUser(Branch $branch, ?SalesCategory $category, string $name): User
    {
        $sales = $this->user('sales', $branch, $name);
        $sales->update(['sales_category' => $category]);

        return $sales->refresh();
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
}
