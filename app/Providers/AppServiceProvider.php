<?php

namespace App\Providers;

use App\Auth\ActiveUserProvider;
use App\Models\Comment;
use App\Models\ConsumerApplication;
use App\Models\ConsumerLegacyIdentity;
use App\Models\ContentItem;
use App\Models\DanaTalangan;
use App\Models\Permission;
use App\Models\SalesAttendance;
use App\Models\SalesAttendanceLeave;
use App\Models\SalesDailyPlan;
use App\Models\SalesLead;
use App\Models\SalesLeadTarget;
use App\Models\User;
use App\Observers\ConsumerApplicationObserver;
use App\Observers\ConsumerLegacyIdentityObserver;
use App\Policies\CommentPolicy;
use App\Policies\ContentItemPolicy;
use App\Policies\DanaTalanganPolicy;
use App\Policies\SalesAttendanceLeavePolicy;
use App\Policies\SalesAttendancePolicy;
use App\Policies\SalesDailyPlanPolicy;
use App\Policies\SalesLeadPolicy;
use App\Policies\SalesLeadTargetPolicy;
use App\Policies\UserPolicy;
use App\Services\AnnouncementService;
use App\Services\CrmAuthorizationService;
use App\Services\ImpersonationService;
use App\Services\ModuleMaintenanceService;
use App\Services\NavigationService;
use App\Services\OrganizationGraphShadowService;
use App\Services\OrganizationScopeService;
use App\Services\SalesAttendanceLeaveAccess;
use App\Services\WorkPlannerReminderService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(OrganizationScopeService::class);
        $this->app->scoped(CrmAuthorizationService::class);
        $this->app->scoped(OrganizationGraphShadowService::class);
    }

    public function boot(): void
    {
        Auth::provider('active-eloquent', fn ($app, array $config) => new ActiveUserProvider($app['hash'], $config['model']));

        ResetPassword::toMailUsing(function (User $user, string $token): MailMessage {
            return (new MailMessage)
                ->subject('Atur ulang kata sandi OASIS')
                ->greeting('Halo '.$user->name.',')
                ->line('Kami menerima permintaan untuk mengatur ulang kata sandi akun OASIS Anda.')
                ->action('Atur ulang kata sandi', url(route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], false)))
                ->line('Tautan reset kata sandi berlaku 60 menit.')
                ->line('Jika Anda tidak meminta pengaturan ulang ini, abaikan email ini.')
                ->salutation('Tim OASIS Marison');
        });

        ConsumerApplication::observe(ConsumerApplicationObserver::class);
        ConsumerLegacyIdentity::observe(ConsumerLegacyIdentityObserver::class);

        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Comment::class, CommentPolicy::class);
        Gate::policy(DanaTalangan::class, DanaTalanganPolicy::class);
        Gate::policy(ContentItem::class, ContentItemPolicy::class);
        Gate::policy(SalesLead::class, SalesLeadPolicy::class);
        Gate::policy(SalesDailyPlan::class, SalesDailyPlanPolicy::class);
        Gate::policy(SalesAttendance::class, SalesAttendancePolicy::class);
        Gate::policy(SalesAttendanceLeave::class, SalesAttendanceLeavePolicy::class);
        Gate::policy(SalesLeadTarget::class, SalesLeadTargetPolicy::class);
        Gate::define('viewDesignSystem', fn (User $user): bool => $user->isSuperadmin());
        Gate::define('manageMarisonMigration', fn (User $user): bool => $user->isSuperadmin());
        Gate::before(function (User $user, string $ability): ?bool {
            return Permission::isRegistered($ability) ? $user->hasPermission($ability) : null;
        });

        View::composer('crm.sales-pocketbook.partials.attendance-recap-link', function (\Illuminate\View\View $view): void {
            $user = Auth::user();
            if ($user?->can('review', SalesAttendanceLeave::class)) {
                $view->with('pendingLeaveCount', app(SalesAttendanceLeaveAccess::class)->pendingCount($user));
            }
        });

        View::composer('layouts.crm', function ($view) {
            $user = Auth::user();
            $impersonationBanner = null;
            $impersonation = app(ImpersonationService::class);
            if ($user && $impersonation->isActive(request())) {
                $target = $impersonation->targetUser(request());
                if ($target?->is($user)) {
                    $target->loadMissing(['role', 'branch']);
                    $impersonationBanner = [
                        'name' => $target->name,
                        'role' => $target->role?->name ?? '-',
                        'branch' => $target->branch?->name ?? '-',
                        'started_at' => request()->session()->get('impersonation.started_at'),
                        'stop_route' => route('impersonation.stop'),
                    ];
                }
            }

            $view->with('impersonationBanner', $impersonationBanner);
            $view->with('moduleMaintenanceContext', request()->attributes->get('module_maintenance_context'));
            if (! $user) {
                $view->with('navigation', [])->with('overdueItems', collect())->with('todayItems', collect())->with('tomorrowItems', collect())->with('needsConfirmation', collect())->with('totalCount', 0)
                    ->with('announcementPopups', collect());

                return;
            }

            $moduleMaintenance = app(ModuleMaintenanceService::class)->enabledMap();

            if ($user->isSales() && request()->boolean('reminder_dismiss_failed')) {
                session()->flash('warning', 'Pengingat belum dapat disembunyikan untuk hari ini. Pengingat mungkin muncul kembali.');
            }

            if (request()->routeIs('admin.design-system')) {
                $view->with('navigation', app(NavigationService::class)->forUser($user, moduleMaintenance: $moduleMaintenance))
                    ->with('overdueItems', collect())->with('todayItems', collect())->with('tomorrowItems', collect())
                    ->with('needsConfirmation', collect())->with('totalCount', 0)
                    ->with('announcementPopups', collect());

                return;
            }

            $plannerReminders = app(WorkPlannerReminderService::class)->forUser($user);
            $overdueItems = $plannerReminders['overdue'];
            $todayItems = $plannerReminders['today'];
            $tomorrowItems = $plannerReminders['tomorrow'];

            $needsConfirmation = $user->isSales()
                ? collect()
                : DanaTalangan::query()
                    ->visibleTo($user)
                    ->where('status', '!=', 'lunas')
                    ->where('konfirmasi_keuangan', false)
                    ->orderBy('tanggal')
                    ->take(10)
                    ->get();

            $overdueEvents = collect();

            $totalCount = $overdueItems->count() + $todayItems->count() + $tomorrowItems->count() + $needsConfirmation->count();
            $navigation = app(NavigationService::class)->forUser($user, moduleMaintenance: $moduleMaintenance);

            $announcementPopups = $impersonation->isActive(request())
                ? collect()
                : app(AnnouncementService::class)->pendingFor($user);

            $view->with(compact('navigation', 'overdueItems', 'todayItems', 'tomorrowItems', 'needsConfirmation', 'totalCount', 'announcementPopups'));
        });
    }
}
