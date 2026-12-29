<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\StoreSalesAttendanceRequest;
use App\Models\SalesAttendance;
use App\Services\SalesAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class SalesAttendanceController extends Controller
{
    public function index(Request $request, SalesAttendanceService $attendance): HttpResponse
    {
        Gate::authorize('view', SalesAttendance::class);
        $state = $attendance->state($request->user(), CarbonImmutable::now(config('app.timezone')));

        return response()
            ->view('crm.sales-attendance.index', [
                'state' => $state,
                'serverDate' => CarbonImmutable::now(config('app.timezone'))->toDateString(),
            ])
            ->header('Permissions-Policy', 'camera=(self), geolocation=(self)');
    }

    public function checkIn(StoreSalesAttendanceRequest $request, SalesAttendanceService $attendance): JsonResponse|RedirectResponse
    {
        Gate::authorize('checkIn', SalesAttendance::class);
        $created = $attendance->checkIn($request->user(), $request->validated(), $request->file('photo'));

        return $request->expectsJson()
            ? response()->json(['attendance' => $created])
            : redirect()->route('sales-attendance.index')->with('success', 'Absen masuk berhasil dicatat.');
    }

    public function checkOut(StoreSalesAttendanceRequest $request, SalesAttendance $attendance, SalesAttendanceService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize('checkOut', $attendance);
        $updated = $service->checkOut($request->user(), $attendance, $request->validated(), $request->file('photo'));

        return $request->expectsJson()
            ? response()->json(['attendance' => $updated])
            : redirect()->route('sales-attendance.index')->with('success', 'Absen pulang berhasil dicatat.');
    }

    public function photo(Request $request, SalesAttendance $attendance, string $phase): Response
    {
        Gate::authorize('photo', $attendance);
        abort_unless(in_array($phase, ['check_in', 'check_out'], true), 404);
        $path = $phase === 'check_in' ? $attendance->check_in_photo_path : $attendance->check_out_photo_path;
        abort_if(! is_string($path) || $path === '', 404);

        return Storage::disk('agenda_evidence')->response(
            $path,
            basename($path),
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }
}
