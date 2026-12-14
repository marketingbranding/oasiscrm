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

test('wp226 UAT contract: date button, shared ruler scale, performance groups, mobile summary, lead badge', () => {
    assert.match(view, /spv-date-today \{\{ \$monitorDate->isSameDay\(\$todayJakarta\)/);
    assert.match(view, /spv-ruler-head-scale/);
    assert.match(view, /style="left:\{\{ \(\(\$hour - 7\) \/ 12\) \* 100 \}\}%"/);
    assert.match(view, /<th colspan="2" class="spv-perf-group-discipline">Disiplin rencana<\/th>/);
    assert.match(view, /<th colspan="5" class="spv-perf-group-movement">Lead yang bergerak dalam periode<\/th>/);
    assert.match(view, /<th rowspan="2" class="spv-perf-group-check">Perlu dicek<\/th>/);
    assert.match(view, /placeholder="Cari nama \/ HP"/);
    assert.match(view, /spv-lead-stage-badge/);
    assert.match(view, /\$detailPeriodLabel/);
    assert.match(appStyles, /\.spv-date-today \{[^}]*height: 36px[^}]*padding: 0 12px/s);
    assert.match(appStyles, /\.spv-ruler-head-scale \{ position: relative/);
    assert.match(appStyles, /\.spv-perf-table \.spv-perf-group-movement \{ border-left: 3px solid #111/s);
    assert.match(appStyles, /\.spv-detail-leads li \.spv-lead-stage-badge \{[^}]*font-size: 11px[^}]*font-weight: 800/s);
    assert.match(appStyles, /\.spv-day-number small \{ display: none; }/);
});

test('wp226 UAT final: hari ini button overrides arrow sizing and ruler header reserves row meta column', () => {
    assert.match(appStyles, /\.spv-date-nav a\.spv-date-today \{[^}]*width: auto;[^}]*min-width: 0;[^}]*height: 36px;[^}]*padding: 0 12px;[^}]*font-size: 13px;[^}]*font-weight: 800;[^}]*white-space: nowrap/s);
    assert.match(appStyles, /\.spv-day-ruler-head \{[^}]*grid-template-columns: minmax\(140px, 220px\) minmax\(0, 1fr\) auto/s);
    assert.match(view, /spv-ruler-head-meta/);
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
