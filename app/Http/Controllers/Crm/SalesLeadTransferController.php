<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\TransferSalesLeadRequest;
use App\Models\SalesLeadUnownedQueue;
use App\Models\User;
use App\Services\AppSettingResolver;
use App\Services\CoordinatorLeadTeamService;
use App\Services\SalesLeadTransferService;
use App\Services\SupervisorSalesMonitoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SalesLeadTransferController extends Controller
{
    public function __construct(
        private readonly SalesLeadTransferService $transfers,
        private readonly CoordinatorLeadTeamService $teams,
        private readonly AppSettingResolver $settings,
        private readonly SupervisorSalesMonitoringService $monitoring,
    ) {}

    public function store(TransferSalesLeadRequest $request): JsonResponse|RedirectResponse
    {
        $target = User::query()->findOrFail($request->integer('target_user_id'));
        $transfers = $this->transfers->transfer(
            $request->user(),
            array_map('intval', $request->input('lead_ids')),
            $target,
            $request->string('reason')->toString(),
            $request->input('notes'),
            $request->integer('queue_id') ?: null,
        );

        return $request->expectsJson()
            ? response()->json(['transferred' => count($transfers)])
            : redirect()->back()->with('success', count($transfers).' Lead berhasil dialihkan.');
    }

    public function queue(Request $request): View|JsonResponse
    {
        $user = $request->user();
        $isCoordinator = $this->teams->isCoordinator($user) && $user->hasPermission('sales_pocketbook.manage_team');
        $isScopedLeader = $user->hasPrimaryRole(['supervisor', 'branch_manager']);
        abort_unless($user->isSuperadmin() || $isCoordinator || $isScopedLeader, 403);

        // WP-2.31: beranda SPV/BM menautkan ke antrean yang sama, ter-scope cabang/proyek.
        $query = SalesLeadUnownedQueue::query()->with(['lead.sales', 'lead.project', 'formerSales', 'coordinator'])->where('status', 'open');
        if ($user->isSuperadmin()) {
            // all open entries
        } elseif ($isCoordinator) {
            $query->where('queue_coordinator_user_id', $user->id);
        } else {
            $scope = $this->monitoring->scope($user);
            $query->whereHas('lead', fn ($lead) => $lead->whereIn('branch_id', $scope['branch_ids'])
                ->when($scope['project_ids'] !== [], fn ($inner) => $inner->whereIn('project_id', $scope['project_ids'])));
        }
        $queue = $query->latest()->get();
        $targets = $user->isSuperadmin()
            ? User::query()->whereHas('role', fn ($role) => $role->where('slug', 'sales'))->where('account_status', 'active')->where('is_active', true)->orderBy('name')->get()
            : ($isCoordinator ? $this->teams->currentSales($user) : collect());
        $data = [
            'queue' => $queue,
            'queueTransferTargets' => $targets,
            'transferReasons' => $this->settings->value('sales_lead.transfer_reasons') ?? [],
            'queueCanTransfer' => $queue->mapWithKeys(fn (SalesLeadUnownedQueue $item): array => [$item->id => $this->transfers->canTransferQueueEntry($user, $item)]),
        ];

        return $request->expectsJson()
            ? response()->json(['queue' => $queue])
            : view('crm.sales-pocketbook.unowned-queue', $data);
    }
}
