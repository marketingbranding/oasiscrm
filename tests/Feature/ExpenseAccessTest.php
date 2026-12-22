<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Services\OptimisticLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\BuildsExpenseFixtures;
use Tests\TestCase;

class ExpenseAccessTest extends TestCase
{
    use BuildsExpenseFixtures, RefreshDatabase;

    public function test_superadmin_and_pusat_can_access_every_expense_endpoint(): void
    {
        $branch = $this->expenseBranch();
        $project = $this->expenseProject($branch);
        $category = $this->expenseCategory();

        foreach (['superadmin', 'pusat'] as $role) {
            $user = $this->expenseUser($role, $branch);
            $expense = $this->expense(compact('branch', 'project', 'category') + ['creator' => $user]);
            $token = app(OptimisticLockService::class)->token($expense);

            $this->actingAs($user)->get(route('expenses.index', ['period_month' => '2026-07']))->assertOk();
            $this->actingAs($user)->get(route('expenses.create'))->assertOk();
            $this->actingAs($user)->get(route('expenses.show', $expense))->assertOk();
            $this->actingAs($user)->get(route('expenses.edit', $expense))->assertOk();
            $this->actingAs($user)->getJson(route('expenses.projects', ['branch_id' => $branch->id]))
                ->assertOk()->assertJsonPath('projects.0.id', $project->id);
            $this->actingAs($user)->get(route('expenses.export', ['period_month' => '2026-07']))
                ->assertOk()->assertDownload();
            $this->actingAs($user)->post(route('expenses.store'), $this->validExpensePayload(
                $branch, $project, $category, ['description' => "Created by {$role}"]
            ))->assertRedirect();
            $this->assertDatabaseHas('expenses', [
                'description' => "Created by {$role}",
                'created_by' => $user->id,
            ]);
            $this->actingAs($user)->put(route('expenses.update', $expense), $this->validExpensePayload(
                $branch, $project, $category, ['description' => "Updated by {$role}", 'expected_updated_at' => $token]
            ))->assertRedirect(route('expenses.show', $expense));

            $expense->refresh();
            $this->actingAs($user)->patch(route('expenses.cancel', $expense), [
                'cancellation_reason' => 'Transaksi dibatalkan untuk pengujian akses.',
                'expected_updated_at' => app(OptimisticLockService::class)->token($expense),
            ])->assertRedirect(route('expenses.show', $expense));
        }
    }

    public function test_wp245_admin_cabang_can_view_but_cannot_update_or_cancel_central_expenses(): void
    {
        $branch = $this->expenseBranch();
        $project = $this->expenseProject($branch);
        $category = $this->expenseCategory();
        $pusat = $this->expenseUser('pusat', $branch, 'Pusat Pembuat');
        $admin = $this->expenseUser('admin', $branch, 'Admin Cabang');
        $expense = $this->expense(compact('branch', 'project', 'category') + ['creator' => $pusat]);

        $html = $this->actingAs($admin)->get(route('expenses.show', $expense))
            ->assertOk()->assertSee($expense->description)->getContent();
        $this->assertStringNotContainsString(route('expenses.edit', $expense), $html);
        $this->assertStringNotContainsString(route('expenses.cancel', $expense), $html);
        $this->actingAs($admin)->get(route('expenses.edit', $expense))->assertForbidden();
        $this->actingAs($admin)->put(route('expenses.update', $expense), $this->validExpensePayload(
            $branch, $project, $category, ['expected_updated_at' => app(OptimisticLockService::class)->token($expense)],
        ))->assertForbidden();
        $this->actingAs($admin)->patch(route('expenses.cancel', $expense), [
            'cancellation_reason' => 'Tidak boleh mengubah catatan pusat.',
            'expected_updated_at' => app(OptimisticLockService::class)->token($expense),
        ])->assertForbidden();

        $this->assertSame('Biaya operasional pengujian', $expense->fresh()->description);
        $this->assertSame('active', $expense->fresh()->status);
    }

