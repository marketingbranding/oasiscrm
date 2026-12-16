import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import registerDanaTalangan from '../../resources/js/dana-talangan.js';

const blade = readFileSync(new URL('../../resources/views/crm/dana-talangan/index.blade.php', import.meta.url), 'utf8');

function makeSelects() {
    return {
        project_name: { value: '' },
        branch_id: { value: '' },
        status: { value: '' },
    };
}

function makePanel(selects) {
    return {
        focused: false,
        querySelector(selector) {
            const match = selector.match(/select\[name="([^"]+)"\]/);
            return match ? (selects[match[1]] ?? null) : null;
        },
        querySelectorAll() {
            return [];
        },
        focus() {
            this.focused = true;
        },
    };
}

function makeComponent(selects, config = {}) {
    globalThis.window = { oasisBodyScroll: { lock() {}, unlock() {} } };
    globalThis.fetch = async () => ({ ok: true, json: async () => ({ options: [] }) });

    let factory = null;
    registerDanaTalangan({ data: (name, fn) => { factory = fn; } });
    const component = factory({});
    component.$nextTick = (fn) => fn();
    component.$refs = {
        editModalPanel: makePanel(selects),
        addModalPanel: makePanel(selects),
    };
    component.$root = {
        querySelector: () => ({ textContent: JSON.stringify(config) }),
    };
    component.kavlingOptionsUrl = 'http://localhost/kavling-options';
    return component;
}

test('wp2331 edit modal selects the record project instead of the first option', () => {
    const selects = makeSelects();
    const component = makeComponent(selects);
    component.projectCatalog = [
        { id: 1, name: 'Marison Kandeman', branch_id: 11 },
        { id: 2, name: 'Marison Tegal', branch_id: 11 },
    ];

    component.openEdit({
        id: 7,
        project_name: 'Marison Tegal',
        branch_id: 11,
        status: 'sanggup',
        kav: 'A12',
    }, null);

    assert.equal(selects.project_name.value, 'Marison Tegal');
    assert.equal(selects.branch_id.value, '11');
    assert.equal(selects.status.value, 'sanggup');
});

test('wp2331 add modal reselects branch and project restored from old input', () => {
    const selects = makeSelects();
    const component = makeComponent(selects, {
        addForm: { branch_id: '11', project_name: 'Marison Tegal', kav: '', consumer_application_id: '' },
    });

    component.init();

    assert.equal(selects.branch_id.value, '11');
    assert.equal(selects.project_name.value, 'Marison Tegal');
});

test('wp2331 blade marks x-for project options as selected from the model', () => {
    assert.match(blade, /:selected="project\.name === editingRecord\.project_name"/);
    assert.match(blade, /:selected="project\.name === addForm\.project_name"/);
});
