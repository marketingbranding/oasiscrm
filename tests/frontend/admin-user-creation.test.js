import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import registerAdminUserCreation from '../../resources/js/admin-user-creation.js';

const view = fs.readFileSync(new URL('../../resources/views/crm/admin-users/create.blade.php', import.meta.url), 'utf8');

function registerComponent(config) {
    let factory;
    const Alpine = {
        data(name, callback) {
            assert.equal(name, 'adminUserCreation');
            factory = callback;
        },
    };

    registerAdminUserCreation(Alpine);

    const component = factory(config);
    component.init();

    return component;
}

function evaluateAlpineExpression(expression, component) {
    return Function('scope', `with (scope) { return (${expression}); }`)(component);
}

function runAlpineInitExpression(component) {
    Function('scope', 'with (scope) { step = initialStep; }')(component);
}

test('proposal prefill renders selected coordinator and primary project options in DOM', () => {
    assert.match(view, /<template x-for="coordinator in visibleCoordinators"[^>]*>\s*<option[^>]*:selected="String\(coordinator\.id\) === String\(coordinatorId\)"/);
    assert.match(view, /<template x-for="project in filteredPrimaryProjects"[^>]*>\s*<option[^>]*:selected="String\(project\.id\) === String\(primaryProjectId\)"/);
});

test('proposal mode evaluates create view Alpine expressions without ReferenceError', () => {
    const component = registerComponent({ proposalMode: true, initialStep: 3 });

    assert.doesNotThrow(() => runAlpineInitExpression(component));
    assert.equal(evaluateAlpineExpression('proposalMode ? \'Review & Ajukan\' : \'Review & Aktivasi\'', component), 'Review & Ajukan');
    assert.equal(component.step, 3);
});

test('superadmin mode evaluates create view Alpine expressions without ReferenceError', () => {
    const component = registerComponent({ proposalMode: false, initialStep: 1 });

    assert.doesNotThrow(() => runAlpineInitExpression(component));
    assert.equal(evaluateAlpineExpression('proposalMode ? \'Review & Ajukan\' : \'Review & Aktivasi\'', component), 'Review & Aktivasi');
    assert.equal(component.step, 1);
});

const proposalsView = fs.readFileSync(new URL('../../resources/views/crm/admin-users/sales-proposals.blade.php', import.meta.url), 'utf8');

test('proposal rejection reason uses Indonesian browser validation message', () => {
    assert.match(proposalsView, /oninvalid="this\.setCustomValidity\(this\.value\.length < 10 \? 'Alasan penolakan minimal 10 karakter\.' : ''\)"/);
    assert.match(proposalsView, /oninput="this\.setCustomValidity\(''\)"/);
});
