<?php

namespace App\Services;

use App\Models\Promo;
use App\Models\SalesCategoryUpgradeProposal;
use App\Models\SalesOnboardingProposal;
use App\Models\User;
use App\Support\FeatureFlag;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LogicException;

class NavigationService
{
    public function __construct(
        private readonly SystemAdministrationAuthorizationService $systemAdministration,
        private readonly SalesAttendanceService $attendance,
        private readonly SalesAttendanceRecapService $attendanceRecap,
    ) {}

    public function forUser(User $user, ?string $routeName = null, array $moduleMaintenance = []): array
    {
        $routeName ??= request()->route()?->getName();
        $isSales = $user->isSales();
        $pendingProposalCount = $user->hasPermission('users.approve_sales')
            ? SalesOnboardingProposal::query()
                ->whereIn('branch_id', app(WorkspaceAccessService::class)->accessibleBranchIds($user))
                ->where('status', SalesOnboardingProposal::STATUS_PENDING)
                ->count()
            : 0;
        if ($user->isSuperadmin() && $user->hasPermission('users.approve_sales')) {
            $pendingProposalCount += SalesCategoryUpgradeProposal::query()
                ->whereIn('branch_id', app(WorkspaceAccessService::class)->accessibleBranchIds($user))
                ->where('status', SalesCategoryUpgradeProposal::STATUS_PENDING)
                ->count();
        }

        return collect([
            $this->group('dashboard', 'Dashboard', 'dashboard', [
                ! $isSales ? $this->item('Dashboard', 'dashboard', 'dashboard', 'dashboard', ['dashboard'], $routeName, null, $moduleMaintenance) : null,
            ], direct: true),
            $this->group('database', 'Database', 'database', [
                ! $isSales && config('oasis.database_operational_enabled') && $user->hasPermission('database.view') && $user->hasScopedPermission('database')
                    ? $this->item('Database', 'database.index', 'database', 'database', ['database.*'], $routeName, 'database', $moduleMaintenance)
                    : null,
            ], direct: true),
            $this->group('activities', 'Aktivitas', 'calendar', [
                ! $isSales && $user->hasScopedPermission('work_planner')
                    ? $this->item('Tugas & Konten', 'content-calendar.index', 'calendar', 'planner', ['content-calendar.*'], $routeName, 'work_planner', $moduleMaintenance)
                    : null,
            ]),
            $this->group('sales', 'Sales', 'sales', [
                $user->hasScopedPermission('sales_pocketbook')
                    ? $this->item('Buku Saku Sales', 'sales-pocketbook.index', 'sales', 'sales', ['sales-pocketbook.*', 'sales-leads.*', 'sales-agendas.*', 'sales-reminders.*'], $routeName, 'sales_pocketbook', $moduleMaintenance)
                    : null,
                $this->attendance->isEligible($user)
                    ? $this->item('Absensi Sales OJT', 'sales-attendance.index', 'clock', 'sales', ['sales-attendance.*'], $routeName, 'sales_pocketbook', $moduleMaintenance)
                    : null,
                $this->attendanceRecap->canAccess($user)
                    ? $this->item('Rekap Absensi OJT', 'sales-attendance-recap.index', 'clock', 'sales', ['sales-attendance-recap.*'], $routeName, 'sales_pocketbook', $moduleMaintenance)
                    : null,
                ! $isSales && FeatureFlag::enabled('org_hierarchical_monitoring') && ($user->hasPermission('sales_pocketbook.view_team') || $user->hasPermission('sales_pocketbook.view_branch'))
                    ? $this->item('Riwayat Tim', 'team-history.index', 'history', 'sales', ['team-history.*'], $routeName, 'sales_pocketbook', $moduleMaintenance)
                    : null,
                ! $isSales && $user->isSuperadmin()
                    ? $this->item('Antrean Lead', 'sales-leads.unowned-queue', 'sales', 'sales', ['sales-leads.unowned-queue'], $routeName, 'sales_pocketbook', $moduleMaintenance)
                    : null,
                ! $isSales && ! $user->isSuperadmin() && $user->hasPrimaryRole('sales_coordinator') && $user->hasPermission('sales_pocketbook.manage_team')
                    ? $this->item('Antrean Lead', 'sales-pocketbook.index', 'sales', 'sales', ['sales-leads.unowned-queue', 'sales-pocketbook.*'], $routeName, 'sales_pocketbook', $moduleMaintenance, 0, ['tab' => 'lead', 'lead_chip' => 'unowned'])
                    : null,
                ! $isSales && config('oasis.consumer_progress_operational_enabled') && $user->hasPermission('consumer_progress.view') && $user->hasScopedPermission('consumer_progress')
                    ? $this->item('Database Konsumen', 'consumer-database.workspace', 'customers', 'consumer-progress', ['consumer-database.*'], $routeName, 'consumer_progress', $moduleMaintenance)
                    : null,
                ! $isSales && config('oasis.consumer_progress_operational_enabled') && $user->hasPermission('consumer_progress.view') && $user->hasScopedPermission('consumer_progress')
                    ? $this->item('NUP / Waiting List', 'consumer-nups.index', 'customers', 'consumer-progress', ['consumer-nups.*'], $routeName, 'consumer_progress', $moduleMaintenance)
                    : null,
                ! $isSales && config('oasis.consumer_progress_operational_enabled') && $user->hasPermission('consumer_progress.view') && $user->hasScopedPermission('consumer_progress')
                    ? $this->item('Konsumen Progress', 'konsumen-progress.index', 'customers', 'consumer-progress', ['konsumen-progress.*'], $routeName, 'consumer_progress', $moduleMaintenance)
                    : null,
                ! $isSales && config('oasis.consumer_progress_operational_enabled') && $user->hasPermission('consumer_progress.view') && $user->hasScopedPermission('consumer_progress')
                    ? $this->item('Selesai', 'consumer-process.selesai', 'check', 'consumer-progress', ['consumer-process.selesai'], $routeName, 'consumer_progress', $moduleMaintenance)
                    : null,
            ]),
            $this->group('operations', 'Operasional', 'operations', [
                ! $isSales && $user->hasPermission('bridge_fund.view') && $user->hasScopedPermission('bridge_fund')
                    ? $this->item('Dana Talangan', 'dana-talangan.index', 'fund', 'bridge-fund', ['dana-talangan.*'], $routeName, 'dana_talangan', $moduleMaintenance)
                    : null,
            ]),
            $this->group('finance', 'Keuangan', 'finance', [
                ! $isSales && $user->hasPermission('expenses.view') && $user->hasScopedPermission('expenses')
                    ? $this->item('Pengeluaran', 'expenses.index', 'finance', 'expenses', ['expenses.*'], $routeName, null, $moduleMaintenance)
                    : null,
                ! $isSales && $user->hasPermission('expenses.view') && $user->hasScopedPermission('expenses') && $user->hasPermission('expenses.manage_categories')
                    ? $this->item('Kategori Pengeluaran', 'expense-categories.index', 'category', 'expenses', ['expense-categories.*'], $routeName, null, $moduleMaintenance)
                    : null,
            ]),
            $this->group('reports', 'Laporan', 'reports', [
                ! $isSales && $user->hasPermission('feedback_reports.review')
                    ? $this->item('Review Laporan', 'feedback-reports.index', 'report', 'reports', ['feedback-reports.index', 'feedback-reports.show', 'feedback-reports.review'], $routeName, 'feedback_reports', $moduleMaintenance)
                    : null,
                ($user->isAdminCabang() || $user->isSuperadmin())
                    && $user->hasPermission('sales_pocketbook.export')
                    && $user->hasScopedPermission('sales_pocketbook', 'export')
                    ? $this->item('Laporan Aktivitas Sales', 'sales-fee-reports.index', 'report', 'reports', ['sales-fee-reports.*'], $routeName, null, $moduleMaintenance)
                    : null,
            ]),
            $this->group('administration', 'Administrasi', 'administration', [
                ! $isSales && $user->can('viewAny', Promo::class)
                    ? $this->item('Promo', 'promos.index', 'sales', 'administration', ['promos.*'], $routeName, 'promo', $moduleMaintenance)
                    : null,
                ! $isSales && $this->systemAdministration->canManage($user, SystemAdministrationAuthorizationService::BRANCHES)
                    ? $this->item('Cabang', 'branches.index', 'branch', 'administration', ['branches.*'], $routeName, 'branches', $moduleMaintenance)
                    : null,
                ! $isSales && $this->systemAdministration->canManage($user, SystemAdministrationAuthorizationService::PROJECTS)
                    ? $this->item('Proyek', 'projects.index', 'project', 'administration', ['projects.*', 'kavlings.*'], $routeName, ['projects', 'kavling'], $moduleMaintenance)
                    : null,
                ! $isSales && $user->hasPermission('users.view')
                    ? $this->item('User', 'admin-users.index', 'users', 'administration', ['admin-users.*'], $routeName, 'users', $moduleMaintenance, $pendingProposalCount)
                    : null,
                ! $isSales && $user->hasPermission('organization.view')
                    ? $this->item('Struktur Organisasi', 'organization.index', 'organization', 'administration', ['organization.*'], $routeName, 'users', $moduleMaintenance)
                    : null,
                ! $isSales && $this->systemAdministration->canManage($user, SystemAdministrationAuthorizationService::ROLES)
                    ? $this->item('Peran dan Izin', 'roles.index', 'organization', 'administration', ['roles.*'], $routeName, 'users', $moduleMaintenance)
                    : null,
                ! $isSales
                    && ($user->isSuperadmin() ? config('oasis.database_operational_enabled') : config('oasis.consumer_progress_operational_enabled'))
                    && ($user->isSuperadmin() || $user->hasPermission('consumer_progress.manage'))
                    ? $this->item('Migrasi Marison', $user->isSuperadmin() ? 'admin.marison-migrations.create' : 'admin.marison-migrations.reconciliation.index', 'database', 'administration', ['admin.marison-migrations.*'], $routeName, 'database', $moduleMaintenance)
                    : null,
                ! $isSales && $user->hasPermission('system_health.view')
                    ? $this->item('System Health', 'admin.system-health', 'health', 'administration', ['admin.system-health'], $routeName, null, $moduleMaintenance)
                    : null,
                ! $isSales && $user->hasPermission('system.maintenance_manage')
                    ? $this->item('Maintenance', 'admin.maintenance.index', 'health', 'administration', ['admin.maintenance.*'], $routeName, null, $moduleMaintenance)
                    : null,
                ! $isSales && $user->isSuperadmin() && $user->hasPermission('system.settings_manage')
                     ? $this->item('Pengaturan Aturan', 'admin.app-settings.index', 'administration', 'administration', ['admin.app-settings.*'], $routeName, null, $moduleMaintenance)
                     : null,
                ! $isSales && $user->isSuperadmin() && $user->hasPermission('system.settings_manage')
                      ? $this->item('Izin Akses Khusus', 'admin.access-grants.index', 'administration', 'administration', ['admin.access-grants.*'], $routeName, null, $moduleMaintenance)
                      : null,
                ! $isSales && $user->isSuperadmin() && $user->hasPermission('system.settings_manage')
                       ? $this->item('Titik Lokasi Absen', 'admin.location-points.index', 'branch', 'administration', ['admin.location-points.*'], $routeName, null, $moduleMaintenance)
                       : null,
                $user->can('viewDesignSystem')
                  ? $this->item('Design System', 'admin.design-system', 'administration', 'administration', ['admin.design-system'], $routeName, null, $moduleMaintenance)
                  : null,
                ! $isSales
                    ? $this->item('Changelog', 'changelogs.index', 'changelog', 'administration', ['changelogs.*'], $routeName, null, $moduleMaintenance)
                    : null,
                ! $isSales && $user->hasPermission('announcements.manage')
                    ? $this->item('Pengumuman', 'admin.announcements.index', 'administration', 'administration', ['admin.announcements.*'], $routeName, null, $moduleMaintenance)
                    : null,
            ]),
        ])->filter()->values()->all();
    }

