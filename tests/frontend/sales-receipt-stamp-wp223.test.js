import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const paperSource = readFileSync(new URL('../../resources/js/sales-agenda-paper.js', import.meta.url), 'utf8');
const appStyles = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
const receiptView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/agenda-receipt.blade.php', import.meta.url), 'utf8');
const canvasView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/agenda-receipt-canvas.blade.php', import.meta.url), 'utf8');

test('cap terkirim disisipkan di halaman lama saat submit dan dug tepat saat cap mendarat', () => {
    assert.match(receiptView, /data-sales-receipt-stamp-host/);
    assert.match(receiptView, /TERKIRIM /);
    assert.match(receiptView, /data-receipt-stamp-hours=/);
    assert.match(canvasView, /data-receipt-stamp-hours=/);
    assert.doesNotMatch(receiptView, /data-sales-stamp="target"/);
    assert.match(canvasView, /data-sales-stamp="target"/);
    assert.match(canvasView, /TARGET TERCAPAI/);
    assert.doesNotMatch(paperSource, /sessionStorage/);
    assert.doesNotMatch(paperSource, /wp223-sales-receipt-stamp/);
    assert.doesNotMatch(paperSource, /oasisToast/);
    assert.match(paperSource, /insertSubmittedStamp\(receiptForm\)/);
    assert.match(paperSource, /dataset\.receiptStampHours/);
    assert.match(paperSource, /scheduleStampSound\(0\.28\)/);
    assert.doesNotMatch(paperSource, /\n\s+playTearSound\(\);\n/);
    assert.match(paperSource, /candidate\.offsetParent !== null/);
    assert.match(paperSource, /oscillator\.type = 'triangle'/);
    assert.match(paperSource, /setValueAtTime\(220, startAt\)/);
    assert.match(paperSource, /exponentialRampToValueAtTime\(90, startAt \+ 0\.15\)/);
    assert.match(paperSource, /gain\.gain\.setValueAtTime\(0\.6, startAt\)/);
    assert.match(paperSource, /noiseFilter\.type = 'lowpass'/);
    assert.match(paperSource, /setValueAtTime\(1200, startAt\)/);
    assert.match(paperSource, /noiseGain\.gain\.setValueAtTime\(0\.5, startAt\)/);
    assert.match(paperSource, /gain\.gain\.value = 0\.09;/);
    assert.match(paperSource, /prefers-reduced-motion: reduce/);
    assert.match(appStyles, /@keyframes sales-stamp-land/);
    assert.match(appStyles, /\.sales-receipt-stamp\.is-stamping \{ animation: sales-stamp-land/s);
    assert.match(appStyles, /scale\(3\.2\)/);
    assert.match(appStyles, /blur\(7px\)/);
    assert.match(appStyles, /cubic-bezier\(\.2,\.8,\.3,1\)/);
});

test('wp224 uat: journey satu kolom, bar bawah hitam, struk berborder dan bergerigi svg', () => {
    assert.match(appStyles, /\.sales-lead-journey-timeline li \{[^}]*grid-template-columns: 16px minmax\(0, 1fr\) auto/s);
    assert.match(appStyles, /\.sales-mobile-detail-page \.sales-lead-detail-contact-actions \{[^}]*grid-template-columns: minmax\(0, 1fr\) 120px[^}]*width: 100%/s);
    assert.match(appStyles, /\.sales-lead-stage-option input\[type='radio'\] \{[^}]*appearance: none/s);
    assert.match(appStyles, /\.sales-lead-stage-option input\[type='radio'\]:checked \{ background-color: #111/s);
    assert.match(appStyles, /\.sales-receipt-bottom-bar \{ background: #111/s);
    assert.match(appStyles, /\.sales-receipt-bottom-bar \.sales-receipt-submit-help \{ color: #fff/s);
    assert.match(appStyles, /\.sales-receipt-inline-paper \{[^}]*border: 2px solid #111/s);
    assert.match(appStyles, /\.sales-receipt-inline-paper::after \{[^}]*data:image\/svg\+xml/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-receipt-paper-heading\.sales-receipt-heading--stamped \{ padding-right: 150px !important;/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-receipt-paper\.sales-receipt-inline-paper \{[^}]*border: 2px solid #111/s);
    assert.match(appStyles, /\.sales-lead-stage-sheet-heading h3 \{ font: 900 18px/s);
    assert.match(appStyles, /\.sales-lead-stage-submit \{ background: #111/s);
    assert.match(appStyles, /\.sales-receipt-inline-paper \{[^}]*clip-path: none/s);
});

test('wp224 v2: baris agenda grid rapat, blok jam kosong, dan meja struk', () => {
    assert.match(appStyles, /\.sales-agenda-row \{ display: grid !important; grid-template-columns: minmax\(0, 1fr\) auto/s);
    assert.match(appStyles, /\.sales-agenda-gap-row \{[^}]*border: 2px dashed #b8b3a4/s);
    assert.match(appStyles, /\.sales-receipt-desk \{ background: #e6e0d0;/s);
    assert.match(appStyles, /\.sales-receipt-desk \.sales-receipt-inline-paper::after \{[^}]*data:image\/svg\+xml/s);
    assert.match(appStyles, /box-shadow: 0 6px 14px rgba\(17, 17, 17, \.12\)/s);
    assert.match(appStyles, /\.sales-submitted-activities-heading h4/s);
});

test('selektor tombol WA lebih spesifik dari aturan putih kartu mobile', () => {
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card \.sales-lead-mobile-card-actions a\.sales-lead-card-wa \{[^}]*background: #1e7b45/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card \.sales-lead-mobile-card-actions a\.sales-lead-card-wa\.is-outline \{[^}]*background: #fff/s);
    assert.doesNotMatch(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card \.sales-lead-card-wa \{/);
});
