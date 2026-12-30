<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\SalesAttendance;
use App\Services\SalesAttendanceRecapService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class SalesAttendanceRecapController extends Controller
{
    public function __construct(private readonly SalesAttendanceRecapService $recap) {}

    public function index(Request $request): HttpResponse
    {
        Gate::authorize('viewRecap', SalesAttendance::class);

        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $branchIds = $this->recap->visibleBranchIds($request->user());
        abort_if($branchIds === [], 403);

        $branchId = isset($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        abort_if($branchId !== null && ! in_array($branchId, $branchIds, true), 403);

        $date = isset($filters['date'])
            ? CarbonImmutable::createFromFormat('Y-m-d', $filters['date'], config('app.timezone'))
            : CarbonImmutable::now(config('app.timezone'));
        $result = $this->recap->rows($request->user(), $date, $branchId, $filters['q'] ?? null);

        return response()->view('crm.sales-attendance-recap.index', [
            'rows' => $result['rows'],
            'summary' => $result['summary'],
            'branches' => Branch::query()->whereIn('id', $branchIds)->orderBy('name')->get(),
            'selectedBranchId' => $branchId,
            'filterDate' => $date->toDateString(),
            'filterName' => $filters['q'] ?? null,
        ]);
    }

    public function photo(SalesAttendance $attendance, string $phase): Response
    {
        Gate::authorize('viewPhoto', $attendance);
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
