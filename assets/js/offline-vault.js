/* Локальный зашифрованный репозиторий, очередь и синхронизация К10.2–К10.6. */
(function bootstrapOfflineVault(global) {
    'use strict';
    const wspace = global.wspace = global.wspace || {};
    const base = (document.currentScript?.dataset.offlineBase || '').replace(/\/+$/, '');
    const name = 'notes-offline-v1:' + base;
    const store = 'vault', recordKey = 'head';
    const limit = 10 * 1024 * 1024, lifetime = 60 * 60 * 1000;
    const encoder = new TextEncoder(), decoder = new TextDecoder('utf-8', { fatal: true });
    const hex = (value, length) => typeof value === 'string' && value.length === length && !/[^a-f0-9]/.test(value);
    const error = (code, message) => Object.assign(new Error(message), { code });
    let database, key = null, scope = null, generation = null, deadline = 0, monotonic = 0;
    let timer, epoch = 0, channel = null, logoutPending = false;
    const requests = new Set(), cleanup = new Map();
    const supported = () => global.isSecureContext && global.crypto?.subtle && global.indexedDB;
    const random = length => global.crypto.getRandomValues(new Uint8Array(length));
    const token = () => Array.from(random(16), byte => byte.toString(16).padStart(2, '0')).join('');

    function notify(state) {
        global.dispatchEvent(new CustomEvent('notes:offline-vault', { detail: { state } }));
    }
    function lock() {
        epoch++;
        for (const request of requests) request.abort();
        requests.clear();
        key = scope = generation = null;
        deadline = monotonic = 0;
        global.clearTimeout(timer);
        notify('locked');
    }
    function live() {
        if (!key || cleanupReason(generation) || Date.now() >= deadline || performance.now() >= monotonic) {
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
            tx.onabort = tx.onerror = () => {
                const cause = failure || tx.error || error('storage', 'Ошибка локального хранения');
                reject(cause.name === 'QuotaExceededError' ? error('quota', 'Достигнут предел локального хранилища') : cause);
            };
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
    const cleanupKey = value => signalKey + ':cleanup:' + value;
    function cleanupReason(value) {
        if (!value) return null;
        try { return cleanup.get(value) || localStorage.getItem(cleanupKey(value)); }
        catch (_) { return cleanup.get(value) || null; }
    }
    function markCleanup(previous, reason) {
        if (!previous?.generation) return;
        reason = cleanupReason(previous.generation) === 'session' ? 'session' : reason;
        cleanup.set(previous.generation, reason);
        // Только случайное поколение и тип очистки, без UID/содержимого.
        try { localStorage.setItem(cleanupKey(previous.generation), reason); } catch (_) { /* Проверка допуска при открытии обязательна. */ }
    }
    function forgetCleanup(previous) {
        if (!previous?.generation) return;
        cleanup.delete(previous.generation);
        try { localStorage.removeItem(cleanupKey(previous.generation)); } catch (_) { /* Поколение уже заменено. */ }
    }
    function broadcast(previous, all = false) {
        channel?.postMessage({ generation: previous?.generation ?? null, cleanup: cleanupReason(previous?.generation), all });
        // Сигнал для браузеров без BroadcastChannel, без данных аккаунта.
        try { localStorage.setItem(signalKey, token()); localStorage.removeItem(signalKey); } catch (_) { /* Хранилище отключено. */ }
    }
    async function purge(previous, block = false) {
        lock();
        const next = { generation: token(), version: 0, blockedScope: block ? (previous?.scope || previous?.blockedScope || null) : null };
        // Отзыв побеждает параллельную запись той же области, но не удаляет новую область.
        let target = previous;
        broadcast(previous, block);
        try {
            await transaction(await open(), 'readwrite', (current, object) => {
                // Отзыв сеанса действует и после конкурентной ротации ключа той же области.
                if (!(sameHead(previous, current) || (previous?.scope && current?.scope === previous.scope
                    && (block || current.generation === previous.generation))))
                    throw error('changed', 'Хранилище изменилось в другой вкладке');
                target = current;
                object.put(next, recordKey);
            });
        } catch (cause) {
            markCleanup(target, block ? 'session' : 'clear');
            broadcast(target, block);
            notify('cleanup_required');
            throw cause;
        }
        forgetCleanup(previous);
        forgetCleanup(target);
        broadcast(target, block);
        notify('cleared');
    }
    async function recoverCleanup(head) {
        const reason = cleanupReason(head?.generation);
        if (!head?.scope || !reason) return false;
        // Не можем доказать, какие старые данные допустимы после сорванной очистки.
        // Восстановление уничтожает карантин целиком; событие не раскрывает данные.
        notify('cleanup_required');
        await purge(head, reason === 'session');
        return true;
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
        } catch (cause) {
            if (controller.signal.aborted) {
                throw error('session_timeout', 'Сервер не подтвердил сессию вовремя. Повторите попытку.');
            }
            throw error('session_transport', 'Не удалось подтвердить сессию. Проверьте подключение к сети.');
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
    async function seal(head, data, secret) {
        const bytes = encoder.encode(JSON.stringify(data));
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
            const data = JSON.parse(decoder.decode(bytes));
            // К10.2 сохранял только массив снимков; миграция при первой записи.
            const entries = Array.isArray(data) ? data : data?.entries;
            const commands = Array.isArray(data) ? [] : data?.commands;
            if (!Array.isArray(entries) || entries.length > 50 || !Array.isArray(commands) || commands.length > 100)
                throw error('corrupt', 'Некорректные локальные записи или команды');
            const snapshots = entries.map(item => normalize(item.kind, item.uid, item.snapshot));
            return { entries: snapshots, commands: normalizeQueue(snapshots, commands) };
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
    const sameValue = (left, right) => JSON.stringify(left) === JSON.stringify(right);
    const versionField = kind => kind === 'tasks' ? 'version' : 'revision';
    const commandVersionField = kind => kind === 'tasks' ? 'expected_version' : 'revision';
    const matchesEntity = (command, kind, uid) => command.module === kind && command.uid === uid;
    function newCommandId() { return 'offline:' + token(); }
    function normalizeCommand(value) {
        const kind = value?.module, type = kind === 'tasks' ? 'task' : 'note';
        const version = commandVersionField(kind);
        const valid = value && typeof value === 'object' && !Array.isArray(value)
            && ['tasks', 'notes'].includes(kind) && value.schema_version === 1 && value.entity_type === type
            && hex(value.uid, 32) && typeof value.command_id === 'string'
            && value.command_id.length >= 8 && value.command_id.length <= 96
            && /^[A-Za-z0-9]/.test(value.command_id) && !/[^A-Za-z0-9._:-]/.test(value.command_id)
            && (kind === 'tasks' ? Number.isSafeInteger(value[version]) && value[version] > 0 : hex(value[version], 64));
        const keys = ['schema_version', 'module', 'entity_type', 'uid', 'command_id', version, 'changes'];
        if (!valid || Object.keys(value).length !== keys.length || keys.some(field => !Object.hasOwn(value, field)))
            throw error('command', 'Недопустимая локальная команда');
        const changes = value.changes;
        const fields = kind === 'tasks' ? ['title', 'description', 'priority', 'due_date', 'status'] : ['notename', 'content'];
        if (!changes || typeof changes !== 'object' || Array.isArray(changes) || !Object.keys(changes).length
            || Object.keys(changes).some(field => !fields.includes(field))) throw error('command', 'Недопустимые поля команды');
        const patch = Object.fromEntries(fields.filter(field => Object.hasOwn(changes, field)).map(field => [field, changes[field]]));
        if (Object.values(patch).some(value => value !== null && typeof value !== 'string'))
            throw error('command', 'Некорректное значение поля команды');
        if (kind === 'tasks') {
            if (Object.hasOwn(patch, 'title')) {
                if (typeof patch.title !== 'string' || !patch.title.trim() || Array.from(patch.title).length > 255)
                    throw error('command', 'Некорректное название задачи');
                patch.title = patch.title.trim();
            }
            if (Object.hasOwn(patch, 'description') && patch.description !== null
                && (typeof patch.description !== 'string' || Array.from(patch.description).length > 10000))
                throw error('command', 'Некорректное описание задачи');
            if (Object.hasOwn(patch, 'due_date') && patch.due_date !== null
                && (typeof patch.due_date !== 'string' || patch.due_date.length !== 19
                    || !/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(patch.due_date)))
                throw error('command', 'Некорректный срок задачи');
        }
        return { schema_version: 1, module: kind, entity_type: type, uid: value.uid,
            command_id: value.command_id, [version]: value[version], changes: patch };
    }
    function normalizeQueue(entries, commands) {
        const ids = new Set(), latest = new Map();
        const result = commands.map(item => {
            const command = normalizeCommand(item?.command);
            const kind = command.module, uid = command.uid, entity = kind + ':' + uid;
            const base = normalize(kind, uid, item.base).snapshot;
            const local = normalize(kind, uid, item.local).snapshot;
            const previous = latest.get(entity);
            const expected = normalize(kind, uid, { ...(previous?.local ?? base), ...command.changes }).snapshot;
            if (ids.has(command.command_id) || !['pending','sending','conflict','invalid_command'].includes(item.state)
                || (previous && item.state !== 'pending')
                || base[versionField(kind)] !== command[commandVersionField(kind)]
                || (previous && !sameValue(previous.base, base)) || !sameValue(expected, local))
                throw error('corrupt', 'Некорректная локальная очередь');
            ids.add(command.command_id);
            const record = { command, base, local, state: item.state };
            if (item.state === 'conflict' || (item.state === 'invalid_command' && item.current)) record.current = normalize(kind, uid, item.current).snapshot;
            latest.set(entity, record);
            return record;
        });
        for (const { command, local } of latest.values()) {
            const snapshot = entries.find(item => item.kind === command.module && item.uid === command.uid)?.snapshot;
            if (!sameValue(snapshot, local)) throw error('corrupt', 'Снимок не соответствует локальной очереди');
        }
        return result;
    }
    async function enable(passphrase) {
        lock();
        const marker = epoch;
        const initial = await readHead();
        if (await recoverCleanup(initial)) throw error('cleanup_required', 'Карантин локального хранилища очищен');
        checkEpoch(marker);
        const verified = await session(initial);
        checkEpoch(marker);
        if (verified.previous?.scope) throw error('exists', 'Разблокируйте существующее хранилище');
        const head = { scope: verified.scope, generation: token(), version: 1, salt: random(16) };
        const secret = await derive(passphrase, head.salt);
        const encrypted = await seal(head, { entries: [], commands: [] }, secret);
        await replaceHead(verified.previous, encrypted, marker);
        checkEpoch(marker);
        arm(verified); key = secret; scope = head.scope; generation = head.generation; notify('unlocked');
    }
    async function confirmUnlockSession(head, marker) {
        try { return await session(head); }
        catch (cause) {
            // Повторяем только чтение после краткого обрыва, не отказ в авторизации.
            if (!['session_timeout', 'session_transport'].includes(cause.code) || navigator.onLine === false) {
                throw cause;
            }
            await new Promise(resolve => global.setTimeout(resolve, 250));
            checkEpoch(marker);
            if (navigator.onLine === false) throw cause;
            return session(head);
        }
    }
    async function unlock(passphrase) {
        lock();
        const marker = epoch, head = await readHead();
        if (!head?.scope) throw error('empty', 'Локальное хранилище не включено');
        if (await recoverCleanup(head)) throw error('cleanup_required', 'Карантин локального хранилища очищен');
        checkEpoch(marker);
        const verified = await confirmUnlockSession(head, marker);
        checkEpoch(marker);
        const secret = await derive(passphrase, head.salt);
        const data = await unseal(head, secret);
        await checkSelected(marker, head, data, secret);
        checkEpoch(marker);
        if (cleanupReason(head.generation)) throw error('cleanup_required', 'Требуется очистка локального хранилища');
        arm(verified); key = secret; scope = head.scope; generation = head.generation; notify('unlocked');
    }
    async function withEntries(action, write) {
        const current = live();
        const head = await readHead();
        checkEpoch(current.epoch);
        if (head?.scope !== current.scope || head.generation !== current.generation) {
            lock(); throw error('locked', 'Локальное хранилище изменилось');
        }
        const data = await unseal(head, current.key);
        checkEpoch(current.epoch); live();
        const result = action(data.entries, data.commands);
        const changed = typeof write === 'function' ? write(result) : write;
        if (changed) {
            const encrypted = await seal({ ...head, version: head.version + 1 }, data, current.key);
            live();
            await replaceHead(head, encrypted, current.epoch);
        } else if (!sameHead(head, await readHead())) {
            throw error('changed', 'Хранилище изменилось в другой вкладке');
        }
        checkEpoch(current.epoch); live();
        if (changed) {
            channel?.postMessage({ generation: current.generation, changed: true });
            notify('changed');
        }
        return result;
    }
    function put(kind, uid, snapshot) {
        const entry = normalize(kind, uid, snapshot);
        return withEntries((entries, commands) => {
            if (commands.some(item => matchesEntity(item.command, kind, uid)))
                throw error('pending', 'Есть неподтверждённые локальные команды');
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
        return withEntries((entries, commands) => {
            if (commands.some(item => matchesEntity(item.command, kind, uid)))
                throw error('pending', 'Есть неподтверждённые локальные команды');
            const index = entries.findIndex(item => item.kind === kind && item.uid === uid);
            if (index >= 0) entries.splice(index, 1);
        }, true);
    }
    async function enqueue(input, expectedSnapshot = null) {
        const command = normalizeCommand(input);
        const kind = command.module, uid = command.uid, marker = live().epoch;
        for (let attempt = 0; ; attempt++) {
            checkEpoch(marker);
            try {
                const result = await withEntries((entries, commands) => {
                    const existing = commands.find(item => item.command.command_id === command.command_id);
                    if (existing) {
                        if (!sameValue(existing.command, command)) throw error('duplicate', 'command_id уже использован для другой команды');
                        return { record: existing, created: false };
                    }
                    const entry = entries.find(item => item.kind === kind && item.uid === uid);
                    if (!entry) throw error('record', 'Запись не выбрана для автономного редактирования');
                    if (expectedSnapshot && !sameValue(entry.snapshot, normalize(kind, uid, expectedSnapshot).snapshot))
                        throw error('changed', 'Локальная копия изменилась. Откройте её заново.');
                    const first = commands.find(item => matchesEntity(item.command, kind, uid));
                    if (first && first.state !== 'pending')
                        throw error('pending', 'Сначала необходимо получить результат отправленной команды или разрешить конфликт');
                    const base = first?.base ?? entry.snapshot;
                    if (base[versionField(kind)] !== command[commandVersionField(kind)])
                        throw error('version', 'Исходная версия записи изменилась');
                    if (commands.length >= 100) throw error('quota', 'Достигнут предел числа локальных команд');
                    const local = normalize(kind, uid, { ...entry.snapshot, ...command.changes }).snapshot;
                    const record = { command, base, local, state: 'pending' };
                    commands.push(record);
                    entry.snapshot = local;
                    return { record, created: true };
                }, result => result.created);
                return result.record;
            } catch (cause) {
                // Повторить только конкурентное изменение в той же разблокированной области.
                if (cause.code !== 'changed' || attempt >= 1) throw cause;
            }
        }
    }
    function listCommands() { return withEntries((entries, commands) => commands, false); }
    function inspect() {
        return withEntries((entries, commands) => ({ entries, commands }), false);
    }

    const groupFor = (commands, kind, uid) => commands.filter(item => matchesEntity(item.command, kind, uid));
    const findEntry = (entries, kind, uid) => entries.find(item => item.kind === kind && item.uid === uid);
    function removeGroup(commands, kind, uid) {
        for (let i = commands.length - 1; i >= 0; i--) {
            if (matchesEntity(commands[i].command, kind, uid)) commands.splice(i, 1);
        }
    }
    function aggregate(group) {
        // До первого отправления объединяем правки. Исходная версия и первый
        // идентификатор неизменны, исходные команды остаются в шифртексте.
        return normalizeCommand({ ...group[0].command, changes: Object.assign({}, ...group.map(item => item.command.changes)) });
    }
    async function retryWrite(marker, action, write = true) {
        for (let attempt = 0; ; attempt++) {
            checkEpoch(marker); live();
            try { return await withEntries(action, write); }
            catch (cause) { if (cause.code !== 'changed' || attempt >= 1) throw cause; }
        }
    }
    async function sender(action) {
        const marker = live().epoch;
        // Не имитируем межвкладочный mutex через localStorage: без Web Locks
        // отправка недоступна, зашифрованные команды остаются на устройстве.
        if (!navigator.locks?.request) throw error('unavailable', 'Браузер не поддерживает безопасную координацию синхронизации');
        return navigator.locks.request(name + ':sync', { mode: 'exclusive', ifAvailable: true }, async held => {
            if (!held) throw error('busy', 'Синхронизация выполняется в другой вкладке');
            checkEpoch(marker); live();
            if (!await verifySession()) throw error('session', 'Требуется активная сессия');
            checkEpoch(marker); live();
            return action(marker);
        });
    }
    async function offlineRequest(marker, kind, uid, command = null, opening = null) {
        if (!['tasks', 'notes'].includes(kind) || !hex(uid, 32)) throw error('record', 'Недопустимая локальная запись');
        checkEpoch(marker);
        const active = opening || live();
        const headers = { Accept: 'application/json', 'X-Offline-Scope': active.scope };
        const options = { method: command ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin',
            redirect: 'error', headers };
        if (command) {
            const csrf = wspace.security?.getCSRFToken();
            if (!csrf) throw error('csrf', 'Обновите страницу для получения защитного токена');
            headers['X-CSRF-Token'] = csrf;
            headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(command);
        }
        const controller = new AbortController();
        const timeout = global.setTimeout(() => controller.abort(), 10000);
        let response, body;
        requests.add(controller);
        try {
            response = await global.fetch(base + '/api/offline/' + kind + '/' + uid, { ...options, signal: controller.signal });
            if (response.status !== 401 && response.status !== 429 && response.status < 500) {
                try { body = await response.json(); }
                catch (cause) { if (![403,404].includes(response.status)) throw cause; }
            }
        } catch (_) {
            checkEpoch(marker);
            throw error('network', 'Не удалось получить подтверждённый ответ сервера');
        } finally { requests.delete(controller); global.clearTimeout(timeout); }
        checkEpoch(marker);
        if (!opening) live();
        if (response.status === 401) {
            const head = await readHead();
            if (head?.scope === active.scope) await purge(head, true);
            else lock();
            throw error('session', 'Сессия автономного хранилища изменилась');
        }
        if ([403, 404].includes(response.status) && body?.code === 'offline_unavailable')
            throw error('denied', 'Запись недоступна для автономного редактирования');
        if ([403, 404].includes(response.status)) {
            // Отсутствие маршрута/непонятный отказ не подтверждает удаление объекта.
            lock(); broadcast(active);
            throw error('route_unavailable', 'Не удалось проверить доступ к автономной записи');
        }
        if (response.status === 429) throw error('rate_limited', 'Сервер ограничил частоту запросов');
        if (response.status >= 500) throw error('network', 'Сервер временно недоступен');
        if (response.status === 422 && command && body?.code === 'invalid_command')
            throw error('invalid_command', 'Сервер отклонил параметры команды');
        const conflict = response.status === 409 && command && body?.success === false && body.code === 'version_conflict';
        const applied = response.ok && body?.success === true && (!command || body.code === 'applied');
        if ((!conflict && !applied) || body?.scope !== active.scope) throw error('network', 'Некорректный ответ синхронизации');
        const current = normalize(kind, uid, body.current).snapshot;
        if (command && applied) {
            const valid = kind === 'tasks'
                ? Number.isSafeInteger(body.applied_version) && body.applied_version > command.expected_version
                    && current.version >= body.applied_version
                : hex(body.applied_revision, 64) && body.applied_revision !== command.revision;
            if (!valid) throw error('network', 'Некорректное подтверждение серверной версии');
        }
        return { current, conflict: Boolean(conflict) };
    }
    async function checkSelected(marker, head, data, secret) {
        let removed = false;
        try {
            // До публикации ключа после перезапуска проверяем допуск каждой записи.
            for (const {kind, uid} of [...data.entries]) {
                try { await offlineRequest(marker, kind, uid, null, head); }
                catch (cause) {
                    if (cause.code !== 'denied') throw cause;
                    removed = true;
                    data.entries.splice(data.entries.findIndex(item => item.kind === kind && item.uid === uid), 1);
                    removeGroup(data.commands, kind, uid);
                }
            }
            if (removed) {
                broadcast(head);
                const encrypted = await seal({ ...head, version: head.version + 1 }, data, secret);
                await replaceHead(head, encrypted, marker);
                broadcast(head);
                notify('access_revoked');
                return encrypted;
            } else if (!sameHead(head, await readHead())) {
                throw error('changed', 'Хранилище изменилось в другой вкладке');
            }
            return head;
        } catch (cause) {
            if (removed) {
                markCleanup(head, 'record');
                broadcast(head);
                notify('cleanup_required');
            }
            lock();
            throw cause;
        }
    }
    async function rotateKey(passphrase) {
        return sender(async marker => {
            const active = live(), head = await readHead();
            if (head?.generation !== active.generation || head.scope !== active.scope)
                throw error('changed', 'Хранилище изменилось в другой вкладке');
            const data = await unseal(head, active.key);
            const current = await checkSelected(marker, head, data, active.key);
            checkEpoch(marker); live();
            // CAS только по проверенному снимку, не захватываем непроверенные параллельные изменения.
            const next = { scope: active.scope, generation: token(), version: 1, salt: random(16) };
            const secret = await derive(passphrase, next.salt);
            const encrypted = await seal(next, data, secret);
            await replaceHead(current, encrypted, marker);
            checkEpoch(marker); live();
            key = secret; generation = next.generation;
            broadcast(current);
            notify('key_rotated');
        });
    }
    async function sendWithRetry(marker, kind, uid, command) {
        try { return await offlineRequest(marker, kind, uid, command); }
        catch (cause) {
            if (cause.code !== 'network') throw cause;
            // Единственный повтор с тем же payload и идентификатором.
            await new Promise(resolve => global.setTimeout(resolve, 250));
            return offlineRequest(marker, kind, uid, command);
        }
    }
    async function dropDenied(marker, kind, uid) {
        const previous = live();
        broadcast(previous);
        try {
            await retryWrite(marker, (entries, commands) => {
                removeGroup(commands, kind, uid);
                const index = entries.findIndex(item => item.kind === kind && item.uid === uid);
                if (index >= 0) entries.splice(index, 1);
            });
        } catch (cause) {
            markCleanup(previous, 'record');
            lock(); broadcast(previous);
            notify('cleanup_required');
            throw cause;
        }
        broadcast(previous);
        notify('access_revoked');
    }
    async function select(kind, uid) {
        return sender(async marker => {
            try {
                const { current } = await offlineRequest(marker, kind, uid);
                await retryWrite(marker, (entries, commands) => {
                    if (groupFor(commands, kind, uid).length) throw error('pending', 'Есть неподтверждённые локальные команды');
                    const existing = findEntry(entries, kind, uid);
                    if (existing) existing.snapshot = current;
                    else {
                        if (entries.length >= 50) throw error('quota', 'Достигнут предел числа локальных записей');
                        entries.push({ kind, uid, snapshot: current });
                    }
                });
                return current;
            } catch (cause) {
                if (cause.code === 'denied') await dropDenied(marker, kind, uid);
                throw cause;
            }
        });
    }
    async function prepareSend(marker, kind, uid) {
        return retryWrite(marker, (entries, commands) => {
            const entry = findEntry(entries, kind, uid);
            if (!entry) return { state: 'missing', write: false };
            const group = groupFor(commands, kind, uid), first = group[0];
            if (!first) return { state: 'refresh', snapshot: entry.snapshot, write: false };
            if (['conflict','invalid_command'].includes(first.state)) return { state: first.state, id: first.command.command_id, write: false };
            const write = first.state === 'pending';
            first.state = 'sending';
            return { state: 'sending', command: aggregate(group), write };
        }, result => result.write);
    }
    async function syncOne(marker, kind, uid) {
        const prepared = await prepareSend(marker, kind, uid);
        if (prepared.state === 'missing') return 'missing';
        try {
            const result = prepared.state === 'sending'
                ? await sendWithRetry(marker, kind, uid, prepared.command)
                : await offlineRequest(marker, kind, uid);
            return retryWrite(marker, (entries, commands) => {
                const entry = findEntry(entries, kind, uid), group = groupFor(commands, kind, uid), first = group[0];
                if (!entry) return 'missing';
                if (prepared.state === 'refresh') {
                    // Правка из другой вкладки за время чтения имеет приоритет.
                    if (first || !sameValue(entry.snapshot, prepared.snapshot)) return 'pending';
                    entry.snapshot = result.current;
                    return 'refreshed';
                }
                if (['conflict','invalid_command'].includes(prepared.state)) {
                    if (first?.state !== prepared.state || first.command.command_id !== prepared.id) return 'pending';
                    first.current = result.current;
                    return prepared.state;
                }
                if (first?.state !== 'sending' || !sameValue(aggregate(group), prepared.command))
                    throw error('changed', 'Локальная отправка изменилась');
                if (result.conflict) {
                    first.state = 'conflict'; first.current = result.current;
                    return 'conflict';
                }
                // Подтверждение и актуальный серверный снимок фиксируются атомарно.
                // При повторе сервер возвращает текущий, а не исторический снимок квитанции.
                entry.snapshot = result.current;
                removeGroup(commands, kind, uid);
                return 'applied';
            });
        } catch (cause) {
            if (cause.code === 'invalid_command' && prepared.state === 'sending') {
                return retryWrite(marker, (entries, commands) => {
                    const group = groupFor(commands, kind, uid), first = group[0];
                    if (first?.state !== 'sending' || !sameValue(aggregate(group), prepared.command))
                        throw error('changed', 'Локальная отправка изменилась');
                    first.state = 'invalid_command';
                    return 'invalid_command';
                });
            }
            if (cause.code !== 'denied') throw cause;
            await dropDenied(marker, kind, uid);
            return 'unavailable';
        }
    }
    async function sync() {
        return sender(async marker => {
            const selected = await retryWrite(marker, entries => entries.map(({kind, uid}) => ({kind, uid})), false);
            const results = [];
            for (const {kind, uid} of selected) {
                try { results.push({kind, uid, state: await syncOne(marker, kind, uid)}); }
                catch (cause) {
                    if (['locked','session','route_unavailable','cleanup_required'].includes(cause.code)) throw cause;
                    results.push({kind, uid, state: cause.code || 'network'});
                    if (['network','rate_limited','csrf','quota','storage'].includes(cause.code) || !cause.code) break;
                }
            }
            return results;
        });
    }
    async function resolveConflict(kind, uid, choice, changes = null) {
        if (!['server','local','merge'].includes(choice) || (choice === 'merge' && (!changes || typeof changes !== 'object' || Array.isArray(changes))))
            throw error('choice', 'Необходимо явно выбрать вариант разрешения конфликта');
        return sender(async marker => {
            const seen = await retryWrite(marker, (entries, commands) => {
                const first = groupFor(commands, kind, uid)[0];
                if (!['conflict','invalid_command'].includes(first?.state)) throw error('conflict', 'Локальный конфликт или отклонённая команда не найдены');
                return first;
            }, false);
            let fresh;
            try { fresh = (await offlineRequest(marker, kind, uid)).current; }
            catch (cause) {
                if (cause.code === 'denied') await dropDenied(marker, kind, uid);
                throw cause;
            }
            const result = await retryWrite(marker, (entries, commands) => {
                const group = groupFor(commands, kind, uid), first = group[0], entry = findEntry(entries, kind, uid);
                if (!entry || first?.state !== seen.state || first.command.command_id !== seen.command.command_id
                    || !sameValue(first.current, seen.current)) throw error('changed', 'Конфликт изменился');
                if (!sameValue(fresh, seen.current)) {
                    first.current = fresh;
                    return { state: 'changed' };
                }
                const local = group[group.length - 1].local;
                const patch = choice === 'server' ? {} : choice === 'merge' ? changes
                    : Object.fromEntries(Object.keys(local).filter(field => field !== versionField(kind)
                        && local[field] !== fresh[field]).map(field => [field, local[field]]));
                let record = null;
                if (Object.keys(patch).length) {
                    const command = normalizeCommand({ schema_version: 1, module: kind, entity_type: kind === 'tasks' ? 'task' : 'note',
                        uid, command_id: newCommandId(), [commandVersionField(kind)]: fresh[versionField(kind)], changes: patch });
                    const snapshot = normalize(kind, uid, { ...fresh, ...command.changes }).snapshot;
                    record = { command, base: fresh, local: snapshot, state: 'pending' };
                }
                removeGroup(commands, kind, uid);
                entry.snapshot = record?.local ?? fresh;
                if (record) commands.push(record);
                return { state: record ? 'pending' : 'resolved', record };
            });
            if (result.state === 'changed') throw error('conflict_changed', 'Серверная версия изменилась, сравните её заново');
            return result;
        });
    }
    async function clear() { lock(); await purge(await readHead()); }
    async function verifySession() {
        const marker = epoch, wasUnlocked = Boolean(key);
        const head = await readHead();
        if (!head?.scope) { if (key && marker === epoch) lock(); return false; }
        if (await recoverCleanup(head)) return false;
        try { await session(head); return true; }
        catch (cause) {
            // Подтверждённый отказ сессии важен даже после новой разблокировки.
            if (cause.code === 'session') { lock(); return false; }
            // Сетевой сбой фоновой проверки относится только к тому открытому
            // состоянию, из которого она началась, и не разрешает синхронизацию.
            if (['session_timeout', 'session_transport', 'network'].includes(cause.code)
                && (!wasUnlocked || marker !== epoch)) return false;
            lock();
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

    wspace.offlineVault = Object.freeze({ enable, unlock, lock, put, get, remove, newCommandId, enqueue, listCommands, inspect, select, sync, resolveConflict, rotateKey, clear, status, verifySession });
    if (!supported()) return;
    if (typeof BroadcastChannel === 'function') {
        channel = new BroadcastChannel(name);
        channel.onmessage = event => {
            if (event.data?.changed === true) {
                if (event.data.generation === generation) notify('changed');
                return;
            }
            if (hex(event.data?.generation, 32) && ['session','record','clear'].includes(event.data?.cleanup))
                markCleanup(event.data, event.data.cleanup);
            if (event.data?.all === true || event.data?.generation === generation || !generation) lock();
        };
    }
    global.addEventListener('storage', event => { if (event.key === signalKey) lock(); });
    global.addEventListener('pagehide', lock);
    global.addEventListener('online', () => {
        if (!key) { void verifySession().catch(() => notify('verification_failed')); return; }
        void sync().then(() => notify('sync_finished')).catch(cause => {
            if (cause.code !== 'busy') notify('sync_failed');
        });
    });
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
                if (head?.scope && !global.confirm('При выходе локальные копии и неотправленные правки будут удалены. Продолжить?')) {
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