    public function test_wp245_creator_filter_keeps_all_visible_creators_when_one_creator_is_selected(): void
    {
        $branch = $this->expenseBranch('Cabang Pembuat');
        $project = $this->expenseProject($branch, 'Proyek Pembuat');
        $category = $this->expenseCategory();
        $firstCreator = $this->expenseUser('admin', $branch, 'Pembuat Pertama');
        $secondCreator = $this->expenseUser('admin', $branch, 'Pembuat Kedua');
        $first = $this->expense(compact('branch', 'project', 'category') + ['creator' => $firstCreator]);
        $this->expense(compact('branch', 'project', 'category') + ['creator' => $secondCreator]);
        $response = $this->actingAs($firstCreator)->get(route('expenses.index', [
            'period_month' => '2026-07',
            'created_by' => $firstCreator->id,
        ]));

        $response->assertOk()->assertViewHas('creators', function ($creators) use ($firstCreator, $secondCreator): bool {
            return $creators->pluck('id')->contains($firstCreator->id)
                && $creators->pluck('id')->contains($secondCreator->id);
        });
        $this->assertSame($firstCreator->id, $first->created_by);
    }

    public function test_wp245_cancelled_expense_does_not_render_edit_link(): void
    {
        $branch = $this->expenseBranch('Cabang Batal');
        $project = $this->expenseProject($branch, 'Proyek Batal');
        $category = $this->expenseCategory();
        $admin = $this->expenseUser('admin', $branch);
        $expense = $this->expense(compact('branch', 'project', 'category') + ['creator' => $admin]);
        $expense->update(['status' => 'cancelled', 'cancellation_reason' => 'Pengujian tampilan']);

        $html = $this->actingAs($admin)->get(route('expenses.index', [
            'period_month' => '2026-07',
            'status' => 'all',
        ]))
            ->assertOk()
            ->assertSee($expense->description)
            ->getContent();

        $this->assertStringNotContainsString(route('expenses.edit', $expense), $html);
        $this->actingAs($admin)->get(route('expenses.edit', $expense))->assertStatus(422);
        $this->actingAs($admin)->put(route('expenses.update', $expense), $this->validExpensePayload(
            $branch, $project, $category, ['expected_updated_at' => app(OptimisticLockService::class)->token($expense->fresh())],
        ))->assertStatus(422);
        $this->assertSame('cancelled', $expense->fresh()->status);
    }

