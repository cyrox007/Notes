/* Локальный зашифрованный репозиторий К10.2. Не является очередью отправки. */
(function bootstrapOfflineVault(global) {
    'use strict';
    const wspace = global.wspace = global.wspace || {};
    const base = (document.currentScript?.dataset.offlineBase || '').replace(/\/+$/, '');
    const name = 'notes-offline-v1:' + base;
    const store = 'vault', recordKey = 'head';
    const limit = 10 * 1024 * 1024, lifetime = 60 * 60 * 1000;
    const encoder = new TextEncoder(), decoder = new TextDecoder('utf-8', { fatal: true });
    const hex = (value, length) => typeof value === 'string' && value.length === length && /^[a-f0-9]+$/.test(value);
    const error = (code, message) => Object.assign(new Error(message), { code });
    let database, key = null, scope = null, generation = null, deadline = 0, monotonic = 0;
    let timer, epoch = 0, channel = null, logoutPending = false;
    const supported = () => global.isSecureContext && global.crypto?.subtle && global.indexedDB;
    const random = length => global.crypto.getRandomValues(new Uint8Array(length));
    const token = () => Array.from(random(16), byte => byte.toString(16).padStart(2, '0')).join('');

    function notify(state) {
        global.dispatchEvent(new CustomEvent('notes:offline-vault', { detail: { state } }));
    }
    function lock() {
        epoch++;
        key = scope = generation = null;
        deadline = monotonic = 0;
        global.clearTimeout(timer);
        notify('locked');
    }
    function live() {
        if (!key || Date.now() >= deadline || performance.now() >= monotonic) {
            if (key) lock();
            throw error('locked', 'Локальное хранилище заблокировано');
        }
        return { key, scope, generation, epoch };
    }
    function checkEpoch(value) {
        if (value !== epoch || logoutPending) throw error('locked', 'Локальное хранилище заблокировано');
    }
    function arm(verified) {
        deadline = verified.wall + lifetime;
        monotonic = verified.mono + lifetime;
        const remaining = Math.min(deadline - Date.now(), monotonic - performance.now());
        if (remaining <= 0) throw error('locked', 'Срок проверки сеанса истёк');
        global.clearTimeout(timer);
        timer = global.setTimeout(lock, remaining);
    }
    function open() {
        if (!supported()) return Promise.reject(error('unavailable', 'Защищённое хранилище недоступно'));
        if (!database) database = new Promise((resolve, reject) => {
            const req = indexedDB.open(name, 1);
            req.onupgradeneeded = () => req.result.createObjectStore(store);
            req.onsuccess = () => {
                const db = req.result;
                db.onversionchange = () => { lock(); db.close(); database = null; };
                resolve(db);
            };
            req.onerror = req.onblocked = () => reject(error('storage', 'Не удалось открыть локальное хранилище'));
        }).catch(cause => { database = null; throw cause; });
        return database;
    }
    function transaction(db, mode, action) {
        return new Promise((resolve, reject) => {
            const tx = db.transaction(store, mode);
            const object = tx.objectStore(store);
            let result, failure;
            tx.oncomplete = () => resolve(result);
            tx.onabort = tx.onerror = () => reject(failure || tx.error || error('storage', 'Ошибка локального хранения'));
            const req = object.get(recordKey);
            req.onsuccess = () => {
                try { result = action(req.result ?? null, object); }
                catch (cause) { failure = cause; tx.abort(); }
            };
        });
    }
    async function readHead() {
        return transaction(await open(), 'readonly', current => current);
    }
    function sameHead(a, b) {
        return a === null ? b === null : b !== null && a.generation === b.generation && a.version === b.version;
    }
    async function replaceHead(previous, next, expectedEpoch = null) {
        return transaction(await open(), 'readwrite', (current, object) => {
            if (expectedEpoch !== null) { checkEpoch(expectedEpoch); if (key) live(); }
            if (!sameHead(previous, current)) throw error('changed', 'Хранилище изменилось в другой вкладке');
            object.put(next, recordKey);
        });
    }
    const signalKey = 'notes-offline-lock:' + base;
    function broadcast(previous) {
        channel?.postMessage({ generation: previous?.generation ?? null });
        // Сигнал для браузеров без BroadcastChannel, без данных аккаунта.
        try { localStorage.setItem(signalKey, token()); localStorage.removeItem(signalKey); } catch (_) { /* Хранилище отключено. */ }
    }
    async function purge(previous, block = false) {
        lock();
        const next = { generation: token(), version: 0, blockedScope: block ? (previous?.scope || previous?.blockedScope || null) : null };
        // Отзыв побеждает параллельную запись той же области, но не удаляет новую область.
        await transaction(await open(), 'readwrite', (current, object) => {
            if (!(sameHead(previous, current) || (previous?.scope && current?.scope === previous.scope
                && current.generation === previous.generation))) throw error('changed', 'Хранилище изменилось в другой вкладке');
            object.put(next, recordKey);
        });
        broadcast(previous);
        notify('cleared');
    }
    async function session(previous) {
        const controller = new AbortController();
        const timeout = global.setTimeout(() => controller.abort(), 10000);
        let response;
        try {
            response = await global.fetch(base + '/api/offline/session', {
                method: 'GET', cache: 'no-store', credentials: 'same-origin', redirect: 'error',
                headers: { Accept: 'application/json' }, signal: controller.signal
            });
        } finally { global.clearTimeout(timeout); }
        if (response.status === 401) {
            if (previous?.scope) await purge(previous, true);
            throw error('session', 'Требуется активная сессия');
        }
        if (!response.ok) throw error('network', 'Не удалось подтвердить сессию');
        const data = await response.json();
        if (data?.status !== 'ok' || !hex(data.scope, 64)) throw error('network', 'Некорректный ответ проверки сессии');
        if (previous?.scope && previous.scope !== data.scope) {
            await purge(previous, true);
            throw error('session', 'Сессия изменилась. Локальные данные очищены');
        }
        if (previous?.blockedScope === data.scope) throw error('session', 'Сессия закрывается');
        return { scope: data.scope, previous, wall: Date.now(), mono: performance.now() };
    }
    async function derive(passphrase, salt) {
        if (typeof passphrase !== 'string' || passphrase.length < 12 || passphrase.length > 1024)
            throw error('passphrase', 'Локальная парольная фраза должна содержать от 12 до 1024 символов');
        const bytes = encoder.encode(passphrase);
        try {
            const material = await crypto.subtle.importKey('raw', bytes, 'PBKDF2', false, ['deriveKey']);
            return await crypto.subtle.deriveKey({ name: 'PBKDF2', hash: 'SHA-256', salt, iterations: 600000 },
                material, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
        } finally { bytes.fill(0); }
    }
    function aad(head) {
        return encoder.encode(JSON.stringify(['notes-offline-v1', base, head.scope, head.generation, head.version]));
    }
    async function seal(head, entries, secret) {
        const bytes = encoder.encode(JSON.stringify(entries));
        try {
            if (bytes.byteLength + 16 > limit) throw error('quota', 'Достигнут предел локального хранилища');
            const iv = random(12);
            const ciphertext = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: aad(head), tagLength: 128 }, secret, bytes);
            return { ...head, iv, ciphertext };
        } finally { bytes.fill(0); }
    }
    async function unseal(head, secret) {
        if (!head?.scope || !(head.salt instanceof Uint8Array) || head.salt.length !== 16
            || !(head.iv instanceof Uint8Array) || head.iv.length !== 12 || !(head.ciphertext instanceof ArrayBuffer)
            || head.ciphertext.byteLength > limit || head.ciphertext.byteLength < 16)
            throw error('corrupt', 'Локальное хранилище повреждено');
        let bytes;
        try {
            bytes = new Uint8Array(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: head.iv, additionalData: aad(head), tagLength: 128 }, secret, head.ciphertext));
            const entries = JSON.parse(decoder.decode(bytes));
            if (!Array.isArray(entries) || entries.length > 50) throw error('corrupt', 'Некорректные локальные записи');
            return entries.map(item => normalize(item.kind, item.uid, item.snapshot));
        } catch (_) {
            throw error('decrypt', 'Неверная парольная фраза или повреждённое хранилище');
        } finally { bytes?.fill(0); }
    }
    function normalize(kind, uid, snapshot) {
        const valid = ['tasks','notes'].includes(kind) && hex(uid, 32);
        if (!valid || !snapshot || typeof snapshot !== 'object' || Array.isArray(snapshot)) throw error('record', 'Недопустимая локальная запись');
        const fields = kind === 'tasks' ? ['version','title','description','priority','due_date','status'] : ['revision','notename','content'];
        if (Object.keys(snapshot).length !== fields.length || fields.some(field => !Object.hasOwn(snapshot, field)))
            throw error('record', 'Недопустимые поля локальной записи');
        const text = value => typeof value === 'string';
        if (kind === 'tasks') {
            if (!Number.isSafeInteger(snapshot.version) || snapshot.version < 1 || !text(snapshot.title)
                || !(snapshot.description === null || text(snapshot.description))
                || !(snapshot.due_date === null || text(snapshot.due_date))
                || !['pending','studying','in_progress','review','completed'].includes(snapshot.status)
                || !['low','medium','high','urgent'].includes(snapshot.priority)) throw error('record', 'Некорректная личная задача');
        } else if (!hex(snapshot.revision, 64) || !text(snapshot.notename) || !text(snapshot.content)) {
            throw error('record', 'Некорректная текстовая заметка');
        }
        return { kind, uid, snapshot: Object.fromEntries(fields.map(field => [field, snapshot[field]])) };
    }
    async function enable(passphrase) {
        lock();
        const marker = epoch;
        const initial = await readHead();
        checkEpoch(marker);
        const verified = await session(initial);
        checkEpoch(marker);
        if (verified.previous?.scope) throw error('exists', 'Разблокируйте существующее хранилище');
        const head = { scope: verified.scope, generation: token(), version: 1, salt: random(16) };
        const secret = await derive(passphrase, head.salt);
        const encrypted = await seal(head, [], secret);
        await replaceHead(verified.previous, encrypted, marker);
        checkEpoch(marker);
        arm(verified); key = secret; scope = head.scope; generation = head.generation; notify('unlocked');
    }
    async function unlock(passphrase) {
        lock();
        const marker = epoch, head = await readHead();
        if (!head?.scope) throw error('empty', 'Локальное хранилище не включено');
        checkEpoch(marker);
        const verified = await session(head);
        checkEpoch(marker);
        const secret = await derive(passphrase, head.salt);
        await unseal(head, secret);
        if (!sameHead(head, await readHead())) throw error('changed', 'Хранилище изменилось в другой вкладке');
        checkEpoch(marker);
        arm(verified); key = secret; scope = head.scope; generation = head.generation; notify('unlocked');
    }
    async function withEntries(action, write) {
        const current = live();
        const head = await readHead();
        checkEpoch(current.epoch);
        if (head?.scope !== current.scope || head.generation !== current.generation) {
            lock(); throw error('locked', 'Локальное хранилище изменилось');
        }
        const entries = await unseal(head, current.key);
        checkEpoch(current.epoch); live();
        const result = action(entries);
        if (write) {
            const encrypted = await seal({ ...head, version: head.version + 1 }, entries, current.key);
            live();
            await replaceHead(head, encrypted, current.epoch);
        } else if (!sameHead(head, await readHead())) {
            throw error('changed', 'Хранилище изменилось в другой вкладке');
        }
        checkEpoch(current.epoch); live();
        return result;
    }
    function put(kind, uid, snapshot) {
        const entry = normalize(kind, uid, snapshot);
        return withEntries(entries => {
            const index = entries.findIndex(item => item.kind === kind && item.uid === uid);
            if (index >= 0) entries[index] = entry;
            else {
                if (entries.length >= 50) throw error('quota', 'Достигнут предел числа локальных записей');
                entries.push(entry);
            }
        }, true);
    }
    function get(kind, uid) {
        return withEntries(entries => entries.find(item => item.kind === kind && item.uid === uid)?.snapshot ?? null, false);
    }
    function remove(kind, uid) {
        return withEntries(entries => {
            const index = entries.findIndex(item => item.kind === kind && item.uid === uid);
            if (index >= 0) entries.splice(index, 1);
        }, true);
    }
    async function clear() { lock(); await purge(await readHead()); }
    async function verifySession() {
        const head = await readHead();
        if (!head?.scope) { if (key) lock(); return false; }
        try { await session(head); return true; }
        catch (cause) {
            lock();
            if (cause.code === 'session') return false;
            throw cause;
        }
    }
    async function status() {
        const head = await readHead();
        let unlocked = false;
        try { const current = live(); unlocked = head?.generation === current.generation && head?.scope === current.scope; }
        catch (_) { /* Хранилище заблокировано. */ }
        if (!unlocked && key) lock();
        return { enabled: Boolean(head?.scope), unlocked };
    }

    wspace.offlineVault = Object.freeze({ enable, unlock, lock, put, get, remove, clear, status, verifySession });
    if (!supported()) return;
    if (typeof BroadcastChannel === 'function') {
        channel = new BroadcastChannel(name);
        channel.onmessage = event => {
            if (event.data?.generation === generation || !generation) lock();
        };
    }
    global.addEventListener('storage', event => { if (event.key === signalKey) lock(); });
    global.addEventListener('pagehide', lock);
    global.addEventListener('online', () => { void verifySession().catch(() => notify('verification_failed')); });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            if (key) { try { live(); } catch (_) { /* Срок закончился. */ } }
            if (navigator.onLine !== false) void verifySession().catch(() => notify('verification_failed'));
        }
    });
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('.navbar__logout-form')) return;
        event.preventDefault();
        if (logoutPending) return;
        logoutPending = true; lock();
        void (async () => {
            try {
                const head = await Promise.race([readHead(), new Promise((_, reject) => global.setTimeout(
                    () => reject(error('storage', 'Истекло время очистки')), 3000))]);
                if (head?.scope && !global.confirm('При выходе локальные копии будут удалены. Продолжить?')) {
                    logoutPending = false; return;
                }
                await Promise.race([purge(head, true), new Promise((_, reject) => global.setTimeout(
                    () => reject(error('storage', 'Истекло время очистки')), 3000))]);
            } catch (_) {
                global.alert('Не удалось очистить локальное хранилище. Оно заблокировано; очистка будет повторена после выхода.');
            }
            HTMLFormElement.prototype.submit.call(form);
        })();
    }, true);
    // В том числе на странице входа: подтверждённая потеря сеанса очищает старую область.
    if (navigator.onLine !== false) void verifySession().catch(() => notify('verification_failed'));
})(window);
