import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import registerSalesLeadDetailStage from '../../resources/js/sales-lead-detail-stage.js';

const leadDetailView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/lead-detail.blade.php', import.meta.url), 'utf8');
const pocketbookView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/index.blade.php', import.meta.url), 'utf8');
const appStyles = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

function createComponent() {
    const registrations = {};
    registerSalesLeadDetailStage({
        data(name, factory) {
            registrations[name] = factory;
        },
    });

    const component = registrations.salesLeadDetailStage();
    component.$nextTick = (callback) => callback();
    component.$salesBodyScroll = { lock() {}, unlock() {} };
    component.$refs = { stageDialog: { querySelector() {} }, stageError: { focus() {} } };
    return component;
}

test('renders full Dihubungi stage label without truncation styles', () => {
    assert.match(leadDetailView, /\$label = \\App\\Models\\SalesLead::STAGE_V3_LABELS\[\$stage\]/);
    assert.match(appStyles, /\.stage-button \{[^}]*white-space: normal;[^}]*overflow-wrap: anywhere;/);
    assert.match(appStyles, /\.sales-lead-detail-progress \.sales-lead-stage-controls--progress strong,[^}]*white-space: nowrap !important;/s);
});

test('keeps stage dialog Save as the primary action before Cancel', () => {
    const actions = leadDetailView.match(/<div class="sales-pocketbook-dialog-actions">([\s\S]*?)<\/div>/)?.[1] || '';
    assert.ok(actions.indexOf('variant="primary"') < actions.indexOf('variant="secondary"'));
    assert.match(actions, /x-text="stageSaving \? 'Menyimpan\.\.\.' : 'Simpan'"/);
    assert.match(pocketbookView, /const reason = needsConfirmation \? this\.stageEdit\.reason\.trim\(\) : null/);

    const pocketbookActions = pocketbookView.match(/<div class="sales-pocketbook-dialog-actions">([\s\S]*?)<\/div>/)?.[1] || '';
    assert.ok(pocketbookActions.indexOf('variant="primary"') < pocketbookActions.indexOf('variant="secondary"'));
    assert.match(pocketbookActions, /data-autofocus/);
});

test('creates a fallback operation token when randomUUID is unavailable', async () => {
    const component = createComponent();
    const previousCrypto = globalThis.crypto;
    const previousDocument = globalThis.document;
    const previousFetch = globalThis.fetch;
    const previousWindow = globalThis.window;
    let request;

    Object.defineProperty(globalThis, 'crypto', { configurable: true, value: {} });
    globalThis.document = { querySelector: () => ({ content: 'csrf-token' }) };
    globalThis.fetch = async (_url, options) => {
        request = JSON.parse(options.body);
        return { ok: true, status: 200, json: async () => ({}) };
    };
    globalThis.window = { location: { reload() {} }, dispatchEvent() {} };

    try {
        component.stage({ currentTarget: { dataset: { url: '/leads/1/stage', stage: 'dihubungi', label: 'Dihubungi', correction: '0' }, closest: () => ({ dataset: { token: 'token' } }) } });
        await component.saveStage();
        assert.match(request.operation_uuid, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i);
    } finally {
        Object.defineProperty(globalThis, 'crypto', { configurable: true, value: previousCrypto });
        globalThis.document = previousDocument;
        globalThis.fetch = previousFetch;
        globalThis.window = previousWindow;
    }
});

function makeButton(overrides = {}) {
    const dataset = {
        url: '/leads/1/stage',
        stage: 'dihubungi',
        label: 'Dihubungi',
        correction: '0',
        ...overrides,
    };

    return {
        dataset,
        closest: () => ({ dataset: { token: 'expected-token' } }),
        focus() {},
    };
}

function installRequestGlobals(fetch) {
    const previousDocument = globalThis.document;
    const previousFetch = globalThis.fetch;
    const previousWindow = globalThis.window;
    globalThis.document = { querySelector: () => ({ content: 'csrf-token' }) };
    globalThis.fetch = fetch;
    globalThis.window = { location: { reload() {} }, dispatchEvent() {} };

    return () => {
        globalThis.document = previousDocument;
        globalThis.fetch = previousFetch;
        globalThis.window = previousWindow;
    };
}

test('forwards a lead stage update with optimistic-lock and operation tokens', async () => {
    const component = createComponent();
    let request;
    const restore = installRequestGlobals(async (_url, options) => {
        request = JSON.parse(options.body);
        return { ok: true, status: 200, json: async () => ({}) };
    });

    try {
        component.stage({ currentTarget: makeButton() });
        await component.saveStage();

        assert.deepEqual(request, {
            stage: 'dihubungi',
            action: 'set',
            reason: null,
            reversal_confirmed: null,
            expected_updated_at: 'expected-token',
            operation_uuid: request.operation_uuid,
        });
        assert.match(request.operation_uuid, /^[0-9a-f-]{36}$/i);
    } finally {
        restore();
    }
});

