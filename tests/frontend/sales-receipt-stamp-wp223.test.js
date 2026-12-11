import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const paperSource = readFileSync(new URL('../../resources/js/sales-agenda-paper.js', import.meta.url), 'utf8');
const appStyles = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
const receiptView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/agenda-receipt.blade.php', import.meta.url), 'utf8');

test('cap terkirim memakai animasi jatuh dan bunyi dug web audio', () => {
    assert.match(receiptView, /data-sales-receipt-stamp-host/);
    assert.match(receiptView, /TERKIRIM /);
    assert.match(receiptView, /TARGET TERCAPAI/);
    assert.match(paperSource, /wp223-sales-receipt-stamp/);
    assert.match(paperSource, /sessionStorage/);
    assert.match(paperSource, /Rencana terkirim ke koordinator\./);
    assert.match(paperSource, /140/);
    assert.match(paperSource, /42/);
    assert.match(paperSource, /prefers-reduced-motion: reduce/);
    assert.match(appStyles, /@keyframes sales-stamp-land/);
    assert.match(appStyles, /scale\(3\.2\)/);
    assert.match(appStyles, /blur\(7px\)/);
    assert.match(appStyles, /cubic-bezier\(\.2,\.8,\.3,1\)/);
});
