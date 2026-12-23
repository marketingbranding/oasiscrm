<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\SalesLead;
use App\Services\CoordinatorLeadTeamService;
use App\Services\OrganizationScopeService;
use App\Services\PromoOptionService;
use App\Services\SalesLeadSheetOptionService;
use App\Services\WorkspaceAccessService;
use App\Support\FeatureFlag;
use App\Support\SalesLeadMasterData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalesLeadOptionController extends Controller
{
    /**
     * Satu jalur pilihan promo per proyek dan tanggal lead.
     */
    public function promos(
        Request $request,
        LeadMaster $project,
        WorkspaceAccessService $access,
        CoordinatorLeadTeamService $coordinatorTeam,
        PromoOptionService $promoOptions,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($project->is_active && $access->canAccessProject($user, $project), 403);

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'lead_id' => ['nullable', 'integer'],
        ]);

        $lead = isset($data['lead_id']) ? SalesLead::findOrFail($data['lead_id']) : null;
        if ($lead !== null) {
            $this->authorize('update', $lead);
        } else {
            $this->authorize('create', SalesLead::class);
        }

        if ($user->hasPrimaryRole('sales_coordinator')
            && ! $coordinatorTeam->currentSalesQuery($user)
                ->whereHas('assignedProjects', fn ($query) => $query->whereKey($project->id))
                ->exists()) {
            abort(403);
        }

        $options = $promoOptions->optionsForProject($project, $data['date'], $lead);

        return response()->json([
            'options' => $options->pluck('name')->values()->all(),
            'details' => $options->mapWithKeys(fn (array $option): array => [
                $option['name'] => [
                    'description' => $option['description'],
                    'end_date' => $option['end_date'],
                ],
            ])->all(),
        ]);
    }

    public function __invoke(
        Request $request,
        Branch $branch,
        WorkspaceAccessService $access,
        OrganizationScopeService $organizationScope,
        CoordinatorLeadTeamService $coordinatorTeam,
    ): JsonResponse {
        $this->authorize('create', SalesLead::class);
        abort_unless($access->canViewBranch($request->user(), $branch), 403);
        if (FeatureFlag::enabled('org_hierarchical_monitoring')) {
            abort_unless(in_array($branch->id, $organizationScope->branchIds($request->user(), 'sales_pocketbook', 'view'), true), 403);
        }

        if (! config('services.google_sheets.sales_lead_sync_enabled')) {
            return response()->json(['options' => [
                'promo' => app(PromoOptionService::class)->availableForBranchAndDate($branch->id, today())->all(),
                'source' => SalesLeadMasterData::SOURCES,
                'channel' => SalesLeadMasterData::CHANNELS,
                'activity' => SalesLeadMasterData::ACTIVITIES,
                'project' => [],
                'sales' => [],
                'status' => [],
            ]]);
        }

        $options = app(SalesLeadSheetOptionService::class)->forBranch($branch);
        if (FeatureFlag::enabled('org_hierarchical_monitoring') && $coordinatorTeam->isCoordinator($request->user())) {
            $salesNames = $coordinatorTeam->currentSales($request->user())
                ->filter(fn ($sales) => (int) $sales->branch_id === (int) $branch->id)
                ->pluck('name')
                ->all();
            $options['sales'] = array_values(array_intersect($options['sales'], $salesNames));
        }

        return response()->json(['options' => $options]);
    }
}
