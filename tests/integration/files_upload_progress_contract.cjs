const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../modules/files/assets/upload-progress.js'), 'utf8');
const sandbox = { window: {}, DOMException };
vm.runInNewContext(source, sandbox);
const upload = sandbox.window.wspace.fileUpload;

class FakeXhr extends EventTarget {
    upload = new EventTarget();
    headers = {};
    open(method, url) { this.method = method; this.url = url; }
    setRequestHeader(name, value) { this.headers[name] = value; }
    send(body) { this.body = body; }
}

function event(target, name, properties = {}) {
    target.dispatchEvent(Object.assign(new Event(name), properties));
}

async function main() {
    const body = {};
    const xhr = new FakeXhr();
    const seen = [];
    let finished = false;
    const task = upload.send({xhr: () => xhr}, '/files/upload/', body, (...state) => seen.push(state))
        .then(result => { finished = true; return result; });
    assert.equal(xhr.method, 'POST');
    assert.equal(xhr.url, '/files/upload/');
    assert.equal(xhr.body, body);
    assert.equal(xhr.headers.Accept, 'application/json');
    event(xhr.upload, 'progress', {lengthComputable: false});
    event(xhr.upload, 'progress', {lengthComputable: true, loaded: 42, total: 100});
    event(xhr.upload, 'progress', {lengthComputable: true, loaded: 100, total: 100});
    event(xhr.upload, 'load');
    await Promise.resolve();
    assert.equal(finished, false);
    assert.deepEqual(seen, [
        ['uploading', 0], ['uploading', null], ['uploading', 42], ['uploading', 99], ['saving', 100],
    ]);
    xhr.status = 200;
    xhr.responseText = '{"success":true}';
    event(xhr, 'load');
    await Promise.resolve();
    assert.equal(finished, false);
    event(xhr, 'loadend');
    assert.equal((await task).result.success, true);

    for (const [name, expected] of [['error', /Ошибка сети/], ['abort', {name:'AbortError'}], ['loadend', /некорректный ответ/]]) {
        const failed = new FakeXhr();
        failed.status = 200;
        failed.responseText = '<html>';
        const request = upload.send({xhr: () => failed}, '/files/upload/', body, () => {});
        event(failed, name);
        await assert.rejects(request, expected);
    }
    const conflict = new FakeXhr();
    const conflictRequest = upload.send({xhr: () => conflict}, '/files/spaces/global/upload/', body, () => {});
    conflict.status = 409;
    conflict.responseText = '{"success":false,"error":"version_conflict"}';
    event(conflict, 'loadend');
    assert.equal((await conflictRequest).ok, false);
    assert.equal((await conflictRequest).status, 409);
    assert.equal((await conflictRequest).result.error, 'version_conflict');

    const bar = {value: 0, removeAttribute: name => assert.equal(name, 'value')};
    const percent = {textContent: ''};
    const status = {textContent: ''};
    const root = {querySelector: selector => ({
        '[data-upload-bar]': bar, '[data-upload-percent]': percent, '[data-upload-status]': status,
    })[selector]};
    upload.render(root, 'uploading', null);
    assert.equal(percent.textContent, '');
    upload.render(root, 'uploading', 42);
    assert.equal(bar.value, 42);
    assert.equal(percent.textContent, '42%');
    upload.render(root, 'saving', 100);
    assert.equal(bar.value, 100);
    assert.match(status.textContent, /Сервер сохраняет/);
    console.log('Files upload: проценты, ожидание сервера, конфликт, ошибки сети и отмена');
}

main().catch(error => { console.error(error); process.exitCode = 1; });
