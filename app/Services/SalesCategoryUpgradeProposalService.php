<?php

namespace App\Services;

use App\Enums\SalesCategory;
use App\Models\ActivityLog;
use App\Models\SalesCategoryUpgradeProposal;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesCategoryUpgradeProposalService
{
    public function __construct(
        private readonly WorkspaceAccessService $workspace,
        private readonly AccountAuditService $audit,
        private readonly CollaborationNotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): SalesCategoryUpgradeProposal
    {
        abort_unless($actor->isAdminCabang() && $actor->hasPermission('users.propose_sales'), 403);

        try {
            $proposal = DB::transaction(function () use ($data, $actor): SalesCategoryUpgradeProposal {
                $sales = User::query()->with(['role', 'branch'])->lockForUpdate()->findOrFail((int) $data['sales_user_id']);
                $this->assertEligibleSales($actor, $sales);

                if (SalesCategoryUpgradeProposal::query()
                    ->where('sales_user_id', $sales->id)
                    ->where('status', SalesCategoryUpgradeProposal::STATUS_PENDING)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'sales_user_id' => 'Sales tersebut sudah memiliki pengajuan perubahan status yang masih menunggu.',
                    ]);
                }

                $proposal = SalesCategoryUpgradeProposal::create([
                    'sales_user_id' => $sales->id,
                    'branch_id' => $sales->branch_id,
                    'effective_date' => $data['effective_date'],
                    'notes' => $data['notes'] ?? null,
                    'submitted_by' => $actor->id,
                    'submitted_at' => now(),
                ]);
                $this->logProposal($proposal, 'sales_category_upgrade_proposed', $actor, [
                    'sales_user_id' => $sales->id,
                    'sales_name' => $sales->name,
                    'branch_id' => $sales->branch_id,
                    'effective_date' => $proposal->effective_date->toDateString(),
                ]);

                return $proposal;
            });
        } catch (QueryException $exception) {
            if (SalesCategoryUpgradeProposal::query()
                ->where('sales_user_id', (int) $data['sales_user_id'])
                ->where('status', SalesCategoryUpgradeProposal::STATUS_PENDING)
                ->exists()) {
                throw ValidationException::withMessages([
                    'sales_user_id' => 'Sales tersebut sudah memiliki pengajuan perubahan status yang masih menunggu.',
                ]);
            }

            throw $exception;
        }

        User::query()
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user): bool => $user->isSuperadmin() && $user->hasPermission('users.approve_sales'))
            ->each(fn (User $user): mixed => $this->notifications->create(
                $user,
                'sales_category_upgrade_proposed',
                'Pengajuan status Sales baru',
                'Pengajuan perubahan status '.$proposal->sales?->name.' dari OJT ke Inhouse menunggu persetujuan Anda.',
                route('admin-users.sales-proposals.index', ['tab' => 'pending']),
                $proposal,
            ));

        return $proposal;
    }

    /**
     * @return array{proposal: SalesCategoryUpgradeProposal, changed: bool}
     */
    public function approve(SalesCategoryUpgradeProposal $proposal, User $actor, string $decisionToken): array
    {
        abort_unless($actor->isSuperadmin() && $actor->hasPermission('users.approve_sales'), 403);

        $result = DB::transaction(function () use ($proposal, $actor, $decisionToken): array {
            $proposal = SalesCategoryUpgradeProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            if ($proposal->status === SalesCategoryUpgradeProposal::STATUS_APPROVED) {
                return ['proposal' => $proposal, 'changed' => false];
            }
            $this->assertPendingDecision($proposal, $decisionToken);

            $sales = User::query()->with(['role', 'branch'])->lockForUpdate()->findOrFail($proposal->sales_user_id);
            if (! $sales->isAccountActive() || ! $sales->is_active || ! $sales->isSales()) {
                throw ValidationException::withMessages(['proposal' => 'Sales sudah tidak aktif atau bukan lagi akun Sales. Pengajuan tetap menunggu untuk ditinjau ulang.']);
            }
            if ($sales->sales_category !== SalesCategory::Ojt) {
                throw ValidationException::withMessages(['proposal' => 'Sales tidak lagi berstatus OJT. Pengajuan tetap menunggu untuk ditinjau ulang.']);
            }
            if ((int) $sales->branch_id !== (int) $proposal->branch_id) {
                throw ValidationException::withMessages(['proposal' => 'Sales sudah berpindah cabang. Pengajuan tetap menunggu untuk ditinjau ulang.']);
            }

            $sales->forceFill(['sales_category' => SalesCategory::Inhouse])->save();
            $proposal->forceFill([
                'status' => SalesCategoryUpgradeProposal::STATUS_APPROVED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_token' => str()->uuid()->toString(),
            ])->save();

            $this->audit->log('sales_category_upgraded', $sales, $actor, [
                'sales_category' => SalesCategory::Ojt->value,
            ], [
                'sales_category' => SalesCategory::Inhouse->value,
                'effective_date' => $proposal->effective_date->toDateString(),
                'proposal_id' => $proposal->id,
                'submitted_by' => $proposal->submitted_by,
                'decided_by' => $actor->id,
            ]);
            $this->logProposal($proposal, 'sales_category_upgrade_approved', $actor, [
                'sales_user_id' => $sales->id,
                'sales_name' => $sales->name,
                'status' => SalesCategoryUpgradeProposal::STATUS_APPROVED,
                'effective_date' => $proposal->effective_date->toDateString(),
            ]);

            return ['proposal' => $proposal, 'changed' => true];
        });

        if ($result['changed']) {
            $this->notifications->create(
                $result['proposal']->submitter,
                'sales_category_upgrade_approved',
                'Pengajuan status Sales disetujui',
                'Pengajuan perubahan status '.$result['proposal']->sales?->name.' menjadi Inhouse disetujui.',
                route('admin-users.sales-proposals.index', ['tab' => 'mine']),
                $result['proposal'],
            );
        }

        return $result;
    }

    public function reject(SalesCategoryUpgradeProposal $proposal, User $actor, string $decisionToken, string $reason): SalesCategoryUpgradeProposal
    {
        abort_unless($actor->isSuperadmin() && $actor->hasPermission('users.approve_sales'), 403);

        $proposal = DB::transaction(function () use ($proposal, $actor, $decisionToken, $reason): SalesCategoryUpgradeProposal {
            $proposal = SalesCategoryUpgradeProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            $this->assertPendingDecision($proposal, $decisionToken);
            $proposal->forceFill([
                'status' => SalesCategoryUpgradeProposal::STATUS_REJECTED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_reason' => $reason,
                'decision_token' => str()->uuid()->toString(),
            ])->save();
            $this->logProposal($proposal, 'sales_category_upgrade_rejected', $actor, [
                'status' => SalesCategoryUpgradeProposal::STATUS_REJECTED,
                'reason' => $reason,
            ]);

            return $proposal;
        });

        $this->notifications->create(
            $proposal->submitter,
            'sales_category_upgrade_rejected',
            'Pengajuan status Sales ditolak',
            'Pengajuan perubahan status '.$proposal->sales?->name.' ditolak. Alasan: '.$reason,
            route('admin-users.sales-proposals.index', ['tab' => 'mine']),
            $proposal,
        );

        return $proposal;
    }

    public function cancel(SalesCategoryUpgradeProposal $proposal, User $actor): SalesCategoryUpgradeProposal
    {
        abort_unless($actor->isAdminCabang() && $actor->hasPermission('users.propose_sales'), 403);

        return DB::transaction(function () use ($proposal, $actor): SalesCategoryUpgradeProposal {
            $proposal = SalesCategoryUpgradeProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            abort_unless((int) $proposal->submitted_by === (int) $actor->id, 403);
            $this->assertPendingDecision($proposal, $proposal->decision_token);
            $proposal->forceFill([
                'status' => SalesCategoryUpgradeProposal::STATUS_CANCELLED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_token' => str()->uuid()->toString(),
            ])->save();
            $this->logProposal($proposal, 'sales_category_upgrade_cancelled', $actor, [
                'status' => SalesCategoryUpgradeProposal::STATUS_CANCELLED,
            ]);

            return $proposal;
        });
    }

    private function assertEligibleSales(User $actor, User $sales): void
    {
        if (! $sales->isAccountActive() || ! $sales->is_active || ! $sales->isSales()) {
            throw ValidationException::withMessages(['sales_user_id' => 'Pilih Sales aktif yang masih berstatus OJT.']);
        }
        if ($sales->sales_category !== SalesCategory::Ojt) {
            throw ValidationException::withMessages(['sales_user_id' => 'Perubahan status hanya dapat diajukan dari OJT ke Inhouse.']);
        }
        if (! in_array((int) $sales->branch_id, $this->workspace->accessibleBranchIds($actor), true)) {
            throw ValidationException::withMessages(['sales_user_id' => 'Sales harus berada pada cabang yang menjadi lingkup Anda.']);
        }
    }

    private function assertPendingDecision(SalesCategoryUpgradeProposal $proposal, string $decisionToken): void
    {
        abort_if($proposal->status !== SalesCategoryUpgradeProposal::STATUS_PENDING, 409, 'Pengajuan sudah diputuskan.');
        if (! is_string($proposal->decision_token) || $decisionToken === '' || ! hash_equals($proposal->decision_token, $decisionToken)) {
            abort(409, 'Pengajuan telah berubah. Muat ulang daftar pengajuan.');
        }
    }

    /** @param array<string, mixed> $properties */
    private function logProposal(SalesCategoryUpgradeProposal $proposal, string $event, User $actor, array $properties): void
    {
        ActivityLog::create([
            'causer_id' => $actor->id,
            'subject_type' => SalesCategoryUpgradeProposal::class,
            'subject_id' => $proposal->id,
            'event' => $event,
            'description' => match ($event) {
                'sales_category_upgrade_proposed' => 'Pengajuan perubahan status Sales OJT ke Inhouse dibuat',
                'sales_category_upgrade_approved' => 'Pengajuan perubahan status Sales OJT ke Inhouse disetujui',
                'sales_category_upgrade_rejected' => 'Pengajuan perubahan status Sales OJT ke Inhouse ditolak',
                'sales_category_upgrade_cancelled' => 'Pengajuan perubahan status Sales OJT ke Inhouse dibatalkan',
                default => 'Aktivitas pengajuan perubahan status Sales',
            },
            'properties' => $properties,
        ]);
    }
}
