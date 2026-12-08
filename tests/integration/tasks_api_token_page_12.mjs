import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

class Element {
    constructor(tag = 'div') {
        this.tag = tag;
        this.children = [];
        this.listeners = {};
        this.value = '';
        this.hidden = false;
        this.disabled = false;
        this.textContent = '';
        this.classList = { toggle() {} };
        this.dataset = {};
    }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = [...nodes]; }
    addEventListener(name, callback) { this.listeners[name] = callback; }
    querySelector(selector) {
        if (selector === '[name="csrf_token"]') return csrf;
        if (selector === '[type="submit"]') return submit;
        return null;
    }
    querySelectorAll(tag) {
        return this.children.flatMap(node => [
            ...(node.tag === tag ? [node] : []), ...node.querySelectorAll(tag)
        ]);
    }
    reset() {}
    focus() {}
    select() {}
}

const csrf = new Element('input');
csrf.value = 'test-csrf';
const submit = new Element('button');
const form = new Element('form');
const status = new Element('p');
const list = new Element('div');
const secretPanel = new Element('section');
const secretValue = new Element('input');
const refresh = new Element('button');
const copy = new Element('button');
const hide = new Element('button');
const auditStatus = new Element('p');
const auditList = new Element('div');
const auditRefresh = new Element('button');
secretPanel.hidden = true;

const page = new Element('main');
page.dataset = {
    listUrl: '/tasks/api-tokens/',
    createUrl: '/tasks/api-tokens/',
    revokeRoot: '/tasks/api-tokens',
    historyUrl: '/tasks/api-tokens/history'
};
const refs = {
    '[data-token-create]': form,
    '[data-token-status]': status,
    '[data-token-list]': list,
    '[data-token-secret]': secretPanel,
    '[data-token-secret-value]': secretValue,
    '[data-token-refresh]': refresh,
    '[data-token-copy]': copy,
    '[data-token-hide]': hide,
    '[data-audit-status]': auditStatus,
    '[data-audit-list]': auditList,
    '[data-audit-refresh]': auditRefresh
};
page.querySelector = selector => refs[selector] || null;

const requests = [];
const active = {
    id: 4, name: '<script>не HTML</script>', scope: 'tasks.read',
    expires_at: '2030-01-01 00:00:00', revoked_at: null
};
const revoked = {
    id: 2, name: 'Старое подключение', scope: 'tasks.read',
    expires_at: '2025-01-01 00:00:00', revoked_at: '2025-01-01 00:00:00'
};
let secretCopied = '';
let confirmed = false;
let listGate;

const context = {
    URLSearchParams,
    Date,
    Number,
    String,
    Array,
    document: {
        querySelector: selector => selector === '[data-tasks-api-keys]' ? page : null,
        createElement: tag => new Element(tag)
    },
    window: {
        addEventListener() {},
        confirm() { confirmed = true; return true; }
    },
    navigator: { clipboard: { async writeText(value) { secretCopied = value; } } },
    FormData: class {
        constructor(owner) { assert.equal(owner, form); }
    },
    async fetch(url, options = {}) {
        requests.push({ url, method: options.method || 'GET', options });
        let data = {};
        if (url.endsWith('/history')) {
            data = { items: [{ token_name: 'Мой телефон', action: 'read', status_code: 200, created_at: '2026-10-22 12:00:00' }] };
        } else if (options.method === 'POST' && url.endsWith('/revoke')) {
            data = { revoked: true };
        } else if (options.method === 'POST') {
            data = { created: { token: 'ntk1_' + 'a'.repeat(64) } };
        } else {
            if (listGate) await listGate;
            data = { items: [revoked, active] };
        }
        return {
            ok: true,
            headers: { get() { return 'application/json'; } },
            async json() { return data; }
        };
    }
};
const path = new URL('../../modules/tasks/assets/api-tokens.js', import.meta.url);
runInNewContext(readFileSync(path, 'utf8'), context);

async function flush() {
    for (let attempt = 0; attempt < 4; attempt++) {
        await new Promise(resolve => setImmediate(resolve));
    }
}
await flush();
assert.equal(requests[0].method, 'GET');
assert.ok(requests.some(item => item.url.endsWith('/history')));
assert.equal(auditList.children[0].children[0].children[0].textContent, 'Мой телефон');
assert.equal(list.children[0].textContent, 'Действующие');
assert.equal(list.children[2].textContent, 'История');
assert.equal(list.children[1].children[0].children[0].textContent, active.name);

await form.listeners.submit({ preventDefault() {} });
await flush();
assert.equal(secretPanel.hidden, false);
assert.ok(secretValue.value.startsWith('ntk1_'));
assert.equal(requests.find(item => item.method === 'POST').url, '/tasks/api-tokens/');

await auditRefresh.listeners.click();
assert.equal(auditStatus.textContent, 'История обновлена');
await copy.listeners.click();
assert.equal(secretCopied, secretValue.value);
hide.listeners.click();
assert.equal(secretValue.value, '');
assert.equal(secretPanel.hidden, true);

const revokeButton = () => list.children[1].children.find(child => child.tag === 'button');
let releaseList;
listGate = new Promise(resolve => { releaseList = resolve; });
const pendingRefresh = refresh.listeners.click();
assert.equal(refresh.disabled, true);
assert.equal(submit.disabled, true);
assert.equal(revokeButton().disabled, true);
await revokeButton().listeners.click();
assert.equal(confirmed, false);
await form.listeners.submit({ preventDefault() {} });
assert.equal(requests.filter(item => item.method === 'POST').length, 1);
releaseList();
await pendingRefresh;
listGate = undefined;
assert.equal(refresh.disabled, false);
assert.equal(submit.disabled, false);
assert.equal(revokeButton().disabled, false);

let rejectList;
listGate = new Promise((resolve, reject) => { rejectList = reject; });
const failedRefresh = refresh.listeners.click();
assert.equal(revokeButton().disabled, true);
rejectList(new Error('Список временно недоступен'));
await failedRefresh;
listGate = undefined;
assert.equal(status.textContent, 'Список временно недоступен');
assert.equal(refresh.disabled, false);
assert.equal(submit.disabled, false);
const revoke = revokeButton();
assert.equal(revoke.disabled, false);
await revoke.listeners.click();
await flush();
assert.equal(confirmed, true);
const call = requests.find(item => item.url.endsWith('/4/revoke'));
assert.equal(call.method, 'POST');
assert.equal(call.options.body.get('csrf_token'), 'test-csrf');

console.log('Страница ключей Tasks: загрузка, безопасный текст, выпуск, копирование и отзыв проверены');
