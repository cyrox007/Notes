// Проверка фоновой PWA без настоящих сетевых запросов или телефонных данных.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const root = new URL('../../', import.meta.url);
const source = fs.readFileSync(new URL('service-worker.js', root), 'utf8');
const manifest = JSON.parse(fs.readFileSync(new URL('manifest.webmanifest', root), 'utf8'));
const pushUI = fs.readFileSync(new URL('assets/js/pwa-push.js', root), 'utf8');
const handlers = new Map();
const displayed = [];
const navigations = [];
const logs = [];
const scope = 'https://notes.example.test/notes/';
let opened = null;
let focused = false;
let tabs;
let matchAllFailure = null;
let openWindowFailure = null;
const tab = {
    url: scope + 'tasks',
    async navigate(url) { navigations.push(url); return tab; },
    async focus() { focused = true; return tab; },
};

const workerConsole = {
    info(...args) { logs.push(['info', ...args]); },
    error(...args) { logs.push(['error', ...args]); },
};

const worker = {
    location: { origin: 'https://notes.example.test' },
    registration: {
        scope,
        async showNotification(title, options) { displayed.push({ title, ...options }); },
    },
    clients: {
        async matchAll() {
            if (matchAllFailure) throw matchAllFailure;
            return tabs;
        },
        async openWindow(url) {
            opened = url;
            if (openWindowFailure) throw openWindowFailure;
            return { url };
        },
        async claim() {},
    },
    async skipWaiting() {},
    addEventListener(name, listener) { handlers.set(name, listener); },
};
tabs = [tab];
vm.runInNewContext(source, {
    self: worker,
    URL,
    Promise,
    console: workerConsole,
}, { filename: 'service-worker.js' });
assert(handlers.has('push') && handlers.has('notificationclick'));
assert(!handlers.has('fetch'), 'нельзя кэшировать страницы или API');

let background;
handlers.get('push')({
    data: { json: () => ({ id: 17, path: '/notes/messenger/12', body: 'Секрет' }) },
    waitUntil(promise) { background = promise; },
});
await background;
assert.equal(displayed[0].title, 'Notes');
assert(!displayed[0].body.includes('Секрет'), 'текст из внешнего события не должен показываться');
assert.equal(displayed[0].data.url, scope + 'messenger/12');

let clicked;
handlers.get('notificationclick')({
    notification: { data: { url: displayed[0].data.url }, close() {} },
    action: '',
    waitUntil(promise) { clicked = promise; },
});
await clicked;
assert.deepEqual(navigations, [scope + 'messenger/12']);
assert(focused, 'должна открыться существующая вкладка');
assert(logs.some((entry) => entry[2] === 'notificationclick.received'));
assert(logs.some((entry) => entry[2] === 'notificationclick.focused'));
assert(!JSON.stringify(logs).includes('Секрет'), 'журнал не должен содержать текст уведомления');

focused = false;
handlers.get('notificationclick')({
    notification: { data: { url: 'https://attacker.example.org/steal' }, close() {} },
    action: '',
    waitUntil(promise) { clicked = promise; },
});
await clicked;
assert.equal(navigations.at(-1), scope, 'открытие постороннего домена запрещено');

handlers.get('push')({
    data: { json: () => ({ id: 30, path: '//attacker.example.org/x' }) },
    waitUntil(promise) { background = promise; },
});
await background;
assert.equal(displayed.at(-1).data.url, scope, 'сетевой путь без домена Notes запрещён');
assert.equal(opened, null, 'внешняя вкладка не должна открываться');

// Если вкладок Notes нет, клик обязан открыть новую вкладку.
tabs = [];
opened = null;
handlers.get('notificationclick')({
    notification: { data: { url: scope + 'admin/notifications' }, close() {} },
    action: '',
    waitUntil(promise) { clicked = promise; },
});
await clicked;
assert.equal(opened, scope + 'admin/notifications');
assert(logs.some((entry) => entry[2] === 'notificationclick.window_opened'));

// Сломанная или уже закрытая вкладка не должна блокировать открытие нового окна.
const staleTab = {
    url: scope + 'tasks',
    async navigate() { throw new Error('client is gone'); },
    async focus() { throw new Error('focus must not be called'); },
};
tabs = [staleTab];
opened = null;
handlers.get('notificationclick')({
    notification: { data: { url: scope + 'messenger/12' }, close() {} },
    action: '',
    waitUntil(promise) { clicked = promise; },
});
await clicked;
assert.equal(opened, scope + 'messenger/12');
assert(logs.some((entry) => entry[2] === 'notificationclick.navigate_failed'));

