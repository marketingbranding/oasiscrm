import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { calculateAgendaRange, calculateAgendaSlot, formatAgendaTime, resolveAgendaDuration, scheduleForDate } from '../../resources/js/sales-agenda-slot.js';
import registerSalesAgendaWorkspace from '../../resources/js/sales-agenda-workspace.js';

test('does not hide the agenda end-time field in source or built CSS', () => {
    const css = fs.readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

    assert.doesNotMatch(css, /:has\(#sales-agenda-end-time\)[^{]*\{[^}]*display:\s*none/);
});

test('formats agenda minutes as HH:MM', () => {
    assert.equal(formatAgendaTime(0), '00:00');
    assert.equal(formatAgendaTime(510), '08:30');
});

test('accepts 23.55 and rejects 23.59 as end times under five-minute rules', () => {
    const accepted = calculateAgendaRange({
        date: '2026-10-26',
        startTime: '17:00',
        endTime: '23:55',
        allowOutsideSchedule: true,
    });
    const rejected = calculateAgendaRange({
        date: '2026-10-26',
        startTime: '17:00',
        endTime: '23:59',
        allowOutsideSchedule: true,
    });

    assert.equal(accepted.ok, true);
    assert.equal(accepted.durationMinutes, 415);
    assert.equal(rejected.ok, false);
    assert.match(rejected.message, /kelipatan 5 menit/);
    assert.equal(calculateAgendaRange({ date: '2026-10-26', startTime: '20:00', endTime: '00:00', allowOutsideSchedule: true }).message, 'Agenda paling malam sampai jam 23.55. Kalau kegiatannya lanjut lewat tengah malam, buat agenda baru untuk besok mulai jam 00.00.');
});

test('calculates a selected 17.00–21.00 range as 240 minutes', () => {
    const result = calculateAgendaRange({
        date: '2026-10-26',
        startTime: '17:00',
        endTime: '21:00',
        allowOutsideSchedule: true,
    });

    assert.equal(result.ok, true);
    assert.equal(result.durationMinutes, 240);
    assert.equal(result.endTime, '21:00');
});

test('rejects a range that crosses midnight with the agenda-specific message', () => {
    const result = calculateAgendaRange({
        date: '2026-10-26',
        startTime: '17:00',
        endTime: '00:00',
        allowOutsideSchedule: true,
    });

    assert.equal(result.ok, false);
    assert.match(result.message, /Agenda paling malam sampai jam 23\.55/);
});

test('starts an empty Monday at 08:00 and computes remaining weekday minutes', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [],
        durationMinutes: 60,
    });

    assert.deepEqual(result, {
        ok: true,
        startTime: '08:00',
        endTime: '09:00',
        durationMinutes: 60,
        remainingMinutes: 420,
        message: '',
    });
});

test('uses changed server schedule values instead of fixed client defaults', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [],
        durationMinutes: 30,
        schedule: {
            isWeekend: false,
            isFreeDay: false,
            startTime: '08:30',
            endTime: '16:30',
            breakStart: '12:30',
            breakEnd: '13:30',
            targetMinutes: 450,
        },
    });

    assert.equal(result.startTime, '08:30');
    assert.equal(result.endTime, '09:00');
    assert.equal(result.remainingMinutes, 420);
});

test('starts an empty Friday at 07:30', () => {
    const result = calculateAgendaSlot({ date: '2026-10-30', agendas: [], durationMinutes: 30 });

    assert.equal(result.startTime, '07:30');
    assert.equal(result.endTime, '08:00');
});

test('counts a full Friday schedule from 07:30 to 17:00 as 480 effective minutes', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-30',
        agendas: [],
        requestedStart: '07:30',
        durationMinutes: 570,
    });

    assert.deepEqual(result, {
        ok: true,
        startTime: '07:30',
        endTime: '17:00',
        durationMinutes: 570,
        remainingMinutes: 0,
        message: '',
    });
});