test('does not PATCH a reverse operation when the trimmed reason is empty', async () => {
    const component = createComponent();
    let patchCount = 0;
    const restore = installRequestGlobals(async () => {
        patchCount += 1;
        return { ok: true, status: 200, json: async () => ({}) };
    });

    try {
        component.stage({ currentTarget: makeButton({ stage: 'lead_baru', label: 'Lead Baru', correction: '1' }) });
        component.stageEdit.confirmed = true;
        component.stageEdit.reason = '   ';
        await component.saveStage();

        assert.equal(patchCount, 0);
        assert.equal(component.stageSaving, false);
        assert.match(component.stageValidationError, /Alasan perubahan wajib diisi/);
    } finally {
        restore();
    }
});

test('shows a non-empty Indonesian reason message for whitespace-only correction', async () => {
    const component = createComponent();
    const restore = installRequestGlobals(async () => ({ ok: true, status: 200, json: async () => ({}) }));

    try {
        component.stage({ currentTarget: makeButton({ stage: 'lead_baru', label: 'Lead Baru', correction: '1' }) });
        component.stageEdit.confirmed = true;
        component.stageEdit.reason = '   ';
        await component.saveStage();

        assert.equal(component.stageValidationError, 'Alasan perubahan wajib diisi.');
        assert.notEqual(component.stageValidationError.trim(), '');
    } finally {
        restore();
    }
});

test('does not PATCH a reverse operation without confirmation', async () => {
    const component = createComponent();
    let patchCount = 0;
    const restore = installRequestGlobals(async () => {
        patchCount += 1;
        return { ok: true, status: 200, json: async () => ({}) };
    });

    try {
        component.stage({ currentTarget: makeButton({ stage: 'lead_baru', label: 'Lead Baru', correction: '1' }) });
        component.stageEdit.reason = 'Koreksi data';
        await component.saveStage();

        assert.equal(patchCount, 0);
        assert.match(component.stageValidationError, /Konfirmasi perubahan tahap wajib dicentang/);
    } finally {
        restore();
    }
});

test('prevents duplicate PATCH requests while the first submit is pending', async () => {
    const component = createComponent();
    let patchCount = 0;
    let resolveRequest;
    const restore = installRequestGlobals(() => {
        patchCount += 1;
        return new Promise((resolve) => {
            resolveRequest = resolve;
        });
    });

    try {
        component.stage({ currentTarget: makeButton() });
        const first = component.saveStage();
        const second = component.saveStage();
        assert.equal(patchCount, 1);

        resolveRequest({ ok: true, status: 200, json: async () => ({}) });
        await Promise.all([first, second]);
    } finally {
        restore();
    }
});

test('reuses operation UUID and optimistic-lock token when retrying the same payload', async () => {
    const component = createComponent();
    const requests = [];
    let attempt = 0;
    const restore = installRequestGlobals(async (_url, options) => {
        requests.push(JSON.parse(options.body));
        attempt += 1;
        return attempt === 1
            ? { ok: false, status: 409, json: async () => ({ message: 'Konflik' }) }
            : { ok: true, status: 200, json: async () => ({}) };
    });

    try {
        component.stage({ currentTarget: makeButton() });
        await component.saveStage();
        await component.saveStage();

        assert.equal(requests.length, 2);
        assert.equal(requests[0].operation_uuid, requests[1].operation_uuid);
        assert.equal(requests[0].expected_updated_at, requests[1].expected_updated_at);
    } finally {
        restore();
    }
});

test('creates a new operation UUID when the target or reason changes', async () => {
    const component = createComponent();
    const requests = [];
    const restore = installRequestGlobals(async (_url, options) => {
        requests.push(JSON.parse(options.body));
        return { ok: false, status: 422, json: async () => ({ message: 'Gagal' }) };
    });

    try {
        component.stage({ currentTarget: makeButton() });
        await component.saveStage();
        component.stage({ currentTarget: makeButton({ stage: 'lead_baru', label: 'Lead Baru', correction: '1' }) });
        component.stageEdit.reason = '  Koreksi data baru  ';
        component.stageEdit.confirmed = true;
        await component.saveStage();

        assert.equal(requests.length, 2);
        assert.notEqual(requests[0].operation_uuid, requests[1].operation_uuid);
        assert.equal(requests[1].reason, 'Koreksi data baru');
        assert.equal(requests[1].action, 'reverse');
    } finally {
        restore();
    }
});
