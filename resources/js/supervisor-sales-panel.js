const DETAIL_PARAMS = ['detail_sales_id', 'detail_tab', 'lead_stage', 'lead_q', 'lead_page'];

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (character) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    }[character]));
}

export function closePanelUrl(href) {
    const url = new URL(href, 'http://localhost');
    DETAIL_PARAMS.forEach((param) => url.searchParams.delete(param));

    return url.pathname + url.search + url.hash;
}

function panelHead(name) {
    return `<div class="spv-detail-head">
        <div class="spv-detail-head-main">
            <p class="spv-detail-coordinator">Memuat detail</p>
            <h2 id="spv-detail-name">${escapeHtml(name)}</h2>
        </div>
        <button type="button" class="spv-detail-close" data-spv-detail-close aria-label="Tutup detail sales">✕</button>
    </div>`;
}

function skeletonHtml(name) {
    return `<div class="spv-detail-backdrop" data-spv-detail-close aria-hidden="true"></div>
        <aside id="sales-detail" class="spv-sales-detail" role="dialog" aria-modal="true" aria-labelledby="spv-detail-name" tabindex="-1" aria-busy="true">
            ${panelHead(name)}
            <div class="spv-detail-skeleton" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></div>
        </aside>`;
}

function errorHtml(name) {
    return `<div class="spv-detail-backdrop" data-spv-detail-close aria-hidden="true"></div>
        <aside id="sales-detail" class="spv-sales-detail" role="dialog" aria-modal="true" aria-labelledby="spv-detail-name" tabindex="-1">
            ${panelHead(name)}
            <div class="spv-detail-error" role="alert">
                <p>Gagal memuat. Coba lagi.</p>
                <button type="button" data-spv-retry>Coba lagi</button>
            </div>
        </aside>`;
}

