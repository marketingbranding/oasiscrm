import fs from 'node:fs';
import test from 'node:test';
import assert from 'node:assert/strict';
import registerSalesAgendaWorkspace from '../../resources/js/sales-agenda-workspace.js';

const agendaReceiptView = fs.readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/agenda-create-sheet.blade.php', import.meta.url), 'utf8');

function createWorkspace({ title, submit, form }) {
    const registrations = {};
    const previousDocument = globalThis.document;

    globalThis.document = {
        getElementById: (id) => id === 'sales-agenda-create-title' ? title : null,
        querySelector: (selector) => selector === '#sales-agenda-create-sheet [data-agenda-submit-label]' ? submit : null,
    };

    registerSalesAgendaWorkspace({
        data(name, factory) {
            registrations[name] = factory;
        },
    });

    const workspace = registrations.salesAgendaWorkspace();
    workspace.$refs = {};
    workspace.$refs.agendaPanel = {
        querySelector: (selector) => selector === '[data-agenda-slot-form]' ? form : null,
    };

    return {
        workspace,
        restore() {
            globalThis.document = previousDocument;
        },
    };
}

test('opening an early agenda after a late agenda refreshes the actual form summary and clears stale validation', () => {
    assert.match(agendaReceiptView, /data-agenda-slot-form/);
    assert.match(agendaReceiptView, /data-total-preview/);
    assert.match(agendaReceiptView, /data-slot-error/);

    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const registrations = {};
    const fields = new Map([
        ['[data-agenda-method]', { value: '' }],
        ['[data-agenda-expected-updated-at]', { value: '' }],
        ['[data-receipt-context]', { value: '0' }],
        ['[name="sales_activity_category"]', { value: '' }],
        ['[name="title"]', { value: '' }],
        ['[name="start_time"]', { value: '21:00' }],
        ['[name="end_time"]', { value: '22:00' }],
        ['[name="duration_minutes"]', { value: '60' }],
        ['[name="location"]', { value: '' }],
        ['[name="activity_result"]', { value: '' }],
        ['[name="reason"]', { value: '', required: false }],
        ['[data-submitted-edit-reason]', { hidden: true }],
        ['[data-total-preview]', { textContent: 'Total 1 jam · selesai jam 22.00' }],
        ['[data-slot-error]', { textContent: 'Pesan validasi lama' }],
    ]);
    const form = {
        action: '/sales-agendas',
        dataset: {
            agendaDate: '2026-12-13',
            agendas: '[]',
            schedule: '{"is_free_day":true}',
            createAction: '/sales-agendas',
            createLabel: 'Tambahkan Rencana',
            agendaSubmitted: 'false',
        },
        querySelector: selector => fields.get(selector) || null,
    };
    const panel = {
        querySelector(selector) {
            if (selector === '[data-agenda-slot-form]' || selector === 'form') return form;
            return fields.get(selector) || null;
        },
    };

    globalThis.document = { activeElement: null, body: { style: { overflow: '' } } };
    globalThis.window = { matchMedia: () => ({ matches: false }) };

    try {
        registerSalesAgendaWorkspace({ data(name, factory) { registrations[name] = factory; } });
        const workspace = registrations.salesAgendaWorkspace();
        workspace.$nextTick = callback => callback();
        workspace.$refs = { agendaPanel: panel, sheetClose: { focus() {} } };
        workspace.syncChipState = () => {};
        workspace.setAgendaFormLabels = () => {};

        workspace.openAgendaEdit({ currentTarget: { dataset: {
            agendaId: '7',
            agendaUpdateUrl: '/sales-agendas/7',
            agendaToken: 'token',
            agendaTitle: 'Agenda pagi',
            agendaCategory: 'Canvassing',
            agendaStart: '08:00',
            agendaEnd: '08:30',
            agendaLocation: 'Kantor',
        } } });

        assert.equal(fields.get('[data-total-preview]').textContent, 'Total 30 menit · selesai jam 08.30');
        assert.equal(fields.get('[data-slot-error]').textContent, '');
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});

test('midnight range error appears once below the time selectors, not in the total', () => {
    const { workspace, restore } = createWorkspace({});
    const error = { textContent: '' };
    const total = { textContent: 'Total lama' };
    const fields = new Map([
        ['[data-agenda-slot-form]', { dataset: { agendaDate: '2026-12-13', agendas: '[]', schedule: '{"is_free_day":true}' } }],
        ['[name="start_time"]', { value: '23:30' }],
        ['[name="end_time"]', { value: '00:00' }],
        ['[data-slot-error]', error],
        ['[data-total-preview]', total],
    ]);
    workspace.$refs.agendaPanel.querySelector = selector => fields.get(selector) || null;
    workspace.syncChipState = () => {};
    try {
        const result = workspace.syncSlot();
        assert.equal(result.ok, false);
        assert.match(error.textContent, /tengah malam/);
        assert.equal(total.textContent, '');
    } finally {
        restore();
    }
});

function createForm() {
    const fields = new Map([
        ['[data-agenda-method]', { value: 'PATCH' }],
        ['[data-agenda-expected-updated-at]', { value: 'token' }],
        ['[data-receipt-context]', { value: '1' }],
        ['[name="sales_activity_category"]', { value: 'Canvassing' }],
        ['[name="title"]', { value: 'Agenda lama' }],
        ['[name="start_time"]', { value: '08:00' }],
        ['[name="end_time"]', { value: '09:00' }],
        ['[name="location"]', { value: 'Lokasi lama' }],
        ['[name="activity_result"]', { value: 'Hasil lama' }],
        ['[name="duration_minutes"]', { value: '60' }],
        ['[name="custom_duration_minutes"]', { value: '' }],
    ]);

    return {
        action: '/agenda/store',
        dataset: { createAction: '/agenda/store', createLabel: 'Tambahkan Rencana' },
        reset() {
            for (const field of fields.values()) {
                field.value = '';
            }
        },
        querySelector(selector) {
            return fields.get(selector) || null;
        },
    };
}

test('opens the shared delete dialog from an agenda action', () => {
    const registrations = {};
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const events = [];

    globalThis.document = { activeElement: null, body: { style: { overflow: '' } } };
    globalThis.window = { matchMedia: () => ({ matches: true }) };

    try {
        registerSalesAgendaWorkspace({
            data(name, factory) {
                registrations[name] = factory;
            },
        });

        const workspace = registrations.salesAgendaWorkspace();
        workspace.$dispatch = (name, detail) => events.push({ name, detail });
        const button = {
            dataset: {
                agendaDeleteUrl: '/agendas/42',
                agendaToken: 'updated-token',
                agendaTitle: 'Kunjungan tambahan',
                agendaCancel: 'true',
            },
        };

        workspace.requestAgendaDelete({ currentTarget: button });

        assert.equal(workspace.deleteAgendaUrl, '/agendas/42');
        assert.equal(workspace.deleteRequiresReason, true);
        assert.deepEqual(events, [{
            name: 'oasis:modal-open',
            detail: { name: 'sales-agenda-delete-confirm', trigger: button },
        }]);
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});

test('keeps a stable submit-label target in the agenda Blade view', () => {
    assert.match(agendaReceiptView, /data-agenda-submit-label\s+x-show="!submitting"/);
    assert.doesNotMatch(agendaReceiptView, /name="activity_result"/);
});

test('opens add modal without Alpine refs and updates both add labels', () => {
    const title = { textContent: 'old title' };
    const submit = { textContent: 'old submit' };
    const form = createForm();
    const { workspace, restore } = createWorkspace({ title, submit, form });

    try {
        workspace.resetAgendaForm();

        assert.equal(title.textContent, 'Tambah Rencana');
        assert.equal(submit.textContent, 'Tambahkan Rencana');
    } finally {
        restore();
    }
});

test('opens edit modal without Alpine refs and updates both edit labels', () => {
    const title = { textContent: 'old title' };
    const submit = { textContent: 'old submit' };
    const form = createForm();
    const { workspace, restore } = createWorkspace({ title, submit, form });
    workspace.editingAgenda = {
        updateUrl: '/agenda/42',
        token: 'updated-at-token',
        category: 'Canvassing',
        title: 'Agenda baru',
        start: '09:00',
        end: '10:00',
        location: 'Lokasi baru',
    };

    try {
        workspace.populateAgendaForm();

        assert.equal(title.textContent, 'Ubah agenda');
        assert.equal(submit.textContent, 'Simpan perubahan');
    } finally {
        restore();
    }
});

test('does not throw when agenda label elements are unavailable', () => {
    const form = createForm();
    const { workspace, restore } = createWorkspace({ title: null, submit: null, form });

    try {
        assert.doesNotThrow(() => workspace.resetAgendaForm());
        workspace.editingAgenda = {
            updateUrl: '/agenda/42',
            token: 'updated-at-token',
            category: 'Canvassing',
            title: 'Agenda baru',
            start: '09:00',
            end: '10:00',
            location: 'Lokasi baru',
        };
        assert.doesNotThrow(() => workspace.populateAgendaForm());
    } finally {
        restore();
    }
});
