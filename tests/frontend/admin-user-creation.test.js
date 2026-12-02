import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const view = fs.readFileSync(new URL('../../resources/views/crm/admin-users/create.blade.php', import.meta.url), 'utf8');

test('proposal prefill renders selected coordinator and primary project options in DOM', () => {
    assert.match(view, /<template x-for="coordinator in visibleCoordinators"[^>]*>\s*<option[^>]*:selected="String\(coordinator\.id\) === String\(coordinatorId\)"/);
    assert.match(view, /<template x-for="project in filteredPrimaryProjects"[^>]*>\s*<option[^>]*:selected="String\(project\.id\) === String\(primaryProjectId\)"/);
});

const proposalsView = fs.readFileSync(new URL('../../resources/views/crm/admin-users/sales-proposals.blade.php', import.meta.url), 'utf8');

test('proposal rejection reason uses Indonesian browser validation message', () => {
    assert.match(proposalsView, /oninvalid="this\.setCustomValidity\(this\.value\.length < 10 \? 'Alasan penolakan minimal 10 karakter\.' : ''\)"/);
    assert.match(proposalsView, /oninput="this\.setCustomValidity\(''\)"/);
});
