import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const view = fs.readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/lead-saya.blade.php', import.meta.url), 'utf8');
const script = fs.readFileSync(new URL('../../resources/js/sales-pocketbook.js', import.meta.url), 'utf8');
const css = fs.readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

test('Lead Saya exposes shareable date filter controls with preserved status and search', () => {
    assert.match(view, /name="lead_period"/);
    assert.match(view, /name="lead_date_from"/);
    assert.match(view, /name="lead_date_to"/);
    assert.match(view, /lead_status/);
    assert.match(view, /name="q"/);
    assert.match(view, /Minggu ini/);
    assert.match(view, /Minggu lalu/);
    assert.match(view, /Bulan ini/);
    assert.match(view, /Hari ini/);
    assert.match(view, /Dari – Sampai/);
    assert.match(view, /sales-lead-period-sheet/);
});

test('Lead Saya date controls support touch targets and URL-first browser persistence', () => {
    assert.match(css, /\.sales-lead-period-option \{[^}]*min-height: 48px/s);
    assert.match(css, /\.sales-lead-filter-chip, \.sales-lead-period-button \{[^}]*min-height: 44px/s);
    assert.match(script, /new URLSearchParams\(window\.location\.search\)/);
    assert.match(script, /localStorage\.setItem/);
    assert.match(script, /salesLeadDateFilter/);
});

test('Lead Saya filtered empty state resets the selected period and browser preference', () => {
    assert.match(view, /Tidak ada lead pada/);
    assert.match(view, /Tampilkan semua lead/);
    assert.match(view, /@click="remember\('all'\)"/);
    assert.match(view, /lead_period.*all/s);
});

test('Lead Saya renders date validation feedback beside the filter', () => {
    assert.match(view, /Filter tanggal belum diterapkan\./);
    assert.match(view, /leadDateFilterErrorMessages/);
    assert.match(script, /validPeriods/);
});

test('Lead Saya reset action persists the all-period selection at runtime', () => {
    const componentSource = script.match(/    Alpine\.data\('salesLeadDateFilter'[\s\S]*?\n    \}\)\);/)[0];
    let factory;
    const Alpine = { data: (_name, callback) => { factory = callback; } };

    new Function('Alpine', componentSource)(Alpine);
    const stored = [];
    globalThis.localStorage = { setItem: (...args) => stored.push(args) };

    const filter = factory('this_week', '2026-11-16', '2026-11-22', 42);
    filter.remember('all');

    assert.deepEqual(stored, [['oasis.sales.42.lead-date-filter', '{"period":"all","dateFrom":"2026-11-16","dateTo":"2026-11-22"}']]);
});
