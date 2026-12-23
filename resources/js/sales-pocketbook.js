import { lockBodyScroll, unlockBodyScroll } from './body-scroll-lock';

const NO_PROMO = 'No Promo';
const PROMO_LOAD_ERROR = 'Daftar promo belum bisa dimuat. Lead tetap bisa disimpan.';

function promoOptionState() {
    return {
        promoOptions: [NO_PROMO],
        promoDetails: {},
        promoOptionsLoading: false,
        promoOptionsError: '',
        promoRequestId: 0,
        promoRequestController: null,
        promoLoadedKey: null,
        promoProject: null,
        promoOriginProject: '',
        promoOriginValue: '',
        promo: NO_PROMO,

        beginPromoRefresh(project, date, preserveOnFailure = false, originProject = this.promoOriginProject, originValue = this.promoOriginValue) {
            const key = `${project}|${date}`;
            const sameOriginProject = preserveOnFailure && String(project) === String(originProject);
            const projectChanged = this.promoProject !== null && this.promoProject !== String(project);
            this.promoProject = String(project);

            if (projectChanged) {
                this.promo = sameOriginProject && originValue ? originValue : NO_PROMO;
            }
            if (projectChanged || (this.promoLoadedKey !== null && this.promoLoadedKey !== key)) {
                this.promoOptions = [...new Set([NO_PROMO, this.promo])];
                this.promoDetails = {};
                this.promoLoadedKey = null;
            }

            return { key, sameOriginProject, originValue };
        },

        finishPromoRefresh(result, context) {
            if (result.status === 'stale') return result;

            if (result.status === 'success') {
                this.promoLoadedKey = context.key;
                if (!this.promoOptions.includes(this.promo)) this.promo = NO_PROMO;
            } else {
                const kept = context.sameOriginProject && context.originValue ? context.originValue : NO_PROMO;
                if (this.promo !== NO_PROMO) this.promo = kept;
                this.promoOptions = [...new Set([NO_PROMO, kept])];
                this.promoDetails = {};
                this.promoLoadedKey = null;
            }

            return { ...result, promo: this.promo };
        },

        async requestPromoOptions(endpoint, project, date, leadId = null) {
            this.promoRequestController?.abort();
            const requestId = ++this.promoRequestId;
            const controller = new AbortController();
            this.promoRequestController = controller;
            this.promoOptionsLoading = true;
            this.promoOptionsError = '';
            try {
                const url = new URL(endpoint.replace('PROJECT_ID', project), window.location.origin);
                url.searchParams.set('date', date);
                if (leadId) url.searchParams.set('lead_id', leadId);
                const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (requestId !== this.promoRequestId) return { status: 'stale' };
                this.promoOptions = Array.isArray(data.options) && data.options.length ? data.options : [NO_PROMO];
                this.promoDetails = data.details || {};
                return { status: 'success', data };
            } catch (_) {
                if (requestId !== this.promoRequestId) return { status: 'stale' };
                this.promoOptionsError = PROMO_LOAD_ERROR;
                return { status: 'error' };
            } finally {
                if (requestId === this.promoRequestId) {
                    this.promoOptionsLoading = false;
                    this.promoRequestController = null;
                }
            }
        },

        promoDescription(name) {
            return name && name !== NO_PROMO ? (this.promoDetails?.[name]?.description || '') : '';
        },

        promoSummary(name) {
            if (!name || name === NO_PROMO) return '';
            const detail = this.promoDetails?.[name] || {};
            const lines = [name];
            if (detail.description) lines.push(detail.description);
            if (detail.end_date) lines.push(`Berakhir: ${detail.end_date.split('-').reverse().join('/')}`);

            return lines.join('\n');
        },

        promoHasChoices() {
            return this.promoOptions.some((option) => option !== NO_PROMO);
        },
    };
}

function salesPromoPickerState(endpoint, initial = {}) {
    return {
        ...promoOptionState(),
        endpoint: endpoint || '',
        project: String(initial.project || ''),
        date: String(initial.date || ''),
        leadId: String(initial.leadId || ''),
        promo: initial.promo || NO_PROMO,

        init() {
            const form = this.$root.closest('form');
            const sync = () => {
                const project = form?.querySelector('[name="project_id"]:checked')?.value
                    ?? form?.querySelector('[name="project_id"]')?.value
                    ?? '';
                const date = form?.querySelector('[name="lead_date"]')?.value ?? '';
                if (project === this.project && date === this.date) return;
                this.project = project;
                this.date = date;
                this.refresh();
            };
            form?.addEventListener('change', sync);
            form?.addEventListener('input', sync);
            this.refresh();
        },

        async refresh() {
            if (!this.endpoint || !this.project || !this.date) {
                this.promoRequestController?.abort();
                this.promoRequestId++;
                this.promoProject = '';
                this.promoOptions = [NO_PROMO];
                this.promoDetails = {};
                this.promoOptionsLoading = false;
                this.promoLoadedKey = null;
                this.promo = NO_PROMO;

                return;
            }

            const context = this.beginPromoRefresh(this.project, this.date);
            const result = await this.requestPromoOptions(this.endpoint, this.project, this.date, this.leadId || null);
            this.finishPromoRefresh(result, context);
        },
    };
}

