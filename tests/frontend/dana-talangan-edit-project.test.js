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
        status_perkawinan: { value: '' },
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
        status_perkawinan_pilihan: 'Kawin',
        keterangan_status_kawin: 'nikah siri',
        kav: 'A12',
    }, null);

    assert.equal(selects.project_name.value, 'Marison Tegal');
    assert.equal(selects.branch_id.value, '11');
    assert.equal(selects.status.value, 'sanggup');
    assert.equal(selects.status_perkawinan.value, 'Kawin');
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

test('wp2332 single-branch user with many projects can pick a project', () => {
    const selects = makeSelects();
    const component = makeComponent(selects, {
        addForm: { branch_id: '11', project_name: '', kav: '', consumer_application_id: '' },
    });
    component.projectCatalog = [
        { id: 1, name: 'Marison Kandeman', branch_id: 11 },
        { id: 2, name: 'Marison Tegal', branch_id: 11 },
    ];

    component.init();

    assert.equal(component.addForm.branch_id, '11');
    assert.equal(component.addForm.project_name, '');
    assert.equal(selects.branch_id.value, '11');
});

test('wp2332 single-project branch auto-selects the project and loads kav suggestions', async () => {
    const selects = makeSelects();
    const fetched = [];
    const component = makeComponent(selects, {
        addForm: { branch_id: '11', project_name: '', kav: '', consumer_application_id: '' },
    });
    component.projectCatalog = [
        { id: 2, name: 'Marison Tegal', branch_id: 11 },
    ];
    globalThis.fetch = async (url) => {
        fetched.push(String(url));
        return { ok: true, json: async () => ({ options: ['A12'] }) };
    };

    component.init();
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.equal(component.addForm.project_name, 'Marison Tegal');
    assert.equal(selects.project_name.value, 'Marison Tegal');
    assert.ok(fetched.some((url) => url.includes('project_name=Marison+Tegal')));
});

test('wp2332 changing branch to a single-project branch auto-selects it', () => {
    const selects = makeSelects();
    const component = makeComponent(selects);
    component.projectCatalog = [
        { id: 1, name: 'Marison Kandeman', branch_id: 11 },
        { id: 9, name: 'Proyek Kecil', branch_id: 12 },
    ];
    component.addForm = { branch_id: '12', project_name: 'Marison Kandeman', kav: 'A1', consumer_application_id: '' };

    component.changeAddBranch();

    assert.equal(component.addForm.project_name, 'Proyek Kecil');
});

test('wp2332 multi-branch user without a chosen branch stays unselected', () => {
    const selects = makeSelects();
    const component = makeComponent(selects, {
        addForm: { branch_id: '', project_name: '', kav: '', consumer_application_id: '' },
    });
    component.projectCatalog = [
        { id: 2, name: 'Marison Tegal', branch_id: 11 },
        { id: 3, name: 'Marison Jepara', branch_id: 12 },
    ];

    component.init();

    assert.equal(component.addForm.branch_id, '');
    assert.equal(component.addForm.project_name, '');
});

test('wp235 projects are grouped by branch and branch follows the chosen project', () => {
    const selects = makeSelects();
    const component = makeComponent(selects);
    component.projectCatalog = [
        { id: 1, name: 'Marison Kandeman', branch_id: 11, branch_name: 'KC Batang' },
        { id: 2, name: 'Marison Tegal', branch_id: 11, branch_name: 'KC Batang' },
        { id: 3, name: 'Marison Jepara', branch_id: 12, branch_name: 'KC Jepara' },
    ];
    component.addForm = { branch_id: '', project_name: 'Marison Tegal', kav: '', consumer_application_id: '' };

    const groups = component.groupedProjects();
    assert.equal(groups.length, 2);
    assert.equal(groups[0].branch_name, 'KC Batang');
    assert.deepEqual(groups[0].projects.map((project) => project.name), ['Marison Kandeman', 'Marison Tegal']);

    component.changeAddProject();
    assert.equal(component.addForm.branch_id, '11');
    assert.equal(component.branchNameForProject('Marison Tegal'), 'KC Batang');
});

test('wp235 nominal input formats thousands and stores plain digits', () => {
    const component = makeComponent(makeSelects());
    const event = { target: { value: '15000000' } };

    component.onNominalInput(event, 'add');

    assert.equal(event.target.value, '15.000.000');
    assert.equal(component.addForm.nominal, '15000000');
    assert.equal(component.formatRupiah('1500000'), '1.500.000');
    assert.equal(component.formatRupiah('15000000.00'), '15.000.000');
});

test('wp235 id preview uses branch code, tanggal month, and next sequence', () => {
    const component = makeComponent(makeSelects());
    component.projectCatalog = [{ id: 2, name: 'Marison Tegal', branch_id: 11, branch_name: 'KC Jepara', branch_code: 'JPR' }];
    component.branchCodes = { 11: 'JPR' };
    component.idTransaksiCounts = { '11|2612': 20 };
    component.addForm = { branch_id: '11', project_name: 'Marison Tegal', tanggal: '2026-12-15', kav: '', consumer_application_id: '' };

    assert.equal(component.idPreviewText(), 'ID transaksi dibuat otomatis: DT-JPR-2612-0021 (perkiraan).');

    component.addForm.project_name = '';
    assert.equal(component.idPreviewText(), 'ID transaksi dibuat otomatis setelah proyek dipilih.');
});

test('wp235 blade forms drop removed fields and use grouped project selects', () => {
    assert.match(blade, /<optgroup :label="group\.branch_name">/);
    assert.match(blade, /Keterangan Status Kawin/);
    assert.match(blade, /Sudah dikonfirmasi keuangan/);
    assert.doesNotMatch(blade, /Pilih Konsumen Workspace/);
    assert.doesNotMatch(blade, /ID PSJB/);
    assert.doesNotMatch(blade, /name="id_transaksi"/);
});
