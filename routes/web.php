<?php

use App\Http\Controllers\Auth\PasswordChangeController;
use App\Http\Controllers\Crm\AccessGrantController;
use App\Http\Controllers\Crm\AdminUserController;
use App\Http\Controllers\Crm\AdminUserImportController;
use App\Http\Controllers\Crm\AiChatController;
use App\Http\Controllers\Crm\AnnouncementController;
use App\Http\Controllers\Crm\AppSettingController;
use App\Http\Controllers\Crm\BranchController;
use App\Http\Controllers\Crm\BranchMigrationStateController;
use App\Http\Controllers\Crm\BranchParityController;
use App\Http\Controllers\Crm\ChangelogController;
use App\Http\Controllers\Crm\CommentController;
use App\Http\Controllers\Crm\CommentModerationController;
use App\Http\Controllers\Crm\CommentThreadController;
use App\Http\Controllers\Crm\ConsumerComparisonController;
use App\Http\Controllers\Crm\ConsumerDatabaseController;
use App\Http\Controllers\Crm\ConsumerHistoricalProcessImportController;
use App\Http\Controllers\Crm\ConsumerLifecycleController;
use App\Http\Controllers\Crm\ConsumerMigrationReconciliationController;
use App\Http\Controllers\Crm\ConsumerNupController;
use App\Http\Controllers\Crm\ConsumerPasteImportController;
use App\Http\Controllers\Crm\ConsumerProcessController;
use App\Http\Controllers\Crm\ContentCalendarController;
use App\Http\Controllers\Crm\CoordinatorSalesLeadWorkspaceController;
use App\Http\Controllers\Crm\DanaTalanganController;
use App\Http\Controllers\Crm\DanaTalanganPaymentController;
use App\Http\Controllers\Crm\DashboardController;
use App\Http\Controllers\Crm\DatabaseController;
use App\Http\Controllers\Crm\ExpenseCategoryController;
use App\Http\Controllers\Crm\ExpenseController;
use App\Http\Controllers\Crm\FeedbackReportController;
use App\Http\Controllers\Crm\HistoricalProcessImportController;
use App\Http\Controllers\Crm\HolidayController;
use App\Http\Controllers\Crm\ImpersonationController;
use App\Http\Controllers\Crm\KavlingController;
use App\Http\Controllers\Crm\KonsumenProgressController;
use App\Http\Controllers\Crm\LeadSourceController;
use App\Http\Controllers\Crm\LocationPointController;
use App\Http\Controllers\Crm\MarisonMigrationController;
use App\Http\Controllers\Crm\ModuleMaintenanceController;
use App\Http\Controllers\Crm\NotificationController;
use App\Http\Controllers\Crm\OperationalMaintenanceController;
use App\Http\Controllers\Crm\OrganizationWorkspaceController;
use App\Http\Controllers\Crm\PresenceController;
use App\Http\Controllers\Crm\ProjectController;
use App\Http\Controllers\Crm\PromoController;
use App\Http\Controllers\Crm\PromoImportController;
use App\Http\Controllers\Crm\RoleAdministrationController;
use App\Http\Controllers\Crm\SalesAgendaController;
use App\Http\Controllers\Crm\SalesAgendaEvidenceArchiveController;
use App\Http\Controllers\Crm\SalesAgendaEvidenceController;
use App\Http\Controllers\Crm\SalesAgendaExportController;
use App\Http\Controllers\Crm\SalesAgendaTaskController;
use App\Http\Controllers\Crm\SalesAttendanceController;
use App\Http\Controllers\Crm\SalesAttendanceLeaveController;
use App\Http\Controllers\Crm\SalesAttendanceRecapController;
use App\Http\Controllers\Crm\SalesDailyReminderController;
use App\Http\Controllers\Crm\SalesFeeReportController;
use App\Http\Controllers\Crm\SalesLeadCompletionController;
use App\Http\Controllers\Crm\SalesLeadController;
use App\Http\Controllers\Crm\SalesLeadLifecycleController;
use App\Http\Controllers\Crm\SalesLeadLifecycleSyncController;
use App\Http\Controllers\Crm\SalesLeadOptionController;
use App\Http\Controllers\Crm\SalesLeadStageController;
use App\Http\Controllers\Crm\SalesLeadTargetController;
use App\Http\Controllers\Crm\SalesLeadTransferController;
use App\Http\Controllers\Crm\SalesOnboardingProposalController;
use App\Http\Controllers\Crm\SalesPocketbookController;
use App\Http\Controllers\Crm\SalesPocketbookOnboardingController;
use App\Http\Controllers\Crm\SalesSheetIdentityController;
use App\Http\Controllers\Crm\SupervisorSalesPocketbookController;
use App\Http\Controllers\Crm\SystemHealthController;
use App\Http\Controllers\Crm\TeamHistoryController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\WorkspaceV2\WorkspaceController;
use App\Models\Comment;
use App\Models\ContentItem;
use App\Models\DanaTalangan;
use App\Models\LeadMaster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route(auth()->user()->landingRouteName())
        : redirect()->route('login');
});

Route::middleware(['auth', 'active', 'verified'])->group(function () {
    Route::get('/password/change', [PasswordChangeController::class, 'show'])->name('password.change');
    Route::put('/password/change', [PasswordChangeController::class, 'update'])->name('password.change.update');
    Route::post('/impersonation/stop', [ImpersonationController::class, 'stop'])->name('impersonation.stop');
});

