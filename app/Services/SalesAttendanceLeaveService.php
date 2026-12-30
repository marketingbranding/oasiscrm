<?php

namespace App\Services;

use App\Models\SalesAttendance;
use App\Models\SalesAttendanceLeave;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class SalesAttendanceLeaveService
{
    public function __construct(
        private readonly AppSettingResolver $settings,
        private readonly SalesWorkCalendarService $calendar,
        private readonly SalesAgendaEvidenceImageService $images,
    ) {}

    /** @param array{type:string,start_date:string,end_date:string,reason:string,photo?:?UploadedFile} $data */
    public function store(User $actor, array $data): void
    {
        $path = null;
        try {
            DB::transaction(function () use ($actor, $data, &$path): void {
                $sales = User::query()->lockForUpdate()->findOrFail($actor->id);
                Gate::forUser($sales)->authorize('create', SalesAttendanceLeave::class);
                $this->validateRange($sales, $data['start_date'], $data['end_date']);

                if (isset($data['photo'])) {
                    $path = $this->images->store($data['photo'])['storage_path'];
                }
                SalesAttendanceLeave::create([
                    'user_id' => $sales->id,
                    'branch_id' => $sales->branch_id,
                    'status' => 'pending',
                    'type' => $data['type'],
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'reason' => $data['reason'],
                    'photo_path' => $path,
                ]);
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk('agenda_evidence')->delete($path);
            }
            throw $exception;
        }
    }

    private function validateRange(User $sales, string $start, string $end): void
    {
        $backdate = $this->settings->int('sales_attendance.leave_backdate_days');
        $max = $this->settings->int('sales_attendance.leave_max_days');
        $today = CarbonImmutable::today(config('app.timezone'));
        if ($start < $today->subDays($backdate)->toDateString()) {
            throw ValidationException::withMessages(['start_date' => "Tanggal mulai paling jauh {$backdate} hari ke belakang."]);
        }

        $days = 0;
        $last = CarbonImmutable::parse($end, $today->timezone);
        for ($day = CarbonImmutable::parse($start, $today->timezone); $day <= $last; $day = $day->addDay()) {
            if ($this->calendar->isFreeDay($day, $sales->branch_id)) {
                continue;
            }
            if (++$days > $max) {
                throw ValidationException::withMessages(['end_date' => "Maksimal {$max} hari kerja per pengajuan."]);
            }
        }
        if ($days === 0) {
            throw ValidationException::withMessages(['end_date' => 'Rentang harus mencakup minimal satu hari kerja.']);
        }

        if (SalesAttendanceLeave::query()->active()->where('user_id', $sales->id)
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)->exists()) {
            throw ValidationException::withMessages(['start_date' => 'Tanggal bertumpuk dengan pengajuan menunggu atau disetujui.']);
        }
        if (SalesAttendance::query()->where('user_id', $sales->id)->whereNotNull('check_in_at')
            ->whereDate('attendance_date', '>=', $start)->whereDate('attendance_date', '<=', $end)->exists()) {
            throw ValidationException::withMessages(['start_date' => 'Sudah ada absen masuk dalam rentang ini.']);
        }
    }

    public function transition(User $actor, SalesAttendanceLeave $leave, string $status, ?string $reason = null): void
    {
        DB::transaction(function () use ($actor, $leave, $status, $reason): void {
            $locked = SalesAttendanceLeave::query()->lockForUpdate()->findOrFail($leave->id);
            $ability = match ($status) {
                'cancelled' => 'cancel',
                'approved', 'rejected' => 'decide',
            };
            Gate::forUser($actor)->authorize($ability, $locked);
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages(['leave' => 'Pengajuan ini sudah diproses.']);
            }
            $locked->update([
                'status' => $status,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'rejection_reason' => $reason,
            ]);
        });
    }
}