// Окно другой установки на том же origin нельзя переиспользовать.
const outsideTab = {
    url: 'https://notes.example.test/tasks',
    async navigate() { throw new Error('other installation must not be navigated'); },
    async focus() { throw new Error('other installation must not be focused'); },
};
tabs = [outsideTab];
opened = null;
handlers.get('notificationclick')({
    notification: { data: { url: scope + 'tasks' }, close() {} },
    action: '',
    waitUntil(promise) { clicked = promise; },
});
await clicked;
assert.equal(opened, scope + 'tasks');


// Ошибка перечисления окон не должна отменять открытие приложения.
tabs = [];
matchAllFailure = new Error('client enumeration failed');
opened = null;
handlers.get('notificationclick')({
    notification: { data: { url: scope + 'tasks' }, close() {} },
    action: '',
    waitUntil(promise) { clicked = promise; },
});
await clicked;
assert.equal(opened, scope + 'tasks');
assert(logs.some((entry) => entry[2] === 'notificationclick.match_all_failed'));
matchAllFailure = null;

// Ошибка фокусировки после навигации также приводит к открытию отдельного окна.
const unfocusableTab = {
    url: scope + 'tasks',
    async navigate() { return this; },
    async focus() { throw new Error('focus denied'); },
};
tabs = [unfocusableTab];
opened = null;
handlers.get('notificationclick')({
    notification: { data: { url: scope + 'messenger/12' }, close() {} },
    action: '',
    waitUntil(promise) { clicked = promise; },
});
await clicked;
assert.equal(opened, scope + 'messenger/12');
assert(logs.some((entry) => entry[2] === 'notificationclick.focus_failed'));

// Ошибка браузера при открытии окна фиксируется и не становится необработанным Promise.
tabs = [];
openWindowFailure = new Error('window opening denied');
handlers.get('notificationclick')({
    notification: { data: { url: scope + 'tasks' }, close() {} },
    action: '',
    waitUntil(promise) { clicked = promise; },
});
await clicked;
assert(logs.some((entry) => entry[2] === 'notificationclick.open_window_failed'
    && entry[0] === 'error'));
openWindowFailure = null;

assert.equal(manifest.display, 'standalone');
assert(manifest.icons.length > 0);
assert(manifest.shortcuts.some(x => x.name === 'Задачи'));
assert(manifest.shortcuts.some(x => x.name === 'Сообщения'));
assert(pushUI.includes('Notification.requestPermission()'));
assert(pushUI.includes("request('/subscribe'") && pushUI.includes("request('/unsubscribe'"));
assert(pushUI.includes("'/api/notifications/push'"), 'браузерная регистрация должна использовать защищённый API Notes');
assert(!pushUI.includes('localStorage.setItem'), 'приватные Push-ключи не сохраняются в браузерном хранилище');
console.log('Проверен PWA Push: безопасный переход, повторное открытие, диагностика и явная привязка');

// Две обычные локальные установки используют разные worker-регистрации на одном origin.
// Моделируем выдачу клиентов так же, как браузер: без includeUncontrolled
// другой контроллер не отдаёт свою вкладку этому worker.
for (const [ownScope, ownPath, otherPath] of [
    ['/', '/tasks', '/workspace/tasks'],
    ['/workspace/', '/workspace/tasks', '/tasks'],
]) {
    const ownOrigin = 'https://notes.example.test';
    const target = ownOrigin + ownScope + 'tasks';
    for (const ownOpen of [true, false]) {
        const actions = [];
        const listeners = new Map();
        const makeTab = (name, path) => ({
            url: ownOrigin + path,
            async navigate(url) { actions.push([name, 'navigate', url]); return this; },
            async focus() { actions.push([name, 'focus']); return this; },
        });
        const own = makeTab('own', ownPath);
        const other = makeTab('other', otherPath);
        const globals = {
            location: { origin: ownOrigin },
            registration: { scope: ownOrigin + ownScope },
            clients: {
                async matchAll({ type, includeUncontrolled }) {
                    assert.equal(type, 'window');
                    return includeUncontrolled ? [other, ...(ownOpen ? [own] : [])] : (ownOpen ? [own] : []);
                },
                async openWindow(url) { actions.push(['open', url]); return { url }; },
            },
            addEventListener(name, listener) { listeners.set(name, listener); },
        };
        vm.runInNewContext(source, {
            self: globals,
            URL,
            Promise,
            console: workerConsole,
        });
        let result;
        listeners.get('notificationclick')({
            notification: { data: { url: target }, close() {} },
            action: '',
            waitUntil(promise) { result = promise; },
        });
        await result;
        assert.deepEqual(actions, ownOpen ? [['own', 'navigate', target], ['own', 'focus']]
            : [['open', target]], 'Клик из ' + ownScope + ' не должен заменять вкладку другой установки');
    }
}
console.log('PWA: root and /workspace/ reuse only their own controlled windows, otherwise open a new window (4/4)');