Route::middleware(['auth', 'active', 'verified', 'password.changed', 'operational.maintenance', 'crm.read-only', 'sales.access'])->group(function () {
    Route::bind('comment', fn ($value) => Comment::withTrashed()->findOrFail($value));
    Route::get('/kembali', function (Request $request) {
        return redirect()->route($request->user()->landingRouteName())
            ->with('warning', 'Halaman tadi tidak bisa dibuka langsung. Data yang sudah tersimpan aman.');
    })->name('return-home');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/team-history', [TeamHistoryController::class, 'index'])->name('team-history.index');

    Route::prefix('sales-attendance')->name('sales-attendance.')->middleware(['permission:sales_attendance.manage_own', 'attendance.device'])->group(function (): void {
        Route::get('/', [SalesAttendanceController::class, 'index'])->name('index');
        Route::post('/check-in', [SalesAttendanceController::class, 'checkIn'])->middleware('not.impersonating')->name('check-in');
        Route::post('/{attendance}/check-out', [SalesAttendanceController::class, 'checkOut'])->middleware('not.impersonating')->name('check-out');
        Route::get('/{attendance}/photo/{phase}', [SalesAttendanceController::class, 'photo'])->name('photo');
    });

    Route::prefix('sales-attendance-recap')->name('sales-attendance-recap.')->middleware(['permission:sales_attendance.view_recap', 'module.maintenance:sales_pocketbook'])->group(function (): void {
        Route::get('/', [SalesAttendanceRecapController::class, 'index'])->name('index');
        Route::get('/{attendance}/photo/{phase}', [SalesAttendanceRecapController::class, 'photo'])->name('photo');
    });

    Route::prefix('admin/izin-akses-khusus')->name('admin.access-grants.')->middleware(['permission:system.settings_manage', 'system.admin:settings'])->group(function (): void {
        Route::get('/', [AccessGrantController::class, 'index'])->name('index');
        Route::post('/', [AccessGrantController::class, 'store'])->middleware('not.impersonating')->name('store');
        Route::patch('/{accessGrant}/revoke', [AccessGrantController::class, 'revoke'])->middleware('not.impersonating')->name('revoke');
    });

    Route::prefix('admin/pengaturan-aturan')->name('admin.app-settings.')->middleware(['permission:system.settings_manage', 'system.admin:settings'])->group(function () {
        Route::get('/', [AppSettingController::class, 'index'])->name('index');
        Route::put('/', [AppSettingController::class, 'update'])->middleware('not.impersonating')->name('update');
        Route::post('/target-lead/bawaan', [SalesLeadTargetController::class, 'updateDefaults'])->middleware(['permission:sales_pocketbook.targets_manage', 'not.impersonating'])->name('targets.defaults');
        Route::post('/target-lead/terapkan', [SalesLeadTargetController::class, 'applyCategory'])->middleware(['permission:sales_pocketbook.targets_manage', 'not.impersonating'])->name('targets.apply');
        Route::post('/target-lead/pengecualian', [SalesLeadTargetController::class, 'storeOverride'])->middleware(['permission:sales_pocketbook.targets_manage', 'not.impersonating'])->name('targets.override-store');
        Route::post('/target-lead/pengecualian/kembalikan', [SalesLeadTargetController::class, 'clearOverride'])->middleware(['permission:sales_pocketbook.targets_manage', 'not.impersonating'])->name('targets.override-clear');
    });

    Route::prefix('admin/status-migrasi-cabang')->name('admin.branch-migration-states.')->middleware(['permission:system.branch_migration_manage', 'system.admin:settings'])->group(function (): void {
        Route::get('/', [BranchMigrationStateController::class, 'index'])->name('index');
        Route::put('/{branch}', [BranchMigrationStateController::class, 'update'])->middleware('not.impersonating')->name('update');
    });

    Route::prefix('admin/laporan-paritas')->name('admin.branch-parity.')->middleware(['permission:system.branch_migration_manage', 'system.admin:settings'])->group(function (): void {
        Route::get('/', [BranchParityController::class, 'index'])->name('index');
        Route::post('/{branch}/jalankan', [BranchParityController::class, 'run'])->middleware('not.impersonating')->name('run');
        Route::get('/{branch}/xlsx', [BranchParityController::class, 'export'])->name('export');
    });

    Route::prefix('admin/hari-libur')->name('admin.holidays.')->middleware(['permission:system.settings_manage', 'system.admin:settings'])->group(function (): void {
        Route::get('/', [HolidayController::class, 'index'])->name('index');
        Route::post('/', [HolidayController::class, 'store'])->middleware('not.impersonating')->name('store');
        Route::delete('/{holiday}', [HolidayController::class, 'destroy'])->middleware('not.impersonating')->name('destroy');
    });

    Route::prefix('admin/titik-lokasi')->name('admin.location-points.')->middleware(['permission:system.settings_manage', 'system.admin:settings'])->group(function (): void {
        Route::get('/', [LocationPointController::class, 'index'])->name('index');
        Route::post('/pratinjau', [LocationPointController::class, 'preview'])->middleware('not.impersonating')->name('preview');
        Route::post('/', [LocationPointController::class, 'store'])->middleware('not.impersonating')->name('store');
        Route::put('/{locationPoint}', [LocationPointController::class, 'update'])->middleware('not.impersonating')->name('update');
        Route::patch('/{locationPoint}/status', [LocationPointController::class, 'toggle'])->middleware('not.impersonating')->name('toggle');
    });

    Route::prefix('admin/pengumuman')->name('admin.announcements.')->middleware(['permission:announcements.manage', 'system.admin:settings'])->group(function (): void {
        Route::get('/', [AnnouncementController::class, 'index'])->name('index');
        Route::post('/', [AnnouncementController::class, 'store'])->middleware('not.impersonating')->name('store');
        Route::put('/{announcement}', [AnnouncementController::class, 'update'])->middleware('not.impersonating')->name('update');
        Route::delete('/{announcement}', [AnnouncementController::class, 'destroy'])->middleware('not.impersonating')->name('destroy');
    });

    Route::prefix('admin/roles')->name('roles.')->middleware(['permission:roles.view', 'system.admin:roles'])->group(function () {
        Route::get('/', [RoleAdministrationController::class, 'index'])->name('index');
        Route::middleware('not.impersonating')->group(function () {
            Route::post('/', [RoleAdministrationController::class, 'store'])->middleware('permission:roles.create')->name('store');
            Route::put('/{role}', [RoleAdministrationController::class, 'update'])->middleware('permission:roles.update')->name('update');
            Route::put('/{role}/permissions', [RoleAdministrationController::class, 'updatePermissions'])->middleware('permission:roles.assign_permissions')->name('permissions.update');
        });
    });

    Route::get('/admin/sales-lead-targets', [SalesLeadTargetController::class, 'index'])
        ->middleware('permission:sales_pocketbook.targets_manage')
        ->name('sales-lead-targets.index');
    Route::post('/admin/sales-lead-targets', [SalesLeadTargetController::class, 'store'])
        ->middleware(['permission:sales_pocketbook.targets_manage', 'not.impersonating'])
        ->name('sales-lead-targets.store');
    Route::post('/admin/sales-lead-targets/bulk', [SalesLeadTargetController::class, 'bulkStore'])
        ->middleware(['permission:sales_pocketbook.targets_manage', 'not.impersonating'])
        ->name('sales-lead-targets.bulk-store');

    Route::middleware('permission:organization.view')->group(function () {
        Route::get('/organization', [OrganizationWorkspaceController::class, 'index'])->name('organization.index');
        Route::patch('/organization/users/{user}/move', [OrganizationWorkspaceController::class, 'move'])
            ->middleware(['permission:organization.move_user', 'not.impersonating'])
            ->name('organization.move');
        Route::patch('/organization/team-chart/users/{user}/move-coordinator', [OrganizationWorkspaceController::class, 'moveSalesToCoordinator'])
            ->middleware('not.impersonating')
            ->name('organization.team-chart.move-sales');
        Route::patch('/organization/team-chart/coordinators/{user}/replace-coordinator', [OrganizationWorkspaceController::class, 'replaceCoordinator'])
            ->middleware('not.impersonating')
            ->name('organization.team-chart.replace-coordinator');
        Route::patch('/organization/users/{user}/unit', [OrganizationWorkspaceController::class, 'moveToUnit'])
            ->middleware(['permission:organization.move_user', 'not.impersonating'])
            ->name('organization.move-unit');
        Route::delete('/organization/users/{user}/structure', [OrganizationWorkspaceController::class, 'removeFromStructure'])
            ->middleware(['permission:organization.move_user', 'not.impersonating'])
            ->name('organization.remove-structure');
    });

    Route::prefix('workspace')->name('workspace-v2.')->middleware('workspace.v2')->group(function () {
        Route::get('/', [WorkspaceController::class, 'dashboard'])->name('dashboard');
        Route::get('/lead', [WorkspaceController::class, 'lead'])->name('lead');
        Route::get('/nup', [WorkspaceController::class, 'nup'])->name('nup');
        Route::middleware('operational.module:consumer_progress')->group(function () {
            Route::get('/transaksi', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->name('transactions');
            Route::get('/transaksi/data-konsumen', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->defaults('view', 'data-konsumen')->name('transactions.data-konsumen');
            Route::post('/transaksi/data-konsumen', [WorkspaceController::class, 'storeConsumer'])->middleware(['permission:consumer_progress.manage', 'not.impersonating'])->name('transactions.data-konsumen.store');
            Route::get('/transaksi/psjb', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->defaults('view', 'psjb')->name('transactions.psjb');
            Route::get('/transaksi/bi-checking', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->defaults('view', 'bi-checking')->name('transactions.bi-checking');
            Route::get('/transaksi/pemberkasan', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->defaults('view', 'pemberkasan')->name('transactions.pemberkasan');
            Route::get('/transaksi/proses-bank', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->defaults('view', 'proses-bank')->name('transactions.proses-bank');
            Route::get('/transaksi/ppjb-dev', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->defaults('view', 'ppjb-dev')->name('transactions.ppjb-dev');
            Route::get('/transaksi/akad', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->defaults('view', 'akad')->name('transactions.akad');
            Route::get('/transaksi/bast', [WorkspaceController::class, 'transactions'])->middleware('permission:consumer_progress.view')->defaults('view', 'bast')->name('transactions.bast');
            Route::get('/transaksi/data-konsumen/create', [WorkspaceController::class, 'consumerForm'])->middleware('permission:consumer_progress.manage')->name('transactions.data-konsumen.create');
            Route::get('/transaksi/{consumerApplication}/input/{process}', [WorkspaceController::class, 'processForm'])->middleware('permission:consumer_progress.manage')->name('transactions.process-form');
            Route::get('/transaksi/{consumerApplication}', [WorkspaceController::class, 'transactionDetail'])->middleware('permission:consumer_progress.view')->name('transaction.detail');
            Route::get('/mundur', [WorkspaceController::class, 'aggregate'])->middleware('permission:consumer_progress.view')->defaults('workspace', 'mundur')->name('mundur');
            Route::get('/kendala', [WorkspaceController::class, 'aggregate'])->middleware('permission:consumer_progress.view')->defaults('workspace', 'kendala')->name('kendala');
            Route::get('/garansi', [WorkspaceController::class, 'aggregate'])->middleware('permission:consumer_progress.view')->defaults('workspace', 'garansi')->name('garansi');
            Route::get('/selesai', [WorkspaceController::class, 'aggregate'])->middleware('permission:consumer_progress.view')->defaults('workspace', 'selesai')->name('selesai');
        });
        Route::get('/aktivitas', [WorkspaceController::class, 'activity'])->name('activity');
        Route::get('/tugas', [WorkspaceController::class, 'activity'])->name('tasks');
        Route::get('/notifikasi', [WorkspaceController::class, 'activity'])->name('notifications');
        Route::get('/laporan', [WorkspaceController::class, 'reports'])->name('reports');
        Route::get('/pengaturan', [WorkspaceController::class, 'settings'])->name('settings');
    });

    Route::get('/comments', [CommentController::class, 'index'])->middleware(['permission:comments.view', 'throttle:120,1'])->name('comments.index');
    Route::post('/comments', [CommentController::class, 'store'])->middleware(['permission:comments.view', 'throttle:30,1'])->name('comments.store');
    Route::get('/comments/mentionable-users', [CommentController::class, 'mentionableUsers'])->middleware(['permission:comments.mention', 'throttle:120,1'])->name('comments.mentionable-users');
    Route::get('/comments/thread/{alias}/{id}', [CommentThreadController::class, 'show'])->middleware('permission:comments.view')->name('comments.thread');
    Route::patch('/comments/{comment}', [CommentController::class, 'update'])->middleware(['permission:comments.view', 'throttle:60,1'])->name('comments.update');
    Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->middleware(['permission:comments.view', 'throttle:60,1'])->name('comments.destroy');
    Route::post('/comments/{comment}/restore', [CommentController::class, 'restore'])->middleware(['permission:comments.moderate', 'throttle:60,1'])->name('comments.restore');
    Route::get('/comments/{comment}/history', [CommentController::class, 'history'])->middleware(['permission:comments.view', 'throttle:120,1'])->name('comments.history');
    Route::post('/comments/{comment}/moderate', [CommentModerationController::class, 'store'])->middleware(['permission:comments.moderate', 'throttle:60,1'])->name('comments.moderate');

    Route::middleware('module.maintenance:sales_pocketbook')->group(function () {
        Route::prefix('sales-attendance/leaves')->name('sales-attendance.leaves.')->group(function (): void {
            Route::middleware('permission:sales_attendance.request_leave')->group(function (): void {
                Route::get('/', [SalesAttendanceLeaveController::class, 'index'])->name('index');
                Route::post('/', [SalesAttendanceLeaveController::class, 'store'])->middleware('not.impersonating')->name('store');
                Route::post('/{leave}/cancel', [SalesAttendanceLeaveController::class, 'cancel'])->middleware('not.impersonating')->name('cancel');
            });
            Route::get('/{leave}/photo', [SalesAttendanceLeaveController::class, 'photo'])
                ->middleware('permissions.any:sales_attendance.request_leave,sales_attendance.approve_leave')->name('photo');
        });
        Route::prefix('sales-attendance-approvals')->name('sales-attendance-approvals.')->middleware('permission:sales_attendance.approve_leave')->group(function (): void {
            Route::get('/', [SalesAttendanceLeaveController::class, 'approvals'])->name('index');
            Route::post('/{leave}/approve', [SalesAttendanceLeaveController::class, 'approve'])->middleware('not.impersonating')->name('approve');
            Route::post('/{leave}/reject', [SalesAttendanceLeaveController::class, 'reject'])->middleware('not.impersonating')->name('reject');
        });

        Route::get('/buku-saku-sales/onboarding', [SalesPocketbookOnboardingController::class, 'show'])->middleware('permission:sales_pocketbook.view_own')->name('sales-pocketbook.onboarding.show');
        Route::post('/buku-saku-sales/onboarding/skip', [SalesPocketbookOnboardingController::class, 'skip'])->middleware('permission:sales_pocketbook.view_own')->name('sales-pocketbook.onboarding.skip');
        Route::post('/buku-saku-sales/onboarding/complete', [SalesPocketbookOnboardingController::class, 'complete'])->middleware('permission:sales_pocketbook.view_own')->name('sales-pocketbook.onboarding.complete');
        Route::post('/buku-saku-sales/onboarding/replay', [SalesPocketbookOnboardingController::class, 'replay'])->middleware('permission:sales_pocketbook.view_own')->name('sales-pocketbook.onboarding.replay');
        Route::get('/buku-saku-sales', [SalesPocketbookController::class, 'index'])->name('sales-pocketbook.index');
        Route::get('/sales-fee-reports', [SalesFeeReportController::class, 'index'])->middleware('permission:sales_pocketbook.export')->name('sales-fee-reports.index');
        Route::get('/sales-fee-reports/export', [SalesFeeReportController::class, 'export'])->middleware('permission:sales_pocketbook.export')->name('sales-fee-reports.export');
        Route::get('/sales-fee-reports/{salesUser}/{project}', [SalesFeeReportController::class, 'show'])->middleware('permission:sales_pocketbook.export')->name('sales-fee-reports.show');
        Route::get('/sales-fee-reports/{salesUser}/{project}/print', [SalesFeeReportController::class, 'print'])->middleware('permission:sales_pocketbook.export')->name('sales-fee-reports.print');
        Route::get('/buku-saku-sales/supervisor/agenda-export', [SupervisorSalesPocketbookController::class, 'agendaExport'])->middleware('permission:sales_pocketbook.export_team')->name('sales-pocketbook.supervisor-monitoring.agenda-export');
        Route::get('/buku-saku-sales/supervisor/lead-export', [SupervisorSalesPocketbookController::class, 'leadExport'])->middleware('permission:sales_pocketbook.export_team')->name('sales-pocketbook.supervisor-monitoring.lead-export');
        Route::get('/buku-saku-sales/export', [SalesPocketbookController::class, 'export'])->middleware('permission:sales_pocketbook.export')->name('sales-pocketbook.export');
        Route::post('/buku-saku-sales/lifecycle-sync', [SalesLeadLifecycleSyncController::class, 'sync'])->middleware(['operational.module:spreadsheet_sync', 'permission:sales_pocketbook.sync'])->name('sales-pocketbook.lifecycle-sync');
        Route::post('/buku-saku-sales/lead-bridge/sync', [SalesLeadLifecycleSyncController::class, 'bridgeSync'])->middleware(['operational.module:spreadsheet_sync', 'permission:sales_pocketbook.sync'])->name('sales-pocketbook.lead-bridge-sync');
        Route::get('/buku-saku-sales/lifecycle-sync/status', [SalesLeadLifecycleSyncController::class, 'status'])->middleware('operational.module:spreadsheet_sync')->name('sales-pocketbook.lifecycle-sync.status');
        Route::get('/buku-saku-sales/lifecycle-reconciliations', [SalesLeadLifecycleSyncController::class, 'reconciliations'])->middleware(['operational.module:spreadsheet_sync', 'permission:sales_pocketbook.reconcile'])->name('sales-pocketbook.lifecycle-reconciliations.index');
        Route::get('/buku-saku-sales/agendas/workspace', [SalesAgendaController::class, 'index'])->middleware('permission:sales_pocketbook.view_own')->name('sales-agendas.index');
        Route::get('/buku-saku-sales/agendas/export', SalesAgendaExportController::class)->middleware('permission:sales_pocketbook.export_own')->name('sales-agendas.export');
        Route::get('/buku-saku-sales/agendas/{agenda}', [SalesAgendaController::class, 'show'])->middleware('permission:sales_pocketbook.view_own')->name('sales-agendas.show');
        Route::post('/buku-saku-sales/agendas', [SalesAgendaController::class, 'store'])->middleware('permissions.any:sales_pocketbook.manage_own,sales_pocketbook.view_branch')->name('sales-agendas.store');
        Route::post('/buku-saku-sales/agendas/submit', [SalesAgendaController::class, 'submit'])->middleware('permission:sales_pocketbook.manage_own')->name('sales-agendas.submit');
        Route::patch('/buku-saku-sales/agendas/{agenda}/plan', [SalesAgendaController::class, 'updatePlan'])->middleware('permissions.any:sales_pocketbook.manage_own,sales_pocketbook.view_branch')->name('sales-agendas.plan.update');
        Route::patch('/buku-saku-sales/agendas/{agenda}/submitted-plan', [SalesAgendaController::class, 'updateSubmittedPlan'])->middleware('permissions.any:sales_pocketbook.manage_own,sales_pocketbook.view_branch')->name('sales-agendas.submitted-plan.update');
        Route::delete('/buku-saku-sales/agendas/{agenda}/plan', [SalesAgendaController::class, 'deletePlan'])->middleware(['permissions.any:sales_pocketbook.manage_own,sales_pocketbook.view_branch', 'not.impersonating'])->name('sales-agendas.plan.destroy');
        Route::patch('/buku-saku-sales/agendas/{agenda}', [SalesAgendaController::class, 'update'])->middleware('permission:sales_pocketbook.manage_own')->name('sales-agendas.update');
        Route::post('/buku-saku-sales/agendas/{agenda}/tasks', [SalesAgendaTaskController::class, 'store'])->middleware('permission:sales_pocketbook.manage_own')->name('sales-agendas.tasks.store');
        Route::patch('/buku-saku-sales/agendas/{agenda}/tasks/{task}', [SalesAgendaTaskController::class, 'update'])->middleware('permission:sales_pocketbook.manage_own')->name('sales-agendas.tasks.update');
        Route::delete('/buku-saku-sales/agendas/{agenda}/tasks/{task}', [SalesAgendaTaskController::class, 'destroy'])->middleware('permission:sales_pocketbook.manage_own')->name('sales-agendas.tasks.destroy');
        Route::post('/buku-saku-sales/agendas/{agenda}/reschedule', [SalesAgendaController::class, 'reschedule'])->middleware('permission:sales_pocketbook.manage_own')->name('sales-agendas.reschedule');
        Route::post('/buku-saku-sales/agendas/{agenda}/evidence', [SalesAgendaEvidenceController::class, 'store'])->middleware('permission:sales_pocketbook.manage_own')->name('sales-agendas.evidence.store');
        Route::get('/buku-saku-sales/agendas/{agenda}/evidence/{evidence}', [SalesAgendaEvidenceController::class, 'show'])->name('sales-agendas.evidence.show');
        Route::delete('/buku-saku-sales/agendas/{agenda}/evidence/{evidence}', [SalesAgendaEvidenceController::class, 'destroy'])->middleware('permission:sales_pocketbook.manage_own')->name('sales-agendas.evidence.destroy');
        Route::match(['post', 'delete'], '/buku-saku-sales/agendas/{agenda}/cleanup', [SalesAgendaEvidenceController::class, 'cleanup'])->name('sales-agendas.cleanup');
        Route::get('/buku-saku-sales/agenda-evidence-archives', [SalesAgendaEvidenceArchiveController::class, 'index'])->middleware('permission:sales_pocketbook.manage_branch')->name('sales-agendas.evidence-archives.index');
        Route::post('/buku-saku-sales/agenda-evidence-archives/build', [SalesAgendaEvidenceArchiveController::class, 'build'])->middleware('permission:sales_pocketbook.manage_branch')->name('sales-agendas.evidence-archives.build');
        Route::get('/buku-saku-sales/agenda-evidence-archives/{archive}/download', [SalesAgendaEvidenceArchiveController::class, 'download'])->middleware('permission:sales_pocketbook.manage_branch')->name('sales-agendas.evidence-archives.download');
        Route::post('/buku-saku-sales/agenda-evidence-archives/purge', [SalesAgendaEvidenceArchiveController::class, 'purge'])->middleware('permission:sales_pocketbook.manage_all')->name('sales-agendas.evidence-archives.purge');
        Route::get('/buku-saku-sales/input', [SalesLeadController::class, 'create'])->name('sales-leads.create');
        Route::get('/buku-saku-sales/duplicate-phone', [SalesLeadController::class, 'duplicatePhone'])->name('sales-leads.duplicate-phone');
        Route::get('/buku-saku-sales/branches/{branch}/lead-options', SalesLeadOptionController::class)->name('sales-leads.options');
        Route::get('/buku-saku-sales/leads/export', [CoordinatorSalesLeadWorkspaceController::class, 'export'])->middleware('permission:sales_pocketbook.export_team')->name('coordinator-leads.export');
        Route::post('/buku-saku-sales/coordinator/agenda-reminders', [CoordinatorSalesLeadWorkspaceController::class, 'remind'])->middleware('permissions.any:sales_pocketbook.manage_team,sales_pocketbook.view_branch')->name('coordinator-agenda-reminders.store');
        Route::post('/buku-saku-sales/coordinator/agendas/{agenda}/change-request', [CoordinatorSalesLeadWorkspaceController::class, 'changeRequest'])->middleware('permissions.any:sales_pocketbook.manage_team,sales_pocketbook.view_branch')->name('coordinator-agendas.change-request');
        Route::post('/buku-saku-sales/coordinator/agendas/{agenda}/pindah-koordinator', [CoordinatorSalesLeadWorkspaceController::class, 'moveAgenda'])->middleware(['permissions.any:sales_pocketbook.manage_team,sales_pocketbook.view_branch', 'not.impersonating'])->name('coordinator-agendas.move');
        Route::delete('/buku-saku-sales/coordinator/agendas/{agenda}/hapus-koordinator', [CoordinatorSalesLeadWorkspaceController::class, 'deleteAgenda'])->middleware(['permissions.any:sales_pocketbook.manage_team,sales_pocketbook.view_branch', 'not.impersonating'])->name('coordinator-agendas.delete');
        Route::get('/buku-saku-sales/projects/{project}/promo-options', [SalesLeadOptionController::class, 'promos'])->name('sales-leads.promo-options');
        Route::post('/buku-saku-sales/leads/sync', [CoordinatorSalesLeadWorkspaceController::class, 'push'])->middleware(['operational.module:spreadsheet_sync', 'permission:sales_pocketbook.sync'])->name('coordinator-leads.sync');
        Route::post('/buku-saku-sales/leads/transfers', [SalesLeadTransferController::class, 'store'])->middleware(['permission:sales_pocketbook.manage_team', 'not.impersonating'])->name('sales-leads.transfers.store');
        Route::post('/buku-saku-sales/coordinator/leads/transfers', [CoordinatorSalesLeadWorkspaceController::class, 'transfer'])->middleware(['permission:sales_pocketbook.manage_team', 'not.impersonating'])->name('coordinator-leads.transfers.store');
        Route::get('/buku-saku-sales/leads/unowned-queue', [SalesLeadTransferController::class, 'queue'])->name('sales-leads.unowned-queue');
        Route::post('/buku-saku-sales/leads', [SalesLeadController::class, 'store'])->name('sales-leads.store');
        Route::get('/buku-saku-sales/leads/{sales_lead}', [SalesLeadController::class, 'show'])->name('sales-leads.show');
        Route::patch('/buku-saku-sales/leads/{sales_lead}/complete', SalesLeadCompletionController::class)->middleware('permission:sales_pocketbook.manage_own')->name('sales-leads.complete');
        Route::get('/buku-saku-sales/leads/{sales_lead}/edit', [SalesLeadController::class, 'edit'])->name('sales-leads.edit');
        Route::put('/buku-saku-sales/leads/{sales_lead}', [SalesLeadController::class, 'update'])->name('sales-leads.update');
        Route::delete('/buku-saku-sales/leads/{sales_lead}', [SalesLeadController::class, 'destroy'])->middleware('not.impersonating')->name('sales-leads.destroy');
        Route::patch('/buku-saku-sales/leads/{sales_lead}/stage', [SalesLeadStageController::class, 'update'])->middleware('not.impersonating')->name('sales-leads.stage.update');
        Route::patch('/buku-saku-sales/leads/{sales_lead}/lifecycle-status', [SalesLeadLifecycleController::class, 'updateStatus'])->name('sales-leads.lifecycle-status.update');
        Route::post('/buku-saku-sales/leads/{sales_lead}/site-visits', [SalesLeadLifecycleController::class, 'siteVisit'])->name('sales-leads.site-visits.store');
        Route::post('/buku-saku-sales/leads/{sales_lead}/utj', [SalesLeadLifecycleController::class, 'markUtj'])->name('sales-leads.utj.store');
        Route::patch('/buku-saku-sales/leads/{sales_lead}/site-visits/{site_visit}', [SalesLeadLifecycleController::class, 'updateSiteVisit'])->name('sales-leads.site-visits.update');
        Route::post('/buku-saku-sales/leads/{sales_lead}/consumer', [SalesLeadLifecycleController::class, 'consumer'])->middleware('operational.module:consumer_progress')->name('sales-leads.consumer.store');
        Route::post('/buku-saku-sales/leads/{sales_lead}/slik', [SalesLeadLifecycleController::class, 'slik'])->name('sales-leads.slik.store');
        Route::patch('/buku-saku-sales/leads/{sales_lead}/slik/{slik_attempt}/reject', [SalesLeadLifecycleController::class, 'rejectSlik'])->name('sales-leads.slik.reject');
        Route::post('/buku-saku-sales/leads/{sales_lead}/freelance', [SalesLeadLifecycleController::class, 'freelance'])->name('sales-leads.freelance.store');
        Route::post('/sales-reminders/dismiss', [SalesDailyReminderController::class, 'dismiss'])->name('sales-reminders.dismiss');
    });

    Route::post('/presence/heartbeat', [PresenceController::class, 'heartbeat'])->middleware('throttle:180,1')->name('presence.heartbeat');
    Route::get('/presence', [PresenceController::class, 'index'])->middleware('throttle:240,1')->name('presence.index');
    Route::delete('/presence', [PresenceController::class, 'destroy'])->middleware('throttle:180,1')->name('presence.destroy');

    Route::get('/notifications', [NotificationController::class, 'index'])->middleware('throttle:120,1')->name('notifications.index');
    Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');

    Route::get('/pengumuman/{announcement}', [AnnouncementController::class, 'show'])->name('announcements.show');
    Route::post('/pengumuman/{announcement}/dibaca', [AnnouncementController::class, 'read'])->middleware('not.impersonating')->name('announcements.read');

    Route::get('/ai-chat', [AiChatController::class, 'index'])->name('ai-chat.index');
    Route::get('/ai-chat/{conversation}', [AiChatController::class, 'show'])->name('ai-chat.show');
    Route::post('/ai-chat', [AiChatController::class, 'chat'])->middleware('throttle:30,60')->name('ai-chat.chat');
    Route::delete('/ai-chat/{conversation}', [AiChatController::class, 'destroy'])->name('ai-chat.destroy');

    Route::bind('content_calendar', fn ($value) => ContentItem::findOrFail($value));
    Route::middleware('module.maintenance:work_planner')->group(function () {
        Route::get('content-calendar/export', [ContentCalendarController::class, 'export'])->middleware('permission:work_planner.export')->name('content-calendar.export');
        Route::get('content-calendar/export-template', [ContentCalendarController::class, 'exportTemplate'])->middleware('permission:work_planner.export')->name('content-calendar.export-template');
        Route::get('content-calendar/import', [ContentCalendarController::class, 'import'])->middleware('permission:work_planner.create')->name('content-calendar.import');
        Route::post('content-calendar/import', [ContentCalendarController::class, 'importStore'])->middleware('permission:work_planner.create')->name('content-calendar.import-store');
        Route::get('content-calendar/{content_calendar}/detail', [ContentCalendarController::class, 'detail'])->name('content-calendar.detail');
        Route::patch('content-calendar/{content_calendar}/status', [ContentCalendarController::class, 'updateStatus'])->middleware('permission:work_planner.update')->name('content-calendar.update-status');
        Route::post('content-calendar/bulk-update', [ContentCalendarController::class, 'bulkUpdate'])->middleware('permission:work_planner.update')->name('content-calendar.bulk-update');
        Route::post('content-calendar/bulk-delete', [ContentCalendarController::class, 'bulkDelete'])->middleware('permission:work_planner.update')->name('content-calendar.bulk-delete');
        Route::get('content-calendar', [ContentCalendarController::class, 'index'])->name('content-calendar.index');
        Route::get('content-calendar/create', [ContentCalendarController::class, 'create'])->middleware('permission:work_planner.create')->name('content-calendar.create');
        Route::post('content-calendar', [ContentCalendarController::class, 'store'])->middleware('permission:work_planner.create')->name('content-calendar.store');
        Route::get('content-calendar/{content_calendar}', [ContentCalendarController::class, 'show'])->name('content-calendar.show');
        Route::get('content-calendar/{content_calendar}/edit', [ContentCalendarController::class, 'edit'])->middleware('permission:work_planner.update')->name('content-calendar.edit');
        Route::match(['put', 'patch'], 'content-calendar/{content_calendar}', [ContentCalendarController::class, 'update'])->middleware('permission:work_planner.update')->name('content-calendar.update');
        Route::delete('content-calendar/{content_calendar}', [ContentCalendarController::class, 'destroy'])->middleware('permission:work_planner.update')->name('content-calendar.destroy');
    });

    Route::middleware(['module.maintenance:database', 'operational.module:database'])->group(function () {
        Route::get('/database', [DatabaseController::class, 'index'])->middleware('permission:database.view')->name('database.index');
        Route::get('/database/consumer/{branch}', [DatabaseController::class, 'consumer'])->middleware('permission:database.view')->name('database.consumer');
        Route::get('/database/state/{branch}', [DatabaseController::class, 'state'])->middleware('permission:database.view')->name('database.state');
        Route::get('/database/sheet/{branchId}/{sheetName}', [DatabaseController::class, 'sheetData'])->middleware('permission:database.view')->name('database.sheet');
        Route::post('/database/sync', [DatabaseController::class, 'sync'])->middleware(['operational.module:spreadsheet_sync', 'permission:database.sync'])->name('database.sync');
        Route::get('/database/sync/status', [DatabaseController::class, 'syncStatus'])->middleware(['operational.module:spreadsheet_sync', 'permission:database.sync'])->name('database.sync-status');
        Route::post('/database/records', [DatabaseController::class, 'store'])->middleware(['operational.module:spreadsheet_sync', 'permission:database.edit'])->name('database.records.store');
        Route::put('/database/records/{record}', [DatabaseController::class, 'update'])->middleware(['operational.module:spreadsheet_sync', 'permission:database.edit'])->name('database.records.update');
        Route::delete('/database/records/{record}', [DatabaseController::class, 'destroy'])->middleware(['operational.module:spreadsheet_sync', 'permission:database.edit'])->name('database.records.destroy');
        Route::post('/database/import/preview', [DatabaseController::class, 'importPreview'])->middleware(['operational.module:spreadsheet_sync', 'permission:database.edit'])->name('database.import.preview');
        Route::post('/database/import', [DatabaseController::class, 'importSave'])->middleware(['operational.module:spreadsheet_sync', 'permission:database.edit'])->name('database.import.save');
    });

    Route::prefix('admin/migrations/marison')->name('admin.marison-migrations.')->middleware(['module.maintenance:database', 'operational.module:database', 'can:manageMarisonMigration'])->group(function () {
        Route::get('/', [MarisonMigrationController::class, 'create'])->name('create');
        Route::get('/history', [MarisonMigrationController::class, 'history'])->name('history');
        Route::post('/mappings', [MarisonMigrationController::class, 'storeMapping'])->middleware('not.impersonating')->name('mappings.store');
        Route::post('/preview', [MarisonMigrationController::class, 'preview'])->middleware('not.impersonating')->name('preview');
        Route::get('/batches/{marisonImportBatch}', [MarisonMigrationController::class, 'show'])->name('batches.show');
        Route::post('/batches/{marisonImportBatch}/confirm', [MarisonMigrationController::class, 'confirm'])->middleware('not.impersonating')->name('batches.confirm');
    });

    Route::prefix('admin/migrations/marison')->name('admin.marison-migrations.')->middleware(['module.maintenance:consumer_progress', 'operational.module:consumer_progress', 'permission:consumer_migration.reconcile'])->group(function () {
        Route::get('/reconciliation', [ConsumerMigrationReconciliationController::class, 'index'])->name('reconciliation.index');
        Route::get('/reconciliation/{reconciliation}', [ConsumerMigrationReconciliationController::class, 'show'])->name('reconciliation.show');
        Route::post('/reconciliation/{reconciliation}', [ConsumerMigrationReconciliationController::class, 'resolve'])->middleware('not.impersonating')->name('reconciliation.resolve');
    });

    Route::middleware(['module.maintenance:consumer_progress', 'operational.module:consumer_progress'])->group(function () {
        Route::get('/consumer-workspace', [ConsumerDatabaseController::class, 'index'])->middleware('permission:consumer_progress.view')->name('consumer-database.workspace');
        Route::get('/consumer-workspace/create', [ConsumerDatabaseController::class, 'create'])->middleware('permission:consumer_progress.manage')->name('consumer-database.workspace.create');
        Route::post('/consumer-workspace', [ConsumerDatabaseController::class, 'store'])->middleware('not.impersonating')->name('consumer-database.workspace.store');
        Route::get('/consumer-workspace/lead-link/conflicts', [ConsumerDatabaseController::class, 'linkConflicts'])->middleware('permission:consumer_progress.manage')->name('consumer-database.workspace.lead-link-conflicts');
        Route::get('/consumer-workspace/lead-link/conflicts/{conflict}', [ConsumerDatabaseController::class, 'showLinkConflict'])->middleware('permission:consumer_progress.manage')->name('consumer-database.workspace.lead-link-conflict.show');
        Route::post('/consumer-workspace/lead-link/conflicts/{conflict}', [ConsumerDatabaseController::class, 'resolveLinkConflict'])->middleware(['permission:consumer_progress.manage', 'not.impersonating'])->name('consumer-database.workspace.lead-link-conflict.resolve');
        Route::get('/consumer-workspace/lead-link/bulk-legacy/preview', [ConsumerDatabaseController::class, 'previewBulkLegacy'])->middleware('permission:consumer_progress.manage')->name('consumer-database.workspace.bulk-legacy.preview');
        Route::post('/consumer-workspace/lead-link/bulk-legacy', [ConsumerDatabaseController::class, 'storeBulkLegacy'])->middleware(['permission:consumer_progress.manage', 'not.impersonating'])->name('consumer-database.workspace.bulk-legacy.store');
        Route::post('/consumer-workspace/{consumerApplication}/lead-link-decision', [ConsumerDatabaseController::class, 'storeLeadLinkDecision'])->middleware('not.impersonating')->name('consumer-database.workspace.lead-link-decision.store');
        Route::get('/consumer-workspace/link-subject/{subjectType}/{subjectId}', [ConsumerDatabaseController::class, 'showLinkSubject'])->name('consumer-database.workspace.link-subject.show');
        Route::get('/consumer-workspace/link-subject/{subjectType}/{subjectId}/lead-options', [ConsumerDatabaseController::class, 'linkSubjectLeadOptions'])->name('consumer-database.workspace.link-subject.lead-options');
        Route::post('/consumer-workspace/link-subject/{subjectType}/{subjectId}/lead-link-decision', [ConsumerDatabaseController::class, 'storeLeadLinkDecision'])->middleware('not.impersonating')->name('consumer-database.workspace.link-subject.lead-link-decision.store');
        Route::get('/consumer-workspace/{consumerApplication}', [ConsumerDatabaseController::class, 'show'])->middleware('permission:consumer_progress.view')->name('consumer-database.workspace.show');
        Route::get('/nups', [ConsumerNupController::class, 'index'])->middleware('permission:consumer_progress.view')->name('consumer-nups.index');
        Route::get('/nups/create', [ConsumerNupController::class, 'create'])->middleware('permission:consumer_progress.manage')->name('consumer-nups.create');
        Route::post('/nups', [ConsumerNupController::class, 'store'])->middleware('not.impersonating')->name('consumer-nups.store');
        Route::post('/nups/{consumerNup}/convert', [ConsumerNupController::class, 'convert'])->middleware('not.impersonating')->name('consumer-nups.convert');
        Route::post('/konsumen-progress/applications/{consumerApplication}/kembali-ke-nup', [ConsumerNupController::class, 'returnToNup'])->middleware('not.impersonating')->name('consumer-nups.return');
        Route::get('/consumer-process/selesai', [ConsumerProcessController::class, 'selesai'])->middleware('permission:consumer_progress.view')->name('consumer-process.selesai');
        Route::get('/consumer-process/{process}', [ConsumerProcessController::class, 'index'])->middleware('permission:consumer_progress.view')->name('consumer-process.index');
        Route::post('/consumer-process/applications/{consumerApplication}/slik', [ConsumerProcessController::class, 'slik'])->middleware('not.impersonating')->name('consumer-process.slik');
        Route::post('/consumer-process/applications/{consumerApplication}/psjb', [ConsumerProcessController::class, 'psjb'])->middleware('not.impersonating')->name('consumer-process.psjb');
        Route::post('/consumer-process/applications/{consumerApplication}/pemberkasan', [ConsumerProcessController::class, 'pemberkasan'])->middleware('not.impersonating')->name('consumer-process.pemberkasan');
        Route::post('/consumer-process/applications/{consumerApplication}/bank', [ConsumerProcessController::class, 'bank'])->middleware('not.impersonating')->name('consumer-process.bank');
        Route::post('/consumer-process/applications/{consumerApplication}/sp3k', [ConsumerProcessController::class, 'sp3k'])->middleware('not.impersonating')->name('consumer-process.sp3k');
        Route::post('/consumer-process/applications/{consumerApplication}/ppjb', [ConsumerProcessController::class, 'ppjb'])->middleware('not.impersonating')->name('consumer-process.ppjb');
        Route::post('/consumer-process/applications/{consumerApplication}/garansi', [ConsumerProcessController::class, 'warranty'])->middleware('not.impersonating')->name('consumer-process.garansi');
        Route::post('/consumer-process/applications/{consumerApplication}/kendala', [ConsumerProcessController::class, 'issue'])->middleware('not.impersonating')->name('consumer-process.kendala');
        Route::patch('/consumer-process/issues/{consumerIssue}/resolve', [ConsumerProcessController::class, 'resolveIssue'])->middleware('not.impersonating')->name('consumer-issues.resolve');
        Route::get('/consumer-comparison', [ConsumerComparisonController::class, 'index'])->middleware('not.impersonating')->name('consumer-comparison.index');
        Route::get('/consumer-import', [ConsumerPasteImportController::class, 'create'])->middleware('not.impersonating')->name('consumer-import.create');
        Route::get('/consumer-import/projects', [ConsumerPasteImportController::class, 'projects'])->middleware('not.impersonating')->name('consumer-import.projects');
        Route::post('/consumer-import/preview', [ConsumerPasteImportController::class, 'preview'])->middleware('not.impersonating')->name('consumer-import.preview');
        Route::get('/consumer-import/{consumer_import_batch}', [ConsumerPasteImportController::class, 'show'])->middleware('not.impersonating')->name('consumer-import.show');
        Route::post('/consumer-import/nik/{customer}/reveal', [ConsumerPasteImportController::class, 'revealNik'])->middleware('not.impersonating')->name('consumer-import.nik-reveal');
        Route::post('/consumer-import/{consumer_import_batch}/confirm', [ConsumerPasteImportController::class, 'confirm'])->middleware('not.impersonating')->name('consumer-import.confirm');
        Route::post('/consumer-import/{consumer_import_batch}/enrich', [ConsumerPasteImportController::class, 'enrich'])->middleware('not.impersonating')->name('consumer-import.enrich');
        Route::get('/historical-process-import', [ConsumerHistoricalProcessImportController::class, 'create'])->middleware('not.impersonating')->name('historical-process-import.create');
        Route::get('/historical-process-import/projects', [ConsumerHistoricalProcessImportController::class, 'projects'])->middleware('not.impersonating')->name('historical-process-import.projects');
        Route::post('/historical-process-import/preview', [ConsumerHistoricalProcessImportController::class, 'preview'])->middleware('not.impersonating')->name('historical-process-import.preview');
        Route::get('/historical-process-import/{consumer_import_batch}', [ConsumerHistoricalProcessImportController::class, 'show'])->middleware('not.impersonating')->name('historical-process-import.show');
        Route::post('/historical-process-import/{consumer_import_batch}/confirm', [ConsumerHistoricalProcessImportController::class, 'confirm'])->middleware('not.impersonating')->name('historical-process-import.confirm');
        Route::get('/konsumen-progress', [KonsumenProgressController::class, 'index'])->middleware('permission:consumer_progress.view')->name('konsumen-progress.index');
        Route::get('/konsumen-progress/stage', [KonsumenProgressController::class, 'stage'])->middleware('permission:consumer_progress.view')->name('konsumen-progress.stage');
        Route::post('/konsumen-progress/sync', [KonsumenProgressController::class, 'sync'])->middleware(['operational.module:spreadsheet_sync', 'permission:consumer_progress.sync'])->name('konsumen-progress.sync');
        Route::get('/konsumen-progress/sync/status', [KonsumenProgressController::class, 'syncStatus'])->middleware(['operational.module:spreadsheet_sync', 'permission:consumer_progress.sync'])->name('konsumen-progress.sync-status');
        Route::post('/konsumen-progress/applications/{consumer_application}/mundur', [ConsumerLifecycleController::class, 'mundur'])->middleware('not.impersonating')->name('consumer-applications.mundur');
        Route::post('/konsumen-progress/applications/{consumer_application}/pindah-kavling', [ConsumerLifecycleController::class, 'pindahKavling'])->middleware('not.impersonating')->name('consumer-applications.pindah-kavling');
        Route::post('/konsumen-progress/applications/{consumer_application}/ganti-bank', [ConsumerLifecycleController::class, 'gantiBank'])->middleware('not.impersonating')->name('consumer-applications.ganti-bank');
        Route::post('/konsumen-progress/applications/{consumer_application}/ganti-konsumen', [ConsumerLifecycleController::class, 'gantiKonsumen'])->middleware('not.impersonating')->name('consumer-applications.ganti-konsumen');
        Route::post('/konsumen-progress/applications/{consumer_application}/ready100', [ConsumerLifecycleController::class, 'ready100'])->middleware('not.impersonating')->name('consumer-applications.ready100');
        Route::post('/konsumen-progress/applications/{consumer_application}/akad', [ConsumerLifecycleController::class, 'akad'])->middleware('not.impersonating')->name('consumer-applications.akad');
        Route::post('/konsumen-progress/applications/{consumer_application}/bast', [ConsumerLifecycleController::class, 'bast'])->middleware('not.impersonating')->name('consumer-applications.bast');
    });

    Route::middleware(['operational.module:consumer_progress', 'permission:consumer_progress.view'])->group(function () {
        Route::get('historical-process/import', [HistoricalProcessImportController::class, 'create'])->name('historical-process.import.create');
        Route::post('historical-process/import/preview', [HistoricalProcessImportController::class, 'preview'])->middleware('not.impersonating')->name('historical-process.import.preview');
        Route::get('historical-process/import/{historical_process_import_batch}', [HistoricalProcessImportController::class, 'show'])->name('historical-process.import.show');
        Route::post('historical-process/import/{historical_process_import_batch}/confirm', [HistoricalProcessImportController::class, 'confirm'])->middleware('not.impersonating')->name('historical-process.import.confirm');
    });

    Route::get('changelogs', [ChangelogController::class, 'index'])->name('changelogs.index');

    Route::middleware('module.maintenance:promo')->group(function () {
        Route::get('promos', [PromoController::class, 'index'])->name('promos.index');
        Route::get('promos/import', [PromoImportController::class, 'create'])->name('promos.import.create');
        Route::post('promos/import/preview', [PromoImportController::class, 'preview'])->middleware('not.impersonating')->name('promos.import.preview');
        Route::get('promos/import/{promo_import_batch}', [PromoImportController::class, 'show'])->name('promos.import.show');
        Route::post('promos/import/{promo_import_batch}/confirm', [PromoImportController::class, 'confirm'])->middleware('not.impersonating')->name('promos.import.confirm');
        Route::get('promos/create', [PromoController::class, 'create'])->name('promos.create');
        Route::post('promos', [PromoController::class, 'store'])->middleware('not.impersonating')->name('promos.store');
        Route::get('promos/{promo}/edit', [PromoController::class, 'edit'])->name('promos.edit');
        Route::put('promos/{promo}', [PromoController::class, 'update'])->middleware('not.impersonating')->name('promos.update');
        Route::patch('promos/{promo}/toggle', [PromoController::class, 'toggle'])->middleware('not.impersonating')->name('promos.toggle');
    });

    Route::middleware('permission:lead_sources.manage')->group(function () {
        Route::post('lead-sources/bulk-delete', [LeadSourceController::class, 'bulkDestroy'])->name('lead-sources.bulk-destroy');
        Route::post('lead-sources/{leadSource}/toggle-active', [LeadSourceController::class, 'toggleActive'])->name('lead-sources.toggle-active');
        Route::resource('lead-sources', LeadSourceController::class);
    });

    Route::bind('dana_talangan', fn ($v) => DanaTalangan::findOrFail($v));
    Route::middleware('module.maintenance:dana_talangan')->group(function () {
        Route::get('dana-talangan/kavling-options', [DanaTalanganController::class, 'kavlingOptions'])->middleware('permission:bridge_fund.view')->name('dana-talangan.kavling-options');
        Route::get('dana-talangan/consumer-options', [DanaTalanganController::class, 'consumerOptions'])->middleware('permission:bridge_fund.view')->name('dana-talangan.consumer-options');
        Route::post('dana-talangan/{dana_talangan}/payments', [DanaTalanganPaymentController::class, 'store'])->middleware(['permission:bridge_fund.manage', 'not.impersonating'])->name('dana-talangan.payments.store');
        Route::put('dana-talangan/{dana_talangan}/payments/{payment}', [DanaTalanganPaymentController::class, 'update'])->middleware(['permission:bridge_fund.manage', 'not.impersonating'])->name('dana-talangan.payments.update');
        Route::delete('dana-talangan/{dana_talangan}/payments/{payment}', [DanaTalanganPaymentController::class, 'destroy'])->middleware(['permission:bridge_fund.manage', 'not.impersonating'])->name('dana-talangan.payments.destroy');
        Route::get('dana-talangan/{dana_talangan}/payments/{payment}/evidence', [DanaTalanganPaymentController::class, 'evidence'])->middleware('permission:bridge_fund.view')->name('dana-talangan.payments.evidence');
        Route::post('dana-talangan/sync', [DanaTalanganController::class, 'sync'])->middleware(['operational.module:spreadsheet_sync', 'permission:bridge_fund.manage_all', 'can:manageAll,App\\Models\\DanaTalangan', 'not.impersonating'])->name('dana-talangan.sync');
        Route::get('dana-talangan/sync/status', [DanaTalanganController::class, 'syncStatus'])->middleware(['operational.module:spreadsheet_sync', 'permission:bridge_fund.manage_all', 'can:manageAll,App\\Models\\DanaTalangan'])->name('dana-talangan.sync-status');
        Route::get('dana-talangan/reconciliation', [DanaTalanganController::class, 'reconciliation'])->middleware(['operational.module:spreadsheet_sync', 'permission:bridge_fund.manage_all', 'can:manageAll,App\\Models\\DanaTalangan'])->name('dana-talangan.reconciliation');
        Route::post('dana-talangan/reconciliation/{reconciliationItem}/approve', [DanaTalanganController::class, 'approveReconciliation'])->middleware(['operational.module:spreadsheet_sync', 'permission:bridge_fund.manage_all', 'can:manageAll,App\\Models\\DanaTalangan', 'not.impersonating'])->name('dana-talangan.reconciliation.approve');
        Route::post('dana-talangan/{dana_talangan}/retry', [DanaTalanganController::class, 'retry'])->middleware(['operational.module:spreadsheet_sync', 'permission:bridge_fund.manage', 'not.impersonating'])->name('dana-talangan.retry');
        Route::get('dana-talangan/report', [DanaTalanganController::class, 'report'])->middleware('permission:bridge_fund.view')->name('dana-talangan.report');
        Route::get('dana-talangan/report/export', [DanaTalanganController::class, 'exportReport'])->middleware('permission:bridge_fund.export')->name('dana-talangan.report.export');
        Route::get('dana-talangan/export', [DanaTalanganController::class, 'export'])->middleware('permission:bridge_fund.export')->name('dana-talangan.export');
        Route::get('dana-talangan/export-template', [DanaTalanganController::class, 'exportTemplate'])->middleware('permission:bridge_fund.export')->name('dana-talangan.export-template');
        Route::get('dana-talangan/import', [DanaTalanganController::class, 'import'])->middleware('permission:bridge_fund.manage')->name('dana-talangan.import');
        Route::post('dana-talangan/import', [DanaTalanganController::class, 'importStore'])->middleware(['permission:bridge_fund.manage', 'not.impersonating'])->name('dana-talangan.import-store');
        Route::post('dana-talangan/bulk-delete', [DanaTalanganController::class, 'bulkDestroy'])->middleware(['permission:bridge_fund.manage', 'not.impersonating'])->name('dana-talangan.bulk-destroy');
        Route::post('dana-talangan/bulk-update', [DanaTalanganController::class, 'bulkUpdate'])->middleware(['permission:bridge_fund.manage', 'not.impersonating'])->name('dana-talangan.bulk-update');
        Route::get('dana-talangan/{dana_talangan}/detail', [DanaTalanganController::class, 'detail'])->middleware('permission:bridge_fund.view')->name('dana-talangan.detail');
        Route::resource('dana-talangan', DanaTalanganController::class)
            ->middlewareFor(['index', 'show'], 'permission:bridge_fund.view')
            ->middlewareFor(['create', 'edit'], 'permission:bridge_fund.manage')
            ->middlewareFor(['store', 'update', 'destroy'], ['permission:bridge_fund.manage', 'not.impersonating']);
    });

    Route::middleware('module.maintenance:feedback_reports')->group(function () {
        Route::post('feedback-reports', [FeedbackReportController::class, 'store'])->middleware('throttle:10,1')->name('feedback-reports.store');
        Route::get('feedback-reports/history', [FeedbackReportController::class, 'history'])->name('feedback-reports.history');
        Route::get('feedback-reports/{feedbackReport}/screenshot', [FeedbackReportController::class, 'screenshot'])->name('feedback-reports.screenshot');
        Route::get('feedback-reports', [FeedbackReportController::class, 'index'])->middleware('permission:feedback_reports.review')->name('feedback-reports.index');
        Route::get('feedback-reports/{feedbackReport}', [FeedbackReportController::class, 'show'])->middleware('permission:feedback_reports.review')->name('feedback-reports.show');
        Route::patch('feedback-reports/{feedbackReport}', [FeedbackReportController::class, 'review'])->middleware('permission:feedback_reports.review')->name('feedback-reports.review');
    });

    Route::middleware('permission:expenses.manage_categories')->group(function () {
        Route::get('pengeluaran/kategori', [ExpenseCategoryController::class, 'index'])->name('expense-categories.index');
        Route::post('pengeluaran/kategori', [ExpenseCategoryController::class, 'store'])->middleware('not.impersonating')->name('expense-categories.store');
        Route::put('pengeluaran/kategori/{expenseCategory}', [ExpenseCategoryController::class, 'update'])->middleware('not.impersonating')->name('expense-categories.update');
        Route::patch('pengeluaran/kategori/{expenseCategory}/toggle', [ExpenseCategoryController::class, 'toggle'])->middleware('not.impersonating')->name('expense-categories.toggle');
    });

    Route::get('pengeluaran', [ExpenseController::class, 'index'])->middleware('permission:expenses.view')->name('expenses.index');
    Route::get('pengeluaran/create', [ExpenseController::class, 'create'])->middleware('permission:expenses.create')->name('expenses.create');
    Route::post('pengeluaran', [ExpenseController::class, 'store'])->middleware(['permission:expenses.create', 'not.impersonating'])->name('expenses.store');
    Route::get('pengeluaran/projects', [ExpenseController::class, 'projects'])->middleware('permission:expenses.view')->name('expenses.projects');
    Route::get('pengeluaran/export', [ExpenseController::class, 'export'])->middleware('permission:expenses.export')->name('expenses.export');
    Route::get('pengeluaran/{expense}', [ExpenseController::class, 'show'])->middleware('permission:expenses.view')->name('expenses.show');
    Route::get('pengeluaran/{expense}/edit', [ExpenseController::class, 'edit'])->middleware('permission:expenses.update')->name('expenses.edit');
    Route::put('pengeluaran/{expense}', [ExpenseController::class, 'update'])->middleware(['permission:expenses.update', 'not.impersonating'])->name('expenses.update');
    Route::patch('pengeluaran/{expense}/cancel', [ExpenseController::class, 'cancel'])->middleware(['permission:expenses.cancel', 'not.impersonating'])->name('expenses.cancel');

    Route::middleware('role:superadmin')->group(function () {
        Route::resource('changelogs', ChangelogController::class)->except('index');
    });

    Route::get('/admin/system-health', SystemHealthController::class)->middleware('permission:system_health.view')->name('admin.system-health');
    Route::middleware('permission:system.maintenance_manage')->prefix('/admin/maintenance')->name('admin.maintenance.')->group(function () {
        Route::get('/', [OperationalMaintenanceController::class, 'index'])->name('index');
        Route::put('/enable', [OperationalMaintenanceController::class, 'enable'])->middleware('not.impersonating')->name('enable');
        Route::put('/disable', [OperationalMaintenanceController::class, 'disable'])->middleware('not.impersonating')->name('disable');
        Route::middleware('not.impersonating')->prefix('/modules/{module}')->whereIn('module', array_keys(config('oasis_modules')))->name('modules.')->group(function () {
            Route::put('/enable', [ModuleMaintenanceController::class, 'enable'])->name('enable');
            Route::put('/', [ModuleMaintenanceController::class, 'update'])->name('update');
            Route::put('/disable', [ModuleMaintenanceController::class, 'disable'])->name('disable');
        });
    });
    Route::view('/admin/design-system', 'crm.design-system.index')->middleware('can:viewDesignSystem')->name('admin.design-system');
    Route::middleware(['module.maintenance:branches', 'permission:branches.manage', 'system.admin:branches'])->group(function () {
        Route::get('/branches', [BranchController::class, 'index'])->name('branches.index');
        Route::get('/branches/{branch}/edit', [BranchController::class, 'edit'])->name('branches.edit');
        Route::put('/branches/{branch}', [BranchController::class, 'update'])->middleware('not.impersonating')->name('branches.update');
        Route::get('/branches/{branch}/assign', [BranchController::class, 'assignForm'])->name('branches.assign');
        Route::post('/branches/{branch}/assign', [BranchController::class, 'assignStore'])->middleware('not.impersonating')->name('branches.assign-store');
        Route::delete('/branches/{user}/remove-admin', [BranchController::class, 'removeAdmin'])->middleware('not.impersonating')->name('branches.remove-admin');

    });
    Route::middleware(['permission:projects.manage', 'system.admin:projects'])->group(function () {
        Route::bind('project', fn ($v) => LeadMaster::findOrFail($v));
        Route::resource('projects', ProjectController::class)
            ->middleware('module.maintenance:projects')
            ->middlewareFor(['store', 'update', 'destroy'], 'not.impersonating');
        Route::put('/projects/{project}/spreadsheet', [ProjectController::class, 'updateSpreadsheet'])->middleware(['module.maintenance:projects', 'not.impersonating'])->name('projects.spreadsheet.update');
        Route::post('/projects/{project}/spreadsheet/inspect', [ProjectController::class, 'inspectSpreadsheet'])->middleware(['module.maintenance:projects', 'not.impersonating'])->name('projects.spreadsheet.inspect');
        Route::middleware(['module.maintenance:kavling', 'system.admin:kavlings'])->group(function () {
            Route::get('/projects/{project}/kavlings', [KavlingController::class, 'index'])->name('kavlings.index');
            Route::get('/projects/{project}/kavlings/bulk-import', [KavlingController::class, 'bulkImport'])->name('kavlings.bulk-import');
            Route::post('/projects/{project}/kavlings/bulk-store', [KavlingController::class, 'bulkStore'])->middleware('not.impersonating')->name('kavlings.bulk-store');
            Route::delete('/kavlings/{kavling}', [KavlingController::class, 'destroy'])->middleware('not.impersonating')->name('kavlings.destroy');
            Route::post('kavlings/bulk-delete', [KavlingController::class, 'bulkDestroy'])->middleware('not.impersonating')->name('kavlings.bulk-destroy');
        });
    });

    Route::middleware('module.maintenance:users')->prefix('admin-users')->name('admin-users.')->group(function () {
        Route::post('/{target}/impersonate', [ImpersonationController::class, 'start'])->middleware('not.impersonating')->name('impersonate');
        Route::middleware('permissions.all:users.create,users.invite,users.assign_roles,users.assign_branches,users.assign_projects,users.assign_supervisor')->group(function () {
            Route::get('/import', [AdminUserImportController::class, 'create'])->name('import');
            Route::post('/import/preview', [AdminUserImportController::class, 'preview'])->name('import-preview');
            Route::post('/import/confirm', [AdminUserImportController::class, 'confirm'])->middleware('not.impersonating')->name('import-confirm');
            Route::get('/import/template', [AdminUserImportController::class, 'template'])->name('import-template');
            Route::get('/import/history', [AdminUserImportController::class, 'history'])->name('import-history');
            Route::get('/import/batches/{user_import_batch}/result', [AdminUserImportController::class, 'result'])->name('import-result');
            Route::get('/import/batches/{user_import_batch}/credentials', [AdminUserImportController::class, 'credentials'])
                ->middleware(['signed', 'throttle:3,1', 'not.impersonating'])->name('import-credentials');
            Route::get('/import/batches/{user_import_batch}', [AdminUserImportController::class, 'show'])->name('import-batches.show');
        });
        Route::get('/', [AdminUserController::class, 'index'])->middleware('permission:users.view')->name('index');
        Route::get('/sales-proposals', [SalesOnboardingProposalController::class, 'index'])->name('sales-proposals.index');
        Route::get('/sales-proposals/create', [SalesOnboardingProposalController::class, 'create'])->middleware('permission:users.propose_sales')->name('sales-proposals.create');
        Route::post('/sales-proposals', [SalesOnboardingProposalController::class, 'store'])->middleware(['permission:users.propose_sales', 'not.impersonating'])->name('sales-proposals.store');
        Route::post('/sales-proposals/{sales_onboarding_proposal}/approve', [SalesOnboardingProposalController::class, 'approve'])->middleware(['permission:users.approve_sales', 'not.impersonating'])->name('sales-proposals.approve');
        Route::post('/sales-proposals/{sales_onboarding_proposal}/reject', [SalesOnboardingProposalController::class, 'reject'])->middleware(['permission:users.approve_sales', 'not.impersonating'])->name('sales-proposals.reject');
        Route::patch('/sales-proposals/{sales_onboarding_proposal}/cancel', [SalesOnboardingProposalController::class, 'cancel'])->middleware(['permission:users.propose_sales', 'not.impersonating'])->name('sales-proposals.cancel');
        Route::post('/sales-proposals/category-upgrade', [SalesOnboardingProposalController::class, 'storeCategoryUpgrade'])->middleware(['permission:users.propose_sales', 'not.impersonating'])->name('sales-proposals.category-upgrade.store');
        Route::post('/sales-proposals/category-upgrade/{sales_category_upgrade_proposal}/approve', [SalesOnboardingProposalController::class, 'approveCategoryUpgrade'])->middleware(['permission:users.approve_sales', 'not.impersonating'])->name('sales-proposals.category-upgrade.approve');
        Route::post('/sales-proposals/category-upgrade/{sales_category_upgrade_proposal}/reject', [SalesOnboardingProposalController::class, 'rejectCategoryUpgrade'])->middleware(['permission:users.approve_sales', 'not.impersonating'])->name('sales-proposals.category-upgrade.reject');
        Route::patch('/sales-proposals/category-upgrade/{sales_category_upgrade_proposal}/cancel', [SalesOnboardingProposalController::class, 'cancelCategoryUpgrade'])->middleware(['permission:users.propose_sales', 'not.impersonating'])->name('sales-proposals.category-upgrade.cancel');
        Route::get('/create', [AdminUserController::class, 'create'])->middleware('permission:users.create')->name('create');
        Route::post('/', [AdminUserController::class, 'store'])->middleware(['permission:users.create', 'not.impersonating'])->name('store');
        Route::post('/bulk-reset-access', [AdminUserController::class, 'bulkResetAccess'])->middleware(['permission:users.reset_password', 'not.impersonating'])->name('bulk-reset-access');
        Route::get('/{admin_user}', [AdminUserController::class, 'show'])->middleware('permission:users.view')->name('show');
        Route::get('/{admin_user}/edit', [AdminUserController::class, 'edit'])->middleware('permission:users.update')->name('edit');
        Route::put('/{admin_user}', [AdminUserController::class, 'update'])->middleware(['permission:users.update', 'not.impersonating'])->name('update');
        Route::get('/{admin_user}/sales-sheet-identities/{branch}', [SalesSheetIdentityController::class, 'edit'])->middleware('permission:users.update')->name('sales-sheet-identity.edit');
        Route::put('/{admin_user}/sales-sheet-identities/{branch}', [SalesSheetIdentityController::class, 'update'])->middleware(['permission:users.update', 'not.impersonating'])->name('sales-sheet-identity.update');
        Route::post('/{admin_user}/invitation', [AdminUserController::class, 'sendInvitation'])->middleware(['permission:users.invite', 'not.impersonating'])->name('invitation.send');
        Route::post('/{admin_user}/invitation/resend', [AdminUserController::class, 'resendInvitation'])->middleware(['permission:users.invite', 'not.impersonating'])->name('invitation.resend');
        Route::patch('/{admin_user}/invitation/revoke', [AdminUserController::class, 'revokeInvitation'])->middleware(['permission:users.invite', 'not.impersonating'])->name('invitation.revoke');
        Route::patch('/{admin_user}/suspend', [AdminUserController::class, 'suspend'])->middleware(['permission:users.suspend', 'not.impersonating'])->name('suspend');
        Route::patch('/{admin_user}/reactivate', [AdminUserController::class, 'reactivate'])->middleware(['permission:users.reactivate', 'not.impersonating'])->name('reactivate');
        Route::patch('/{admin_user}/deactivate', [AdminUserController::class, 'deactivate'])->middleware(['permission:users.deactivate', 'not.impersonating'])->name('deactivate');
        Route::patch('/{admin_user}/anonymize', [AdminUserController::class, 'anonymize'])->middleware(['permission:users.anonymize', 'not.impersonating'])->name('anonymize');
        Route::patch('/{admin_user}/release-email', [AdminUserController::class, 'releaseEmail'])->middleware(['permission:users.release_email', 'not.impersonating'])->name('release-email');
        Route::delete('/{admin_user}', [AdminUserController::class, 'destroy'])->middleware(['permission:users.delete_permanently', 'not.impersonating'])->name('destroy');
        Route::post('/{admin_user}/reset-access', [AdminUserController::class, 'resetAccess'])->middleware(['permission:users.reset_password', 'not.impersonating'])->name('reset-access');
    });
});

Route::middleware(['auth', 'active', 'verified', 'password.changed', 'operational.maintenance'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';
