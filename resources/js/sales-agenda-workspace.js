import { lockBodyScroll, unlockBodyScroll } from './body-scroll-lock.js';
import { calculateAgendaRange } from './sales-agenda-slot.js';

export default function registerSalesAgendaWorkspace(Alpine) {
    Alpine.data('salesAgendaWorkspace', () => ({
        agendaOpen: false,
        receiptOpen: false,
        receiptTrigger: null,
        agendaTrigger: null,
        editingAgenda: null,
        deleteAgendaUrl: '',
        deleteAgendaToken: '',
        deleteAgendaTitle: '',
        deleteRequiresReason: false,
        deletePending: false,
        receiptLockOwner: 'sales-agenda-receipt-preview',
        agendaLockOwner: 'sales-agenda-create-sheet',
        copyYesterdayOpen: false,
        copyYesterdayItems: [],
        copyYesterdayStoreUrl: '',
        copyYesterdayScheduledDate: '',
        copyYesterdayResults: null,

        init() {
            this.handleChipSelection = (event) => {
                const category = event.target.closest('[data-category-option]');
                const duration = event.target.closest('[data-duration-option]');
                 const durationAdd = event.target.closest('[data-duration-add]');
                const panel = this.$refs.agendaPanel;

                if (!panel || (!category && !duration && !durationAdd)) {
                    return;
                }

                if (category) {
                    const select = panel.querySelector('[name="sales_activity_category"]');
                    if (select) {
                        select.value = category.dataset.categoryOption;
                        select.dispatchEvent(new Event('change', { bubbles: true }));
                        this.syncAutoTitle();
                    }
                }

                if (durationAdd) {
                    const start = panel.querySelector('[name="start_time"]');
                    const end = panel.querySelector('[name="end_time"]');
                    const startMinutes = this.timeToMinutes(start?.value);
                    if (end && startMinutes !== null) {
                        end.value = this.formatTime(startMinutes + Number(durationAdd.dataset.durationAdd));
                        end.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }

                this.syncChipState();
                this.syncAutoTitle();
            };
            this.$el.addEventListener('click', this.handleChipSelection);
            this.$el.addEventListener('input', (event) => {
                if (event.target.matches('[name="title"]')) {
                    event.target.dataset.tintaManual = 'true';
                }
                if (event.target.matches('[name="sales_activity_category"], [name="location"]')) {
                    this.syncAutoTitle();
                }
            });

            if (this.$el.dataset.resumeReceipt === 'true') {
                this.$nextTick(() => this.openAgendaPreview(null, true));
            }
            const editId = typeof window !== 'undefined' && window.location?.search
                ? new URLSearchParams(window.location.search).get('edit')
                : null;
            if (editId) {
                this.$nextTick(() => {
                    const button = this.$el.querySelector(`[data-agenda-edit][data-agenda-id="${CSS.escape(editId)}"]`);
                    if (button) this.openAgendaEdit({ currentTarget: button });
                });
            }
        },

        destroy() {
            this.$el.removeEventListener('click', this.handleChipSelection);
            unlockBodyScroll(this.receiptLockOwner);
            unlockBodyScroll(this.agendaLockOwner);
        },

        copyYesterdayAgenda(event) {
            const target = event.currentTarget;
            this.copyYesterdayItems = JSON.parse(target.dataset.tintaCopyYesterday || '[]');
            this.copyYesterdayStoreUrl = target.dataset.copyStoreUrl || '';
            this.copyYesterdayScheduledDate = target.dataset.copyScheduledDate || '';
            this.copyYesterdayOpen = this.copyYesterdayItems.length > 0;
            this.copyYesterdayResults = null;
        },

        closeCopyYesterday() {
            const shouldReload = this.copyYesterdayResults?.copied > 0 && this.copyYesterdayResults.rejected.length > 0;
            const scheduledDate = this.copyYesterdayScheduledDate;
            this.copyYesterdayOpen = false;
            this.copyYesterdayResults = null;
            if (shouldReload) {
                window.location.href = `${window.location.pathname}?work_date=${encodeURIComponent(scheduledDate)}`;
            }
        },

        async copyYesterdaySelected() {
            const selected = [...(this.$refs.copyYesterdayPanel?.querySelectorAll('[data-copy-yesterday-item]:checked') || [])]
                .map((input) => this.copyYesterdayItems.find((agenda) => String(agenda.id) === String(input.value)))
                .filter(Boolean);
            if (selected.length === 0) {
                this.copyYesterdayResults = { copied: 0, rejected: ['Pilih minimal satu agenda.'] };
                return;
            }
            const storeUrl = this.copyYesterdayStoreUrl;
            const scheduledDate = this.copyYesterdayScheduledDate;
            const dataToken = document.querySelector('meta[name="csrf-token"]')?.content;
            if (!storeUrl || !scheduledDate || !dataToken) {
                this.copyYesterdayResults = { copied: 0, rejected: ['Form atau URL salin agenda tidak tersedia.'] };
                return;
            }
            const results = { copied: 0, rejected: [] };
            for (const agenda of selected) {
                const data = new FormData();
                data.append('_token', dataToken);
                data.append('operation_uuid', crypto.randomUUID());
                data.append('scheduled_date', scheduledDate);
                data.append('start_time', agenda.start || '');
                data.append('end_time', agenda.end || '');
                data.append('sales_activity_category', agenda.category || '');
                data.append('title', agenda.title || '');
                data.append('location', agenda.location || '');
                if (!['30', '60', '90', '120'].includes(String(agenda.duration))) {
                    data.append('custom_duration_minutes', String(agenda.duration || ''));
                }
                try {
                    const response = await fetch(storeUrl, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                    if (!response.ok) {
                        const payload = await response.json().catch(() => ({}));
                        throw new Error(Object.values(payload.errors || {}).flat()[0] || 'Ditolak server.');
                    }
                    results.copied += 1;
                } catch (error) {
                    results.rejected.push(`${agenda.title}: ${error.message}`);
                }
            }
            this.copyYesterdayResults = results;
            if (results.copied > 0 && results.rejected.length === 0) {
                this.copyYesterdayOpen = false;
                window.location.href = `${window.location.pathname}?work_date=${encodeURIComponent(scheduledDate)}`;
            }
        },

        openAgendaSheet(event = null, editingAgenda = null) {
            this.agendaTrigger = event?.currentTarget || document.activeElement;
            this.editingAgenda = editingAgenda;
            const resumeReceiptAfterSave = !editingAgenda && Boolean(event?.currentTarget?.closest?.('[data-receipt-preview-add]'));
            this.agendaOpen = true;
            lockBodyScroll(this.agendaLockOwner);
            this.$nextTick(() => {
                if (this.editingAgenda) {
                    this.populateAgendaForm();
                } else {
                    this.resetAgendaForm();
                }
                const receiptContext = this.$refs.agendaPanel?.querySelector('[data-receipt-context]');
                if (receiptContext) {
                    receiptContext.value = resumeReceiptAfterSave ? '1' : '0';
                }
                this.$refs.sheetClose?.focus();
                this.initializeSlot();
                this.syncSlot();
                this.syncChipState();
            });
        },

        handleAgendaFormKeydown(event) {
            if (event.key !== 'Enter' || event.isComposing || event.target?.tagName === 'TEXTAREA') {
                return;
            }

            const form = event.target?.form;
            if (!form || event.target.matches('button, select, textarea, [type="submit"]')) {
                return;
            }

            const focusable = [...form.querySelectorAll(
                'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])',
            )].filter((element) => element.offsetParent !== null && element.type !== 'submit');
            const currentIndex = focusable.indexOf(event.target);
            const next = focusable[currentIndex + 1];
            if (!next) {
                return;
            }

            event.preventDefault();
            next.focus();
        },

        openAgendaEdit(event) {
            const button = event.currentTarget;

            this.openAgendaSheet(event, {
                id: button.dataset.agendaId,
                updateUrl: button.dataset.agendaUpdateUrl,
                token: button.dataset.agendaToken,
                title: button.dataset.agendaTitle || '',
                category: button.dataset.agendaCategory || '',
                start: button.dataset.agendaStart || '',
                end: button.dataset.agendaEnd || '',
                location: button.dataset.agendaLocation || '',
                deleteUrl: button.dataset.agendaDeleteUrl || '',
                deleteCancel: button.dataset.agendaCancel || '',
            });
        },

        openAgendaGap(event) {
            const button = event.currentTarget;
            this.openAgendaSheet(event);
            this.$nextTick(() => {
                const start = this.$refs.agendaPanel?.querySelector('[data-slot-start]');
                const end = this.$refs.agendaPanel?.querySelector('[data-slot-end]');
                if (start) {
                    start.value = button.dataset.gapStart || '';
                }
                if (end) {
                    end.value = button.dataset.gapEnd || '';
                }
                this.syncSlot();
            });
        },

        requestAgendaDelete(event) {
            const button = event.currentTarget;

            this.deleteAgendaUrl = button.dataset.agendaDeleteUrl || '';
            this.deleteAgendaToken = button.dataset.agendaToken || '';
            this.deleteAgendaTitle = button.dataset.agendaTitle || 'agenda ini';
            this.deleteRequiresReason = button.dataset.agendaCancel === 'true';
            this.deletePending = false;
            this.$dispatch('oasis:modal-open', {
                name: 'sales-agenda-delete-confirm',
                trigger: button,
            });
        },

        openAgendaPreview(event = null, forcePreview = false) {
            const preview = this.$refs.receiptPreview || document.getElementById?.('sales-agenda-receipt-preview');
            if (!preview || (!forcePreview && !window.matchMedia('(max-width: 767px)').matches)) {
                this.openAgendaSheet(event);
                return;
            }

            this.receiptTrigger = event?.currentTarget || document.activeElement;
            this.receiptOpen = true;
            lockBodyScroll(this.receiptLockOwner);
            this.$nextTick(() => this.$refs.receiptClose?.focus());
        },

        closeReceipt(restoreFocus = true) {
            if (!this.receiptOpen) {
                return;
            }

            this.receiptOpen = false;
            unlockBodyScroll(this.receiptLockOwner);
            if (restoreFocus) {
                this.$nextTick(() => this.receiptTrigger?.focus());
            }
        },

        closeSheet(restoreFocus = true) {
            if (!this.agendaOpen) {
                return;
            }

            this.agendaOpen = false;
            unlockBodyScroll(this.agendaLockOwner);
            this.resetAgendaForm();
            this.editingAgenda = null;
            if (restoreFocus) {
                this.$nextTick(() => this.agendaTrigger?.focus());
            }
        },

        handleSheetKeydown(event) {
            if (!this.agendaOpen) {
                return;
            }
            if (event.key === 'Escape') {
                event.preventDefault();
                this.closeSheet();
                return;
            }
            if (event.key !== 'Tab') {
                return;
            }

            const focusable = [...this.$refs.agendaPanel.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
            )].filter(element => element.offsetParent !== null);
            if (!focusable.length) {
                event.preventDefault();
                this.$refs.agendaPanel.focus();
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },

        handleReceiptKeydown(event) {
            if (!this.receiptOpen) {
                return;
            }
            if (event.key === 'Escape') {
                event.preventDefault();
                this.closeReceipt();
                return;
            }
            if (event.key !== 'Tab') {
                return;
            }

            const focusable = [...this.$refs.receiptPanel?.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
            ) || []].filter((element) => element.offsetParent !== null);
            if (!focusable.length) {
                event.preventDefault();
                this.$refs.receiptClose?.focus();
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },

         syncAutoTitle() {
            const panel = this.$refs.agendaPanel;
            const category = panel?.querySelector('[name="sales_activity_category"]')?.value;
            const location = panel?.querySelector('[name="location"]')?.value;
            const title = panel?.querySelector('[name="title"]');
            if (title && !title.dataset.tintaManual && category && location) {
                title.value = `${category} di ${location}`;
            }
        },

        syncDuration(duration) {
            this.syncSlot(duration);
        },

        initializeSlot() {
            const panel = this.$refs.agendaPanel;
            const start = panel?.querySelector('[name="start_time"]');
            const end = panel?.querySelector('[name="end_time"]');
            if (!panel || !start || !end) {
                return;
            }

            if (!start.value && !this.isWeekend(panel)) {
                this.syncSlot();
            } else {
                this.syncChipState();
            }
        },

        syncSlot() {
            const panel = this.$refs.agendaPanel;
            const form = panel?.querySelector('[data-agenda-slot-form]') || panel?.querySelector('form');
            const startInput = panel?.querySelector('[name="start_time"]');
            const endInput = panel?.querySelector('[name="end_time"]');
            const totalPreview = panel?.querySelector('[data-total-preview]');
            const error = panel?.querySelector('[data-slot-error]');
            if (!form || !startInput || !endInput) {
                return;
            }

            const result = calculateAgendaRange({
                date: form.dataset.agendaDate,
                agendas: this.parseAgendas(form.dataset.agendas, this.editingAgenda?.id),
                startTime: startInput.value || null,
                endTime: endInput.value || null,
                schedule: this.parseSchedule(form.dataset.schedule),
                allowOutsideSchedule: form.dataset.agendaSubmitted === 'true',
            });

            if (!result.ok) {
                if (error) error.textContent = result.message;
                if (totalPreview) totalPreview.textContent = '';
                this.syncChipState();
                return result;
            }

            startInput.value = result.startTime;
            endInput.value = result.endTime;
            const durationHidden = panel.querySelector('[name="duration_minutes"]');
            if (durationHidden) durationHidden.value = String(result.durationMinutes);
            if (error) error.textContent = '';
            if (totalPreview) {
                const hours = Math.floor(result.durationMinutes / 60);
                const minutes = result.durationMinutes % 60;
                const duration = [hours ? `${hours} jam` : '', minutes ? `${minutes} menit` : ''].filter(Boolean).join(' ');
                totalPreview.textContent = `Total ${duration} · selesai jam ${result.endTime.replace(':', '.')}`;
            }
            this.syncChipState();

            return result;
        },

        parseSchedule(value) {
            try {
                const schedule = JSON.parse(value || '{}');

                return {
                    isWeekend: Boolean(schedule.is_weekend),
                    isFreeDay: Boolean(schedule.is_free_day),
                    startTime: schedule.start_time,
                    endTime: schedule.end_time,
                    breakStart: schedule.break_start,
                    breakEnd: schedule.break_end,
                    targetMinutes: Number(schedule.target_minutes) || 0,
                    breakExcludedFrom: schedule.break_excluded_from || null,
                    excludeBreak: schedule.break_excluded === undefined || schedule.break_excluded === null
                        ? undefined
                        : Boolean(schedule.break_excluded),
                };
            } catch {
                return undefined;
            }
        },

        parseAgendas(value, excludedId = null) {
            try {
                const agendas = JSON.parse(value || '[]');

                return excludedId === null
                    ? agendas
                    : agendas.filter((agenda) => String(agenda.id) !== String(excludedId));
            } catch (_) {
                return [];
            }
        },

        populateAgendaForm() {
            const panel = this.$refs.agendaPanel;
            const form = panel?.querySelector('[data-agenda-slot-form]');
            const agenda = this.editingAgenda;
            if (!form || !agenda) {
                return;
            }

            form.action = agenda.updateUrl;
            form.querySelector('[data-agenda-method]').value = 'PATCH';
            form.querySelector('[data-agenda-expected-updated-at]').value = agenda.token;
            form.querySelector('[name="sales_activity_category"]').value = agenda.category;
            form.querySelector('[name="title"]').value = agenda.title;
            form.querySelector('[name="start_time"]').value = agenda.start;
            form.querySelector('[name="end_time"]').value = agenda.end;
            form.querySelector('[name="duration_minutes"]').value = '';
            form.querySelector('[name="location"]').value = agenda.location;
            const reason = form.querySelector('[name="reason"]');
            const reasonPanel = form.querySelector('[data-submitted-edit-reason]');
            if (reason) {
                reason.required = true;
                reason.value = '';
            }
            if (reasonPanel) reasonPanel.hidden = false;
            this.setAgendaFormLabels('Ubah agenda', 'Simpan perubahan');
        },

        resolveAgendaFormElement(refName, selector) {
            const ref = this.$refs?.[refName];
            if (ref) {
                return ref.querySelector?.(selector) || ref;
            }

            const panel = this.$refs?.agendaPanel;
            if (panel) {
                const panelElement = panel.querySelector(selector);
                if (panelElement) {
                    return panelElement;
                }
            }

            if (refName === 'agendaFormTitle') {
                return document.getElementById('sales-agenda-create-title');
            }

            return document.querySelector(`#sales-agenda-create-sheet ${selector}`);
        },

        setAgendaFormLabels(title, submit) {
            const titleElement = this.resolveAgendaFormElement('agendaFormTitle', '#sales-agenda-create-title');
            const submitElement = this.resolveAgendaFormElement('agendaFormSubmit', '[data-agenda-submit-label]');

            if (titleElement) {
                titleElement.textContent = title;
            }
            if (submitElement) {
                submitElement.textContent = submit;
            }
        },

        resetAgendaForm() {
            const form = this.$refs.agendaPanel?.querySelector('[data-agenda-slot-form]');
            if (!form) {
                return;
            }

            form.reset();
            const titleInput = form.querySelector('[name="title"]');
            if (typeof titleInput?.removeAttribute === 'function') {
                titleInput.removeAttribute('data-tinta-manual');
            }
            form.action = form.dataset.createAction;
            form.querySelector('[data-agenda-method]').value = '';
            form.querySelector('[data-agenda-expected-updated-at]').value = '';
            const reason = form.querySelector('[name="reason"]');
            const reasonPanel = form.querySelector('[data-submitted-edit-reason]');
            if (reason) {
                reason.required = false;
                reason.value = '';
            }
            if (reasonPanel) reasonPanel.hidden = true;
            const receiptContext = form.querySelector('[data-receipt-context]');
            if (receiptContext) receiptContext.value = '0';
            this.setAgendaFormLabels('Tambah Rencana', form.dataset.createLabel || 'Tambahkan Rencana');
        },

        formatTime(minutes) {
            const safeMinutes = Math.min(23 * 60 + 55, Math.max(0, Number(minutes) || 0));

            return `${String(Math.floor(safeMinutes / 60)).padStart(2, '0')}:${String(safeMinutes % 60).padStart(2, '0')}`;
        },

        timeToMinutes(value) {
            if (!value || !/^\d{2}:\d{2}$/.test(String(value).slice(0, 5))) {
                return null;
            }

            const [hours, minutes] = String(value).slice(0, 5).split(':').map(Number);

            return (hours * 60) + minutes;
        },

        isWeekend(panel) {
            const form = panel?.querySelector('[data-agenda-slot-form]') || panel?.querySelector('form');
            if (!form) {
                return false;
            }

            const date = new Date(`${form.dataset.agendaDate}T12:00:00`);
            return date.getDay() === 0 || date.getDay() === 6;
        },

        syncChipState() {
            const panel = this.$refs.agendaPanel;
            if (!panel) {
                return;
            }

            const category = panel.querySelector('[name="sales_activity_category"]')?.value;
            panel.querySelectorAll('[data-category-option]').forEach((button) => button.classList.toggle('is-active', button.dataset.categoryOption === category));
            panel.querySelectorAll('[data-duration-add]').forEach((button) => button.classList.remove('is-active'));
        },
    }));
}
