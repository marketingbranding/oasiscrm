import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const view = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/supervisor-monitoring.blade.php', import.meta.url), 'utf8');
const panel = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/supervisor-sales-panel.blade.php', import.meta.url), 'utf8');
const dayBoard = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/team-day-board.blade.php', import.meta.url), 'utf8');
const perfTable = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/team-performance-table.blade.php', import.meta.url), 'utf8');
const datePicker = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/team-date-picker.blade.php', import.meta.url), 'utf8');
const appStyles = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

test('wp225 supervisor monitoring view has no Times and carries the new sections', () => {
    assert.doesNotMatch(view, /Times_New_Roman/);
    assert.match(view, /Monitoring tim/);
    assert.match(view, /Yang perlu ditindaklanjuti/);
    assert.match(view, /Kinerja periode/);
    assert.doesNotMatch(view, /Belum ke Sheet/);
    assert.match(view, /Semua aman hari ini\./);
    assert.match(panel, /Chat lewat WhatsApp/);
    assert.match(panel, /7 hari terakhir/);
    assert.match(view, /tema-tinta-monitoring-tim/);
});

test('wp226 UAT contract: date button, shared ruler scale, performance groups, mobile summary, lead badge', () => {
    assert.match(view, /spv-date-today \{\{ \$monitorDate->isSameDay\(\$todayJakarta\)/);
    assert.match(dayBoard, /spv-ruler-head-scale/);
    assert.match(dayBoard, /style="left:\{\{ \(\(\$hour - 7\) \/ 12\) \* 100 \}\}%"/);
    assert.match(perfTable, /<th colspan="2" class="spv-perf-group-discipline">Disiplin rencana<\/th>/);
    assert.match(perfTable, /<th colspan="5" class="spv-perf-group-movement">Lead yang bergerak dalam periode<\/th>/);
    assert.match(perfTable, /<th class="spv-perf-group-check">Perlu dicek<\/th>/);
    assert.match(perfTable, /<th class="spv-perf-group-check">Lead tanpa kabar<\/th>/);
    assert.doesNotMatch(perfTable, /rowspan="2" class="spv-perf-group-check"/);
    assert.match(panel, /placeholder="Cari nama \/ HP"/);
    assert.match(panel, /spv-lead-stage-badge/);
    assert.match(panel, /\$detailPeriodLabel/);
    assert.match(appStyles, /\.spv-date-today \{[^}]*height: 36px[^}]*padding: 0 12px/s);
    assert.match(appStyles, /\.spv-ruler-head-scale \{ position: relative/);
    assert.match(appStyles, /\.spv-perf-table \.spv-perf-group-movement \{ border-left: 3px solid #111/s);
    assert.match(appStyles, /\.spv-detail-leads li \.spv-lead-stage-badge \{[^}]*font-size: 11px[^}]*font-weight: 800/s);
    assert.match(appStyles, /\.spv-day-number small \{ display: none; }/);
});

test('wp226 UAT final: hari ini button overrides arrow sizing and ruler header reserves row meta column', () => {
    assert.match(appStyles, /\.spv-date-nav a\.spv-date-today \{[^}]*width: auto;[^}]*min-width: 0;[^}]*height: 36px;[^}]*padding: 0 12px;[^}]*font-size: 13px;[^}]*font-weight: 800;[^}]*white-space: nowrap/s);
    assert.match(appStyles, /\.spv-day-ruler-head \{[^}]*grid-template-columns: minmax\(140px, 220px\) minmax\(0, 1fr\) auto/s);
    assert.match(dayBoard, /spv-ruler-head-meta/);
});

