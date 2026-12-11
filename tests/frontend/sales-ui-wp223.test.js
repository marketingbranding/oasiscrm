import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const reminderSource = readFileSync(new URL('../../resources/js/sales-daily-reminder.js', import.meta.url), 'utf8');
const leadDetailView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/lead-detail.blade.php', import.meta.url), 'utf8');
const appStyles = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
const reminderView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/_daily-reminder.blade.php', import.meta.url), 'utf8');

test('wp223 daily reminder remembers dismissal today in localStorage with try/catch', () => {
    assert.match(reminderSource, /hideToday: false/);
    assert.match(reminderView, /x-model="hideToday">/);
    assert.doesNotMatch(reminderView, /id="sales-daily-reminder-hide-today"[^>]*checked/);
    assert.match(reminderSource, /window\.localStorage\.setItem\(key, '1'\)/);
    assert.match(reminderSource, /window\.localStorage\.getItem\(key\)/);
    assert.match(reminderSource, /sales-daily-reminder-dismissed:/);
    assert.match(reminderSource, /async close\(\) \{[^}]*this\.rememberDismissal\(\)/s);
    assert.ok((reminderSource.match(/try \{/g) || []).length >= 2);
});

test('wp223 lead progress labels do not break mid-word and are not duplicated', () => {
    assert.match(appStyles, /\.sales-lead-detail-progress-steps span \{[^}]*white-space: nowrap !important;/s);
    assert.match(appStyles, /\.sales-lead-stage-controls--progress strong,\s*\n\s*\.sales-lead-detail-progress \.sales-lead-stage-placeholder strong|\.sales-lead-stage-placeholder strong \{[^}]*white-space: nowrap !important;/s);
    assert.doesNotMatch(leadDetailView, /\$isCorrection \? 'Koreksi Data' : 'Catat'/);
    assert.match(leadDetailView, /\$isCorrection \? 'Koreksi' : 'Catat'/);
    assert.doesNotMatch(leadDetailView, /sales-lead-detail-progress-steps">@foreach\(array_slice\(\\App\\Models\\SalesLead::STAGE_V3_ORDER/);
});

test('wp223 add-lead panel on phones is a full-height flex column with a scrolling middle area', () => {
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-entry-panel\[open\] \{ display: flex !important; flex-direction: column !important; height: 100dvh !important;/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-entry-panel\[open\] > \.sales-lead-entry-form \{ flex: none !important; height: calc\(100dvh - 76px\) !important; min-height: 0 !important; display: flex !important; flex-direction: column !important;/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-entry-panel\[open\] > \.sales-lead-entry-form \.sales-lead-entry-scroll \{ flex: 1 1 0px !important; min-height: 0 !important; overflow-y: auto !important; -webkit-overflow-scrolling: touch;/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-entry-panel\[open\] > \.sales-lead-entry-form \.sales-lead-form-actions \{ position: static !important;[^}]*env\(safe-area-inset-bottom\)/s);
});

test('wp223 compact lead card css keeps actions at 36px and card padding small', () => {
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card \{[^}]*padding: 10px 12px !important;/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card \.sales-lead-mobile-card-actions a \{[^}]*min-height: 36px !important;/s);
    assert.match(appStyles, /body\.sales-personal-page \.sales-lead-mobile-card-top h3 \{[^}]*white-space: nowrap !important;/s);
});
