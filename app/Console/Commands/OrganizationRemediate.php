<?php

namespace App\Console\Commands;

use App\Exceptions\OrganizationAssignmentConflictException;
use App\Models\OrganizationAssignment;
use App\Models\SalesCoordinatorSales;
use App\Models\User;
use App\Services\OrganizationBackfillService;
use App\Services\OrganizationGraphRemediationService;
use App\Services\OrganizationParityService;
use App\Services\SalesCoordinatorAssignmentService;
use App\Support\OrganizationParityFilter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('organization:remediate
    {--dry-run : Hanya menampilkan kandidat tanpa menulis data}
    {--apply : Menerapkan remediasi yang lolos validasi}
    {--close-inactive : Menutup mapping Sales aktif untuk user nonaktif}
    {--reason= : Alasan wajib untuk remediasi}
    {--user=* : ID pengguna yang dibatasi, dapat diulang}')]
#[Description('Meremediasi assignment graph yang hilang secara aman tanpa mengubah mode baca.')]
class OrganizationRemediate extends Command
{
    public function handle(
        OrganizationBackfillService $backfill,
        OrganizationGraphRemediationService $remediation,
        SalesCoordinatorAssignmentService $salesAssignments,
        OrganizationParityService $parity,
    ): int {
        if ((bool) $this->option('apply') && (bool) $this->option('dry-run')) {
            $this->error('Gunakan tepat satu dari --dry-run atau --apply.');

            return self::FAILURE;
        }

        $reason = trim((string) $this->option('reason'));
        if ((bool) $this->option('apply') && $reason === '') {
            $this->error('Opsi --reason wajib diisi saat --apply.');

            return self::FAILURE;
        }

        try {
            $userIds = collect((array) $this->option('user'))->map(function (mixed $id): int {
                if (! is_scalar($id) || filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id < 1) {
                    throw new \InvalidArgumentException('Opsi --user harus berupa ID positif.');
                }

                return (int) $id;
            })->unique()->values()->all();
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $report = $backfill->run(true);
        $proposals = collect($report['proposals'] ?? [])->when($userIds !== [], fn ($items) => $items->whereIn('user_id', $userIds));
        $details = collect($report['details'] ?? [])->when($userIds !== [], fn ($items) => $items->whereIn('user_id', $userIds));
        $result = $this->emptyResult();

        foreach ($proposals as $proposal) {
            $this->processProposal($proposal, (bool) $this->option('apply'), $reason, $remediation, $result);
        }

        foreach ($details as $detail) {
            $this->processInactiveDetail($detail, (bool) $this->option('apply'), (bool) $this->option('close-inactive'), $reason, $salesAssignments, $result);
        }

        $this->printResult($result, (bool) $this->option('apply'));
        if ((bool) $this->option('apply')) {
            $summary = $parity->report(new OrganizationParityFilter(onlyDifferences: true, onlyLoss: true))['summary'];
            $this->table(['Parity', 'Nilai'], [
                ['comparisons', $summary['comparisons'] ?? 0],
                ['access_loss', $summary['access_loss'] ?? 0],
                ['access_expansion', $summary['access_expansion'] ?? 0],
            ]);
        }

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $proposal @param array<string, array<int, int|string>> $result */
    private function processProposal(array $proposal, bool $apply, string $reason, OrganizationGraphRemediationService $remediation, array &$result): void
    {
        $userId = (int) ($proposal['user_id'] ?? 0);
        $parentId = (int) ($proposal['parent_user_id'] ?? 0);
        $relationshipType = (string) ($proposal['relationship_type'] ?? '');
        if (($proposal['classification'] ?? null) !== 'MISSING_GRAPH_ASSIGNMENT' || ($proposal['confidence'] ?? null) !== 'HIGH') {
            $this->skip($result, $userId, 'filter proposal');

            return;
        }
        if ($relationshipType === OrganizationAssignment::REPORTS_TO && ($proposal['role'] ?? null) === 'superadmin' && ($proposal['parent_role'] ?? null) === 'superadmin') {
            $this->skip($result, $userId, 'superadmin-superadmin');

            return;
        }
        if (! $this->validRoles($relationshipType, (string) ($proposal['role'] ?? ''), (string) ($proposal['parent_role'] ?? ''))) {
            $this->skip($result, $userId, 'role tidak valid');

            return;
        }
        if (! $apply) {
            $this->resultId($result['dry_run'], $userId);

            return;
        }

        try {
            DB::transaction(function () use ($proposal, $reason, $remediation, $userId, $parentId, $relationshipType, &$result): void {
                $user = User::query()->with('role')->lockForUpdate()->find($userId);
                $parent = User::query()->with('role')->lockForUpdate()->find($parentId);
                $legacyParentId = $relationshipType === OrganizationAssignment::SALES_TEAM_MEMBER_OF
                    ? SalesCoordinatorSales::query()->current()->where('sales_user_id', $userId)->value('coordinator_user_id')
                    : $user?->supervisor_user_id;
                if (! $user instanceof User || ! $parent instanceof User || (int) $legacyParentId !== $parentId || ! $user->is_active || ! $user->isAccountActive() || ! $parent->is_active || ! $parent->isAccountActive()) {
                    throw new OrganizationAssignmentConflictException(null);
                }
                if (! $this->validRoles($relationshipType, $user->role?->slug ?? '', $parent->role?->slug ?? '')) {
                    throw new \RuntimeException('role tidak valid');
                }
                $assignment = OrganizationAssignment::query()->where('user_id', $userId)->when($relationshipType === OrganizationAssignment::SALES_TEAM_MEMBER_OF, fn ($query) => $query->currentSalesTeam(), fn ($query) => $query->current())->lockForUpdate()->first();
                if ($assignment !== null) {
                    $this->skip($result, $userId, 'sudah ada assignment');

                    return;
                }
                $remediation->applyApproved([...$proposal, 'reason' => $reason, 'expected_legacy_parent_user_id' => $parentId, 'expected_graph_parent_user_id' => null, 'source' => 'wp33b_remediation']);
                $this->resultId($result['applied'], $userId);
            });
        } catch (OrganizationAssignmentConflictException) {
            $this->skip($result, $userId, 'berubah sejak dry-run');
        } catch (Throwable $exception) {
            $this->recordFailure($result, $userId, $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $detail @param array<string, array<int, int|string>> $result */
    private function processInactiveDetail(array $detail, bool $apply, bool $closeInactive, string $reason, SalesCoordinatorAssignmentService $salesAssignments, array &$result): void
    {
        $detailReason = (string) ($detail['reason'] ?? 'tanpa alasan');
        $relationshipType = (string) ($detail['relationship_type'] ?? 'tanpa tipe relasi');
        $userId = (int) ($detail['user_id'] ?? 0);
        $parentId = (int) ($detail['parent_user_id'] ?? 0);
        if ($detailReason !== 'Pengguna yang dipindahkan harus aktif.' || $relationshipType !== OrganizationAssignment::SALES_TEAM_MEMBER_OF) {
            $this->skip($result, $userId, "detail {$detailReason} / {$relationshipType} tidak ditangani");

            return;
        }
        if (! $closeInactive) {
            $this->skip($result, $userId, 'gunakan --close-inactive');

            return;
        }
        if (! $apply) {
            $this->resultId($result['dry_run'], $userId);

            return;
        }
        try {
            DB::transaction(function () use ($userId, $parentId, $reason, $salesAssignments, &$result): void {
                $sales = User::query()->lockForUpdate()->findOrFail($userId);
                $coordinator = User::query()->lockForUpdate()->findOrFail($parentId);
                $mapping = SalesCoordinatorSales::query()->current()->where('sales_user_id', $userId)->where('coordinator_user_id', $parentId)->lockForUpdate()->first();
                if ($mapping === null) {
                    $this->skip($result, $userId, 'mapping sudah ditutup');

                    return;
                }
                $salesAssignments->closeSalesCoordinator($sales, $coordinator, null, $reason);
                $this->resultId($result['closed'], $userId);
            });
        } catch (Throwable $exception) {
            $this->recordFailure($result, $userId, $exception->getMessage());
        }
    }

    private function validRoles(string $type, string $userRole, string $parentRole): bool
    {
        return $type === OrganizationAssignment::SALES_TEAM_MEMBER_OF
            ? $userRole === 'sales' && $parentRole === 'sales_coordinator'
            : $userRole === 'sales' && in_array($parentRole, ['sales_coordinator', 'supervisor', 'branch_manager'], true);
    }

    /** @return array<string, array<int, int|string>> */
    private function emptyResult(): array
    {
        return ['dry_run' => [], 'applied' => [], 'closed' => [], 'skipped' => [], 'failed' => []];
    }

    private function resultId(array &$bucket, int $id): void
    {
        $bucket[] = $id;
    }

    /** @param array<string, array<int, int|string>> $result */
    private function skip(array &$result, int $id, string $reason): void
    {
        $result['skipped'][] = $id.':'.$reason;
    }

    /** @param array<string, array<int, int|string>> $result */
    private function recordFailure(array &$result, int $id, string $reason): void
    {
        $result['failed'][] = $id.':'.$reason;
    }

    /** @param array<string, array<int, int|string>> $result */
    private function printResult(array $result, bool $apply): void
    {
        $this->line('mode: '.($apply ? 'apply' : 'dry-run'));
        $labels = [
            'dry_run' => 'dry-run',
            'applied' => 'diterapkan',
            'closed' => 'ditutup',
            'skipped' => 'dilewati',
            'failed' => 'gagal',
        ];
        foreach ($result as $key => $ids) {
            $this->line(($labels[$key] ?? $key).': '.count($ids).($ids === [] ? '' : ' IDs: '.implode(', ', $ids)));
        }
        if ($apply) {
            $this->line('graph_mode: legacy');
        }
    }
}
