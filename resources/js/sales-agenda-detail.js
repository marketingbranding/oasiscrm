export const UNSUPPORTED_PHOTO_MESSAGE = 'Format foto belum didukung. Ubah ke JPG atau ambil foto langsung dari kamera.';
const MAX_PHOTO_DIMENSION = 1600;
const JPEG_QUALITY = 0.85;

function decodeWithImageElement(file) {
    return new Promise((resolve, reject) => {
        const image = new Image();
        const objectUrl = URL.createObjectURL(file);
        image.onload = () => {
            URL.revokeObjectURL(objectUrl);
            resolve(image);
        };
        image.onerror = () => {
            URL.revokeObjectURL(objectUrl);
            reject(new Error('Image decode failed'));
        };
        image.src = objectUrl;
    });
}

async function decodePhoto(file) {
    if (typeof globalThis.createImageBitmap === 'function') {
        try {
            return await globalThis.createImageBitmap(file, { imageOrientation: 'from-image' });
        } catch {
            // Fall through to the native Image decoder when available.
        }
    }

    if (typeof globalThis.Image === 'function') {
        return decodeWithImageElement(file);
    }

    throw new Error('Native image decoder unavailable');
}

export async function convertHeicToJpeg(file) {
    let decoded;

    try {
        decoded = await decodePhoto(file);
        const width = Number(decoded.width || decoded.naturalWidth);
        const height = Number(decoded.height || decoded.naturalHeight);

        if (!width || !height) {
            throw new Error('Decoded image has no dimensions');
        }

        const scale = Math.min(1, MAX_PHOTO_DIMENSION / Math.max(width, height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        const context = canvas.getContext('2d');

        if (!context) {
            throw new Error('Canvas context unavailable');
        }

        context.drawImage(decoded, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((resolve) => {
            canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY);
        });

        if (!blob || blob.type !== 'image/jpeg') {
            throw new Error('JPEG encoding failed');
        }

        return blob;
    } catch (error) {
        throw new Error(UNSUPPORTED_PHOTO_MESSAGE, { cause: error });
    } finally {
        decoded?.close?.();
    }
}

function replaceInputFile(input, blob, originalFile) {
    if (typeof DataTransfer !== 'function' || typeof File !== 'function') {
        throw new Error('Native file replacement unavailable');
    }

    const transfer = new DataTransfer();
    transfer.items.add(new File([blob], `${originalFile.name.replace(/\.[^.]+$/, '')}.jpg`, { type: 'image/jpeg' }));
    input.files = transfer.files;
}

function setPhotoError(form, message) {
    const state = form.querySelector('[data-photo-state]');
    if (state) {
        state.textContent = message;
    }
    form.querySelector('[data-photo-retry]')?.removeAttribute('hidden');
}

export function syncAgendaCompletionState(form) {
    const result = form.querySelector('[data-agenda-result]');
    const submit = form.querySelector('[data-complete-agenda]');

    if (!result || !submit) {
        return;
    }

    const hasResult = result.value.trim().length > 0;
    const hasEvidence = Number(form.dataset?.evidenceCount || 0) > 0;
    const canComplete = hasResult && hasEvidence;
    submit.disabled = !canComplete;
    submit.setAttribute('aria-disabled', String(!canComplete));
}

export default function registerSalesAgendaDetail() {
    document.querySelectorAll('[data-completion-form]').forEach((form) => {
        const result = form.querySelector('[data-agenda-result]');

        if (!result) {
            return;
        }

        const sync = () => syncAgendaCompletionState(form);
        result.addEventListener('input', sync);
        result.addEventListener('change', sync);
        sync();
    });

    document.querySelectorAll('[data-agenda-photo-slot]').forEach((form) => {
        const input = form.querySelector('[data-photo-input]');

        if (!input) {
            return;
        }

        form.querySelector('[data-photo-retry]')?.addEventListener('click', () => input.click());

        input.addEventListener('change', async () => {
            const file = input.files?.[0];

            if (!file) {
                return;
            }

            try {
                if (/^image\/hei[cf]$/i.test(file.type) || /\.(hei[cf])$/i.test(file.name)) {
                    const converted = await convertHeicToJpeg(file);
                    replaceInputFile(input, converted, file);
                }
                form.requestSubmit();
            } catch (error) {
                setPhotoError(form, error.message === UNSUPPORTED_PHOTO_MESSAGE ? error.message : UNSUPPORTED_PHOTO_MESSAGE);
            }
        });
    });
}
