<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\OrganizationUnit;
use App\Models\Role;
use App\Models\SalesOnboardingProposal;
use App\Models\User;
use App\Models\UserImportBatch;
use App\Models\UserImportRow;
use App\Services\OptimisticLockService;
use App\Services\OrganizationGraphService;
use App\Services\SalesOnboardingProposalService;
use App\Services\UserImportExecutionService;
use App\Services\UserImportValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesBranchEditPermissionCallerTest extends TestCase
{
    use RefreshDatabase;

    public function test_br13_all_sales_branch_assignment_callers_produce_editable_primary_membership(): void
    {
        $superadmin = $this->user('superadmin', null, 'Caller Superadmin');
        $admin = $this->user('admin', $this->branch('ADM'), 'Caller Admin');
        $onboardingBranch = $this->branch('ONB');
        $onboardingProject = $this->project($onboardingBranch, 'Onboarding Project');
        $coordinator = $this->user('sales_coordinator', $onboardingBranch, 'Caller Coordinator');

        $proposal = SalesOnboardingProposal::create([
            'name' => 'Onboarding Caller Sales',
            'email' => 'caller-onboarding@example.test',
            'phone' => '08123456789',
            'role_id' => Role::where('slug', 'sales')->value('id'),
            'branch_id' => $onboardingBranch->id,
            'project_id' => $onboardingProject->id,
            'coordinator_user_id' => $coordinator->id,
            'submitted_by' => $admin->id,
            'submitted_scope' => ['branch_id' => $onboardingBranch->id],
            'submitted_at' => now(),
        ]);
        $onboardingSales = app(SalesOnboardingProposalService::class)->approve($proposal, $superadmin, $proposal->decision_token)['user'];

        $adminBranch = $this->branch('CRT');
        $adminProject = $this->project($adminBranch, 'Admin Create Project');
        $adminCoordinator = $this->user('sales_coordinator', $adminBranch, 'Admin Create Coordinator');
        $admin->forceFill(['branch_id' => $adminBranch->id])->save();
        $this->actingAs($superadmin)->post(route('admin-users.store'), [
            'name' => 'Admin Create Sales',
            'email' => 'caller-admin-create@example.test',
            'role_id' => Role::where('slug', 'sales')->value('id'),
            'branch_id' => $adminBranch->id,
            'branch_ids' => [$adminBranch->id],
            'primary_project_id' => $adminProject->id,
            'assigned_project_ids' => [$adminProject->id],
            'coordinator_user_id' => $adminCoordinator->id,
            'sales_category' => 'INHOUSE',
            'provisioning_mode' => 'direct',
            'temporary_password' => 'Temporary123',
            'temporary_password_confirmation' => 'Temporary123',
            'submit_action' => 'activate',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $adminCreateSales = User::where('email', 'caller-admin-create@example.test')->firstOrFail();

        $adminCreateSales->branches()->updateExistingPivot($adminBranch->id, ['can_edit' => true]);
        $this->actingAs($superadmin)->put(route('admin-users.update', $adminCreateSales), [
            'name' => $adminCreateSales->name,
            'email' => $adminCreateSales->email,
            'role_id' => $adminCreateSales->role_id,
            'branch_id' => $adminBranch->id,
            'branch_ids' => [$adminBranch->id],
            'primary_project_id' => $adminProject->id,
            'assigned_project_ids' => [$adminProject->id],
            'expected_updated_at' => app(OptimisticLockService::class)->token($adminCreateSales),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $importBranch = $this->branch('IMP');
        $importProject = $this->project($importBranch, 'Import Project');
        $batch = UserImportBatch::create([
            'original_filename' => 'callers.xlsx',
            'uploaded_by' => $superadmin->id,
            'status' => UserImportBatch::STATUS_PREVIEW_READY,
            'total_rows' => 1,
            'valid_rows' => 1,
            'expires_at' => now()->addHour(),
        ]);
        $normalized = [
            'name' => 'Import Caller Sales',
            'email' => 'caller-import@example.test',
            'role_id' => Role::where('slug', 'sales')->value('id'),
            'role_slug' => 'sales',
            'staff_type' => '',
            'scope_level' => '',
            'primary_branch_id' => $importBranch->id,
            'branch_ids' => [$importBranch->id],
            'primary_project_id' => $importProject->id,
            'project_ids' => [$importProject->id],
            'supervisor_email' => '',
            'sales_coordinator_email' => '',
            'status' => AccountStatus::PendingInvitation->value,
        ];
        $batch->rows()->create([
            'row_number' => 2,
            'raw_data' => [],
            'normalized_data' => $normalized,
            'validation_status' => UserImportRow::VALIDATION_VALID,
        ]);
        $this->app->instance(UserImportValidationService::class, new class($normalized) extends UserImportValidationService
        {
            public function __construct(private array $normalized) {}

            public function validate(array $parsedRows, User $actor): array
            {
                return [[
                    'row_number' => 2,
                    'normalized_data' => $this->normalized,
                    'validation_status' => UserImportRow::VALIDATION_VALID,
                    'errors' => [],
                    'warnings' => [],
                ]];
            }
        });
        app(UserImportExecutionService::class)->execute(
            $batch->id,
            $superadmin,
            false,
            $batch->updated_at->toISOString(),
            UserImportBatch::ACTIVATION_MODE_DIRECT,
        );
        $importSales = User::where('email', 'caller-import@example.test')->firstOrFail();

        $graphOldBranch = $this->branch('GRO');
        $graphTargetBranch = $this->branch('GRT');
        $graphSales = $this->user('sales', $graphOldBranch, 'Graph Caller Sales');
        $graphTargetUnit = OrganizationUnit::query()->where('branch_id', $graphTargetBranch->id)->firstOrFail();
        app(OrganizationGraphService::class)->moveToUnit($superadmin, $graphSales, $graphTargetUnit->id, $graphSales->organization_unit_id);
        $graphSales->refresh();

        foreach ([
            $onboardingSales,
            $adminCreateSales,
            $importSales,
            $graphSales,
        ] as $sales) {
            $this->assertDatabaseHas('branch_user', [
                'user_id' => $sales->id,
                'branch_id' => $sales->branch_id,
                'is_current' => true,
                'can_edit' => true,
            ]);
        }
    }

    private function branch(string $code): Branch
    {
        return Branch::create(['name' => $code, 'code' => $code, 'is_active' => true]);
    }

    private function project(Branch $branch, string $name): LeadMaster
    {
        return LeadMaster::create(['branch_id' => $branch->id, 'project_name' => $name, 'is_active' => true]);
    }

    private function user(string $role, ?Branch $branch, string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => str($name)->slug('-').'@example.test',
            'role_id' => Role::where('slug', $role)->firstOrFail()->id,
            'branch_id' => $branch?->id,
            'account_status' => AccountStatus::Active,
            'password_changed_at' => now(),
        ]);
    }
}
