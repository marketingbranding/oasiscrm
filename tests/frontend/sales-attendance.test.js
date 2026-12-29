import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { formatDistance, locateDevice, nearestPoint, waitForVideoMetadata } from '../../resources/js/sales-attendance.js';

const source = readFileSync(new URL('../../resources/js/sales-attendance.js', import.meta.url), 'utf8');
const view = readFileSync(new URL('../../resources/views/crm/sales-attendance/index.blade.php', import.meta.url), 'utf8');
const reminderSource = readFileSync(new URL('../../resources/js/sales-daily-reminder.js', import.meta.url), 'utf8');
const serviceWorker = readFileSync(new URL('../../public/service-worker.js', import.meta.url), 'utf8');

 test('attendance uses camera capture and high-accuracy geolocation without a gallery input', () => {
    assert.match(source, /navigator\.mediaDevices\?\.getUserMedia/);
    assert.match(source, /facingMode: \{ ideal: 'environment' \}/);
    assert.match(source, /geolocation\.getCurrentPosition/);
    assert.match(source, /enableHighAccuracy: true/);
    assert.match(source, /await this\.locate\(\)/);
    assert.match(source, /loadedmetadata/);
    assert.match(source, /canvas\.toBlob/);
    assert.match(source, /payload\.append\('photo', this\.photo/);
    assert.doesNotMatch(view, /<input[^>]+type=["']file/);
    assert.doesNotMatch(view, /location_point_id/);
});

test('attendance stops camera tracks and blocks duplicate submission', () => {
    assert.match(source, /this\.stream\?\.getTracks\(\)\.forEach\(track => track\.stop\(\)\)/);
    assert.match(source, /this\.stopCamera\(\);\s+this\.cameraState = 'error'/);
    assert.match(source, /get canSubmit\(\) \{[\s\S]*!this\.pending/);
    assert.match(source, /if \(!this\.canSubmit\) \{\s+return;/);
});

test('attendance camera metadata and GPS helpers execute their failure and refresh paths', async () => {
    const video = new EventTarget();
    let videoWidth = 0;
    let videoHeight = 0;
    Object.defineProperties(video, {
        videoWidth: { get: () => videoWidth },
        videoHeight: { get: () => videoHeight },
    });
    const metadataReady = waitForVideoMetadata(video, 50);
    videoWidth = 640;
    videoHeight = 480;
    video.dispatchEvent(new Event('loadedmetadata'));
    await metadataReady;
    await assert.rejects(waitForVideoMetadata(new EventTarget(), 5), /camera_metadata_timeout/);

    let options;
    const position = await locateDevice({
        getCurrentPosition(resolve, reject, receivedOptions) {
            options = receivedOptions;
            resolve({ coords: { latitude: 1.2, longitude: 3.4, accuracy: 12 } });
        },
    });
    assert.deepEqual(position.coords, { latitude: 1.2, longitude: 3.4, accuracy: 12 });
    assert.deepEqual(options, { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 });
    assert.equal(await locateDevice({ getCurrentPosition(resolve, reject) { reject(new Error('denied')); } }), null);
});

test('attendance reminder keeps dismissal keys separate and service worker never caches CRM HTML', () => {
    assert.match(reminderSource, /config\.reminderKeys\?\.length/);
    assert.match(reminderSource, /body: JSON\.stringify\(\{ reminder_key: reminderKey \}\)/);
    assert.match(serviceWorker, /if \(request\.mode === 'navigate'\)/);
    assert.match(serviceWorker, /networkFirstNavigate\(request\)/);
    assert.doesNotMatch(serviceWorker, /cache\.put\(request[\s\S]*request\.mode === 'navigate'/);
});

test('attendance presents required labels and nearest point feedback', () => {
    assert.match(view, /Ambil foto/);
    assert.match(view, /Aktifkan kamera/);
    assert.match(view, /Absen tambahan/);
    assert.match(view, /Tepat waktu|Terlambat|Pulang cepat/);
    assert.match(view, /Server memilih ulang titik dan radius saat dikirim/);
    assert.equal(formatDistance(125), '125 meter');
    assert.equal(formatDistance(1250), '1.25 km');
    assert.equal(nearestPoint([{ name: 'A', latitude: 0, longitude: 0 }, { name: 'B', latitude: 1, longitude: 1 }], 0, 0).point.name, 'A');
    assert.equal(nearestPoint([
        { name: 'Near outside', latitude: 0, longitude: 0, radius_meter: 100 },
        { name: 'Far inside', latitude: 0, longitude: 0.002, radius_meter: 150 },
    ], 0, 0.0009).point.name, 'Far inside');
});