test('counts a Friday schedule from 08:00 to 17:00 as 450 effective minutes', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-30',
        agendas: [],
        requestedStart: '08:00',
        durationMinutes: 540,
    });

    assert.equal(result.endTime, '17:00');
    assert.equal(result.remainingMinutes, 30);
});

test('wp236 does not subtract break before break_excluded_from but does on/after it', () => {
    const before = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [],
        requestedStart: '08:00',
        durationMinutes: 480,
        schedule: scheduleForDate('2026-10-26', '2026-12-01'),
    });
    assert.equal(before.remainingMinutes, 0);

    const after = calculateAgendaSlot({
        date: '2026-12-07',
        agendas: [],
        requestedStart: '08:00',
        durationMinutes: 480,
        schedule: scheduleForDate('2026-12-07', '2026-12-01'),
    });
    assert.equal(after.remainingMinutes, 60);
});

test('wp236 schedule carries break_excluded_from and excludeBreak flag', () => {
    assert.equal(scheduleForDate('2026-10-26', '2026-12-01').excludeBreak, false);
    assert.equal(scheduleForDate('2026-12-07', '2026-12-01').excludeBreak, true);
    assert.equal(scheduleForDate('2026-12-07', '2026-12-01').breakExcludedFrom, '2026-12-01');
});

test('defaults to the last agenda end time', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [{ startTime: '09:00', endTime: '10:30', durationMinutes: 90 }],
        durationMinutes: 30,
    });

    assert.equal(result.startTime, '10:30');
    assert.equal(result.endTime, '11:00');
});

test('defaults to the end of break when the last agenda ends during break', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [{ startTime: '11:30', endTime: '12:15', durationMinutes: 45 }],
        durationMinutes: 30,
    });

    assert.equal(result.startTime, '13:00');
    assert.equal(result.endTime, '13:30');
});

test('allows an explicitly selected break agenda without charging the target', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [],
        requestedStart: '12:00',
        durationMinutes: 60,
    });

    assert.deepEqual(result, {
        ok: true,
        startTime: '12:00',
        endTime: '13:00',
        durationMinutes: 60,
        remainingMinutes: 480,
        message: '',
    });
});

test('counts only effective minutes for Friday agendas crossing the break', () => {
    const startsAtBreak = calculateAgendaSlot({
        date: '2026-10-30',
        agendas: [],
        requestedStart: '11:30',
        durationMinutes: 120,
    });
    const startsBeforeBreak = calculateAgendaSlot({
        date: '2026-10-30',
        agendas: [],
        requestedStart: '11:00',
        durationMinutes: 150,
    });

    assert.equal(startsAtBreak.ok, true);
    assert.equal(startsAtBreak.remainingMinutes, 450);
    assert.equal(startsBeforeBreak.ok, true);
    assert.equal(startsBeforeBreak.remainingMinutes, 420);
});

test('rejects an agenda overlapping an existing agenda', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [{ startTime: '10:00', endTime: '11:00', durationMinutes: 60 }],
        requestedStart: '10:30',
        durationMinutes: 30,
    });

    assert.equal(result.ok, false);
    assert.match(result.message, /bentrok dengan agenda lain/i);
});

test('ignores outside, cancelled, and rescheduled agendas for automatic slots and overlaps', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [
            { startTime: '08:00', endTime: '09:00', status: 'cancelled' },
            { startTime: '09:00', endTime: '10:00', status: 'rescheduled' },
            { startTime: '17:00', endTime: '18:00', isOutsideSchedule: true },
        ],
        durationMinutes: 60,
    });

    assert.equal(result.ok, true);
    assert.equal(result.startTime, '08:00');
    assert.equal(result.endTime, '09:00');
});

test('allows submitted-day additions outside weekday hours without overlap rejection', () => {
    const result = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [{ startTime: '08:00', endTime: '09:00' }],
        requestedStart: '18:00',
        durationMinutes: 60,
        allowOutsideSchedule: true,
    });

    assert.deepEqual(result, {
        ok: true,
        startTime: '18:00',
        endTime: '19:00',
        durationMinutes: 60,
        remainingMinutes: 420,
        message: '',
    });
});

