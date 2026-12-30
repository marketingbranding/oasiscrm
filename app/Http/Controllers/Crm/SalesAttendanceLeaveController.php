<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\StoreSalesAttendanceLeaveRequest;
use App\Models\SalesAttendanceLeave;
use App\Services\AppSettingResolver;
use App\Services\SalesAttendanceLeaveAccess;
use App\Services\SalesAttendanceLeaveService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class SalesAttendanceLeaveController extends Controller
{
    public function __construct(private readonly SalesAttendanceLeaveService $leaves) {}

    public function index(Request $request, AppSettingResolver $settings): Response
    {
        Gate::authorize('create', SalesAttendanceLeave::class);

        return response()->view('crm.sales-attendance.leaves', [
            'leaves' => SalesAttendanceLeave::query()->with('branch')->where('user_id', $request->user()->id)->latest('id')->paginate(15),
            'backdateDays' => $settings->int('sales_attendance.leave_backdate_days'),
            'maxDays' => $settings->int('sales_attendance.leave_max_days'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(StoreSalesAttendanceLeaveRequest $request): RedirectResponse
    {
        $this->leaves->store($request->user(), $request->validated());

        return to_route('sales-attendance.leaves.index')->with('success', 'Pengajuan dikirim untuk disetujui.');
    }

    public function cancel(Request $request, SalesAttendanceLeave $leave): RedirectResponse
    {
        $this->leaves->transition($request->user(), $leave, 'cancelled');

        return to_route('sales-attendance.leaves.index')->with('success', 'Pengajuan dibatalkan.');
    }

    public function approvals(Request $request, SalesAttendanceLeaveAccess $access): Response
    {
        Gate::authorize('review', SalesAttendanceLeave::class);

        return response()->view('crm.sales-attendance.approvals', [
            'leaves' => $access->pending($request->user()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function approve(Request $request, SalesAttendanceLeave $leave): RedirectResponse
    {
        $this->leaves->transition($request->user(), $leave, 'approved');

        return to_route('sales-attendance-approvals.index')->with('success', 'Pengajuan disetujui.');
    }

    public function reject(Request $request, SalesAttendanceLeave $leave): RedirectResponse
    {
        Gate::authorize('decide', $leave);
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:2000']], [
            'rejection_reason.required' => 'Alasan penolakan wajib diisi.',
            'rejection_reason.*' => 'Tulis alasan penolakan maksimal 2.000 karakter.',
        ]);
        $this->leaves->transition($request->user(), $leave, 'rejected', $data['rejection_reason']);

        return to_route('sales-attendance-approvals.index')->with('success', 'Pengajuan ditolak.');
    }

    public function photo(SalesAttendanceLeave $leave): Response
    {
        Gate::authorize('photo', $leave);
        $disk = Storage::disk('agenda_evidence');
        abort_unless($leave->photo_path && $disk->exists($leave->photo_path), 404);

        return $disk->response($leave->photo_path, 'bukti.webp', [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
