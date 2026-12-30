import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import registerAttendance, { formatDistance, locateDevice, nearestPoint, waitForVideoMetadata } from '../../resources/js/sales-attendance.js';
import registerReminder from '../../resources/js/sales-daily-reminder.js';

function component(register, config) {
    let instance;
    register({ data(name, factory) { instance = factory(config); } });
    return instance;
}

const source = readFileSync(new URL('../../resources/js/sales-attendance.js', import.meta.url), 'utf8');
const view = readFileSync(new URL('../../resources/views/crm/sales-attendance/index.blade.php', import.meta.url), 'utf8');
test('each dismissal posts only the selected key and leaves the other reminder visible on reload', async t => {
    const storage = new Map();
    const posted = [];
    globalThis.window = { setTimeout, clearTimeout, localStorage: { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) } };
    globalThis.document = { body: { style: {} }, querySelector: () => null };
    t.after(() => { delete globalThis.window; delete globalThis.document; });
    t.mock.method(globalThis, 'fetch', async (_, options) => {
        posted.push(JSON.parse(options.body).reminder_key);
        return { ok: true };
    });
    const config = { userId: 7, today: '2026-12-29', shouldShow: true, reminderKey: 'activity', attendanceKey: 'attendance', reminderKeys: ['activity', 'attendance'] };
    const load = options => {
        const reminder = component(registerReminder, options);
        reminder.$nextTick = () => {};
        reminder.init();
        return reminder;
    };
    for (const activity of [true, false]) {
        storage.clear();
        posted.length = 0;
        const reminder = load(config);
        reminder.hideToday = activity;
        reminder.hideAttendanceToday = !activity;
        await reminder.close();
        assert.deepEqual(posted, [activity ? 'activity' : 'attendance']);
        const next = load(config);
        assert.equal(next.open, true);
        assert.equal(next.showActivity, !activity);
        assert.equal(next.showAttendance, activity);
        assert.equal(load({ ...config, today: '2026-12-30' }).showAttendance, true);
        assert.equal(load({ ...config, userId: 8 }).showActivity, true);
    }
    storage.clear();
    posted.length = 0;
    const both = load(config);
    both.hideToday = both.hideAttendanceToday = true;
    both.$root = {};
    both.$nextTick = callback => callback();
    window.requestAnimationFrame = callback => callback();
    let destination;
    window.location = { origin: 'https://example.test', assign: url => { destination = url; } };
    await both.navigate('/attendance');
    assert.deepEqual(posted, ['activity', 'attendance']);
    assert.equal(destination, 'https://example.test/attendance');
});
const serviceWorker = readFileSync(new URL('../../public/service-worker.js', import.meta.url), 'utf8');

test('activating the camera after a failed switch retries the last working camera', async t => {
    Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: {
        async getUserMedia({ video }) {
            if (video.facingMode.ideal === 'environment') throw new Error('Camera unavailable');
            return { getTracks: () => [] };
        },
    } });
    t.after(() => { delete navigator.mediaDevices; });
    const page = component(registerAttendance, {});
    page.$refs = { video: { videoWidth: 640, videoHeight: 480 } };
    await page.startCamera();
    assert.equal(page.cameraState, 'ready');
    await page.switchCamera();
    assert.equal(page.cameraState, 'error');
    assert.equal(page.stream, null);
    await page.startCamera();
    assert.equal(page.cameraState, 'ready');
    assert.equal(page.error, '');
});

test('portrait camera frames the preview to the video ratio instead of a fixed landscape box', async t => {
    Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: {
        async getUserMedia() { return { getTracks: () => [] }; },
    } });
    t.after(() => { delete navigator.mediaDevices; });
    const page = component(registerAttendance, {});
    const cameraFrame = { style: {} };
    page.$refs = { video: { videoWidth: 360, videoHeight: 640 }, cameraFrame };
    await page.startCamera();
    assert.equal(page.cameraState, 'ready');
    assert.equal(cameraFrame.style.aspectRatio, '360 / 640');
});