export default function registerSalesPocketbook(Alpine) {
    window.oasisPromoOptions = promoOptionState;
    if (typeof window.salesPocketbook === 'function') {
        Alpine.data('salesPocketbook', window.salesPocketbook);
    }

    Alpine.data('salesCascade', (projects, salesUsers, initial = {}) => ({
        ...promoOptionState(),
        projects,
        salesUsers,
        submitting: false,
        branch: String(initial.branch || ''),
        project: String(initial.project || ''),
        sales: String(initial.sales || ''),
        optionsEndpoint: initial.optionsEndpoint || '',
        promoOptionsEndpoint: initial.promoOptionsEndpoint || '',
        promoLeadId: String(initial.promoLeadId || ''),
        promoOriginProject: String(initial.promoOriginProject || initial.project || ''),
        promoOriginValue: String(initial.promoOriginValue || initial.promo || ''),
        leadDate: String(initial.leadDate || ''),
        sheetOptions: { promo: initial.promos || [], source: [], channel: [], activity: [], project: [], sales: [], status: [] },
        promoOptions: initial.promos || [NO_PROMO],
        optionsLoading: false,
        optionsError: '',
        source: String(initial.source || ''),
        historicalSource: '',
        platform: String(initial.platform || ''),
        campaignName: String(initial.campaignName || ''),
        promo: String(initial.promo || NO_PROMO),
        v3AllBranches: Boolean(initial.v3AllBranches),
        v3Branches: (initial.v3Branches || []).map(String),

        v3Enabled() {
            return this.v3AllBranches || this.v3Branches.includes(this.branch);
        },

        init() {
            if (this.optionsEndpoint && this.branch) this.loadSheetOptions();
            if (this.promoOptionsEndpoint && this.project && this.leadDate) this.loadPromoOptions();
        },

        projectVisible(id) {
            return !this.branch || this.projects.find((item) => item.id === String(id))?.branch_id === this.branch;
        },

        salesVisible(id) {
            const sales = this.salesUsers.find((item) => item.id === String(id));
            if (!sales) return false;
            if (this.project) return sales.project_ids.includes(this.project);
            if (this.branch) {
                return sales.project_ids.some((projectId) => (
                    this.projects.find((item) => item.id === projectId)?.branch_id === this.branch
                ));
            }
            return true;
        },

        branchChanged() {
            if (this.project && !this.projectVisible(this.project)) this.project = '';
            if (this.sales && !this.salesVisible(this.sales)) this.sales = '';
            if (this.optionsEndpoint) this.loadSheetOptions();
        },

        async loadSheetOptions() {
            if (!this.branch) return;
            this.optionsLoading = true;
            this.optionsError = '';
            try {
                const response = await fetch(this.optionsEndpoint.replace('BRANCH_ID', this.branch), { headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error();
                this.sheetOptions = (await response.json()).options;
                if (this.source && !this.sheetOptions.source.includes(this.source)) {
                    this.historicalSource = this.source;
                    this.source = '';
                } else {
                    this.historicalSource = '';
                }
                if (this.platform && !this.sheetOptions.channel.includes(this.platform)) this.platform = '';
                if (this.campaignName && !this.sheetOptions.activity.includes(this.campaignName)) this.campaignName = '';
            } catch (_) {
                this.optionsError = 'Pilihan spreadsheet cabang belum dapat dimuat.';
                this.sheetOptions = { promo: [], source: [], channel: [], activity: [], project: [], sales: [], status: [] };
            } finally {
                this.optionsLoading = false;
            }
        },

        projectChanged() {
            const previousBranch = this.branch;
            const selected = this.projects.find((item) => item.id === this.project);
            if (selected) this.branch = selected.branch_id;
            if (this.sales && !this.salesVisible(this.sales)) this.sales = '';
            if (this.optionsEndpoint && this.branch && this.branch !== previousBranch) this.loadSheetOptions();
            if (this.promoOptionsEndpoint) this.loadPromoOptions();
        },

        async loadPromoOptions() {
            if (!this.promoOptionsEndpoint) return;
            if (!this.project || !this.leadDate) {
                this.promoRequestController?.abort();
                this.promoRequestId++;
                this.promoProject = '';
                this.promoOptions = [NO_PROMO];
                this.promoDetails = {};
                this.promoLoadedKey = null;
                this.promo = NO_PROMO;

                return;
            }

            const context = this.beginPromoRefresh(this.project, this.leadDate, Boolean(this.promoLeadId));
            const result = await this.requestPromoOptions(this.promoOptionsEndpoint, this.project, this.leadDate, this.promoLeadId || null);
            if (result.status !== 'stale') this.promo = this.finishPromoRefresh(result, context).promo;
        },

        setSubmitting(event) {
            if (this.submitting) {
                event?.preventDefault();

                return;
            }

            this.submitting = true;
        },
    }));

    Alpine.data('salesPromoPicker', salesPromoPickerState);

    Alpine.data('salesLeadDateFilter', (period, dateFrom, dateTo, userId) => ({
        period,
        dateFrom,
        dateTo,
        customOpen: period === 'custom',
        storageKey: `oasis.sales.${userId}.lead-date-filter`,

        init() {
            if (new URLSearchParams(window.location.search).has('lead_period')) return;

            try {
                const saved = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
                const validPeriods = ['today', 'this_week', 'last_week', 'this_month', 'custom'];
                if (!validPeriods.includes(saved?.period)) return;
                if (saved.period === 'custom' && (!saved.dateFrom || !saved.dateTo)) return;

                const url = new URL(window.location.href);
                url.searchParams.set('lead_period', saved.period);
                if (saved.period === 'custom') {
                    url.searchParams.set('lead_date_from', saved.dateFrom);
                    url.searchParams.set('lead_date_to', saved.dateTo);
                }
                window.location.replace(url);
            } catch (_) {
                // Browser storage is optional; server URL remains authoritative.
            }
        },

        remember(nextPeriod) {
            try {
                localStorage.setItem(this.storageKey, JSON.stringify({
                    period: nextPeriod,
                    dateFrom: this.dateFrom,
                    dateTo: this.dateTo,
                }));
            } catch (_) {
                // Browser storage is optional.
            }
        },
    }));

    Alpine.data('salesLeadStageSheet', () => ({
        open: false,
        saving: false,
        error: '',
        toast: '',
        lead: {},
        options: [],
        selectedStage: '',
        operationUuid: null,

        stageOptions() {
            const definitions = [
                { key: 'dihubungi', label: 'Dihubungi', desc: 'Sudah ada balasan atau obrolan', order: 1 },
                { key: 'tatap_muka', label: 'Tatap Muka', desc: 'Sudah bertemu langsung', order: 2 },
                { key: 'survey', label: 'Survey', desc: 'Sudah cek lokasi', order: 3 },
                { key: 'utj', label: 'UTJ', desc: 'Lead terkunci setelah UTJ', order: 4 },
            ];

            return definitions
                .filter((option) => option.key !== 'utj' || this.lead.canUtj)
                .map((option) => ({ ...option, disabled: option.order <= this.lead.currentOrder }));
        },

        selectedLabel() {
            return this.options.find((option) => option.key === this.selectedStage)?.label || '';
        },

        openSheet(event) {
            const button = event.currentTarget;
            const data = button.dataset;
            this.lead = {
                id: data.stageLeadId || '',
                name: data.stageLeadName || '',
                currentKey: data.stageCurrentKey || 'lead_baru',
                currentLabel: data.stageCurrentLabel || '',
                currentOrder: Number.parseInt(data.stageCurrentOrder || '0', 10),
                token: data.stageToken || '',
                stageUrl: data.stageUrl || '',
                utjUrl: data.utjUrl || '',
                canUtj: data.canUtj === '1',
            };
            this.options = this.stageOptions();
            this.selectedStage = this.options.find((option) => !option.disabled)?.key || '';
            this.operationUuid = window.crypto?.randomUUID?.() || null;
            this.error = '';
            this.saving = false;
            this.open = true;
            this.$nextTick(() => this.$refs.stageSheetClose?.focus());
        },

        close() {
            if (!this.saving) {
                this.open = false;
            }
        },

        updateCard(label, responseData = {}) {
            const card = document.querySelector(`[data-lead-id="${CSS.escape(this.lead.id)}"]`);
            if (!card) {
                return;
            }
            const badge = card.querySelector('.crm-status-badge');
            if (badge) {
                badge.textContent = label;
            }
            const orderByKey = { lead_baru: 0, dihubungi: 1, tatap_muka: 2, survey: 3, utj: 4 };
            const newOrder = orderByKey[this.selectedStage] ?? -1;
            const trail = card.querySelector('[data-stage-trail]');
            if (trail) {
                trail.setAttribute('aria-label', `Tahap ${newOrder + 1} dari 5: ${label}`);
                trail.querySelectorAll('li').forEach((item, index) => {
                    item.classList.toggle('is-filled', index <= newOrder);
                });
            }
            let note = card.querySelector('[data-lead-card-note]');
            if (!note) {
                note = document.createElement('p');
                note.dataset.leadCardNote = '';
                const actions = card.querySelector('.sales-lead-mobile-card-actions');
                card.insertBefore(note, actions);
            }
            note.className = 'sales-lead-mobile-card-note is-contacted';
            note.textContent = '✓ Sudah dihubungi hari ini';
            const wa = card.querySelector('.sales-lead-card-wa');
            if (wa) {
                wa.classList.add('is-outline');
                wa.textContent = 'Chat lagi';
            }
            const stageButton = card.querySelector('.sales-lead-card-stage');
            if (stageButton) {
                stageButton.dataset.stageCurrentKey = this.selectedStage;
                stageButton.dataset.stageCurrentLabel = label;
                stageButton.dataset.stageCurrentOrder = String(newOrder);
                if (responseData.updated_at) {
                    stageButton.dataset.stageToken = responseData.updated_at;
                }
            }
            this.lead = {
                ...this.lead,
                currentKey: this.selectedStage,
                currentLabel: label,
                currentOrder: newOrder,
                ...(responseData.updated_at ? { token: responseData.updated_at } : {}),
            };
            if (this.selectedStage === 'utj') {
                stageButton?.remove();
            }
        },

        async save() {
            if (this.saving || !this.selectedStage) {
                return;
            }
            this.saving = true;
            this.error = '';
            const isUtj = this.selectedStage === 'utj';
            try {
                const response = await fetch(isUtj ? this.lead.utjUrl : this.lead.stageUrl, {
                    method: isUtj ? 'POST' : 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify(isUtj
                        ? { operation_uuid: this.operationUuid }
                        : { stage: this.selectedStage, action: 'set', expected_updated_at: this.lead.token, operation_uuid: this.operationUuid }),
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    this.error = Object.values(data.errors || {})[0]?.[0] || data.message || 'Tahap gagal disimpan.';
                    return;
                }
                const label = this.selectedLabel();
                this.updateCard(label, data);
                this.open = false;
                this.toast = `Tahap ${this.lead.name} dicatat: ${label}.`;
                const toastText = this.toast;
                window.setTimeout(() => {
                    if (this.toast === toastText) {
                        this.toast = '';
                    }
                }, 4000);
            } catch (_) {
                this.error = 'Tahap gagal disimpan. Periksa koneksi lalu coba lagi.';
            } finally {
                this.saving = false;
            }
        },
    }));

    Alpine.data('salesLeadSubmit', () => ({
        submitting: false,
        projectName: '',

        init() {
            this.projectName = this.$root.dataset.projectName || '';

            this.$root.querySelectorAll('[required]').forEach((field) => {
                field.addEventListener('invalid', () => field.setCustomValidity(field.value ? '' : 'Kolom ini wajib diisi.'));
                field.addEventListener('input', () => field.setCustomValidity(''));
                field.addEventListener('change', () => field.setCustomValidity(''));
            });
        },

        chooseProject(event) {
            this.projectName = event.target.dataset.projectName || '';
        },

        beginSubmit(event) {
            if (this.submitting) {
                event.preventDefault();

                return;
            }

            const submitter = event.submitter;
            if (submitter?.name && submitter.value) {
                const preserved = document.createElement('input');
                preserved.type = 'hidden';
                preserved.name = submitter.name;
                preserved.value = submitter.value;
                preserved.dataset.submitActionPreserved = 'true';
                this.$root.appendChild(preserved);
            }

            this.submitting = true;
        },
    }));

    Alpine.data('salesDuplicatePhone', (endpoint, exceptId = null) => ({
        duplicates: [],
        duplicatePending: false,
        phoneController: null,
        phoneRequestId: 0,

        async checkPhone(phone) {
            this.phoneController?.abort();
            const requestId = ++this.phoneRequestId;
            if (!phone) {
                this.duplicates = [];
                this.duplicatePending = false;
                return;
            }

            const controller = new AbortController();
            this.phoneController = controller;
            this.duplicatePending = true;
            try {
                const url = new URL(endpoint, window.location.origin);
                url.searchParams.set('phone', phone);
                if (exceptId) url.searchParams.set('except_id', exceptId);
                const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error();
                const matches = (await response.json()).matches;
                if (requestId === this.phoneRequestId) this.duplicates = matches;
            } catch (error) {
                if (error.name === 'AbortError' || requestId !== this.phoneRequestId) return;
                this.duplicates = [];
                window.oasisToast('Pemeriksaan nomor duplikat belum tersedia. Data tetap dapat disimpan.', 'warning');
            } finally {
                if (requestId === this.phoneRequestId) {
                    this.duplicatePending = false;
                    this.phoneController = null;
                }
            }
        },
    }));

    Alpine.magic('salesBodyScroll', () => ({
        lock: lockBodyScroll,
        unlock: unlockBodyScroll,
    }));
}
