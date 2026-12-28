import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import registerAdminUserCreation from '../../resources/js/admin-user-creation.js';

const view = fs.readFileSync(new URL('../../resources/views/crm/admin-users/create.blade.php', import.meta.url), 'utf8');
const initExpression = view.match(/x-init="([^"]+)"/)?.[1];
const reviewLabelExpression = view.match(/label: (proposalMode \? '[^']+' : '[^']+')/)?.[1];

assert.equal(initExpression, 'step = initialStep');
assert.equal(reviewLabelExpression, "proposalMode ? 'Review & Ajukan' : 'Review & Aktivasi'");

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
    Function('scope', `with (scope) { ${initExpression}; }`)(component);
}

test('WP-2.48 sales requires Status Sales in step 1 and shows it plus all projects in review', () => {
    const salesRole = { id: 1, slug: 'sales', name: 'Sales' };
    const projects = [
        { id: 10, project_name: 'Proyek Utama', branch_id: 5, branch: { name: 'Cabang' } },
        { id: 11, project_name: 'Proyek Tambahan', branch_id: 5, branch: { name: 'Cabang' } },
    ];

    const withoutStatus = registerComponent({
        proposalMode: true, initialStep: 1, roles: [salesRole], branches: [{ id: 5, name: 'Cabang', code: 'CBG' }],
        projects, name: 'Sales Baru', email: 'sales@example.test',
        roleId: 1, primaryBranchId: 5, primaryProjectId: 10, salesCategory: '',
    });
    assert.equal(withoutStatus.validateStep(1), false);
    assert.match(withoutStatus.errorSummary, /Status Sales/);

    const withStatus = registerComponent({
        proposalMode: true, initialStep: 1, roles: [salesRole], branches: [{ id: 5, name: 'Cabang', code: 'CBG' }],
        projects, name: 'Sales Baru', email: 'sales@example.test',
        roleId: 1, primaryBranchId: 5, primaryProjectId: 10,
        additionalProjectIds: [11], salesCategory: 'INHOUSE',
    });
    assert.equal(withStatus.validateStep(1), true);
    assert.equal(withStatus.salesCategoryLabel, 'Inhouse');
    assert.deepEqual(withStatus.allSelectedProjects.map((project) => project.id), [10, 11]);
    assert.deepEqual(withStatus.allProjectNames, ['Proyek Utama', 'Proyek Tambahan']);

    const nonSales = registerComponent({
        proposalMode: false, initialStep: 1, roles: [{ id: 2, slug: 'supervisor', name: 'Supervisor' }],
        roleId: 2, salesCategory: '',
    });
    assert.equal(nonSales.validateStep(1), false); // nama/email belum diisi, bukan karena status sales
    nonSales.name = 'Supervisor Baru';
    nonSales.email = 'supervisor@example.test';
    assert.equal(nonSales.validateStep(1), true);
});

test('WP-2.48 create view has required Status Sales field and always-visible additional projects in proposal mode', () => {
    assert.match(view, /label="Status Sales"/);
    assert.match(view, /name="sales_category"/);
    assert.match(view, /x-model="salesCategory"/);
    assert.match(view, /:required="roleSlug === 'sales'"/);
    assert.doesNotMatch(view, /x-show="!proposalMode \|\| !primaryProjectId"/);
    assert.match(view, /Status Sales/);
    assert.match(view, /Semua proyek/);
    assert.match(view, /allProjectNames/);
});

test('WP-2.48.2 x-for selects bind selected value and keep historical selection', () => {
    assert.match(view, /<template x-for="supervisor in visibleSupervisors"[^>]*>\s*<option[^>]*:selected="String\(supervisor\.id\) === String\(supervisorId\)"/);
    assert.match(view, /<template x-for="coordinator in visibleCoordinators"[^>]*>\s*<option[^>]*:selected="String\(coordinator\.id\) === String\(coordinatorId\)"/);
    assert.match(view, /supervisorHistoricalLabel/);
    assert.match(view, /coordinatorHistoricalLabel/);

    const formView = fs.readFileSync(new URL('../../resources/views/crm/admin-users/_form.blade.php', import.meta.url), 'utf8');
    assert.match(formView, /<option :value="coordinator\.id" :selected="String\(coordinator\.id\) === String\(coordinatorId\)"/);
    assert.match(formView, /historicalCoordinatorName/);
    assert.match(formView, /visibleCoordinators\.some/);
});

test('proposal prefill renders selected coordinator and primary project options in DOM', () => {
    assert.match(view, /<template x-for="coordinator in visibleCoordinators"[^>]*>\s*<option[^>]*:selected="String\(coordinator\.id\) === String\(coordinatorId\)"/);
    assert.match(view, /<template x-for="project in filteredPrimaryProjects"[^>]*>\s*<option[^>]*:selected="String\(project\.id\) === String\(primaryProjectId\)"/);
});

test('proposal mode evaluates create view Alpine expressions without ReferenceError', () => {
    const component = registerComponent({ proposalMode: true, initialStep: 3 });

    assert.doesNotThrow(() => runAlpineInitExpression(component));
    assert.equal(evaluateAlpineExpression(reviewLabelExpression, component), 'Review & Ajukan');
    assert.equal(component.step, 3);
});

test('superadmin mode evaluates create view Alpine expressions without ReferenceError', () => {
    const component = registerComponent({ proposalMode: false, initialStep: 1 });

    assert.doesNotThrow(() => runAlpineInitExpression(component));
    assert.equal(evaluateAlpineExpression(reviewLabelExpression, component), 'Review & Aktivasi');
    assert.equal(component.step, 1);
});

const proposalsView = fs.readFileSync(new URL('../../resources/views/crm/admin-users/sales-proposals.blade.php', import.meta.url), 'utf8');

test('proposal rejection reason uses Indonesian browser validation message', () => {
    assert.match(proposalsView, /oninvalid="this\.setCustomValidity\(this\.value\.length < 10 \? 'Alasan penolakan minimal 10 karakter\.' : ''\)"/);
    assert.match(proposalsView, /oninput="this\.setCustomValidity\(''\)"/);
});