export function createPanelController({ root, doc = document, win = window }) {
    let trigger = null;
    let lastRequest = null;
    let sequence = 0;

    const canEnhance = () => typeof win.fetch === 'function' && win.history && typeof win.history.pushState === 'function';
    const page = () => doc.querySelector('.spv-mon-page');
    const panel = () => root.querySelector('#sales-detail');
    const panelName = () => root.querySelector('#spv-detail-name')?.textContent?.trim() || '';
    const urlOf = (href) => new URL(href, win.location.href);

    function setOpenClass(open) {
        const element = page();
        if (!element) return;
        if (open) element.classList.add('has-sales-detail');
        else element.classList.remove('has-sales-detail');
    }

    function setBusy(element, busy) {
        if (!element || typeof element.setAttribute !== 'function') return;
        if (busy) element.setAttribute('aria-busy', 'true');
        else element.removeAttribute('aria-busy');
    }

    function ownerFor(link) {
        const owner = link.closest('[data-spv-sales-id]');

        return owner ? { id: owner.getAttribute('data-spv-sales-id'), name: owner.getAttribute('data-spv-sales-name') || '' } : null;
    }

    function findOwnerById(id) {
        const owners = doc.querySelectorAll('[data-spv-sales-id]');
        for (const owner of owners) {
            if (owner.getAttribute('data-spv-sales-id') === String(id)) return owner;
        }

        return null;
    }

    function focusPanel() {
        const element = panel();
        if (element && typeof element.focus === 'function') element.focus();
    }

    function restoreFocus(name) {
        if (trigger && typeof trigger.focus === 'function') {
            trigger.focus();
            return;
        }
        const owner = name ? doc.querySelectorAll('[data-spv-sales-name]') : null;
        if (!owner) return;
        for (const candidate of owner) {
            if (candidate.getAttribute('data-spv-sales-name') === name) {
                (candidate.querySelector('a[href]') || candidate).focus?.();
                return;
            }
        }
    }

    function appendLeads(html) {
        const parser = new (win.DOMParser || DOMParser)();
        const parsed = parser.parseFromString(html, 'text/html');
        const list = root.querySelector('.spv-detail-leads');
        if (!list) {
            root.innerHTML = html;
            return;
        }
        parsed.querySelectorAll('.spv-detail-leads li').forEach((item) => list.insertAdjacentHTML('beforeend', item.outerHTML));
        const currentMore = root.querySelector('.spv-detail-leads-more');
        const nextMore = parsed.querySelector('.spv-detail-leads-more');
        if (currentMore) {
            if (nextMore) currentMore.setAttribute('href', nextMore.getAttribute('href'));
            else currentMore.remove();
        }
    }

    async function load(url, options = {}) {
        const { append = false, push = true, name = '', busy = null } = options;
        if (!canEnhance()) {
            win.location.href = url;
            return;
        }
        lastRequest = { url, append, push, name };
        const requestId = ++sequence;
        if (!append) {
            root.innerHTML = skeletonHtml(name || panelName());
            setOpenClass(true);
        }
        setBusy(busy, true);
        try {
            const response = await win.fetch(url, {
                headers: { 'X-Spv-Panel': '1', Accept: 'text/html' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('HTTP ' + response.status);
            const html = await response.text();
            if (requestId !== sequence) return;
            if (append) {
                appendLeads(html);
            } else {
                root.innerHTML = html;
                focusPanel();
            }
            if (push) win.history.pushState({ spvPanel: true }, '', url);
        } catch (_) {
            if (requestId !== sequence) return;
            if (append) {
                const list = root.querySelector('.spv-detail-leads');
                const block = `<div class="spv-detail-error" role="alert"><p>Gagal memuat. Coba lagi.</p><button type="button" data-spv-retry>Coba lagi</button></div>`;
                if (list) list.insertAdjacentHTML('afterend', block);
                else root.innerHTML = errorHtml(name || panelName());
            } else {
                root.innerHTML = errorHtml(name || panelName());
                focusPanel();
            }
        } finally {
            setBusy(busy, false);
        }
    }

    function close() {
        const name = panelName();
        sequence++;
        root.innerHTML = '';
        setOpenClass(false);
        if (canEnhance()) win.history.pushState({ spvPanel: false }, '', closePanelUrl(win.location.href));
        restoreFocus(name);
        lastRequest = null;
    }

    function panelLink(event) {
        const link = event.target.closest ? event.target.closest('a[href]') : null;
        if (!link) return null;
        const insidePanel = Boolean(link.closest('#sales-detail'));
        const insideTable = Boolean(link.closest('.spv-perf-table tbody')) || Boolean(link.closest('.spv-perf-cards'));
        const isRow = link.classList.contains('spv-day-row-main');
        if (!insidePanel && !insideTable && !isRow) return null;
        if (!urlOf(link.getAttribute('href')).searchParams.has('detail_sales_id')) return null;

        return link;
    }

    function onClick(event) {
        const closeControl = event.target.closest ? event.target.closest('[data-spv-detail-close]') : null;
        if (closeControl) {
            event.preventDefault();
            close();
            return;
        }
        const retry = event.target.closest ? event.target.closest('[data-spv-retry]') : null;
        if (retry) {
            event.preventDefault();
            if (lastRequest) load(lastRequest.url, { append: lastRequest.append, push: false, name: lastRequest.name, busy: retry });
            return;
        }
        const link = panelLink(event);
        if (!link || !canEnhance()) return;
        if (event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (!link.closest('#sales-detail')) trigger = link;
        const owner = ownerFor(link);
        load(link.getAttribute('href'), {
            append: link.hasAttribute('data-spv-load-more'),
            push: true,
            name: owner?.name || panelName(),
            busy: link,
        });
    }

    function onSubmit(event) {
        const form = event.target.closest ? event.target.closest('#sales-detail form') : null;
        if (!form || !canEnhance()) return;
        // Hanya form GET yang diubah menjadi pemuatan panel. Form POST/PUT/DELETE
        // (mis. "Minta ubah") harus submit normal agar tidak menjadi 405.
        if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get') return;
        event.preventDefault();
        const url = urlOf(form.getAttribute('action') || win.location.href);
        for (const [key, value] of new win.FormData(form).entries()) {
            const text = String(value).trim();
            if (text === '') url.searchParams.delete(key);
            else url.searchParams.set(key, text);
        }
        url.searchParams.delete('lead_page');
        const submit = form.querySelector('button[type="submit"]') || form;
        load(url.pathname + url.search + url.hash, { push: true, name: panelName(), busy: submit });
    }

    function onKeydown(event) {
        if (event.key !== 'Escape' || !panel()) return;
        const sheet = doc.querySelector('.spv-filter-sheet-backdrop');
        if (sheet && sheet.offsetParent) return;
        close();
    }

    function onPopState() {
        const id = urlOf(win.location.href).searchParams.get('detail_sales_id');
        if (id) {
            const owner = findOwnerById(id);
            setOpenClass(true);
            load(win.location.href, { push: false, name: owner?.getAttribute('data-spv-sales-name') || panelName() });
        } else {
            sequence++;
            root.innerHTML = '';
            setOpenClass(false);
            restoreFocus('');
        }
    }

    return { load, close, onClick, onSubmit, onKeydown, onPopState, getTrigger: () => trigger };
}

export default function registerSupervisorSalesPanel(doc = document, win = window) {
    const attach = () => {
        const root = doc.getElementById('spv-detail-root');
        if (!root) return null;
        if (root.dataset) {
            if (root.dataset.spvBound === '1') return null;
            root.dataset.spvBound = '1';
        }
        const controller = createPanelController({ root, doc, win });
        doc.addEventListener('click', controller.onClick);
        doc.addEventListener('submit', controller.onSubmit);
        doc.addEventListener('keydown', controller.onKeydown);
        win.addEventListener('popstate', controller.onPopState);

        return controller;
    };
    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', attach, { once: true });
        return null;
    }

    return attach();
}