    public function test_wp245_creators_are_limited_to_visible_expense_scope(): void
    {
        $branch = $this->expenseBranch('Cabang Terlihat');
        $otherBranch = $this->expenseBranch('Cabang Di Luar');
        $visibleProject = $this->expenseProject($branch, 'Proyek Terlihat');
        $otherProject = $this->expenseProject($otherBranch, 'Proyek Di Luar');
        $category = $this->expenseCategory();
        $visibleCreator = $this->expenseUser('pusat', $branch, 'Pembuat Terlihat');
        $outsideCreator = $this->expenseUser('pusat', $otherBranch, 'Pembuat Di Luar');
        $this->expense(['branch' => $branch, 'project' => $visibleProject, 'category' => $category, 'creator' => $visibleCreator]);
        $this->expense(['branch' => $otherBranch, 'project' => $otherProject, 'category' => $category, 'creator' => $outsideCreator]);
        $viewer = $this->expenseUser('branch_manager', $branch);

        $response = $this->actingAs($viewer)->get(route('expenses.index', ['period_month' => '2026-07']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Pembuat Terlihat', $response);
        $this->assertStringNotContainsString('Pembuat Di Luar', $response);
    }

    public function test_wp245_supervisor_without_assignment_sees_exact_empty_project_message_and_no_totals(): void
    {
        $branch = $this->expenseBranch();
        $project = $this->expenseProject($branch);
        $category = $this->expenseCategory();
        $this->expense(compact('branch', 'project', 'category'));
        $supervisor = $this->expenseUser('supervisor', $branch);

        $response = $this->actingAs($supervisor)->get(route('expenses.index'))->assertOk();

        $response->assertSee('Belum ada proyek yang ditugaskan ke Anda. Hubungi pusat untuk penugasan proyek.');
        $this->assertSame(0, $response->viewData('summary')['count']);
        $this->assertSame(0.0, $response->viewData('summary')['total']);
        $response->assertDontSee('Biaya operasional pengujian');
    }

    public function test_wp245_single_branch_and_project_are_defaulted_without_locking_controls(): void
    {
        $branch = $this->expenseBranch();
        $project = $this->expenseProject($branch);
        $category = $this->expenseCategory();
        $admin = $this->expenseUser('admin', $branch);

        $html = $this->actingAs($admin)->get(route('expenses.create'))->assertOk()->getContent();

        $this->assertStringContainsString('\\u0022branchId\\u0022:\\u0022'.$branch->id.'\\u0022', $html);
        $this->assertStringContainsString('\\u0022id\\u0022:\\u0022'.$project->id.'\\u0022', $html);
        $this->assertStringContainsString('name="branch_id"', $html);
        $this->assertStringContainsString('name="project_id"', $html);
        $this->assertStringNotContainsString('name="branch_id" disabled', $html);
        $this->assertStringNotContainsString('name="project_id" disabled', $html);
    }

    public function test_wp245_multiple_branches_and_projects_remain_selectable(): void
    {
        $firstBranch = $this->expenseBranch('Cabang Pertama');
        $secondBranch = $this->expenseBranch('Cabang Kedua');
        $this->expenseProject($firstBranch, 'Proyek Pertama');
        $this->expenseProject($secondBranch, 'Proyek Kedua');
        $this->expenseCategory();
        $admin = $this->expenseUser('admin', $firstBranch);
        $admin->branches()->attach($secondBranch->id, [
            'membership_role' => 'admin_cabang',
            'is_current' => true,
            'can_view' => true,
            'can_edit' => true,
            'can_sync' => false,
            'can_manage_members' => false,
        ]);

        $html = $this->actingAs($admin)->get(route('expenses.create'))->assertOk()->getContent();

        $this->assertStringContainsString('Cabang Pertama', $html);
        $this->assertStringContainsString('Cabang Kedua', $html);
        $this->assertStringContainsString('— Pilih Cabang —', $html);
        $this->assertStringNotContainsString('name="branch_id" disabled', $html);
        $this->assertStringNotContainsString('name="project_id" disabled', $html);
    }

    public function test_sales_staff_admin_and_manager_receive_forbidden_from_expense_http_endpoints(): void
    {
        $branch = $this->expenseBranch();
        $project = $this->expenseProject($branch);
        $category = $this->expenseCategory();
        $owner = $this->expenseUser('pusat', $branch);
        $expense = $this->expense(compact('branch', 'project', 'category') + ['creator' => $owner]);

        foreach (['sales', 'staff', 'manager'] as $role) {
            $user = $this->expenseUser($role, $branch);
            $token = app(OptimisticLockService::class)->token($expense);

            $this->actingAs($user)->get(route('expenses.index'))->assertForbidden();
            $this->actingAs($user)->get(route('expenses.create'))->assertForbidden();
            $this->actingAs($user)->get(route('expenses.show', $expense))->assertForbidden();
            $this->actingAs($user)->get(route('expenses.edit', $expense))->assertForbidden();
            $this->actingAs($user)->get(route('expenses.export'))->assertForbidden();
            $this->actingAs($user)->getJson(route('expenses.projects', ['branch_id' => $branch->id]))->assertForbidden();
            $this->actingAs($user)->post(route('expenses.store'), $this->validExpensePayload(
                $branch, $project, $category, ['description' => "Forbidden {$role}"]
            ))->assertForbidden();
            $this->actingAs($user)->put(route('expenses.update', $expense), $this->validExpensePayload(
                $branch, $project, $category, ['expected_updated_at' => $token]
            ))->assertForbidden();
            $this->actingAs($user)->patch(route('expenses.cancel', $expense), [
                'cancellation_reason' => 'Tidak berhak',
                'expected_updated_at' => $token,
            ])->assertForbidden();
        }

        $supervisor = $this->expenseUser('supervisor', $branch);
        $supervisor->assignedProjects()->attach($project->id, ['is_primary' => true, 'is_active' => true]);
        $this->actingAs($supervisor)->get(route('expenses.index', ['period_month' => '2026-07']))->assertOk();
        $this->actingAs($supervisor)->get(route('expenses.show', $expense))->assertOk();
        $this->actingAs($supervisor)->get(route('expenses.edit', $expense))->assertForbidden();
        $this->actingAs($supervisor)->get(route('expenses.export', ['period_month' => '2026-07']))->assertOk();
        $this->actingAs($supervisor)->getJson(route('expenses.projects', ['branch_id' => $branch->id]))->assertOk();
        $supervisorToken = app(OptimisticLockService::class)->token($expense);
        $this->actingAs($supervisor)->post(route('expenses.store'), $this->validExpensePayload(
            $branch, $project, $category, ['description' => 'Forbidden supervisor']
        ))->assertForbidden();
        $this->actingAs($supervisor)->put(route('expenses.update', $expense), $this->validExpensePayload(
            $branch, $project, $category, ['expected_updated_at' => $supervisorToken]
        ))->assertForbidden();
        $this->actingAs($supervisor)->patch(route('expenses.cancel', $expense), [
            'cancellation_reason' => 'Tidak berhak',
            'expected_updated_at' => $supervisorToken,
        ])->assertForbidden();

        $admin = $this->expenseUser('admin', $branch);
        $this->actingAs($admin)->get(route('expenses.index', ['period_month' => '2026-07']))->assertOk();
        $this->actingAs($admin)->get(route('expenses.show', $expense))->assertOk();
        $this->actingAs($admin)->get(route('expenses.edit', $expense))->assertForbidden();
        $this->actingAs($admin)->get(route('expenses.export', ['period_month' => '2026-07']))->assertOk();
        $this->actingAs($admin)->getJson(route('expenses.projects', ['branch_id' => $branch->id]))->assertOk();
        $createResponse = $this->actingAs($admin)->get(route('expenses.create'));
        if ($createResponse->status() !== 200) {
            throw new \RuntimeException('admin create status='.$createResponse->status().' location='.($createResponse->headers->get('Location') ?? 'none'));
        }
        $this->actingAs($admin)->post(route('expenses.store'), $this->validExpensePayload(
            $branch, $project, $category, ['description' => 'Pengeluaran admin cabang']
        ))->assertRedirect();
        $adminToken = app(OptimisticLockService::class)->token($expense);
        $this->actingAs($admin)->put(route('expenses.update', $expense), $this->validExpensePayload(
            $branch, $project, $category, ['expected_updated_at' => $adminToken]
        ))->assertForbidden();
        $this->actingAs($admin)->patch(route('expenses.cancel', $expense), [
            'cancellation_reason' => 'Tidak berhak mengubah catatan pusat',
            'expected_updated_at' => $adminToken,
        ])->assertForbidden();
    }

    public function test_wp245_expense_page_hides_create_for_supervisor_and_edit_for_read_only_records(): void
    {
        $branch = $this->expenseBranch();
        $project = $this->expenseProject($branch);
        $category = $this->expenseCategory();
        $creator = $this->expenseUser('pusat', $branch);
        $supervisor = $this->expenseUser('supervisor', $branch);
        $supervisor->assignedProjects()->attach($project->id, ['is_primary' => true, 'is_active' => true]);
        $expense = $this->expense(compact('branch', 'project', 'category') + ['creator' => $creator]);

        $html = $this->actingAs($supervisor)->get(route('expenses.index', ['period_month' => '2026-07']))
            ->assertOk()->getContent();

        $this->assertStringContainsString(route('expenses.show', $expense), $html);
        $this->assertStringNotContainsString(route('expenses.create'), $html);
        $this->assertStringNotContainsString(route('expenses.edit', $expense), $html);
    }

    public function test_navigation_and_dashboard_links_match_authorization_target(): void
    {
        $branch = $this->expenseBranch();

        foreach (['superadmin', 'pusat'] as $role) {
            $response = $this->actingAs($this->expenseUser($role, $branch))->get(route('dashboard'))->assertOk();
            $response->assertSee(route('expenses.index'), false)->assertSee(route('expenses.create'), false);
            if ($role === 'superadmin') {
                $response->assertSee(route('expense-categories.index'), false);
            } else {
                $response->assertDontSee(route('expense-categories.index'), false);
            }
        }

        foreach (['sales', 'staff', 'manager'] as $role) {
            $user = $this->expenseUser($role, $branch);
            $route = $role === 'sales' ? 'sales-pocketbook.index' : 'dashboard';
            $response = $this->actingAs($user)->get(route($route))->assertOk();
            $response->assertDontSee(route('expenses.index'), false)->assertDontSee(route('expenses.create'), false);
        }

        $supervisorResponse = $this->actingAs($this->expenseUser('supervisor', $branch))->get(route('dashboard'))->assertOk();
        $supervisorResponse->assertSee(route('expenses.index'), false);
        $supervisorResponse->assertDontSee(route('expenses.create'), false);

        $adminResponse = $this->actingAs($this->expenseUser('admin', $branch))->get(route('dashboard'))->assertOk();
        $adminResponse->assertSee(route('expenses.index'), false);
        $adminResponse->assertSee(route('expenses.create'), false);
    }

    public function test_expense_form_requires_project_and_labels_active_branches_correctly(): void
    {
        $branch = $this->expenseBranch('Active Expense Branch');
        $user = $this->expenseUser('pusat', $branch);

        $response = $this->actingAs($user)->get(route('expenses.create'))->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('name="project_id"', $html);
        $this->assertStringContainsString('name="project_id" x-model="projectId"', $html);
        $this->assertStringContainsString(':disabled="loadingProjects || !branchId || Boolean(projectError)"', $html);
        $this->assertStringContainsString('x-init="syncProjectSelection()"', $html);
        $this->assertStringContainsString(':disabled="submitting || Boolean(projectError)', $html);
        $this->assertStringContainsString('required class=', $html);
        $this->assertStringNotContainsString('— Tanpa Proyek —', $html);
        $this->assertStringNotContainsString($branch->name.' (Tidak Aktif)', $html);
    }

    public function test_category_management_is_superadmin_only_at_ui_and_http_layers(): void
    {
        $branch = $this->expenseBranch();
        $category = $this->expenseCategory();
        $superadmin = $this->expenseUser('superadmin', $branch);

        $this->actingAs($superadmin)->get(route('expense-categories.index'))->assertOk()->assertSee($category->name);
        $this->actingAs($superadmin)->post(route('expense-categories.store'), [
            'name' => 'Kategori Baru', 'sort_order' => 9,
        ])->assertRedirect();
        $this->actingAs($superadmin)->put(route('expense-categories.update', $category), [
            'name' => 'Kategori Diperbarui', 'sort_order' => 3,
        ])->assertRedirect();
        $this->actingAs($superadmin)->patch(route('expense-categories.toggle', $category))->assertRedirect();

        foreach (['pusat', 'sales', 'staff', 'admin', 'manager'] as $role) {
            $user = $this->expenseUser($role, $branch);

            $this->actingAs($user)->get(route('expense-categories.index'))->assertForbidden();
            $this->actingAs($user)->post(route('expense-categories.store'), [
                'name' => "Terlarang {$role}", 'sort_order' => 1,
            ])->assertForbidden();
            $this->actingAs($user)->put(route('expense-categories.update', $category), [
                'name' => "Terlarang {$role}", 'sort_order' => 1,
            ])->assertForbidden();
            $this->actingAs($user)->patch(route('expense-categories.toggle', $category))->assertForbidden();
        }
    }

    public function test_wp2451_expense_writes_are_rejected_during_impersonation(): void
    {
        $branch = $this->expenseBranch('Cabang Impersonasi');
        $project = $this->expenseProject($branch, 'Proyek Impersonasi');
        $category = $this->expenseCategory();
        $actor = $this->expenseUser('superadmin', $branch, 'Aktor Impersonasi');
        $target = $this->expenseUser('superadmin', $branch, 'Target Impersonasi');
        $expense = $this->expense(compact('branch', 'project', 'category') + ['creator' => $target]);

        $this->actingAs($target)->withSession(['impersonation.original_user_id' => $actor->id]);

        $this->post(route('expenses.store'), $this->validExpensePayload(
            $branch, $project, $category, ['description' => 'Tidak boleh dibuat'],
        ))->assertForbidden();
        $this->put(route('expenses.update', $expense), $this->validExpensePayload(
            $branch, $project, $category, [
                'description' => 'Tidak boleh diubah',
                'expected_updated_at' => app(OptimisticLockService::class)->token($expense),
            ],
        ))->assertForbidden();
        $this->patch(route('expenses.cancel', $expense), [
            'cancellation_reason' => 'Tidak boleh dibatalkan saat impersonasi.',
            'expected_updated_at' => app(OptimisticLockService::class)->token($expense),
        ])->assertForbidden();
        $this->post(route('expense-categories.store'), ['name' => 'Kategori Terlarang', 'sort_order' => 8])
            ->assertForbidden();
        $this->put(route('expense-categories.update', $category), ['name' => 'Kategori Diubah Terlarang', 'sort_order' => 2])
            ->assertForbidden();
        $this->patch(route('expense-categories.toggle', $category))->assertForbidden();

        $this->assertDatabaseMissing('expenses', ['description' => 'Tidak boleh dibuat']);
        $this->assertDatabaseMissing('expenses', ['description' => 'Tidak boleh diubah']);
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'status' => 'active', 'description' => 'Biaya operasional pengujian']);
        $this->assertDatabaseMissing('expense_categories', ['name' => 'Kategori Terlarang']);
        $this->assertDatabaseHas('expense_categories', ['id' => $category->id, 'name' => 'Operasional Test']);

        $this->flushSession();

        $this->post(route('expenses.store'), $this->validExpensePayload(
            $branch, $project, $category, ['description' => 'Boleh dibuat'],
        ))->assertRedirect();
        $this->put(route('expenses.update', $expense), $this->validExpensePayload(
            $branch, $project, $category, [
                'description' => 'Boleh diubah',
                'expected_updated_at' => app(OptimisticLockService::class)->token($expense->fresh()),
            ],
        ))->assertRedirect(route('expenses.show', $expense));
        $this->post(route('expense-categories.store'), ['name' => 'Kategori Boleh', 'sort_order' => 8])
            ->assertRedirect();

        $this->assertDatabaseHas('expenses', ['description' => 'Boleh dibuat']);
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'description' => 'Boleh diubah']);
        $this->assertDatabaseHas('expense_categories', ['name' => 'Kategori Boleh']);
    }

    public function test_expenses_have_no_destroy_route_or_permanent_delete_capability(): void
    {
        $expense = $this->expense();
        $superadmin = $this->expenseUser('superadmin', $expense->branch);
        $pusat = $this->expenseUser('pusat', $expense->branch);

        $this->assertFalse(Route::has('expenses.destroy'));
        $this->assertFalse($superadmin->can('forceDelete', $expense));
        $this->assertFalse($pusat->can('delete', $expense));
        $this->actingAs($pusat)->delete('/pengeluaran/'.$expense->id)->assertStatus(405);
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'deleted_at' => null]);
    }

    public function test_user_management_permanent_delete_is_permission_gated_and_draft_only(): void
    {
        $branch = $this->expenseBranch();
        $superadmin = $this->expenseUser('superadmin', $branch);
        $creator = $this->expenseUser('pusat', $branch);
        $this->expense(['branch' => $branch, 'creator' => $creator]);

        $this->assertTrue(Route::has('admin-users.destroy'));
        $this->actingAs($superadmin)->delete('/admin-users/'.$creator->id, ['reason' => 'uji penghapusan'])
            ->assertRedirect()
            ->assertSessionHas('warning');
        $this->assertDatabaseHas('users', ['id' => $creator->id]);
    }

    public function test_existing_dashboard_and_named_operational_pages_still_render_for_allowed_users(): void
    {
        $branch = $this->expenseBranch();
        $admin = $this->expenseUser('admin', $branch);
        $pusat = $this->expenseUser('pusat', $branch);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('dana-talangan.index'))->assertOk();
        $this->actingAs($admin)->get(route('content-calendar.index'))->assertOk();
        $this->actingAs($pusat)->get(route('sales-pocketbook.index'))->assertOk();

        $this->assertTrue(Route::has('dana-talangan.index'));
        $this->assertTrue(Route::has('content-calendar.index'));
        $this->assertTrue(Route::has('sales-pocketbook.index'));
    }

    public function test_inactive_historical_project_filter_is_preserved_and_scope_authorized(): void
    {
        $branch = $this->expenseBranch('Historical Expense Branch');
        $inactiveProject = $this->expenseProject($branch, 'Inactive Historical Project', false);
        $category = $this->expenseCategory();
        $historical = $this->expense([
            'branch' => $branch, 'project' => $inactiveProject, 'category' => $category,
            'description' => 'Biaya Proyek Historis Nonaktif',
        ]);

        $pusat = $this->expenseUser('pusat', $branch);
        $this->actingAs($pusat)->get(route('expenses.index', ['period_month' => '2026-07', 'project_id' => $inactiveProject->id]))
            ->assertOk()->assertSee($historical->description);

        $assignedProject = $this->expenseProject($branch, 'Assigned Active Project');
        $role = Role::create(['name' => 'Expense Historical Test', 'slug' => 'expense_historical_test', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'expenses.view', 'expenses.view_assigned',
        ])->pluck('id'));
        $assigned = $this->expenseUser($role->slug, $branch);
        DB::table('project_user')->insert([
            'user_id' => $assigned->id, 'project_id' => $assignedProject->id, 'is_primary' => true,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($assigned)->get(route('expenses.index', ['period_month' => '2026-07', 'project_id' => $inactiveProject->id]))
            ->assertForbidden();
        $this->actingAs($assigned)->get(route('expenses.index', ['period_month' => '2026-07', 'project_id' => $assignedProject->id]))
            ->assertOk();
    }

    public function test_assigned_scope_blocks_same_branch_other_project_expenses_everywhere(): void
    {
        $branch = $this->expenseBranch('Assigned Expense Branch');
        $assignedProject = $this->expenseProject($branch, 'Assigned Expense Project');
        $otherProject = $this->expenseProject($branch, 'Other Expense Project');
        $category = $this->expenseCategory();
        $role = Role::create(['name' => 'Expense Assigned Test', 'slug' => 'expense_assigned_test', 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'expenses.view', 'expenses.update', 'expenses.export',
            'expenses.view_assigned', 'expenses.manage_assigned', 'expenses.export_assigned',
        ])->pluck('id'));
        $user = $this->expenseUser($role->slug, $branch);
        DB::table('project_user')->insert([
            'user_id' => $user->id, 'project_id' => $assignedProject->id, 'is_primary' => true,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $allowed = $this->expense(compact('branch', 'category') + ['project' => $assignedProject, 'creator' => $user, 'description' => 'Expense Assigned Visible']);
        $blocked = $this->expense(compact('branch', 'category') + ['project' => $otherProject, 'creator' => $user, 'description' => 'Expense Other Hidden']);

        $this->actingAs($user)->get(route('expenses.index', ['period_month' => '2026-07']))
            ->assertOk()->assertSee($allowed->description)->assertDontSee($blocked->description);
        $this->actingAs($user)->get(route('expenses.show', $blocked))->assertForbidden();
        $response = $this->actingAs($user)->get(route('expenses.export', ['period_month' => '2026-07']))->assertOk();
        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getSheetByName('DETAIL PENGELUARAN');
        $descriptions = $sheet->rangeToArray('E2:E'.$sheet->getHighestRow());
        $this->assertContains($allowed->description, array_column($descriptions, 0));
        $this->assertNotContains($blocked->description, array_column($descriptions, 0));
        $this->actingAs($user)->put(route('expenses.update', $blocked), $this->validExpensePayload(
            $branch,
            $otherProject,
            $category,
            ['expected_updated_at' => app(OptimisticLockService::class)->token($blocked)],
        ))->assertForbidden();
    }
}
