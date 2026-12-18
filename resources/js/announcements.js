const escapeHtml = (value) => value
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');

const inline = (value) => value.replace(/\*\*(.+?)\*\*/gs, '<strong>$1</strong>');

export function renderAnnouncementBody(raw) {
    const lines = escapeHtml(String(raw ?? '')).split(/\r?\n/);
    const output = [];
    let list = null;
    let paragraph = [];

    const flushParagraph = () => {
        if (paragraph.length > 0) {
            output.push(`<p>${paragraph.join('<br>')}</p>`);
            paragraph = [];
        }
    };
    const closeList = () => {
        if (list) {
            output.push(`</${list}>`);
            list = null;
        }
    };

    for (const line of lines) {
        const trimmed = line.trim();

        if (trimmed === '') {
            flushParagraph();
            closeList();
            continue;
        }

        const bullet = trimmed.match(/^[-*]\s+(.*)$/);
        if (bullet) {
            flushParagraph();
            if (list !== 'ul') {
                closeList();
                output.push('<ul>');
                list = 'ul';
            }
            output.push(`<li>${inline(bullet[1])}</li>`);
            continue;
        }

        const numbered = trimmed.match(/^\d+\.\s+(.*)$/);
        if (numbered) {
            flushParagraph();
            if (list !== 'ol') {
                closeList();
                output.push('<ol>');
                list = 'ol';
            }
            output.push(`<li>${inline(numbered[1])}</li>`);
            continue;
        }

        closeList();
        paragraph.push(inline(trimmed));
    }

    flushParagraph();
    closeList();

    return output.join('');
}

export default function registerAnnouncements(Alpine) {
    Alpine.data('announcementEditor', (config = {}) => ({
        tab: 'isi',
        title: config.title || '',
        body: config.body || '',
        roles: config.roles || {},
        roleCounts: config.roleCounts || {},
        selectedRoles: config.selectedRoles || [],

        render(value) {
            return renderAnnouncementBody(value);
        },

        totalRecipients() {
            return this.selectedRoles.reduce((total, slug) => total + Number(this.roleCounts[slug] || 0), 0);
        },

        recipientLabels() {
            return this.selectedRoles.map((slug) => this.roles[slug]).filter(Boolean).join(', ');
        },

        insert(marker) {
            const textarea = this.$refs.body;
            const value = this.body || '';
            const start = textarea ? textarea.selectionStart : value.length;
            const end = textarea ? textarea.selectionEnd : value.length;
            const selected = value.slice(start, end);
            const replacements = {
                bold: `**${selected || 'teks tebal'}**`,
                bullet: `- ${selected || 'poin'}`,
                number: `1. ${selected || 'poin'}`,
            };
            const inserted = replacements[marker] || '';
            this.body = `${value.slice(0, start)}${inserted}${value.slice(end)}`;
            this.$nextTick(() => {
                if (!textarea) return;
                textarea.focus();
                const cursor = start + inserted.length;
                textarea.setSelectionRange(cursor, cursor);
            });
        },
    }));

    Alpine.data('crmAnnouncements', (config = {}) => ({
        items: config.items || [],
        index: 0,
        saving: false,
        csrf: config.csrf || '',

        init() {
            window.oasisBodyScroll?.lock('announcement-popup');
            if (this.items.length > 0) {
                window.dispatchEvent(new CustomEvent('oasis:announcement-open'));
            }
            this.focusAcknowledgement();
        },

        destroy() {
            window.oasisBodyScroll?.unlock('announcement-popup');
        },

        focusAcknowledgement() {
            this.$nextTick(() => {
                const buttons = this.$root.querySelectorAll('[data-announcement-ack]');
                buttons[this.index]?.focus();
            });
        },

        async acknowledge(item) {
            if (this.saving) return;
            this.saving = true;

            try {
                const response = await fetch(item.readUrl, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.csrf },
                });
                if (!response.ok) {
                    window.oasisToast?.('Gagal menyimpan status baca. Coba lagi.', 'error');
                    return;
                }
                this.index += 1;
                this.focusAcknowledgement();
            } catch (_) {
                window.oasisToast?.('Gagal menyimpan status baca. Coba lagi.', 'error');
            } finally {
                this.saving = false;
            }
        },
    }));
}
