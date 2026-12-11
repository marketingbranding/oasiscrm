import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const paperSource = readFileSync(new URL('../../resources/js/sales-agenda-paper.js', import.meta.url), 'utf8');
const appStyles = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
const receiptView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/agenda-receipt.blade.php', import.meta.url), 'utf8');
const canvasView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/agenda-receipt-canvas.blade.php', import.meta.url), 'utf8');

test('cap terkirim memakai animasi jatuh dan bunyi dug web audio', () => {
    assert.match(receiptView, /data-sales-receipt-stamp-host/);
    assert.match(receiptView, /TERKIRIM /);
    assert.doesNotMatch(receiptView, /data-sales-stamp="target"/);
    assert.match(canvasView, /data-sales-stamp="target"/);
    assert.match(canvasView, /TARGET TERCAPAI/);
    assert.match(paperSource, /wp223-sales-receipt-stamp/);
    assert.match(paperSource, /sessionStorage/);
    assert.doesNotMatch(paperSource, /oasisToast/);
    assert.match(paperSource, /scheduleStampSound\(1\.1\)/);
    assert.match(paperSource, /140/);
    assert.match(paperSource, /42/);
    assert.match(paperSource, /prefers-reduced-motion: reduce/);
    assert.match(appStyles, /@keyframes sales-stamp-land/);
    assert.match(appStyles, /scale\(3\.2\)/);
    assert.match(appStyles, /blur\(7px\)/);
    assert.match(appStyles, /cubic-bezier\(\.2,\.8,\.3,1\)/);
});

test('selektor tombol WA lebih spesifik dari aturan putih kartu mobile', () => {
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card \.sales-lead-mobile-card-actions a\.sales-lead-card-wa \{[^}]*background: #1e7b45/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card \.sales-lead-mobile-card-actions a\.sales-lead-card-wa\.is-outline \{[^}]*background: #fff/s);
    assert.doesNotMatch(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card \.sales-lead-card-wa \{/);
});
