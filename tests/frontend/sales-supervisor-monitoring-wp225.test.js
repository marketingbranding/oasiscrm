import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const view = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/supervisor-monitoring.blade.php', import.meta.url), 'utf8');
const appStyles = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

test('wp225 supervisor monitoring view has no Times and carries the new sections', () => {
    assert.doesNotMatch(view, /Times_New_Roman/);
    assert.match(view, /Monitoring tim/);
    assert.match(view, /Yang perlu ditindaklanjuti/);
    assert.match(view, /Kinerja periode/);
    assert.doesNotMatch(view, /Belum ke Sheet/);
    assert.match(view, /Semua aman hari ini\./);
    assert.match(view, /Chat lewat WhatsApp/);
    assert.match(view, /7 hari terakhir/);
    assert.match(view, /tema-tinta-monitoring-tim/);
});

test('wp225 supervisor monitoring css: ruler, four numbers, detail panel, mobile order', () => {
    assert.match(appStyles, /\.spv-mon-numbers \{ display: grid; grid-template-columns: repeat\(4,/s);
    assert.match(appStyles, /\.spv-mon-number\.is-yellow \{ border-left-color: #fcc20f/);
    assert.match(appStyles, /\.spv-mon-number\.is-green \{ border-left-color: #1e7b45/);
    assert.match(appStyles, /\.spv-mon-number\.is-red \{ border-left-color: #c0392b/);
    assert.match(appStyles, /\.spv-ruler-block\.is-done \{ background: #111/);
    assert.match(appStyles, /\.spv-ruler-block\.is-pending \{ background: #fcc20f/);
    assert.match(appStyles, /\.spv-ruler-now \{[^}]*background: #c0392b/s);
    assert.match(appStyles, /\.spv-sales-table tbody tr\.is-selected \{ background: #fff3b0/);
    assert.match(appStyles, /\.spv-sales-detail \{[^}]*width: 440px/s);
    assert.match(appStyles, /@media \(max-width: 1023\.98px\) \{/s);
    assert.match(appStyles, /\.spv-attention-section \{ order: 1;/s);
    assert.match(appStyles, /\.spv-mon-page\.has-sales-detail[^}]*display: none/s);
    assert.match(appStyles, /\.spv-sales-card \.spv-ruler \{ display: block/s);
    assert.match(appStyles, /\.spv-sales-card \.spv-ruler \{[^}]*height: 16px/s);
    assert.match(appStyles, /\.spv-date-nav \{ display: grid !important; grid-template-columns: 42px minmax\(0, 1fr\) 42px auto/s);
    assert.match(appStyles, /@media \(max-width: 479px\) \{[^}]*\.spv-date-full \{ display: none/s);
    assert.match(appStyles, /\.spv-detail-backdrop \{[^}]*background: rgba\(17, 17, 17, \.35\)/s);
    assert.match(view, /detail_sales_id/);
    assert.match(view, /spv-date-short/);
});