    private function group(string $key, string $label, string $icon, array $items, bool $direct = false): ?array
    {
        $children = collect($items)->filter()->values()->all();

        if ($children === []) {
            return null;
        }

        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'direct' => $direct && count($children) === 1,
            'active' => collect($children)->contains('active', true),
            'maintenance' => collect($children)->contains('maintenance', true),
            'children' => $children,
        ];
    }

    private function item(string $label, string $route, string $icon, string $accent, array $activePatterns, ?string $currentRoute, string|array|null $moduleKey, array $moduleMaintenance, int $badge = 0, array $query = []): ?array
    {
        if (! Route::has($route)) {
            if (app()->isProduction()) {
                throw new LogicException("Expected navigation route [{$route}] is not registered.");
            }

            return null;
        }

        return [
            'label' => $label,
            'route' => $route,
            'query' => $query,
            'icon' => $icon,
            'accent' => $accent,
            'module_key' => is_array($moduleKey) ? $moduleKey[0] : $moduleKey,
            'maintenance' => collect((array) $moduleKey)->contains(fn (string $key) => $moduleMaintenance[$key] ?? false),
            'active_patterns' => $activePatterns,
            'active' => $currentRoute !== null && Str::is($activePatterns, $currentRoute),
            'badge' => $badge,
        ];
    }
}
