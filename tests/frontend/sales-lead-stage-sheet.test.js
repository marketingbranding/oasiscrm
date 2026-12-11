import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const script = fs.readFileSync(new URL('../../resources/js/sales-pocketbook.js', import.meta.url), 'utf8');

function createComponent() {
    const componentSource = script.match(/    Alpine\.data\('salesLeadStageSheet'[\s\S]*?\n    \}\)\);/)[0];
    let factory;
    const Alpine = { data: (_name, callback) => { factory = callback; } };

    new Function('Alpine', componentSource)(Alpine);
    const component = factory();
    component.$nextTick = (callback) => callback();
    component.$refs = { stageSheetClose: { focus() {} } };

    return component;
}

test('saving twice on the same card reuses the refreshed token and shows the latest stage as current', async () => {
    const trailItems = Array.from({ length: 5 }, () => ({
        filled: false,
        classList: {
            toggle(_name, on) { this._on = on; },
        },
    }));
    const badge = { textContent: 'Dihubungi' };
    const trail = {
        label: '',
        setAttribute(_name, value) { this.label = value; },
        querySelectorAll() { return trailItems; },
    };
    const note = { className: '', textContent: '', dataset: {} };
    const wa = { textContent: 'WhatsApp', classList: { add() {} } };
    const stageButton = {
        removed: false,
        dataset: {
            stageLeadId: '7',
            stageLeadName: 'Lead Uji',
            stageCurrentKey: 'dihubungi',
            stageCurrentLabel: 'Dihubungi',
            stageCurrentOrder: '1',
            stageToken: 'token-1',
            stageUrl: '/leads/7/stage',
            utjUrl: '/leads/7/utj',
            canUtj: '1',
        },
        remove() { this.removed = true; },
    };
    const card = {
        querySelector(selector) {
            return {
                '.crm-status-badge': badge,
                '[data-stage-trail]': trail,
                '[data-lead-card-note]': note,
                '.sales-lead-card-wa': wa,
                '.sales-lead-card-stage': stageButton,
            }[selector] || null;
        },
        insertBefore() {},
    };

    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    const previousFetch = globalThis.fetch;
    const previousCss = globalThis.CSS;
    const calls = [];
    const tokens = ['token-2', 'token-3'];

    globalThis.CSS = { escape: (value) => value };
    globalThis.window = { crypto: globalThis.crypto, setTimeout: () => 0 };
    globalThis.document = {
        querySelector: (selector) => selector.includes('data-lead-id') ? card : { content: 'csrf-token' },
        createElement: () => ({ dataset: {}, className: '', textContent: '' }),
    };
    globalThis.fetch = async (_url, options) => {
        calls.push(JSON.parse(options.body));

        return { ok: true, json: async () => ({ updated_at: tokens[calls.length - 1] }) };
    };

    try {
        const component = createComponent();
        const event = { currentTarget: stageButton };

        component.openSheet(event);
        assert.equal(component.lead.currentLabel, 'Dihubungi');
        assert.equal(component.selectedStage, 'tatap_muka');
        await component.save();

        assert.equal(calls[0].expected_updated_at, 'token-1');
        assert.equal(stageButton.dataset.stageCurrentKey, 'tatap_muka');
        assert.equal(stageButton.dataset.stageCurrentLabel, 'Tatap Muka');
        assert.equal(stageButton.dataset.stageCurrentOrder, '2');
        assert.equal(stageButton.dataset.stageToken, 'token-2');
        assert.equal(badge.textContent, 'Tatap Muka');
        assert.equal(component.toast, 'Tahap Lead Uji dicatat: Tatap Muka.');

        component.openSheet(event);
        assert.equal(component.lead.currentLabel, 'Tatap Muka');
        assert.equal(component.selectedStage, 'survey');
        await component.save();

        assert.equal(calls[1].expected_updated_at, 'token-2');
        assert.equal(calls[1].stage, 'survey');
        assert.equal(stageButton.dataset.stageCurrentKey, 'survey');
        assert.equal(stageButton.dataset.stageToken, 'token-3');
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
        globalThis.fetch = previousFetch;
        globalThis.CSS = previousCss;
    }
});
