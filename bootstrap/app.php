<?php

use App\Http\Middleware\AllowAttendanceDevicePermissions;
use App\Http\Middleware\AllPermissionsMiddleware;
use App\Http\Middleware\AnyPermissionMiddleware;
use App\Http\Middleware\CheckBranch;
use App\Http\Middleware\CheckRole;
use App\Http\Middleware\EnforceCrmReadOnly;
use App\Http\Middleware\EnforceModuleMaintenance;
use App\Http\Middleware\EnforceOperationalMaintenance;
use App\Http\Middleware\EnsureOperationalModuleEnabled;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureWorkspaceV2Enabled;
use App\Http\Middleware\PermissionMiddleware;
use App\Http\Middleware\RejectImpersonatedRequest;
use App\Http\Middleware\RestrictSalesModuleAccess;
use App\Http\Middleware\SystemAdministrationMiddleware;
use App\Services\HttpErrorLogger;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectUsersTo(fn (Request $request) => route($request->user()?->landingRouteName() ?? 'dashboard'));
        $middleware->alias([
            'attendance.device' => AllowAttendanceDevicePermissions::class,
            'role' => CheckRole::class,
            'branch' => CheckBranch::class,
            'password.changed' => EnsurePasswordChanged::class,
            'active' => EnsureUserIsActive::class,
            'operational.maintenance' => EnforceOperationalMaintenance::class,
            'crm.read-only' => EnforceCrmReadOnly::class,
            'module.maintenance' => EnforceModuleMaintenance::class,
            'permission' => PermissionMiddleware::class,
            'permissions.all' => AllPermissionsMiddleware::class,
            'permissions.any' => AnyPermissionMiddleware::class,
            'not.impersonating' => RejectImpersonatedRequest::class,
            'sales.access' => RestrictSalesModuleAccess::class,
            'workspace.v2' => EnsureWorkspaceV2Enabled::class,
            'operational.module' => EnsureOperationalModuleEnabled::class,
            'system.admin' => SystemAdministrationMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // 405/419 masuk daftar internalDontReport Laravel, jadi reportable tidak
        // akan terpanggil. Pencatatan dilakukan dari renderable (selalu dijalankan
        // saat exception dirender), sebelum respons JSON/view/redirect ditentukan.
        $exceptions->renderable(function (MethodNotAllowedHttpException $exception, Request $request) {
            app(HttpErrorLogger::class)->report($exception, $request, 405);

            if (! $request->isMethodSafe() || $request->expectsJson() || $request->is('api/*')) {
                return null;
            }

            // Routing terjadi sebelum StartSession/auth, jadi user dan flash
            // belum tersedia di sini. Redirect ke route GET /kembali di grup
            // web+auth; di sana sesi aktif dan flash dapat disimpan.
            return redirect()->route('return-home', ['dari' => 405]);
        });

        $exceptions->renderable(function (HttpExceptionInterface $exception, Request $request) {
            if ($exception->getStatusCode() === 419) {
                app(HttpErrorLogger::class)->report($exception, $request, 419);
            }

            return null;
        });
    })->create();
