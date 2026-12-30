function formatDistance(meters) {
    if (!Number.isFinite(meters)) {
        return null;
    }

    if (meters < 1000) {
        return `${Math.round(meters)} meter`;
    }
    const km = meters / 1000;

    return km >= 10 ? `${Math.round(km)} km` : `${km.toFixed(2).replace(/\.?0+$/, '')} km`;
}

function distanceInMeters(latitudeA, longitudeA, latitudeB, longitudeB) {
    const earthRadius = 6371000;
    const latitudeDelta = (latitudeB - latitudeA) * Math.PI / 180;
    const longitudeDelta = (longitudeB - longitudeA) * Math.PI / 180;
    const a = Math.sin(latitudeDelta / 2) ** 2
        + Math.cos(latitudeA * Math.PI / 180) * Math.cos(latitudeB * Math.PI / 180) * Math.sin(longitudeDelta / 2) ** 2;

    return earthRadius * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

export function waitForVideoMetadata(video, timeoutMs = 10000) {
    if (video.videoWidth && video.videoHeight) {
        return Promise.resolve();
    }

    return new Promise((resolve, reject) => {
        let timeoutId;
        const cleanup = () => {
            video.removeEventListener('loadedmetadata', onLoadedMetadata);
            video.removeEventListener('error', onError);
            clearTimeout(timeoutId);
        };
        const onLoadedMetadata = () => {
            cleanup();
            resolve();
        };
        const onError = () => {
            cleanup();
            reject(new Error('camera_metadata'));
        };

        timeoutId = setTimeout(() => {
            cleanup();
            reject(new Error('camera_metadata_timeout'));
        }, timeoutMs);
        video.addEventListener('loadedmetadata', onLoadedMetadata, { once: true });
        video.addEventListener('error', onError, { once: true });
    });
}

export function locateDevice(geolocation) {
    return new Promise(resolve => {
        if (!geolocation) {
            resolve(null);
            return;
        }

        geolocation.getCurrentPosition(resolve, () => resolve(null), {
            enableHighAccuracy: true,
            maximumAge: 0,
            timeout: 15000,
        });
    });
}

export function nearestPoint(points, latitude, longitude) {
    const candidates = points.map(point => ({
        point,
        distance: distanceInMeters(latitude, longitude, Number(point.latitude), Number(point.longitude)),
    }));
    const withinRadius = candidates.filter(candidate => Number.isFinite(Number(candidate.point.radius_meter))
        && candidate.distance <= Number(candidate.point.radius_meter));

    return (withinRadius.length ? withinRadius : candidates).reduce((nearest, candidate) => {
        if (!nearest || candidate.distance < nearest.distance) {
            return candidate;
        }

        return nearest;
    }, null);
}

export default function registerSalesAttendance(Alpine) {
    Alpine.data('salesAttendance', config => ({
        points: config.points || [],
        attendance: config.attendance || null,
        schedule: config.schedule || {},
        isFreeDay: Boolean(config.isFreeDay),
        csrf: config.csrf,
        submitUrl: config.submitUrl,
        cameraState: 'idle',
        facingMode: 'user',
        stream: null,
        photo: null,
        locating: false,
        coords: null,
        nearest: null,
        pending: false,
        error: '',
        success: '',

        get phase() {
            return this.attendance?.check_in_at && !this.attendance?.check_out_at ? 'check_out' : 'check_in';
        },

        get complete() {
            return Boolean(this.attendance?.check_in_at && this.attendance?.check_out_at);
        },

        get canSubmit() {
            return !this.pending && !this.complete && this.points.length > 0 && !!this.photo && !!this.coords;
        },

        get actionLabel() {
            return this.phase === 'check_out' ? 'Absen pulang' : 'Absen masuk';
        },

        get locationSummary() {
            if (!this.nearest) {
                return 'Lokasi belum diperiksa.';
            }

            return `${this.nearest.point.name} · sekitar ${formatDistance(this.nearest.distance)}`;
        },

        async init() {
            window.addEventListener('pagehide', () => this.stopCamera(), { once: true });
        },

        switchCamera() {
            return this.startCamera(this.facingMode === 'user' ? 'environment' : 'user');
        },

        async startCamera(facingMode = this.facingMode) {
            if (this.pending || this.complete || this.locating || this.cameraState === 'starting') return;
            this.cameraState = 'starting';
            this.photo = null;
            this.coords = null;
            this.nearest = null;
            this.error = '';
            if (!navigator.mediaDevices?.getUserMedia) {
                this.error = 'Peramban ini tidak mendukung akses kamera.';
                this.cameraState = 'error';
                return;
            }

            this.stopCamera();
            try {
                this.stream = await navigator.mediaDevices.getUserMedia({
                    audio: false,
                    video: { facingMode: { ideal: facingMode }, width: { ideal: 1280 }, height: { ideal: 720 } },
                });
                const video = this.$refs.video;
                video.srcObject = this.stream;
                if (!video.videoWidth || !video.videoHeight) {
                    await waitForVideoMetadata(video);
                }
                if (!video.videoWidth || !video.videoHeight) {
                    throw new Error('camera_metadata');
                }
                const frame = this.$refs.cameraFrame;
                if (frame) {
                    frame.style.aspectRatio = `${video.videoWidth} / ${video.videoHeight}`;
                }
                this.facingMode = facingMode;
                this.cameraState = 'ready';
            } catch (error) {
                this.stopCamera();
                this.cameraState = 'error';
                this.error = 'Kamera tidak dapat diaktifkan. Izinkan kamera lalu coba lagi.';
            }
        },

        stopCamera() {
            this.stream?.getTracks().forEach(track => track.stop());
            this.stream = null;
            if (this.$refs.video) {
                this.$refs.video.srcObject = null;
            }
        },

        async capture() {
            this.error = '';
            if (!this.stream || this.cameraState !== 'ready') {
                this.error = 'Aktifkan kamera terlebih dahulu.';
                return;
            }

            const video = this.$refs.video;
            const canvas = this.$refs.canvas;
            if (video.readyState < 2) {
                this.error = 'Gambar kamera belum siap. Coba lagi.';
                return;
            }
            this.cameraState = 'capturing';
            try {
                canvas.width = video.videoWidth;
                canvas.height = video.videoHeight;
                canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.82));
                if (blob?.type !== 'image/jpeg') throw new Error('camera_jpeg');
                this.photo = new File([blob], `absensi-${this.phase}.jpg`, { type: blob.type });
            } catch {
                this.cameraState = 'ready';
                this.error = 'Foto tidak dapat diproses. Coba ambil ulang.';
                return;
            }
            this.cameraState = 'captured';
            this.stopCamera();
            await this.locate();
        },

        async locate() {
            if (this.locating) return false;
            this.locating = true;
            this.error = '';
            this.coords = null;
            this.nearest = null;
            const position = await locateDevice(navigator.geolocation).catch(() => null);
            this.locating = false;
            if (!position) {
                this.error = navigator.geolocation
                    ? 'Lokasi GPS belum tersedia. Aktifkan lokasi lalu pilih Cek lokasi lagi.'
                    : 'Peramban ini tidak mendukung lokasi GPS.';
                return false;
            }

            this.coords = position.coords;
            this.nearest = nearestPoint(this.points, this.coords.latitude, this.coords.longitude);

            return true;
        },

        async submit() {
            if (!this.canSubmit) {
                return;
            }

            this.pending = true;
            this.error = '';

            try {
                if (! await this.locate()) {
                    return;
                }

                const payload = new FormData();
                payload.append('photo', this.photo, this.photo.name);
                payload.append('latitude', String(this.coords.latitude));
                payload.append('longitude', String(this.coords.longitude));
                payload.append('accuracy', String(this.coords.accuracy));

                const response = await fetch(this.phase === 'check_out' ? config.checkOutUrl : this.submitUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf, 'X-Requested-With': 'XMLHttpRequest' },
                    body: payload,
                });
                const body = await response.json().catch(() => ({}));
                if (!response.ok) {
                    this.error = Object.values(body.errors || {})[0]?.[0] || body.message || 'Absensi belum dapat disimpan.';
                    return;
                }

                this.stopCamera();
                window.location.reload();
            } catch (error) {
                this.error = 'Koneksi gagal. Periksa jaringan lalu coba lagi.';
            } finally {
                this.pending = false;
            }
        },
    }));
}

export { formatDistance };
