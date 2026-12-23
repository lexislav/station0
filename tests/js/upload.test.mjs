// node --test tests/js/upload.test.mjs — admin/assets/upload.js against a fake
// server (run by tests/Admin/UploadJsTest.php when `node` exists).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

class FakeFormData {
    constructor() { this.entries = []; }
    append(k, v) { this.entries.push([k, v]); }
    get(k) { const e = this.entries.find(x => x[0] === k); return e ? e[1] : null; }
}

const window = {};
vm.runInNewContext(readFileSync(new URL('../../admin/assets/upload.js', import.meta.url), 'utf8'),
    { window, FormData: FakeFormData, Promise, setTimeout, JSON, Math, Object, String, parseInt, parseFloat });
const U = window.Station0Upload;
const { parseSize, formatSize, check, plan, cfg } = U._pure;

/** A blob-like file of `size` bytes whose slices remember their range. */
function file(name, size, type = '') {
    return { name, size, type, slice: (a, b) => ({ range: [a, b], size: b - a }) };
}

/** Fake XHR backed by `handler(form) → {status, json}`; `log` collects forms. */
function server(handler, log = []) {
    return function () {
        const listeners = {};
        const x = {
            upload: { addEventListener() {} },
            open() {}, withCredentials: false,
            addEventListener(ev, fn) { listeners[ev] = fn; },
            abort() { listeners.abort && listeners.abort(); },
            send(form) {
                log.push(form);
                const res = handler(form);
                if (res === 'network') { setTimeout(() => listeners.error(), 0); return; }
                if (res === 'hang') return;
                x.status = res.status;
                x.responseText = res.json === undefined ? '<html>' : JSON.stringify(res.json);
                setTimeout(() => listeners.load(), 0);
            }
        };
        return x;
    };
}

const alerts = [];
U.configure({ chunkSize: 1000, maxImage: 8000, maxFile: 50000, wait: () => Promise.resolve(), alert: m => alerts.push(m),
    csrf: { nameKey: 'csrf_name', name: 'n', valueKey: 'csrf_value', value: 'v' } });

test('sizes parse and format like ByteSize', () => {
    assert.equal(parseSize('45MB'), 45 * 1048576);
    assert.equal(parseSize('512 kb'), 512 * 1024);
    assert.equal(parseSize('2,5M'), Math.round(2.5 * 1048576));
    assert.equal(parseSize('nope'), null);
    assert.equal(formatSize(45 * 1048576), '45\u00a0MB');
    assert.equal(formatSize(1.5 * 1073741824), '1.5\u00a0GB');
    assert.equal(formatSize(3072), '3\u00a0kB');
    assert.equal(formatSize(1000 * 1048576), '1,000\u00a0MB');
});

test('sizes follow the admin language', () => {
    const before = cfg.number;
    cfg.number = { decimal: ',', thousands: '\u00a0' };
    assert.equal(formatSize(2.5 * 1048576), '2,5\u00a0MB');
    assert.equal(formatSize(1000 * 1048576), '1\u00a0000\u00a0MB');
    cfg.number = before;
});

test('plan cuts a file into chunk ranges', () => {
    assert.deepEqual(Array.from(plan(2500, 1000), r => Array.from(r)), [[0, 1000], [1000, 2000], [2000, 2500]]);
});

test('check refuses early with a clear reason', () => {
    assert.match(check(file('a.zip', 10), { kind: 'image' }), /takes images/);
    assert.match(check(file('a.zip', 10), { kind: 'file', accept: ['mp4', 'webm'] }), /\.mp4, \.webm/);
    assert.match(check(file('a.mp4', 5000), { kind: 'file', max: 3000, accept: ['mp4'] }), /larger than the 3\u00a0kB/);
    assert.match(check(file('a.jpg', 9000), null), /8\u00a0kB/);
    assert.equal(check(file('a.JPEG', 100), { kind: 'image', accept: ['jpg'] }), null);
    assert.equal(check(file('a.zip', 40000), null), null);
});

test('a small file goes in one request with its field', async () => {
    const log = [];
    cfg.xhr = server(() => ({ status: 200, json: { filename: 'a.pdf', url: '/media/a/a.pdf' } }), log);
    const res = await U.send(file('a.pdf', 500), { url: '/admin/upload', fields: { pagePath: '/a' }, field: 'page.doc' });
    assert.equal(res.filename, 'a.pdf');
    assert.equal(log.length, 1);
    assert.equal(log[0].get('field'), 'page.doc');
    assert.equal(log[0].get('pagePath'), '/a');
    assert.equal(log[0].get('csrf_value'), 'v');
    assert.ok(log[0].get('file'));
});

test('a large file goes in chunks, resumes after 409 and retries a dropped request', async () => {
    const log = [];
    let received = 0, dropped = false, conflicted = false;
    cfg.xhr = server(form => {
        const offset = Number(form.get('offset'));
        const chunk  = form.get('chunk');
        if (!dropped && offset === 1000) { dropped = true; received += chunk.size; return 'network'; } // stored, answer lost
        if (offset !== received) { conflicted = true; return { status: 409, json: { upload: 'u1', received } }; }
        received += chunk.size;
        if (received === 2500) return { status: 200, json: { filename: 'big.mp4', url: '/media/a/big.mp4' } };
        return { status: 200, json: { upload: 'u1', received } };
    }, log);
    const res = await U.send(file('big.mp4', 2500), { url: '/admin/upload', fields: { pagePath: '/a' }, field: 'page.clip' });
    assert.equal(res.filename, 'big.mp4');
    assert.ok(dropped && conflicted);
    assert.equal(log[0].get('upload'), '');
    assert.equal(log[0].get('total'), '2500');
    assert.equal(log[0].get('name'), 'big.mp4');
    assert.equal(log[1].get('upload'), 'u1');
    assert.deepEqual(Array.from(log.at(-1).get('chunk').range), [2000, 2500]);
});

test('server refusals are shown; a 413 without JSON names the web server limit', async () => {
    alerts.length = 0;
    cfg.xhr = server(() => ({ status: 413 }));
    assert.equal(await U.send(file('big.zip', 2500), { url: '/u' }), null);
    assert.match(alerts.at(-1), /client_max_body_size/);
    cfg.xhr = server(() => ({ status: 415, json: { error: 'Unsupported file type for this field' } }));
    assert.equal(await U.send(file('x.zip', 10), { url: '/u' }), null);
    assert.match(alerts.at(-1), /Unsupported file type for this field/);
});

test('cancel aborts and tells the server to drop the partial file', async () => {
    const log = [];
    let n = 0;
    cfg.xhr = server(form => {
        if (form.get('cancel')) return { status: 200, json: { cancelled: true } };
        return ++n === 1 ? { status: 200, json: { upload: 'u9', received: 1000 } } : 'hang';
    }, log);
    alerts.length = 0;
    // No DOM here: cancel through the job by aborting the hanging request.
    const p = U.send(file('big.mp4', 3000), { url: '/u' });
    await new Promise(r => setTimeout(r, 5));
    // The in-flight XHR is the last one created; abort it like the Cancel button does.
    const pending = log.length;
    assert.equal(pending, 2);
    U._abortAll();
    assert.equal(await p, null);
    await new Promise(r => setTimeout(r, 5));
    const cancel = log.find(f => f.get('cancel'));
    assert.ok(cancel, 'cancel request sent');
    assert.equal(cancel.get('upload'), 'u9');
    assert.equal(alerts.length, 0);
});
