import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const read = (relative) => fs.readFileSync(new URL(relative, import.meta.url), 'utf8');

const coordinatorPanel = read('../../resources/views/crm/sales-pocketbook/partials/coordinator-sales-panel.blade.php');
const supervisorPanel = read('../../resources/views/crm/sales-pocketbook/partials/supervisor-sales-panel.blade.php');
const actions = read('../../resources/views/crm/sales-pocketbook/partials/coordinator-agenda-actions.blade.php');
const cancelledSummary = read('../../resources/views/crm/sales-pocketbook/partials/cancelled-agenda-summary.blade.php');

test('wp236 old Minta ubah kegiatan blocks are removed from both panels', () => {
    assert.doesNotMatch(coordinatorPanel, /<h3>Minta ubah kegiatan<\/h3>/);
    assert.doesNotMatch(supervisorPanel, /<h3>Minta ubah kegiatan<\/h3>/);
    assert.doesNotMatch(coordinatorPanel, /team-change-request/);
    assert.doesNotMatch(supervisorPanel, /team-change-request/);
});

test('wp236 both panels include the per-agenda action menu and cancelled summary', () => {
    assert.match(coordinatorPanel, /coordinator-agenda-actions/);
    assert.match(supervisorPanel, /coordinator-agenda-actions/);
    assert.match(coordinatorPanel, /cancelled-agenda-summary/);
    assert.match(supervisorPanel, /cancelled-agenda-summary/);
});

test('wp236 action menu exposes minta ubah, pindah tanggal, and hapus with optimistic lock', () => {
    assert.match(actions, /aria-label="Aksi kegiatan/);
    assert.match(actions, /⋯/);
    assert.match(actions, /coordinator-agendas\.change-request/);
    assert.match(actions, /coordinator-agendas\.move/);
    assert.match(actions, /coordinator-agendas\.delete/);
    assert.match(actions, /name="expected_updated_at"/);
    assert.match(actions, /name="tanggal_tujuan"/);
    assert.match(actions, /Pindah tanggal/);
    assert.match(actions, /Hapus kegiatan/);
});

test('wp236 delete button stays disabled until a reason is chosen', () => {
    assert.match(actions, /x-data="\{ alasan: '' \}"/);
    assert.match(actions, /x-model="alasan"/);
    assert.match(actions, /:disabled="!alasan"/);
    assert.match(actions, /CoordinatorAgendaActionService::CANCEL_REASONS/);
    const service = read('../../app/Services/CoordinatorAgendaActionService.php');
    for (const reason of ['Salah tanggal', 'Dobel', 'Salah isi', 'Tidak jadi dilakukan']) {
        assert.match(service, new RegExp(reason));
    }
});

test('wp236 cancelled summary shows count and reasons', () => {
    assert.match(cancelledSummary, /kegiatan dibatalkan/);
    assert.match(cancelledSummary, /cancellation_reason/);
});
