import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const timepicker = fs.readFileSync(new URL('../../resources/js/crm-timepicker.js', import.meta.url), 'utf8');

test('time picker tolerates layouts without optional arrow element', () => {
    assert.match(timepicker, /const arrow = wrapper\.querySelector\('\.time-arrow'\);\s*if \(arrow\) arrow\.textContent = '▲';/);
});
