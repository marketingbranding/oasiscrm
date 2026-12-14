import assert from 'node:assert/strict';
import test from 'node:test';
import { closePanelUrl, createPanelController } from '../../resources/js/supervisor-sales-panel.js';

function makeNode(overrides = {}) {
    const attributes = new Map();
    const classes = new Set();
    const node = {
        _html: '',
        focused: false,
        inserted: [],
        classList: {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            contains: (name) => classes.has(name),
        },
        set innerHTML(value) {
            this._html = String(value);
        },
        get innerHTML() {
            return this._html;
        },
        setAttribute(name, value) {
            attributes.set(name, String(value));
        },
        getAttribute(name) {
            return attributes.has(name) ? attributes.get(name) : null;
        },
        removeAttribute(name) {
            attributes.delete(name);
        },
        hasAttribute(name) {
            return attributes.has(name);
        },
        focus() {
            this.focused = true;
        },
        insertAdjacentHTML(position, html) {
            this.inserted.push({ position, html });
        },
        querySelector() {
            return null;
        },
        querySelectorAll() {
            return [];
        },
        closest() {
            return null;
        },
    };

    return Object.assign(node, overrides);
}

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

function clickEvent(target) {
    return {
        target,
        button: 0,
        preventDefault() {},
    };
}

test('closePanelUrl drops detail parameters and keeps monitoring filters', () => {
    const url = closePanelUrl('http://localhost/buku-saku-sales?monitor_date=2026-08-10&view=harian&detail_sales_id=7&detail_tab=lead&lead_stage=utj&lead_q=ana&lead_page=2');

    assert.equal(url, '/buku-saku-sales?monitor_date=2026-08-10&view=harian');
});

test('panel click fetches the partial with X-Spv-Panel and pushes the full URL', async () => {
    const requests = [];
    const pushes = [];
    const link = makeNode({
        getAttribute(name) {
            if (name === 'href') return 'http://localhost/buku-saku-sales?detail_sales_id=7&detail_tab=ringkasan&monitor_date=2026-08-10';
            return null;
        },
        closest(selector) {
            return selector === '[data-spv-sales-id]' ? owner : null;
        },
        classList: { contains: (name) => name === 'spv-day-row-main', add() {}, remove() {} },
    });
    const owner = makeNode({
        getAttribute(name) {
            return name === 'data-spv-sales-name' ? 'Sales Satu' : '7';
        },
    });
    const page = makeNode();
    const panel = makeNode();
    const root = makeNode({
        querySelector(selector) {
            if (selector === '#sales-detail') return panel;
            if (selector === '#spv-detail-name') return null;
            return null;
        },
    });
    const doc = {
        querySelector(selector) {
            return selector === '.spv-mon-page' ? page : null;
        },
        querySelectorAll() {
            return [];
        },
    };
    const win = {
        location: { href: 'http://localhost/buku-saku-sales?monitor_date=2026-08-10' },
        fetch: async (url, options) => {
            requests.push({ url, options });
            return { ok: true, text: async () => '<div id="sales-detail" class="spv-sales-detail"></div>' };
        },
        history: { pushState: (...args) => pushes.push(args) },
        addEventListener() {},
        DOMParser: class {},
    };
    const controller = createPanelController({ root, doc, win });
    const event = clickEvent({
        closest(selector) {
            return selector === 'a[href]' ? link : null;
        },
    });

    controller.onClick(event);
    await flush();

    assert.equal(requests.length, 1);
    assert.equal(requests[0].options.headers['X-Spv-Panel'], '1');
    assert.equal(pushes.length, 1);
    assert.equal(pushes[0][2], 'http://localhost/buku-saku-sales?detail_sales_id=7&detail_tab=ringkasan&monitor_date=2026-08-10');
    assert.match(root.innerHTML, /sales-detail/);
    assert.equal(link.hasAttribute('aria-busy'), false);
    assert.equal(panel.focused, true);
    assert.equal(page.classList.contains('has-sales-detail'), true);
});

test('load more appends lead rows and refreshes the next page link without replacing the panel', async () => {
    const list = makeNode();
    const more = makeNode();
    const root = makeNode({
        querySelector(selector) {
            if (selector === '.spv-detail-leads') return list;
            if (selector === '.spv-detail-leads-more') return more;
            return null;
        },
    });
    root.innerHTML = 'panel-sebelumnya';

    const link = makeNode({
        getAttribute(name) {
            if (name === 'href') return 'http://localhost/buku-saku-sales?detail_sales_id=7&detail_tab=lead&lead_page=2';
            return null;
        },
        hasAttribute(name) {
            return name === 'data-spv-load-more';
        },
        closest(selector) {
            return selector === '#sales-detail' ? {} : null;
        },
        classList: { contains: () => false, add() {}, remove() {} },
    });
    const doc = {
        querySelector: () => makeNode(),
        querySelectorAll: () => [],
    };
    const win = {
        location: { href: 'http://localhost/buku-saku-sales?detail_sales_id=7&detail_tab=lead' },
        fetch: async () => ({ ok: true, text: async () => '<ol class="spv-detail-leads"><li>Lead baru</li></ol><a class="spv-detail-leads-more" href="/buku-saku-sales?lead_page=3">Muat 20 lead berikutnya</a>' }),
        history: { pushState() {} },
        addEventListener() {},
        DOMParser: class {
            parseFromString() {
                return {
                    querySelectorAll: () => [{ outerHTML: '<li>Lead baru</li>' }],
                    querySelector: () => ({ getAttribute: () => '/buku-saku-sales?lead_page=3' }),
                };
            }
        },
    };
    const controller = createPanelController({ root, doc, win });
    const event = clickEvent({
        closest(selector) {
            return selector === 'a[href]' ? link : null;
        },
    });

    controller.onClick(event);
    await flush();

    assert.equal(root.innerHTML, 'panel-sebelumnya');
    assert.deepEqual(list.inserted, [{ position: 'beforeend', html: '<li>Lead baru</li>' }]);
    assert.equal(more.getAttribute('href'), '/buku-saku-sales?lead_page=3');
});