test('wp2261 panel contract: section boxes, rulers, target line at 80 percent, and copy', () => {
    assert.match(view, /partials\.supervisor-sales-panel/);
    assert.match(view, /id="spv-detail-root"/);
    assert.match(dayBoard, /data-spv-sales-id="\{\{ \$row\['id'\] \}\}"/);
    assert.match(panel, /Jam kegiatan 7 hari terakhir/);
    assert.match(panel, /Batang = jam yang dikirim ke koordinator\. Garis putus = target/);
    assert.match(panel, /Kegiatan hari ini/);
    assert.match(panel, /Posisi lead saat ini/);
    assert.match(panel, /Semua lead aktif milik sales ini, menurut tahap sekarang\./);
    assert.match(panel, /Lihat semua lead sales ini/);
    assert.match(panel, /\(int\) \$weekDay\['target_minutes'\] \/ 600\) \* 100/);
    assert.match(panel, /spv-detail-week-bar/);
    assert.match(panel, /spv-detail-week-target/);
    assert.match(panel, /spv-detail-stage-bar/);
    assert.match(panel, /spv-detail-box/);
    assert.match(panel, /data-spv-load-more/);
    assert.match(panel, /aria-labelledby="spv-detail-name"/);
    assert.match(appStyles, /\.spv-detail-box \{[^}]*background: #fff;[^}]*border: 2px solid #111;[^}]*padding: 12px 14px/s);
    assert.match(appStyles, /\.spv-detail-box h3 \{[^}]*font-size: 15px;[^}]*font-weight: 900/s);
    assert.match(appStyles, /\.spv-detail-week-bar-track, \.spv-detail-stage-bar-track \{[^}]*height: 14px;[^}]*background: #f3efe3;[^}]*overflow: visible/s);
    assert.match(appStyles, /\.spv-detail-week-target \{[^}]*top: -3px;[^}]*bottom: -3px;[^}]*border-left: 2px dashed #111/s);
    assert.match(appStyles, /\.spv-detail-week-bar\.is-less, \.spv-detail-stage-bar\.is-less \{[^}]*background: #fcc20f;[^}]*border: 1px solid #111/s);
    assert.match(appStyles, /\.spv-detail-week-bar\.is-done, \.spv-detail-stage-bar\.is-done \{[^}]*background: #111/s);
    assert.match(appStyles, /\.spv-detail-week-bar-row \{ display: grid; grid-template-columns: 70px minmax\(0, 1fr\) 64px/s);
    assert.match(appStyles, /\.spv-detail-stage-bar-row \{ display: grid; grid-template-columns: 90px minmax\(0, 1fr\) 40px/s);
    assert.match(appStyles, /\.spv-detail-agendas li \{[^}]*grid-template-columns: 96px minmax\(0, 1fr\) auto/s);
    assert.match(appStyles, /\.spv-detail-close \{[^}]*width: 38px;[^}]*height: 38px/s);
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
    assert.match(datePicker, /data-team-date-picker/);
    assert.match(datePicker, /data-team-date-grid/);
});

const coordinatorView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/coordinator-leads.blade.php', import.meta.url), 'utf8');
const coordinatorPanel = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/coordinator-sales-panel.blade.php', import.meta.url), 'utf8');
const teamActionSheets = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/team-action-sheets.blade.php', import.meta.url), 'utf8');
const reminderBand = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/coordinator-reminder-band.blade.php', import.meta.url), 'utf8');
const datePickerJs = readFileSync(new URL('../../resources/js/team-date-picker.js', import.meta.url), 'utf8');

test('wp227 coordinator frame: single tab layer, badges, Lainnya menu, no sheet text on main screen', () => {
    assert.match(coordinatorView, /\$tabUrl\('today'\)/);
    assert.match(coordinatorView, /\$tabUrl\('lead'\)/);
    assert.match(coordinatorView, /\$tabUrl\('report'\)/);
    assert.match(coordinatorView, /coordinator-tab-count/);
    assert.match(coordinatorView, /Lainnya/);
    assert.match(coordinatorView, /@if\(\$canSync\)/);
    assert.doesNotMatch(coordinatorView, /Times_New_Roman/);
    assert.doesNotMatch(coordinatorView, />Ringkasan</);
    assert.doesNotMatch(coordinatorView, />Perlu update</);
    assert.match(coordinatorView, /coordinator-bottom-nav/);
    assert.match(coordinatorView, /coordinator-bulk-bar/);
    assert.match(coordinatorView, /dipilih/);
});

test('wp227 calendar popover: month nav, weekday header, status dots, disabled future', () => {
    assert.match(datePicker, /data-team-date-toggle/);
    assert.match(datePicker, /aria-label="Bulan sebelumnya"/);
    assert.match(datePicker, /aria-label="Bulan berikutnya"/);
    assert.match(datePicker, /team-date-dot is-\{\{ \$day\['state'\] \}\}/);
    assert.match(datePicker, /aria-disabled="true"/);
    assert.match(datePicker, /is-today/);
    assert.match(appStyles, /\.team-date-dot\.is-done \{ background: #1e7b45/s);
    assert.match(appStyles, /\.team-date-dot\.is-partial \{ background: #d97706/s);
    assert.match(appStyles, /\.team-date-dot\.is-missing \{ background: #c0392b/s);
    assert.match(datePickerJs, /team-date-picker|TeamDatePicker/);
});

test('wp227 reminder sheet: WA only when phone exists and notes max 200', () => {
    assert.match(teamActionSheets, /x-show="waLink\(id\)"/);
    assert.match(teamActionSheets, /maxlength="200"/);
    assert.match(teamActionSheets, /reminderReason: 'plan'/);
    assert.match(teamActionSheets, /detail\.reason \|\| 'result'/);
});

test('wp227 coordinator activity sheet: times, duration bumps, ruler slots', () => {
    assert.match(teamActionSheets, /name="start_time"/);
    assert.match(teamActionSheets, /name="end_time"/);
    assert.match(teamActionSheets, /\+30 mnt/);
    assert.match(teamActionSheets, /\+4 jam/);
    assert.match(teamActionSheets, /coordinator-activity-ruler/);
    assert.match(teamActionSheets, /coordinator-activity-slots/);
    assert.match(teamActionSheets, /Isi <span/);
    assert.match(teamActionSheets, /Dari atasan\. Sales tetap mengisi hasil dan bukti\./);
});

test('wp227 panel and band: remind/activity actions, change request, dismiss one hour', () => {
    // WP-2.36: formulir minta ubah pindah ke menu ⋯ per kegiatan (partial aksi).
    assert.match(coordinatorPanel, /coordinator-agenda-actions/);
    assert.match(coordinatorPanel, /team-remind/);
    assert.match(coordinatorPanel, /team-activity/);
    assert.match(reminderBand, /Date\.now\(\) \+ 3600000/);
    assert.match(reminderBand, /Nanti/);
});
