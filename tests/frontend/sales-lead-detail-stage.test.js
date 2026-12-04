import assert from 'node:assert/strict';
import test from 'node:test';
import registerSalesLeadDetailStage from '../../resources/js/sales-lead-detail-stage.js';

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

test('forwards a lead stage update with optimistic-lock and operation tokens', async () => {
    const component = createComponent();
    const button = {
        dataset: { url: '/leads/1/stage', stage: 'dihubungi', label: 'Dihubungi', correction: '0' },
        closest: () => ({ dataset: { token: 'expected-token' } }),
        focus() {},
    };
    const previousDocument = globalThis.document;
    const previousFetch = globalThis.fetch;
    const previousLocation = globalThis.window;
    let request;

    globalThis.document = { querySelector: () => ({ content: 'csrf-token' }) };
    globalThis.fetch = async (_url, options) => {
        request = JSON.parse(options.body);
        return { ok: true, status: 200, json: async () => ({}) };
    };
    globalThis.window = { location: { reload() {} }, dispatchEvent() {} };

    try {
        component.stage({ currentTarget: button });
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
        globalThis.document = previousDocument;
        globalThis.fetch = previousFetch;
        globalThis.window = previousLocation;
    }
});
