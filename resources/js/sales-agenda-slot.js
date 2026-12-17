const WEEKDAY_TARGET_MINUTES = 480;

export function isWeekendDate(date) {
    const day = new Date(`${date}T12:00:00`).getDay();

    return day === 0 || day === 6;
}

export function scheduleForDate(date, breakExcludedFrom = null) {
    if (isWeekendDate(date)) {
        return {
            isWeekend: true,
            startTime: null,
            endTime: null,
            breakStart: null,
            breakEnd: null,
            targetMinutes: 0,
            breakExcludedFrom: breakExcludedFrom || null,
            excludeBreak: false,
        };
    }

    const isFriday = new Date(`${date}T12:00:00`).getDay() === 5;

    return {
        isWeekend: false,
        startTime: isFriday ? '07:30' : '08:00',
        endTime: '17:00',
        breakStart: isFriday ? '11:30' : '12:00',
        breakEnd: '13:00',
        targetMinutes: WEEKDAY_TARGET_MINUTES,
        breakExcludedFrom: breakExcludedFrom || null,
        // WP-2.36: istirahat hanya dikurangi untuk tanggal >= batas.
        // Tanpa batas dari server, perilaku lama (dikurangi) dipertahankan.
        excludeBreak: !breakExcludedFrom || date >= breakExcludedFrom,
    };
}

export function formatAgendaTime(minutes) {
    const safeMinutes = Math.max(0, Math.min(Number(minutes) || 0, 24 * 60 - 1));

    return `${String(Math.floor(safeMinutes / 60)).padStart(2, '0')}:${String(safeMinutes % 60).padStart(2, '0')}`;
}

export function resolveAgendaDuration(presetValue, customValue) {
    return String(presetValue || customValue || '');
}

export function calculateAgendaRange({
    date,
    agendas = [],
    startTime,
    endTime,
    schedule = scheduleForDate(date),
    allowOutsideSchedule = false,
}) {
    const start = timeToMinutes(startTime);
    const end = timeToMinutes(endTime);
    const durationMinutes = start === null || end === null ? null : end - start;

    if (start === null || end === null) {
        return invalidResult('Pilih jam mulai dan jam selesai agenda.');
    }

    if (end <= start) {
        return invalidResult('Agenda paling malam sampai jam 23.55. Kalau kegiatannya lanjut lewat tengah malam, buat agenda baru untuk besok mulai jam 00.00.');
    }

    return calculateAgendaSlot({
        date,
        agendas,
        requestedStart: startTime,
        durationMinutes,
        schedule: { ...schedule, endTime: '23:55' },
        allowOutsideSchedule,
    });
}

export function calculateAgendaSlot({
    date,
    agendas = [],
    requestedStart = null,
    durationMinutes,
    schedule = scheduleForDate(date),
    allowOutsideSchedule = false,
}) {
    const duration = Number(durationMinutes);
    if (!Number.isInteger(duration) || duration < 5 || duration % 5 !== 0) {
        return invalidResult('Durasi harus berupa kelipatan 5 menit.');
    }

    const existingAgendas = agendas
        .filter((agenda) => !['cancelled', 'rescheduled'].includes(agenda.status))
        .filter((agenda) => !Boolean(agenda.isOutsideSchedule ?? agenda.is_outside_schedule))
        .map((agenda) => ({
            start: timeToMinutes(agenda.startTime ?? agenda.start_time),
            end: timeToMinutes(agenda.endTime ?? agenda.end_time),
        }))
        .filter((agenda) => agenda.start !== null && agenda.end !== null);

    const normalMinutes = existingAgendas
        .reduce((total, agenda) => total + effectiveMinutes(agenda.start, agenda.end, schedule, date), 0);

    let start = timeToMinutes(requestedStart);
    const automaticStart = start === null;
    if (start === null) {
            if (schedule.isFreeDay || schedule.isWeekend) {
            return invalidResult('Pilih jam mulai untuk agenda hari bebas.');
        }

        start = existingAgendas.reduce(
            (latest, agenda) => Math.max(latest, agenda.end),
            timeToMinutes(schedule.startTime),
        );
    }

    if (!schedule.isFreeDay && !schedule.isWeekend && !allowOutsideSchedule) {
        const workStart = timeToMinutes(schedule.startTime);
        const workEnd = timeToMinutes(schedule.endTime);
        const breakStart = timeToMinutes(schedule.breakStart);
        const breakEnd = timeToMinutes(schedule.breakEnd);

        start = Math.max(start, workStart);
        if (automaticStart && start >= breakStart && start < breakEnd) {
            start = breakEnd;
        }
        if (automaticStart && start < breakStart && start + duration > breakStart) {
            start = breakEnd;
        }

        if (start + duration > workEnd) {
            return invalidResult('Agenda harus selesai sebelum jam 17:00.');
        }

    } else if (start + duration >= 24 * 60) {
        return invalidResult('Agenda paling malam sampai jam 23.55. Kalau kegiatannya lanjut lewat tengah malam, buat agenda baru untuk besok mulai jam 00.00.');
    }

    const end = start + duration;
    const effectiveDuration = effectiveMinutes(start, end, schedule, date);
    const overlaps = !allowOutsideSchedule && existingAgendas.some((agenda) => start < agenda.end && end > agenda.start);
    if (overlaps) {
        return invalidResult('Jam ini bentrok dengan agenda lain. Pilih jam lain.');
    }

    return {
        ok: true,
        startTime: formatAgendaTime(start),
        endTime: formatAgendaTime(end),
        durationMinutes: duration,
        remainingMinutes: schedule.isFreeDay || schedule.isWeekend
            ? null
            : Math.max(0, (schedule.targetMinutes ?? WEEKDAY_TARGET_MINUTES) - normalMinutes - (allowOutsideSchedule ? 0 : effectiveDuration)),
        message: '',
    };
}

function timeToMinutes(value) {
    if (!value || !/^\d{2}:\d{2}$/.test(String(value).slice(0, 5))) {
        return null;
    }

    const [hours, minutes] = String(value).slice(0, 5).split(':').map(Number);
    if (hours > 23 || minutes > 59) {
        return null;
    }

    return (hours * 60) + minutes;
}

function effectiveMinutes(start, end, schedule, date = null) {
    const duration = Math.max(0, end - start);
    if (duration === 0 || schedule.isFreeDay || schedule.isWeekend) {
        return duration;
    }

    if (schedule.excludeBreak === false) {
        return duration;
    }

    if (schedule.breakExcludedFrom && date && date < schedule.breakExcludedFrom) {
        return duration;
    }

    const breakStart = timeToMinutes(schedule.breakStart);
    const breakEnd = timeToMinutes(schedule.breakEnd);
    const breakMinutes = Math.max(0, Math.min(end, breakEnd) - Math.max(start, breakStart));

    return Math.max(0, duration - breakMinutes);
}

function invalidResult(message) {
    return {
        ok: false,
        startTime: null,
        endTime: null,
        durationMinutes: null,
        remainingMinutes: null,
        message,
    };
}