test('allows an agenda crossing lunch but rejects one past the weekday end', () => {
    const crossingLunch = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [],
        requestedStart: '11:00',
        durationMinutes: 90,
    });
    const crossingEnd = calculateAgendaSlot({
        date: '2026-10-26',
        agendas: [],
        requestedStart: '16:30',
        durationMinutes: 60,
    });

    assert.equal(crossingLunch.ok, true);
    assert.equal(crossingLunch.endTime, '12:30');
    assert.equal(crossingEnd.ok, false);
    assert.match(crossingEnd.message, /17:00|jam kerja/i);
});

test('requires a selected start on weekends and has no remaining target', () => {
    const schedule = scheduleForDate('2026-10-31');
    const missingStart = calculateAgendaSlot({ date: '2026-10-31', agendas: [], durationMinutes: 30 });
    const result = calculateAgendaSlot({ date: '2026-10-31', agendas: [], requestedStart: '14:00', durationMinutes: 30 });

    assert.equal(schedule.isWeekend, true);
    assert.equal(missingStart.ok, false);
    assert.match(missingStart.message, /jam mulai/i);
    assert.deepEqual(result, {
        ok: true,
        startTime: '14:00',
        endTime: '14:30',
        durationMinutes: 30,
        remainingMinutes: null,
        message: '',
    });
});

test('rejects custom duration that is not a positive multiple of five', () => {
    const result = calculateAgendaSlot({ date: '2026-10-26', agendas: [], durationMinutes: 17 });

    assert.equal(result.ok, false);
    assert.match(result.message, /kelipatan 5/i);
});

test('resolves custom duration without requiring a preset select option', () => {
    assert.equal(resolveAgendaDuration('', '180'), '180');
    assert.equal(resolveAgendaDuration('60', '180'), '60');
    assert.equal(resolveAgendaDuration('', ''), '');
});

test('copies every checked yesterday agenda and reports partial failures', async () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const previousFetch = globalThis.fetch;
    const requests = [];
    const registrations = {};
    const checked = [{ value: '1' }, { value: '2' }];

    globalThis.document = {
        querySelector: () => ({ content: 'csrf-token' }),
    };
    globalThis.window = { location: { pathname: '/sales-agendas' } };
    const randomUuid = globalThis.crypto.randomUUID;
    globalThis.crypto.randomUUID = () => 'operation-uuid';
    globalThis.fetch = async (_url, options) => {
        requests.push(options.body);
        return { ok: requests.length === 1, json: async () => ({ errors: { title: ['Ditolak server.'] } }) };
    };

    try {
        registerSalesAgendaWorkspace({ data(name, factory) { registrations[name] = factory; } });
        const workspace = registrations.salesAgendaWorkspace();
        workspace.copyYesterdayAgenda({ currentTarget: { dataset: {
            tintaCopyYesterday: JSON.stringify([
                { id: 1, category: 'Kunjungan', title: 'Agenda 1', start: '09:00', end: '10:00', duration: 60, location: 'Kota' },
                { id: 2, category: 'Kunjungan', title: 'Agenda 2', start: '16:00', end: '21:00', duration: 300, location: 'Kota' },
            ]),
            copyStoreUrl: '/sales-agendas',
            copyScheduledDate: '2026-10-30',
        } } });
        workspace.$el = { querySelectorAll: () => [] };
        workspace.$refs = { copyYesterdayPanel: { querySelectorAll: () => checked } };
        await workspace.copyYesterdaySelected();
        assert.equal(requests.length, 2);
        assert.equal(workspace.copyYesterdayResults.copied, 1);
        assert.deepEqual(workspace.copyYesterdayResults.rejected, ['Agenda 2: Ditolak server.']);
        assert.equal(workspace.copyYesterdayOpen, true);
        assert.equal(globalThis.window.location.href, undefined);
        workspace.closeCopyYesterday();
        assert.equal(globalThis.window.location.href, '/sales-agendas?work_date=2026-10-30');
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
        globalThis.fetch = previousFetch;
        globalThis.crypto.randomUUID = randomUuid;
    }
});

