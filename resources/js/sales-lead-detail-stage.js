function makeOperationUuid() {
    if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();

    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
        const random = Math.random() * 16 | 0;
        const value = character === 'x' ? random : (random & 0x3 | 0x8);
        return value.toString(16);
    });
}

export default function registerSalesLeadDetailStage(Alpine) {
    Alpine.data('salesLeadDetailStage', () => ({
        stageModalOpen: false,
        stageSaving: false,
        stageValidationError: '',
        stageTrigger: null,
        stageEdit: {},
        stageOperation: null,
        stageBodyScrollLocked: false,

        stage(event) {
            const button = event.currentTarget;
            const controls = button.closest('[data-token]');
            const reverse = button.dataset.reverse === '1';

            this.stageTrigger = button;
            this.stageEdit = {
                button,
                controls,
                reverse,
                correction: button.dataset.correction === '1',
                targetStage: button.dataset.stage,
                label: button.dataset.label,
                reason: '',
                confirmed: false,
            };
            this.stageOperation = null;
            this.stageValidationError = '';
            this.stageModalOpen = true;
            this.$salesBodyScroll.lock('sales-lead-detail-stage-dialog');
            this.stageBodyScrollLocked = true;
            this.$nextTick(() => this.$refs.stageDialog?.querySelector('textarea, input, button')?.focus());
        },

        closeStageModal() {
            if (!this.stageModalOpen) return;
            this.stageModalOpen = false;
            if (this.stageBodyScrollLocked) {
                this.$salesBodyScroll.unlock('sales-lead-detail-stage-dialog');
                this.stageBodyScrollLocked = false;
            }
            this.$nextTick(() => this.stageTrigger?.focus());
        },

        trapFocus(event, container) {
            const focusable = [...container.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')]
                .filter((element) => element.offsetParent !== null);
            if (!focusable.length) return;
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

        async saveStage() {
            const { button, controls, reverse, correction } = this.stageEdit;
            const needsConfirmation = reverse || correction;
            const reason = needsConfirmation ? this.stageEdit.reason.trim() : null;
            this.stageValidationError = '';

            if (this.stageSaving) return;
            if (needsConfirmation && !reason) {
                this.stageValidationError = 'Alasan perubahan wajib diisi.';
                this.$nextTick(() => this.$refs.stageError?.focus());
                return;
            }
            if (needsConfirmation && !this.stageEdit.confirmed) {
                this.stageValidationError = 'Konfirmasi perubahan tahap wajib dicentang.';
                this.$nextTick(() => this.$refs.stageError?.focus());
                return;
            }

            const payload = {
                stage: this.stageEdit.targetStage || button.dataset.stage,
                action: needsConfirmation ? 'reverse' : 'set',
                reason,
                reversal_confirmed: needsConfirmation ? 1 : null,
                expected_updated_at: controls.dataset.token,
            };
            const signature = JSON.stringify(payload);
            if (this.stageOperation?.signature !== signature) {
                this.stageOperation = { signature, payload: { ...payload, operation_uuid: makeOperationUuid() } };
            }
            const requestPayload = this.stageOperation.payload;
            this.stageSaving = true;

            try {
                const response = await fetch(button.dataset.url, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify(requestPayload),
                });
                const data = await response.json().catch(() => ({}));

                if (response.status === 409) {
                    window.dispatchEvent(new CustomEvent('oasis-conflict', { detail: { response: data, context: { form: this.$refs.stageForm } } }));
                    return;
                }

                if (!response.ok) {
                    this.stageValidationError = Object.values(data.errors || {})[0]?.[0] || data.message || 'Perubahan tahap gagal disimpan.';
                    this.$nextTick(() => this.$refs.stageError?.focus());
                    return;
                }

                window.location.reload();
            } catch (_) {
                this.stageValidationError = 'Perubahan tahap gagal. Periksa koneksi lalu coba lagi.';
                this.$nextTick(() => this.$refs.stageError?.focus());
            } finally {
                this.stageSaving = false;
            }
        },
    }));
}
