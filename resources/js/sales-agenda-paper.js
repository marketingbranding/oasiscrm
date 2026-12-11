export default function registerSalesAgendaPaper() {
    const soundKey = 'oasis.salesAgenda.tearSound';

    document.querySelectorAll('[data-sales-tear-sound]').forEach((toggle) => {
        const enabled = window.localStorage?.getItem(soundKey) !== 'false';
        toggle.setAttribute('aria-pressed', String(enabled));
        toggle.textContent = `Suara sobek: ${enabled ? 'aktif' : 'nonaktif'}`;
        toggle.addEventListener('click', () => {
            const next = toggle.getAttribute('aria-pressed') !== 'true';
            window.localStorage?.setItem(soundKey, String(next));
            toggle.setAttribute('aria-pressed', String(next));
            toggle.textContent = `Suara sobek: ${next ? 'aktif' : 'nonaktif'}`;
        });
    });

    document.addEventListener('submit', (event) => {
        const receiptForm = event.target.closest('[data-receipt-submit]');
        if (receiptForm && receiptForm.dataset.submitting !== 'true') {
            event.preventDefault();
            receiptForm.dataset.submitting = 'true';
            receiptForm.closest('.sales-receipt-canvas')?.classList.add('is-tearing');
            const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            if (!reducedMotion) {
                insertSubmittedStamp(receiptForm);
                scheduleStampSound(0.28);
            }
            const submit = () => HTMLFormElement.prototype.submit.call(receiptForm);
            if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
                submit();
            } else {
                window.setTimeout(submit, 1500);
            }

            return;
        }

        const form = event.target.closest('[data-paper-submit]');
        const item = form?.closest('[data-agenda-paper-item]');

        if (!form || !item || form.dataset.submitting === 'true') {
            return;
        }

        if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        event.preventDefault();
        form.dataset.submitting = 'true';
        item.classList.add('is-tearing');

        let submitted = false;
        const submit = () => {
            if (submitted) {
                return;
            }

            submitted = true;
            HTMLFormElement.prototype.submit.call(form);
        };
        item.addEventListener('animationend', submit, { once: true });
        window.setTimeout(submit, 850);
    });

    function insertSubmittedStamp(form) {
        try {
            const candidates = [...document.querySelectorAll('.sales-receipt-paper')];
            const paper = candidates.find((candidate) => candidate.offsetParent !== null)
                || form.closest('.sales-receipt-canvas')?.querySelector('.sales-receipt-paper')
                || candidates[0];
            if (!paper || paper.querySelector('[data-sales-stamp="terkirim"]')) {
                return;
            }
            const stamp = document.createElement('span');
            stamp.className = 'sales-receipt-stamp sales-receipt-stamp--live is-stamping';
            stamp.dataset.salesStamp = 'terkirim';
            stamp.setAttribute('aria-hidden', 'true');
            stamp.textContent = `TERKIRIM ${form.dataset.receiptStampHours || ''} JAM`;
            paper.appendChild(stamp);
            paper.classList.add('is-stamp-press');
            window.setTimeout(() => paper.classList.remove('is-stamp-press'), 600);
        } catch (_) {
            // Cap langsung bersifat opsional; pengiriman tetap dilanjutkan.
        }
    }

    function scheduleStampSound(delaySeconds = 0.28) {
        try {
            if (window.localStorage?.getItem(soundKey) === 'false') {
                return;
            }
            const AudioCtor = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtor) {
                return;
            }
            const context = new AudioCtor();
            context.resume?.();
            const startAt = context.currentTime + delaySeconds;
            const oscillator = context.createOscillator();
            const gain = context.createGain();
            oscillator.type = 'triangle';
            oscillator.frequency.setValueAtTime(220, startAt);
            oscillator.frequency.exponentialRampToValueAtTime(90, startAt + 0.15);
            gain.gain.setValueAtTime(0.6, startAt);
            gain.gain.exponentialRampToValueAtTime(0.001, startAt + 0.15);
            oscillator.connect(gain).connect(context.destination);
            oscillator.start(startAt);
            oscillator.stop(startAt + 0.15);

            const noiseBuffer = context.createBuffer(1, Math.max(1, Math.floor(context.sampleRate * 0.06)), context.sampleRate);
            const noiseData = noiseBuffer.getChannelData(0);
            for (let index = 0; index < noiseData.length; index += 1) {
                noiseData[index] = Math.random() * 2 - 1;
            }
            const noiseSource = context.createBufferSource();
            noiseSource.buffer = noiseBuffer;
            const noiseFilter = context.createBiquadFilter();
            noiseFilter.type = 'lowpass';
            noiseFilter.frequency.setValueAtTime(1200, startAt);
            const noiseGain = context.createGain();
            noiseGain.gain.setValueAtTime(0.5, startAt);
            noiseGain.gain.exponentialRampToValueAtTime(0.001, startAt + 0.06);
            noiseSource.connect(noiseFilter).connect(noiseGain).connect(context.destination);
            noiseSource.start(startAt);
            oscillator.addEventListener('ended', () => context.close(), { once: true });
        } catch (_) {
            // Bunyi cap gagal dimainkan; tidak ada tindakan lanjutan.
        }
    }

    function playTearSound() {
        if (window.localStorage?.getItem(soundKey) === 'false' || !window.AudioContext) {
            return;
        }

        const context = new window.AudioContext();
        const buffer = context.createBuffer(1, context.sampleRate * 0.16, context.sampleRate);
        const data = buffer.getChannelData(0);
        for (let index = 0; index < data.length; index += 1) {
            data[index] = (Math.random() * 2 - 1) * (1 - index / data.length);
        }
        const source = context.createBufferSource();
        const gain = context.createGain();
        source.buffer = buffer;
        gain.gain.value = 0.09;
        source.connect(gain).connect(context.destination);
        source.start();
        source.addEventListener('ended', () => context.close(), { once: true });
    }
}