test('front camera switches, captures JPEG, retries GPS and discards the previous photo on retake', async t => {
    const cameras = [];
    const stopped = [];
    const coords = { latitude: 1, longitude: 2, accuracy: 5 };
    const fixes = [null, coords, null, coords, null, coords, { latitude: 3, longitude: 4, accuracy: 6 }];
    const fetch = t.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({}) }));
    let reloaded = false;
    globalThis.window = { location: { reload() { reloaded = true; } } };
    Object.defineProperties(navigator, {
        mediaDevices: { configurable: true, value: { async getUserMedia({ video }) {
            const facing = video.facingMode.ideal;
            cameras.push(facing);
            return { getTracks: () => [{ stop: () => stopped.push(facing) }] };
        } } },
        geolocation: { configurable: true, value: { getCurrentPosition(resolve, reject) {
            const position = fixes.shift();
            if (position) resolve({ coords: position }); else reject();
        } } },
    });
    t.after(() => { delete navigator.mediaDevices; delete navigator.geolocation; delete globalThis.window; });
    const page = component(registerAttendance, { points: [{ ...coords, radius_meter: 100 }], checkOutUrl: '/checkout' });
    page.$refs = {
        video: { videoWidth: 640, videoHeight: 480, readyState: 4 },
        canvas: { getContext: () => ({ drawImage() {} }), toBlob: (done, type) => done(new Blob(['photo'], { type })) },
    };
    await page.startCamera();
    assert.deepEqual(cameras, ['user']);
    await page.switchCamera();
    assert.deepEqual(cameras, ['user', 'environment']);
    assert.deepEqual(stopped, ['user']);
    await page.capture();
    const photo = page.photo;
    assert.equal(photo.type, 'image/jpeg');
    assert.equal(photo.name, 'absensi-check_in.jpg');
    assert.deepEqual(stopped, cameras);
    assert.match(page.error, /GPS/);
    assert.equal(page.canSubmit, false);
    await page.locate();
    assert.equal(page.photo, photo);
    assert.equal(page.canSubmit, true);
    await page.submit();
    assert.equal(fetch.mock.callCount(), 0);
    assert.equal(page.canSubmit, false);
    assert.equal(page.photo, photo);
    await page.locate();
    await page.startCamera();
    assert.equal(page.photo, null);
    assert.equal(page.nearest, null);
    assert.equal(page.canSubmit, false);

    page.attendance = { check_in_at: '08:00' };
    await page.capture();
    assert.match(page.error, /GPS/);
    await page.locate();
    await page.submit();
    assert.equal(reloaded, true);
    const [url, { body }] = fetch.mock.calls[0].arguments;
    assert.equal(url, '/checkout');
    assert.equal(body.get('photo').name, 'absensi-check_out.jpg');
    assert.equal(body.get('photo').type, 'image/jpeg');
    assert.equal(body.get('latitude'), '3');
    assert.equal(body.get('longitude'), '4');
    assert.equal(body.get('accuracy'), '6');
});

test('attendance uses camera capture and high-accuracy geolocation without a gallery input', () => {
    assert.match(source, /navigator\.mediaDevices\?\.getUserMedia/);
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

test('service worker never caches CRM HTML', () => {
    assert.match(serviceWorker, /if \(request\.mode === 'navigate'\)/);
    assert.match(serviceWorker, /networkFirstNavigate\(request\)/);
    assert.doesNotMatch(serviceWorker, /cache\.put\(request[\s\S]*request\.mode === 'navigate'/);
});

test('attendance presents required labels and nearest point feedback', () => {
    assert.match(view, /Ambil foto/);
    assert.match(view, /Aktifkan kamera/);
    assert.match(view, /Ganti kamera/);
    assert.match(view, /Ambil ulang/);
    assert.match(view, /Pratinjau foto/);
    assert.match(view, /Cek lokasi lagi/);
    assert.match(view, /Tepat waktu|Terlambat|Pulang cepat/);
    assert.match(view, /Server memilih ulang titik dan radius saat dikirim/);
    assert.equal(formatDistance(125), '125 meter');
    assert.equal(formatDistance(1250), '1.25 km');
    assert.equal(formatDistance(999), '999 meter');
    assert.equal(formatDistance(1000), '1 km');
    assert.equal(formatDistance(116000), '116 km');
    assert.equal(nearestPoint([{ name: 'A', latitude: 0, longitude: 0 }, { name: 'B', latitude: 1, longitude: 1 }], 0, 0).point.name, 'A');
    assert.equal(nearestPoint([
        { name: 'Near outside', latitude: 0, longitude: 0, radius_meter: 100 },
        { name: 'Far inside', latitude: 0, longitude: 0.002, radius_meter: 150 },
    ], 0, 0.0009).point.name, 'Far inside');
});