test('reports a visible message when no yesterday agenda is selected', async () => {
    const registrations = {};

    registerSalesAgendaWorkspace({ data(name, factory) { registrations[name] = factory; } });
    const workspace = registrations.salesAgendaWorkspace();
    workspace.copyYesterdayItems = [{ id: 1, title: 'Agenda', start: '09:00', end: '10:00' }];
    workspace.$refs = { copyYesterdayPanel: { querySelectorAll: () => [] } };

    await workspace.copyYesterdaySelected();

    assert.deepEqual(workspace.copyYesterdayResults, { copied: 0, rejected: ['Pilih minimal satu agenda.'] });
});

test('reloads immediately only when every copied agenda succeeds', async () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const previousFetch = globalThis.fetch;
    const registrations = {};

    globalThis.document = { querySelector: () => ({ content: 'csrf-token' }) };
    globalThis.window = { location: { pathname: '/sales-agendas' } };
    globalThis.fetch = async () => ({ ok: true, json: async () => ({}) });

    try {
        registerSalesAgendaWorkspace({ data(name, factory) { registrations[name] = factory; } });
        const workspace = registrations.salesAgendaWorkspace();
        workspace.copyYesterdayAgenda({ currentTarget: { dataset: {
            tintaCopyYesterday: JSON.stringify([{ id: 1, title: 'Agenda', start: '09:00', end: '10:00', duration: 60 }]),
            copyStoreUrl: '/sales-agendas',
            copyScheduledDate: '2026-10-30',
        } } });
        workspace.$refs = { copyYesterdayPanel: { querySelectorAll: () => [{ value: '1' }] } };
        await workspace.copyYesterdaySelected();
        assert.equal(workspace.copyYesterdayOpen, false);
        assert.equal(globalThis.window.location.href, '/sales-agendas?work_date=2026-10-30');
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
        globalThis.fetch = previousFetch;
    }
});

test('reports missing copy URL instead of failing silently', async () => {
    const previousDocument = globalThis.document;
    const registrations = {};
    globalThis.document = { querySelector: () => ({ content: 'csrf-token' }) };

    try {
        registerSalesAgendaWorkspace({ data(name, factory) { registrations[name] = factory; } });
        const workspace = registrations.salesAgendaWorkspace();
        workspace.copyYesterdayItems = [{ id: 1, title: 'Agenda', start: '09:00', end: '10:00' }];
        workspace.$refs = { copyYesterdayPanel: { querySelectorAll: () => [{ value: '1' }] } };
        await workspace.copyYesterdaySelected();
        assert.match(workspace.copyYesterdayResults.rejected[0], /URL salin agenda tidak tersedia/);
    } finally {
        globalThis.document = previousDocument;
    }
});

test('opens the agenda sheet without focusing and popping the native category picker', () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const focusEvents = [];
    const categoryPicker = { focus: () => focusEvents.push('category') };
    const closeButton = { focus: () => focusEvents.push('close') };
    const trigger = { focus: () => focusEvents.push('trigger') };
    const panel = {
        querySelector(selector) {
            return selector === '[data-autofocus]' ? categoryPicker : null;
        },
        querySelectorAll() {
            return [];
        },
    };
    const registrations = {};

    globalThis.document = { activeElement: trigger, body: { style: { overflow: '' } } };
    globalThis.window = { matchMedia: () => ({ matches: true }) };

    try {
        registerSalesAgendaWorkspace({
            data(name, factory) {
                registrations[name] = factory;
            },
        });

        const workspace = registrations.salesAgendaWorkspace();
        workspace.$nextTick = (callback) => callback();
        workspace.$refs = { agendaPanel: panel, sheetClose: closeButton };

        workspace.openAgendaSheet({ currentTarget: trigger });

        assert.deepEqual(focusEvents, ['close']);
        assert.equal(workspace.agendaOpen, true);
        workspace.closeSheet(false);
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});