test('post form inside the panel submits natively instead of becoming a GET', () => {
    let prevented = false;
    let fetched = false;
    const form = makeNode({
        getAttribute(name) {
            return name === 'method' ? 'post' : null;
        },
        closest(selector) {
            return selector === '#sales-detail form' ? form : null;
        },
    });
    const root = makeNode({ querySelector: () => null });
    const doc = { querySelector: () => null, querySelectorAll: () => [] };
    const win = {
        location: { href: 'http://localhost/buku-saku-sales?detail_sales_id=7' },
        fetch: async () => {
            fetched = true;

            return { ok: true, text: async () => '' };
        },
        history: { pushState() {} },
        addEventListener() {},
    };
    const controller = createPanelController({ root, doc, win });

    controller.onSubmit({ target: form, preventDefault() { prevented = true; } });

    assert.equal(prevented, false, 'Form POST harus submit normal, bukan dicegat.');
    assert.equal(fetched, false, 'Form POST tidak boleh diubah menjadi pemuatan panel.');
});

test('get form inside the panel still loads through the panel', async () => {
    const requests = [];
    let prevented = false;
    const form = makeNode({
        getAttribute(name) {
            if (name === 'method') return 'get';
            if (name === 'action') return 'http://localhost/buku-saku-sales?detail_sales_id=7';

            return null;
        },
        querySelector: () => null,
        closest(selector) {
            return selector === '#sales-detail form' ? form : null;
        },
    });
    const root = makeNode({ querySelector: () => null });
    const doc = { querySelector: () => null, querySelectorAll: () => [] };
    const win = {
        location: { href: 'http://localhost/buku-saku-sales?detail_sales_id=7' },
        FormData: class {
            entries() {
                return [['catatan', ' Mohon ubah ']];
            }
        },
        fetch: async (url, options) => {
            requests.push({ url, options });

            return { ok: true, text: async () => '<div id="sales-detail"></div>' };
        },
        history: { pushState() {} },
        addEventListener() {},
    };
    const controller = createPanelController({ root, doc, win });

    controller.onSubmit({ target: form, preventDefault() { prevented = true; } });
    await flush();

    assert.equal(prevented, true);
    assert.equal(requests.length, 1);
    assert.match(requests[0].url, /catatan=Mohon\+ubah/);
    assert.doesNotMatch(requests[0].url, /_token=/);
});

test('failed panel fetch shows the retry message', async () => {
    const link = makeNode({
        getAttribute(name) {
            if (name === 'href') return 'http://localhost/buku-saku-sales?detail_sales_id=7&detail_tab=ringkasan';
            return null;
        },
        closest(selector) {
            return selector === '[data-spv-sales-id]' ? makeNode({ getAttribute: () => 'Sales Tiga' }) : null;
        },
        classList: { contains: (name) => name === 'spv-day-row-main', add() {}, remove() {} },
    });
    const root = makeNode({ querySelector: () => null });
    const doc = {
        querySelector: () => makeNode(),
        querySelectorAll: () => [],
    };
    const win = {
        location: { href: 'http://localhost/buku-saku-sales' },
        fetch: async () => ({ ok: false, status: 500, text: async () => '' }),
        history: { pushState() {} },
        addEventListener() {},
    };
    const controller = createPanelController({ root, doc, win });

    controller.onClick(clickEvent({ closest: (selector) => (selector === 'a[href]' ? link : null) }));
    await flush();

    assert.match(root.innerHTML, /Gagal memuat\. Coba lagi\./);
    assert.match(root.innerHTML, /data-spv-retry/);
});

test('popstate closes the panel when the URL has no detail parameter', () => {
    const page = makeNode();
    const root = makeNode();
    root.innerHTML = 'panel-terbuka';
    const doc = {
        querySelector: (selector) => (selector === '.spv-mon-page' ? page : null),
        querySelectorAll: () => [],
    };
    const win = {
        location: { href: 'http://localhost/buku-saku-sales?monitor_date=2026-08-10' },
        fetch: async () => ({ ok: true, text: async () => '' }),
        history: { pushState() {} },
        addEventListener() {},
    };
    const controller = createPanelController({ root, doc, win });

    controller.onPopState();

    assert.equal(root.innerHTML, '');
    assert.equal(page.classList.contains('has-sales-detail'), false);
});

test('popstate reopens the panel from the URL with the same partial fetch', async () => {
    const requests = [];
    const owner = makeNode({
        getAttribute(name) {
            return name === 'data-spv-sales-name' ? 'Sales Dua' : '9';
        },
    });
    const root = makeNode({
        querySelector(selector) {
            if (selector === '#spv-detail-name') return null;
            return null;
        },
    });
    const doc = {
        querySelector: () => makeNode(),
        querySelectorAll: (selector) => (selector === '[data-spv-sales-id]' ? [owner] : []),
    };
    const win = {
        location: { href: 'http://localhost/buku-saku-sales?detail_sales_id=9&detail_tab=ringkasan' },
        fetch: async (url, options) => {
            requests.push({ url, options });
            return { ok: true, text: async () => '<div id="sales-detail"></div>' };
        },
        history: { pushState() {} },
        addEventListener() {},
    };
    const controller = createPanelController({ root, doc, win });

    controller.onPopState();
    await flush();

    assert.equal(requests.length, 1);
    assert.equal(requests[0].options.headers['X-Spv-Panel'], '1');
    assert.match(root.innerHTML, /sales-detail/);
});
