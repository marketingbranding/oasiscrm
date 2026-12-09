@php
    $isFreeDay = $receiptSummary['schedule']['is_free_day'];
    $schedule = $receiptSummary['schedule'];
    $toMinutes = static function (?string $time): int {
        if (blank($time)) return 0;
        [$hours, $minutes] = array_map('intval', explode(':', substr((string) $time, 0, 5)));
        return ($hours * 60) + $minutes;
    };
    $agendaSlotData = $agendas->map(fn ($agenda): array => [
        'id' => $agenda->id,
        'startTime' => $agenda->start_time ? substr((string) $agenda->start_time, 0, 5) : null,
        'endTime' => $agenda->end_time ? substr((string) $agenda->end_time, 0, 5) : null,
        'durationMinutes' => $agenda->duration_minutes,
        'status' => $agenda->status,
        'isOutsideSchedule' => (bool) $agenda->is_outside_schedule,
    ])->values()->all();
    $defaultDuration = (int) old('duration_minutes', 30);
    $lastEnd = $agendas->filter(fn ($agenda): bool => filled($agenda->end_time))->max(fn ($agenda): int => $toMinutes((string) $agenda->end_time));
    $defaultStartMinutes = filled(old('start_time')) ? $toMinutes((string) old('start_time')) : ($isFreeDay ? null : ($lastEnd ?: $toMinutes($schedule['start_time'])));
    $defaultStart = $defaultStartMinutes !== null ? sprintf('%02d:%02d', intdiv($defaultStartMinutes, 60), $defaultStartMinutes % 60) : '';
    $defaultEnd = $defaultStartMinutes !== null ? sprintf('%02d:%02d', intdiv($defaultStartMinutes + $defaultDuration, 60), ($defaultStartMinutes + $defaultDuration) % 60) : '';
    $defaultRemaining = $defaultStartMinutes !== null && ! $isFreeDay
        ? max(0, (int) ($receiptSummary['target_minutes'] ?? 0) - $agendas->sum('duration_minutes'))
        : null;
@endphp