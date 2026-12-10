import assert from 'node:assert/strict';
import test from 'node:test';
import registerSalesAgendaDetail, { convertHeicToJpeg, syncAgendaCompletionState, UNSUPPORTED_PHOTO_MESSAGE } from '../../resources/js/sales-agenda-detail.js';
import { readFileSync } from 'node:fs';

const agendaReceiptView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/agenda-receipt.blade.php', import.meta.url), 'utf8');
const agendaCanvasView = readFileSync(new URL('../../resources/views/crm/sales-pocketbook/partials/agenda-receipt-canvas.blade.php', import.meta.url), 'utf8');

test('renders the delete dialog outside the receipt preview wrapper', () => {
    assert.match(agendaReceiptView, /data-agenda-delete-modal="sales-agenda-delete-confirm"/);
    assert.doesNotMatch(agendaCanvasView, /data-agenda-delete-modal/);
});

test('renders the empty agenda state copy', () => {
    assert.match(agendaReceiptView, /Belum ada rencana hari ini/);
});

test('renders planned agendas as a saved draft with edit and delete actions', () => {
    assert.match(agendaReceiptView, /Draft rencana tersimpan/);
    assert.match(agendaReceiptView, /data-agenda-edit/);
    assert.match(agendaReceiptView, /data-agenda-delete/);
});

test('renders completed agendas without draft actions and with completion guidance', () => {
    assert.match(agendaReceiptView, /Semua kegiatan sudah selesai\. Kirim ke koordinator bila target tercapai\./);
    assert.match(agendaReceiptView, /status === 'done'/);
});

test('keeps delete action wired to the shared modal event', () => {
    assert.match(agendaReceiptView, /@click="requestAgendaDelete\(\$event\)"/);
    assert.match(agendaReceiptView, /data-agenda-delete-url=/);
});

function completionForm(resultValue = '') {
    const attributes = {};
    const result = { value: resultValue };
    const submit = {
        disabled: true,
        setAttribute(name, value) {
            attributes[name] = value;
        },
    };

    return {
        result,
        submit,
        dataset: { evidenceCount: '1' },
        attributes,
        querySelector(selector) {
            if (selector === '[data-agenda-result]') {
                return result;
            }

            if (selector === '[data-complete-agenda]') {
                return submit;
            }

            return null;
        },
    };
}

test('converts a natively decoded HEIC image to a resized JPEG blob', async () => {
    const previousCreateImageBitmap = globalThis.createImageBitmap;
    const previousDocument = globalThis.document;
    const previousURL = globalThis.URL;
    const canvas = {
        width: 0,
        height: 0,
        getContext: () => ({ drawImage() {} }),
        toBlob(callback, type, quality) {
            callback({ type, quality, width: this.width, height: this.height });
        },
    };
    globalThis.createImageBitmap = async () => ({ width: 3200, height: 1600, close() {} });
    globalThis.document = { createElement: () => canvas };
    globalThis.URL = { createObjectURL: () => 'blob:heic', revokeObjectURL() {} };

    try {
        const result = await convertHeicToJpeg({ type: 'image/heic' });

        assert.equal(result.type, 'image/jpeg');
        assert.equal(result.width, 1600);
        assert.equal(result.height, 800);
    } finally {
        globalThis.createImageBitmap = previousCreateImageBitmap;
        globalThis.document = previousDocument;
        globalThis.URL = previousURL;
    }
});

test('returns the exact Indonesian error when native HEIC decoding fails', async () => {
    const previousCreateImageBitmap = globalThis.createImageBitmap;
    globalThis.createImageBitmap = async () => {
        throw new Error('decode failed');
    };

    try {
        await assert.rejects(() => convertHeicToJpeg({ type: 'image/heic' }), { message: UNSUPPORTED_PHOTO_MESSAGE });
    } finally {
        globalThis.createImageBitmap = previousCreateImageBitmap;
    }
});

test('keeps agenda completion disabled when activity result is empty or whitespace', () => {
    const form = completionForm('   ');

    syncAgendaCompletionState(form);

    assert.equal(form.submit.disabled, true);
    assert.equal(form.attributes['aria-disabled'], 'true');
});

test('enables agenda completion when activity result contains text', () => {
    const form = completionForm('  Kunjungan selesai  ');

    syncAgendaCompletionState(form);

    assert.equal(form.submit.disabled, false);
    assert.equal(form.attributes['aria-disabled'], 'false');
});

test('does not submit the agenda form when HEIC decoding fails', async () => {
    const previousDocument = globalThis.document;
    const form = {
        requestSubmit() {
            throw new Error('requestSubmit should not be called');
        },
        querySelector(selector) {
            if (selector === '[data-photo-input]') {
                return input;
            }
            return null;
        },
    };
    const listeners = {};
    const input = {
        files: [{ type: 'image/heic' }],
        addEventListener(event, listener) {
            listeners[event] = listener;
        },
    };
    globalThis.document = {
        querySelectorAll(selector) {
            return selector === '[data-agenda-photo-slot]' ? [form] : [];
        },
    };

    try {
        registerSalesAgendaDetail();
        await listeners.change();
    } finally {
        globalThis.document = previousDocument;
    }
});

test('reopens the native picker when HEIC conversion fails and retry is clicked', async () => {
    const previousCreateImageBitmap = globalThis.createImageBitmap;
    const previousDocument = globalThis.document;
    const retry = {
        hidden: true,
        removeAttribute(name) {
            if (name === 'hidden') this.hidden = false;
        },
        addEventListener(event, listener) {
            this.listener = listener;
        },
    };
    const listeners = {};
    let pickerClicks = 0;
    const input = {
        files: [{ type: 'image/heic' }],
        addEventListener(event, listener) {
            listeners[event] = listener;
        },
        click() {
            pickerClicks += 1;
        },
    };
    const form = {
        querySelector(selector) {
            if (selector === '[data-photo-input]') return input;
            if (selector === '[data-photo-retry]') return retry;
            return null;
        },
        requestSubmit() {
            throw new Error('requestSubmit should not be called');
        },
    };
    globalThis.createImageBitmap = async () => {
        throw new Error('decode failed');
    };
    globalThis.document = {
        querySelectorAll(selector) {
            return selector === '[data-agenda-photo-slot]' ? [form] : [];
        },
    };

    try {
        registerSalesAgendaDetail();
        await listeners.change();
        assert.equal(retry.hidden, false);
        retry.listener();
        assert.equal(pickerClicks, 1);
    } finally {
        globalThis.createImageBitmap = previousCreateImageBitmap;
        globalThis.document = previousDocument;
    }
});

test('updates completion state when the result field changes', () => {
    const previousDocument = globalThis.document;
    const form = completionForm();
    const listeners = {};

    form.result.addEventListener = (event, listener) => {
        listeners[event] = listener;
    };
    globalThis.document = {
        querySelectorAll(selector) {
            return selector === '[data-completion-form]' ? [form] : [];
        },
    };

    try {
        registerSalesAgendaDetail();
        form.result.value = 'Hasil aktivitas tercatat';
        listeners.input();

        assert.equal(form.submit.disabled, false);
        assert.equal(form.attributes['aria-disabled'], 'false');

        form.result.value = ' \n ';
        listeners.input();

        assert.equal(form.submit.disabled, true);
        assert.equal(form.attributes['aria-disabled'], 'true');
    } finally {
        globalThis.document = previousDocument;
    }
});
