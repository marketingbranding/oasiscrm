export default function registerDanaTalangan(Alpine) {
    Alpine.data('danaTalanganPage', detailModal => ({
        ...detailModal,
        adding: false,
        editingRecord: null,
        paymentRecord: null,
        filterMode: 'date',
        filterOpen: false,
        tableFrozen: true,
        updateBaseUrl: '',
        kavlingOptionsUrl: '',
        consumerOptionsUrl: '',
        consumerOptions: [],
        consumerSearch: '',
        selectedConsumer: null,
        projectCatalog: [],
        branchCodes: {},
        idTransaksiCounts: {},
        marketingSuggestionsByProject: {},
        addForm: {
            branch_id: '',
            project_name: '',
            kav: '',
            consumer_application_id: '',
            tanggal: '',
            status_perkawinan: '',
            keterangan_status_kawin: '',
            pinjam_nama: false,
            konfirmasi_keuangan: false,
            nominal: '',
        },
        addKavlings: [],
        editKavlings: [],
        addKavLoading: false,
        editKavLoading: false,
        modalTriggers: {},
        modalScrollOwner: 'dana-talangan-modal',
        modalFocusSelector: '',

        init() {
            const config = this.$root.querySelector('[data-dana-talangan-config]');
            Object.assign(this, JSON.parse(config?.textContent || '{}'));
            this.initModalState();

            this.maybeAutoSelectSingleProject();
            if (this.addForm.project_name) {
                this.loadAddKavlings(true);
            }
            this.syncAddSelects();
        },

        // WP-2.33.2: cabang dengan satu proyek memilih proyek itu otomatis.
        maybeAutoSelectSingleProject() {
            if (this.addForm.project_name) return;
            const catalogBranches = [...new Set(this.projectCatalog.map((project) => String(project.branch_id)))];
            const projects = this.addForm.branch_id
                ? this.projectsFor(this.addForm.branch_id, '')
                : (catalogBranches.length === 1 ? [...new Map(this.projectCatalog.map((project) => [`${project.branch_id}|${project.name}`, project])).values()] : []);
            if (projects.length === 1) {
                this.addForm.project_name = projects[0].name;
                if (projects[0].branch_id) this.addForm.branch_id = String(projects[0].branch_id);
            }
        },

        // WP-2.35: proyek dikelompokkan per cabang untuk optgroup.
        groupedProjects() {
            const groups = new Map();
            for (const project of this.projectCatalog) {
                const key = String(project.branch_id ?? '');
                if (!groups.has(key)) {
                    groups.set(key, { branch_id: project.branch_id, branch_name: project.branch_name || ('Cabang ' + (project.branch_id ?? '-')), projects: [] });
                }
                const group = groups.get(key);
                if (!group.projects.some((item) => item.name === project.name)) group.projects.push(project);
            }
            return [...groups.values()];
        },

        branchIdForProject(projectName, currentBranchId = '') {
            const candidates = this.projectCatalog.filter((project) => project.name === projectName);
            const match = candidates.find((project) => String(project.branch_id) === String(currentBranchId)) || candidates[0];
            return match?.branch_id ? String(match.branch_id) : '';
        },

        branchNameForProject(projectName) {
            const candidate = this.projectCatalog.find((project) => project.name === projectName && String(project.branch_id) === String(this.addForm.branch_id))
                || this.projectCatalog.find((project) => project.name === projectName);
            return candidate?.branch_name || '';
        },

        marketingSuggestionsFor(mode) {
            const form = mode === 'edit' ? this.editingRecord : this.addForm;
            if (!form) return [];
            const project = this.projectCatalog.find((item) => item.name === form.project_name && String(item.branch_id) === String(form.branch_id))
                || this.projectCatalog.find((item) => item.name === form.project_name);
            return (project && this.marketingSuggestionsByProject[project.id]) || [];
        },

        formatRupiah(value) {
            const raw = String(value ?? '').trim().replace(/\s/g, '');
            if (raw === '') return '';
            const decimal = raw.match(/^(\d+)\.(\d{2})$/);
            if (decimal) {
                const grouped = Number(decimal[1].replace(/^0+(?=\d)/, '')).toLocaleString('id-ID');
                return decimal[2] === '00' ? grouped : grouped + ',' + decimal[2];
            }
            const digits = raw.replace(/[^\d]/g, '').replace(/^0+(?=\d)/, '');
            return digits === '' ? '' : Number(digits).toLocaleString('id-ID');
        },

        onNominalInput(event, mode) {
            const digits = String(event.target.value || '').replace(/[^\d]/g, '');
            event.target.value = this.formatRupiah(digits);
            if (mode === 'edit') {
                if (this.editingRecord) this.editingRecord.nominal = digits;
            } else {
                this.addForm.nominal = digits;
            }
        },

        idPreviewText() {
            const project = this.projectCatalog.find((item) => item.name === this.addForm.project_name && String(item.branch_id) === String(this.addForm.branch_id))
                || this.projectCatalog.find((item) => item.name === this.addForm.project_name);
            if (!project) return 'ID transaksi dibuat otomatis setelah proyek dipilih.';
            const branchId = project.branch_id;
            const code = this.branchCodes[branchId] || project.branch_code || ('CAB' + branchId);
            const tanggal = String(this.addForm.tanggal || '');
            const yymm = /^\d{4}-\d{2}/.test(tanggal) ? tanggal.slice(2, 4) + tanggal.slice(5, 7) : new Date().toISOString().slice(2, 7).replace('-', '');
            const next = (this.idTransaksiCounts[branchId + '|' + yymm] || 0) + 1;
            return 'ID transaksi dibuat otomatis: DT-' + code + '-' + yymm + '-' + String(next).padStart(4, '0') + ' (perkiraan).';
        },

        // WP-2.33.1: opsi x-for dirender setelah x-model diterapkan sehingga
        // select bisa jatuh ke opsi pertama; setel ulang dari data model.
        syncSelectValues(panel, values) {
            if (!panel) return;
            Object.entries(values).forEach(([name, value]) => {
                const el = panel.querySelector(`select[name="${name}"]`);
                if (el && value !== undefined && value !== null && value !== '') {
                    el.value = String(value);
                }
            });
        },

        syncAddSelects() {
            this.$nextTick(() => this.syncSelectValues(this.$refs.addModalPanel, {
                branch_id: this.addForm.branch_id,
                project_name: this.addForm.project_name,
            }));
        },

        syncEditSelects() {
            this.$nextTick(() => {
                if (!this.editingRecord) return;
                this.syncSelectValues(this.$refs.editModalPanel, {
                    branch_id: this.editingRecord.branch_id,
                    project_name: this.editingRecord.project_name,
                    status: this.editingRecord.status,
                    status_perkawinan: this.editingRecord.status_perkawinan_pilihan,
                });
                const keterangan = this.$refs.editModalPanel?.querySelector('input[name="keterangan_status_kawin"]');
                if (keterangan) keterangan.value = this.editingRecord.keterangan_status_kawin || '';
            });
        },

        openPayment(record) {
            this.paymentRecord = record;
            this.$nextTick(() => this.$refs.paymentAmount?.focus());
        },

        closePayment() {
            this.paymentRecord = null;
        },

        projectsFor(branchId, current = '') {
            const projects = this.projectCatalog
                .filter(project => String(project.branch_id) === String(branchId || ''))
                .filter((project, index, values) => values.findIndex(candidate => candidate.name.trim().toLowerCase() === project.name.trim().toLowerCase()) === index);
            if (current && !projects.some(project => project.name.trim().toLowerCase() === current.trim().toLowerCase())) {
                projects.push({ id: null, name: current, branch_id: branchId });
            }

            return projects;
        },

        normalizeKav(value) {
            return String(value || '').toLowerCase().replace(/[^a-z0-9]/g, '');
        },

        async fetchConsumers(branchId, projectId, search = '') {
            if (!branchId || !projectId) return [];
            const params = new URLSearchParams({ branch_id: branchId, project_id: projectId, search });
            const response = await fetch(`${this.consumerOptionsUrl}?${params.toString()}`, { headers: { Accept: 'application/json' } });
            if (!response.ok) return [];
            return (await response.json()).options || [];
        },

        async selectConsumer(option, editing = false) {
            const target = editing ? this.editingRecord : this.addForm;
            target.consumer_application_id = option.id;
            target.kavling_id = option.kavling_id;
            target.kav = option.kavling || '';
            target.nama_konsumen = option.name || '';
            target.id_transaksi = option.id_transaksi || '';
            if (!editing) {
                target.branch_id = String(option.branch_id);
                const project = this.projectCatalog.find(item => Number(item.id) === Number(option.project_id));
                target.project_name = project?.name || target.project_name;
                await this.loadAddKavlings(true);
            }
            this.selectedConsumer = option;
        },

        async searchConsumers(editing = false) {
            const target = editing ? this.editingRecord : this.addForm;
            const project = this.projectCatalog.find(item => item.name === target.project_name && String(item.branch_id) === String(target.branch_id));
            this.consumerOptions = await this.fetchConsumers(target.branch_id, project?.id, this.consumerSearch);
        },

        async fetchKavlings(branchId, projectName) {
            if (!branchId || !projectName) return [];

            const params = new URLSearchParams({ branch_id: branchId, project_name: projectName });
            const response = await fetch(`${this.kavlingOptionsUrl}?${params.toString()}`, {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) return [];

            const data = await response.json();

            return data.options || [];
        },

        async loadAddKavlings(preserve = false) {
            const projectName = this.addForm.project_name;
            this.addKavLoading = true;
            this.addKavlings = await this.fetchKavlings(this.addForm.branch_id, projectName);

            if (projectName !== this.addForm.project_name) {
                this.addKavLoading = false;

                return;
            }

            if (!preserve) this.addForm.kav = '';
            this.addKavLoading = false;
        },

        changeAddBranch() {
            this.addForm.project_name = '';
            this.addForm.kav = '';
            this.addKavlings = [];
            this.maybeAutoSelectSingleProject();
            if (this.addForm.project_name) {
                this.loadAddKavlings();
            }
        },

        changeAddProject() {
            const branchId = this.branchIdForProject(this.addForm.project_name, this.addForm.branch_id);
            if (branchId) this.addForm.branch_id = branchId;
            this.addForm.kav = '';
            this.loadAddKavlings();
        },

        firstFocusable(panel) {
            if (!panel) return null;

            return Array.from(panel.querySelectorAll(this.modalFocusSelector))
                .find(element => element.offsetParent !== null) || panel;
        },

        trapModalFocus(event, key) {
            const panel = this.$refs[key];
            if (!panel) return;

            const focusable = Array.from(panel.querySelectorAll(this.modalFocusSelector))
                .filter(element => element.offsetParent !== null);
            if (focusable.length === 0) {
                event.preventDefault();
                panel.focus();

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

        lockModalScroll() {
            window.oasisBodyScroll?.lock(this.modalScrollOwner);
        },

        unlockModalScroll() {
            window.oasisBodyScroll?.unlock(this.modalScrollOwner);
        },

        openModal(key, trigger, focusTarget = null) {
            this.modalTriggers[key] = trigger;
            this.lockModalScroll();
            this.$nextTick(() => {
                const panel = this.$refs[key];
                const target = focusTarget || this.firstFocusable(panel);
                target?.focus();
            });
        },

        closeModal(key) {
            const trigger = this.modalTriggers[key];
            this.modalTriggers[key] = null;
            this.unlockModalScroll();
            this.$nextTick(() => trigger?.focus());
        },

        initModalState() {
            if (this.adding) {
                this.lockModalScroll();
                this.$nextTick(() => this.firstFocusable(this.$refs.addModalPanel)?.focus());
            }
        },

        openEdit(record, trigger) {
            this.editingRecord = record;
            this.editKavlings = [];
            this.modalTriggers.editModalPanel = trigger;
            this.lockModalScroll();
            this.$nextTick(() => {
                this.loadEditKavlings(true);
                this.syncEditSelects();
                this.firstFocusable(this.$refs.editModalPanel)?.focus();
            });
        },

        async loadEditKavlings(preserve = false) {
            if (!this.editingRecord) return;

            const projectName = this.editingRecord.project_name;
            this.editKavLoading = true;
            this.editKavlings = await this.fetchKavlings(this.editingRecord.branch_id, projectName);

            if (!this.editingRecord || projectName !== this.editingRecord.project_name) {
                this.editKavLoading = false;

                return;
            }

            if (!preserve) this.editingRecord.kav = '';
            this.editKavLoading = false;
        },

        changeEditBranch() {
            this.editingRecord.project_name = '';
            this.editingRecord.kav = '';
            this.editKavlings = [];
        },

        changeEditProject() {
            const branchId = this.branchIdForProject(this.editingRecord.project_name, this.editingRecord.branch_id);
            if (branchId) this.editingRecord.branch_id = branchId;
            this.editingRecord.kav = '';
            this.loadEditKavlings();
        },

        closeFilterModal() {
            if (!this.filterOpen) return;
            this.filterOpen = false;
            this.closeModal('filterModalPanel');
        },

        closeAddModal() {
            if (!this.adding) return;
            this.adding = false;
            this.closeModal('addModalPanel');
        },

        closeEditModal() {
            if (!this.editingRecord) return;
            this.editingRecord = null;
            this.closeModal('editModalPanel');
        },
    }));
}