test('reopens the receipt preview when the workspace resumes a draft', () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const focusEvents = [];
    const trigger = { focus: () => focusEvents.push('trigger') };
    const root = {
        dataset: { resumeReceipt: 'true' },
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    const registrations = {};

    globalThis.document = { activeElement: trigger, body: { style: { overflow: '' } } };
    globalThis.window = { matchMedia: () => ({ matches: true }) };

    try {
        registerSalesAgendaWorkspace({
            data(name, factory) {
                registrations[name] = factory;
            },
        });

        const workspace = registrations.salesAgendaWorkspace();
        workspace.$el = root;
        workspace.$nextTick = (callback) => callback();
        workspace.$refs = {
            receiptPreview: {},
            receiptClose: { focus: () => focusEvents.push('receipt-close') },
        };
        workspace.init();

        assert.equal(workspace.receiptOpen, true);
        assert.equal(document.body.style.overflow, 'hidden');
        assert.deepEqual(focusEvents, ['receipt-close']);
        workspace.closeReceipt(false);
        workspace.destroy();
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});

test('opens the agenda form without locking the invisible receipt when submitted-day preview DOM is absent on mobile', () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const trigger = { closest: () => null };
    const registrations = {};

    globalThis.document = {
        activeElement: trigger,
        body: { style: { overflow: '' } },
        getElementById: () => null,
    };
    globalThis.window = { matchMedia: (query) => ({ matches: query === '(max-width: 767px)' }) };

    try {
        registerSalesAgendaWorkspace({
            data(name, factory) {
                registrations[name] = factory;
            },
        });

        const workspace = registrations.salesAgendaWorkspace();
        workspace.$nextTick = (callback) => callback();
        workspace.$refs = {
            agendaPanel: { querySelector: () => null },
            sheetClose: { focus: () => {} },
        };
        workspace.resetAgendaForm = () => {};
        workspace.initializeSlot = () => {};
        workspace.syncSlot = () => {};
        workspace.syncChipState = () => {};

        workspace.openAgendaPreview({ currentTarget: trigger });

        assert.equal(workspace.agendaOpen, true);
        assert.equal(workspace.receiptOpen, false);
        assert.equal(document.body.style.overflow, 'hidden');
        workspace.closeSheet(false);
        assert.equal(document.body.style.overflow, '');
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});

test('opens the receipt preview for a resumed draft on desktop too', () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const focusEvents = [];
    const registrations = {};

    globalThis.document = { activeElement: null, body: { style: { overflow: '' } } };
    globalThis.window = { matchMedia: () => ({ matches: false }) };

    try {
        registerSalesAgendaWorkspace({
            data(name, factory) {
                registrations[name] = factory;
            },
        });

        const workspace = registrations.salesAgendaWorkspace();
        workspace.$nextTick = (callback) => callback();
        workspace.$refs = {
            receiptPreview: {},
            receiptClose: { focus: () => focusEvents.push('receipt-close') },
        };
        workspace.openAgendaPreview(null, true);

        assert.equal(workspace.receiptOpen, true);
        assert.equal(workspace.agendaOpen, false);
        assert.deepEqual(focusEvents, ['receipt-close']);
        workspace.closeReceipt(false);
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});

test('uses Enter in a single-line agenda field to move to the next visible control', () => {
    const focusEvents = [];
    const titleInput = {
        tagName: 'INPUT',
        type: 'text',
        disabled: false,
        offsetParent: {},
        matches: () => false,
        focus: () => focusEvents.push('title'),
    };
    const startInput = {
        tagName: 'INPUT',
        type: 'time',
        disabled: false,
        offsetParent: {},
        matches: () => false,
        focus: () => focusEvents.push('start'),
    };
    const form = { querySelectorAll: () => [titleInput, startInput] };
    titleInput.form = form;
    const event = {
        key: 'Enter',
        target: titleInput,
        isComposing: false,
        preventDefault() {
            this.defaultPrevented = true;
        },
    };
    const registrations = {};

    registerSalesAgendaWorkspace({
        data(name, factory) {
            registrations[name] = factory;
        },
    });

    const workspace = registrations.salesAgendaWorkspace();
    workspace.handleAgendaFormKeydown(event);

    assert.equal(event.defaultPrevented, true);
    assert.deepEqual(focusEvents, ['start']);
});

test('keeps nested preview and create-sheet locks and focus restoration independent', () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const focusEvents = [];
    const previewTrigger = { focus: () => focusEvents.push('preview') };
    const sheetTrigger = {
        focus: () => focusEvents.push('sheet'),
        closest: (selector) => selector === '[data-receipt-preview-add]' ? {} : null,
    };
    const receiptContext = { value: '0' };
    const documentStub = {
        activeElement: previewTrigger,
        body: { style: { overflow: '' } },
    };
    const windowStub = {
        matchMedia: () => ({ matches: true }),
    };
    const registrations = {};

    globalThis.document = documentStub;
    globalThis.window = windowStub;

    try {
        registerSalesAgendaWorkspace({
            data(name, factory) {
                registrations[name] = factory;
            },
        });

        const workspace = registrations.salesAgendaWorkspace();
        workspace.$nextTick = (callback) => callback();
        workspace.$refs = {
            receiptPreview: {},
            receiptClose: { focus: () => focusEvents.push('receipt-close') },
            sheetClose: { focus: () => focusEvents.push('sheet-close') },
            agendaPanel: {
                querySelector: (selector) => selector === '[data-receipt-context]' ? receiptContext : null,
                querySelectorAll: () => [],
            },
        };

        workspace.openAgendaPreview({ currentTarget: previewTrigger });
        workspace.openAgendaSheet({ currentTarget: sheetTrigger });
        assert.equal(workspace.receiptOpen, true);
        assert.equal(workspace.agendaOpen, true);
        assert.equal(receiptContext.value, '1');
        assert.equal(documentStub.body.style.overflow, 'hidden');

        workspace.closeSheet();
        assert.equal(workspace.receiptOpen, true);
        assert.equal(documentStub.body.style.overflow, 'hidden');
        assert.deepEqual(focusEvents, ['receipt-close', 'sheet-close', 'sheet']);

        workspace.closeReceipt();
        assert.equal(documentStub.body.style.overflow, '');
        assert.deepEqual(focusEvents, ['receipt-close', 'sheet-close', 'sheet', 'preview']);
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});

test('preserves receipt context after the browser clears currentTarget before nextTick', () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const receiptContext = { value: '0' };
    const previewAddButton = { closest: (selector) => selector === '[data-receipt-preview-add]' ? {} : null };
    const callbacks = [];
    const registrations = {};

    globalThis.document = { activeElement: null, body: { style: { overflow: '' } } };
    globalThis.window = { matchMedia: () => ({ matches: true }) };

    try {
        registerSalesAgendaWorkspace({
            data(name, factory) {
                registrations[name] = factory;
            },
        });

        const workspace = registrations.salesAgendaWorkspace();
        workspace.$nextTick = (callback) => callbacks.push(callback);
        workspace.$refs = {
            agendaPanel: {
                querySelector: (selector) => selector === '[data-receipt-context]' ? receiptContext : null,
                querySelectorAll: () => [],
            },
            sheetClose: { focus() {} },
        };

        const event = { currentTarget: previewAddButton };
        workspace.openAgendaSheet(event);
        event.currentTarget = null;
        callbacks.shift()();

        assert.equal(receiptContext.value, '1');
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});
