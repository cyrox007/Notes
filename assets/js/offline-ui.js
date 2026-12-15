/* Представление автономных копий. Хранилище и предметные правила остаются в offlineVault. */
(function bootstrapOfflineUI() {
    'use strict';
    const wspace = window.wspace;
    const vault = wspace?.offlineVault;
    const panel = document.getElementById('workspaceOffline');
    if (!vault || !panel) return;
    const find = selector => panel.querySelector(selector);
    const status = find('[data-offline-status]'), message = find('[data-offline-message]');
    const keyForm = find('[data-offline-key-form]'), keyHint = find('[data-offline-key-hint]');
    const keySubmit = find('[data-offline-key-submit]'), keyInput = keyForm.elements.namedItem('passphrase');
    const actions = find('[data-offline-actions]'), clear = find('[data-offline-clear]');
    const records = find('[data-offline-records]'), editor = find('[data-offline-editor]');
    const labels = {
        pending: 'Ожидает отправки', sending: 'Результат отправки не подтверждён',
        conflict: 'Конфликт', invalid_command: 'Сервер отклонил правку',
        saved: 'Снимок подтверждён сервером', refreshed: 'Обновлено с сервера',
        applied: 'Подтверждено сервером', unavailable: 'Доступ отозван',
        network: 'Нет подтверждения сервера', quota: 'Хранилище переполнено',
        storage: 'Ошибка хранилища', rate_limited: 'Сервер ограничил запросы',
        busy: 'Синхронизация уже выполняется', changed: 'Локальные данные изменились',
        csrf: 'Обновите страницу для получения защитного токена', route_unavailable: 'Не удалось проверить доступ',
        missing: 'Локальная копия отсутствует'
    };
    const fields = {
        tasks: { title: 'Название', description: 'Описание', priority: 'Приоритет', due_date: 'Срок', status: 'Статус' },
        notes: { notename: 'Название', content: 'Текст' }
    };
    const choices = {
        priority: { low: 'Низкий', medium: 'Средний', high: 'Высокий', urgent: 'Срочный' },
        status: { pending: 'Запланировано', studying: 'Изучение', in_progress: 'В работе', review: 'Проверка', completed: 'Завершено' }
    };
    let target = null, editing = null, dirty = false, busy = false, rotating = false, renderId = 0, privacyEpoch = 0, commandCount = 0;
    let state = { enabled: false, unlocked: false }, returningFocus = null;
    const permitted = () => !window.wspaceRuntime?.licenseReadOnly;
    const element = (tag, text, className) => {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        if (className) node.className = className;
        return node;
    };
    const button = (text, fn, primary = false) => {
        const node = element('button', text, primary ? 'btn-primary' : 'btn-secondary');
        node.type = 'button'; node.addEventListener('click', fn); return node;
    };
    const same = (left, right) => JSON.stringify(left) === JSON.stringify(right);
    const group = (commands, kind, uid) => commands.filter(item => item.command.module === kind && item.command.uid === uid);
    const versionField = kind => kind === 'tasks' ? 'version' : 'revision';
    const localDate = value => value ? String(value).replace(' ', 'T').slice(0, 16) : '';
    function project(kind, snapshot) {
        const result = {};
        for (const field of Object.keys(fields[kind] || {})) {
            const value = snapshot[field];
            result[field] = field === 'due_date' ? localDate(value) : field === 'description' ? value || '' : value;
        }
        return result;
    }
    function diff(kind, baseline, next) {
        const before = project(kind, baseline), after = project(kind, next), changes = {};
        for (const field of Object.keys(fields[kind])) {
            if (before[field] === after[field]) continue;
            const value = after[field];
            changes[field] = field === 'due_date' ? (value ? value.replace('T', ' ') + ':00' : null)
                : field === 'description' ? value || null : value;
        }
        return changes;
    }
    function command(kind, uid, version, changes) {
        return { schema_version: 1, module: kind, entity_type: kind === 'tasks' ? 'task' : 'note',
            uid, command_id: vault.newCommandId(), [kind === 'tasks' ? 'expected_version' : 'revision']: version, changes };
    }
    function assertWritable() {
        if (!permitted()) throw new Error('Изменения недоступны в режиме только для чтения.');
    }
    async function saveEditor(kind, uid, version, baseline, next) {
        assertWritable();
        if (!fields[kind]) throw new Error('Запись не поддерживается автономно.');
        const data = await vault.inspect();
        const entry = data.entries.find(item => item.kind === kind && item.uid === uid);
        if (!entry) throw new Error('Сначала выберите «Автономная копия» в подключённой сессии.');
        if (entry.snapshot[versionField(kind)] !== version || !same(project(kind, entry.snapshot), project(kind, baseline)))
            throw new Error('Локальная копия отличается от редактора. Откройте её в автономном хранилище.');
        const existing = group(data.commands, kind, uid);
        if (existing.length && existing[0].state !== 'pending')
            throw new Error('Сначала получите подтверждение или разрешите конфликт в автономном хранилище.');
        const patch = diff(kind, baseline, next);
        if (!Object.keys(patch).length) return { pending: existing.length > 0, snapshot: entry.snapshot };
        const saved = await vault.enqueue(command(kind, uid, version, patch), entry.snapshot);
        return { pending: true, snapshot: saved.local };
    }
    async function editorState(kind, uid, baseline) {
        const data = await vault.inspect();
        const entry = data.entries.find(item => item.kind === kind && item.uid === uid);
        if (!entry) return { state: 'missing' };
        const queued = group(data.commands, kind, uid);
        return { state: queued[0]?.state || (same(project(kind, entry.snapshot), project(kind, baseline)) ? 'saved' : 'changed'),
            version: entry.snapshot[versionField(kind)] };
    }
    wspace.offlineUI = Object.freeze({ saveEditor, editorState });
    function tell(text) { message.textContent = text; }
    function errorText(error) {
        return error?.message || 'Не удалось выполнить операцию автономного хранилища.';
    }
    function discardEditor(force = false) {
        if (dirty && !force && !window.confirm('Есть несохранённые локальные изменения. Отбросить их?')) return false;
        editing = null; dirty = false; editor.replaceChildren(); editor.hidden = true;
        return true;
    }
    function erase() {
        const hadDirty = dirty;
        ++privacyEpoch;
        discardEditor(true); records.replaceChildren(); records.hidden = true;
        keyInput.value = ''; rotating = false;
        if (hadDirty) tell('Хранилище заблокировано. Несохранённые изменения открытого локального редактора отброшены.');
    }
    function renderHeader(count) {
        const header = document.querySelector('[data-offline-open]');
        if (!header) return;
        const text = !state.enabled ? 'Автономная работа выключена' : !state.unlocked ? 'Автономное хранилище заблокировано'
            : (navigator.onLine === false ? 'Автономно' : 'Автономное хранилище открыто') + (count ? ': команд ' + count : '');
        header.title = text; header.setAttribute('aria-label', text);
        const badge = header.querySelector('[data-offline-count]');
        badge.hidden = !state.unlocked || !count;
        badge.textContent = state.unlocked && count ? String(count) : '';
    }
    function renderControls(count) {
        const connected = navigator.onLine !== false;
        status.textContent = (connected ? 'Подключение доступно. ' : 'Автономно. ') +
            (!state.enabled ? 'Хранилище выключено.' : !state.unlocked ? 'Хранилище заблокировано.' : 'Хранилище открыто. Неотправленных команд: ' + count + '.');
        keyForm.hidden = state.unlocked && !rotating;
        keyInput.disabled = busy || !connected || (!state.enabled && !permitted());
        keySubmit.disabled = keyInput.disabled;
        keySubmit.textContent = rotating ? 'Сменить фразу' : state.enabled ? 'Разблокировать' : 'Включить на этом устройстве';
        keyHint.textContent = rotating ? 'Будет создан новый локальный ключ, очередь сохранится.'
            : state.enabled ? 'Нужны подключение и свежая проверка доступа к выбранным записям.'
            : 'На устройстве будут храниться только выбранные зашифрованные копии. Удалённый отзыв доступа без сети не виден; после перезапуска нужна сеть и отдельная фраза.';
        actions.hidden = !state.unlocked;
        clear.hidden = !state.enabled;
        find('[data-offline-sync]').disabled = busy || !connected || !permitted();
        find('[data-offline-lock]').disabled = busy;
        find('[data-offline-rotate]').disabled = busy || !connected || !permitted();
        clear.disabled = busy;
        renderHeader(count);
    }
    function renderList(data) {
        records.replaceChildren(); records.hidden = false;
        if (!data.entries.length) {
            records.append(element('p', 'Нет выбранных записей. Откройте личную задачу или текстовую заметку и нажмите «Автономная копия».'));
            return;
        }
        for (const entry of data.entries) {
            const queued = group(data.commands, entry.kind, entry.uid);
            const row = element('div', undefined, 'workspace-offline__record');
            const copy = element('div');
            copy.append(element('strong', entry.snapshot.title || entry.snapshot.notename || 'Без названия'),
                element('small', (entry.kind === 'tasks' ? 'Задача' : 'Заметка') + ' · ' + labels[queued[0]?.state || 'saved']));
            const buttons = element('div', undefined, 'workspace-offline__actions');
            buttons.append(button('Открыть', () => void run(() => openEntry(entry.kind, entry.uid))));
            if (!queued.length) buttons.append(button('Удалить копию', () => void run(async () => {
                if (!window.confirm('Удалить локальную копию с этого устройства?')) return;
                if (editing?.kind === entry.kind && editing.uid === entry.uid && !discardEditor()) return;
                await vault.remove(entry.kind, entry.uid); tell('Локальная копия удалена.');
            })));
            row.append(copy, buttons); records.append(row);
        }
    }
    async function refresh(retried = false) {
        const id = ++renderId;
        try {
            const next = await vault.status();
            if (id !== renderId) return;
            let data = { entries: [], commands: [] };
            if (next.unlocked) data = await vault.inspect();
            if (id !== renderId) return;
            // Обычное обновление уже заблокированного диалога не стирает ввод фразы.
            if (state.unlocked && !next.unlocked) erase();
            state = next;
            commandCount = data.commands.length;
            if (panel.open && state.unlocked) {
                if (editing && !data.entries.some(item => item.kind === editing.kind && item.uid === editing.uid)) discardEditor(true);
                renderList(data);
            }
            renderControls(data.commands.length);
            return true;
        } catch (error) {
            if (id !== renderId) return;
            if (error?.code === 'changed') {
                if (!retried) return refresh(true);
                tell('Локальные данные обновились в другой вкладке. Повторите действие.');
                return;
            }
            erase(); state = { enabled: false, unlocked: false }; commandCount = 0;
            renderControls(0); tell(errorText(error));
        }
    }
    async function run(action) {
        if (busy) return;
        busy = true;
        ++renderId; // Отменяем незавершённое фоновое чтение перед операцией.
        renderControls(commandCount);
        panel.setAttribute('aria-busy', 'true');
        try { await action(); }
        catch (error) { tell(errorText(error)); }
        finally {
            try { await refresh(); }
            finally {
                busy = false; panel.removeAttribute('aria-busy'); renderControls(commandCount);
            }
        }
    }
    function fieldControl(kind, field, snapshot) {
        const value = snapshot[field];
        let control;
        if (choices[field]) {
            control = element('select');
            for (const [id, label] of Object.entries(choices[field])) {
                const option = element('option', label); option.value = id; control.append(option);
            }
            control.value = value;
        } else if (['content','description'].includes(field)) {
            control = element('textarea'); control.value = value || '';
            if (field === 'description') control.maxLength = 10000;
        } else {
            control = element('input');
            control.type = field === 'due_date' ? 'datetime-local' : 'text';
            control.value = field === 'due_date' ? localDate(value) : value || '';
            if (field !== 'due_date') { control.maxLength = 255; control.required = kind === 'tasks'; }
        }
        control.name = field;
        const label = element('label', fields[kind][field]); label.append(control);
        return label;
    }
    function readForm(kind, form) {
        const values = {};
        for (const field of Object.keys(fields[kind])) values[field] = form.elements.namedItem(field).value;
        return values;
    }
    function makeEditor(entry, queued) {
        const {kind, uid, snapshot} = entry;
        const first = queued[0], blocked = first && first.state !== 'pending';
        editor.replaceChildren(); editor.hidden = false;
        editing = {kind, uid}; dirty = false;
        editor.append(element('h3', kind === 'tasks' ? 'Локальная задача' : 'Локальная заметка'),
            element('p', labels[first?.state || 'saved']));
        if (first?.state === 'sending') {
            editor.append(element('p', 'Команда отправлялась, но её результат не подтверждён. Сначала синхронизируйте.'));
            return;
        }
        const form = element('form'); form.method = 'dialog';
        for (const field of Object.keys(fields[kind])) form.append(fieldControl(kind, field, snapshot));
        const values = () => readForm(kind, form);
        form.addEventListener('input', () => { dirty = !same(project(kind, values()), project(kind, snapshot)); });
        const controls = element('div', undefined, 'workspace-offline__actions');
        if (blocked) {
            if (!first.current) {
                editor.append(element('p', 'Для исправления отклонённой команды сначала получите актуальный снимок через синхронизацию.'));
                return;
            }
            const compare = element('div', undefined, 'workspace-offline__compare');
            for (const [label, value] of [['Исходная версия', first.base], ['Локальная версия', snapshot], ['Серверная версия', first.current]]) {
                const col = element('section'); col.append(element('strong', label), element('pre', Object.entries(project(kind,value)).map(([key,v]) => fields[kind][key] + ': ' + (v ?? '—')).join('\n'))); compare.append(col);
            }
            editor.append(compare, element('p', 'Выберите версию явно или отредактируйте поля ниже для объединения.'));
            const resolve = choice => run(async () => {
                assertWritable();
                if (choice !== 'merge' && !window.confirm('Применить выбранный вариант разрешения?')) return;
                const patch = choice === 'merge' ? diff(kind, first.current, values()) : null;
                let result;
                try { result = await vault.resolveConflict(kind, uid, choice, patch); }
                catch (error) {
                    if (error.code === 'conflict_changed') { discardEditor(true); await openEntry(kind, uid); }
                    throw error;
                }
                dirty = false; discardEditor(true);
                tell(result.state === 'pending' ? 'Решение сохранено локально. Ожидает отправки.' : 'Принята серверная версия.');
                await openEntry(kind, uid);
            });
            controls.append(button('Оставить серверную', () => void resolve('server')),
                button('Оставить локальную', () => void resolve('local')),
                button('Сохранить объединённую', () => { if (form.reportValidity()) void resolve('merge'); }, true));
            form.addEventListener('submit', event => { event.preventDefault(); if (form.reportValidity()) void resolve('merge'); });
        } else {
            const save = element('button', 'Сохранить локально', 'btn-primary'); save.type = 'submit'; save.disabled = !permitted();
            controls.append(save);
            form.addEventListener('submit', event => {
                event.preventDefault();
                void run(async () => {
                    assertWritable();
                    const patch = diff(kind, snapshot, values());
                    if (Object.keys(patch).length) {
                        await vault.enqueue(command(kind, uid, snapshot[versionField(kind)], patch), snapshot);
                        tell('Сохранено локально. Ожидает отправки.');
                    } else tell('Нет новых изменений.');
                    dirty = false; discardEditor(true); await openEntry(kind, uid);
                });
            });
        }
        controls.append(button('Закрыть редактор', () => discardEditor()));
        form.append(controls); editor.append(form);
    }
    async function openEntry(kind, uid) {
        if (!discardEditor()) return;
        const marker = privacyEpoch;
        const data = await vault.inspect();
        if (marker !== privacyEpoch || !panel.open) return;
        const entry = data.entries.find(item => item.kind === kind && item.uid === uid);
        if (!entry) throw new Error('Локальная копия недоступна.');
        makeEditor(entry, group(data.commands, kind, uid));
    }
    async function selectTarget() {
        if (!target || !state.unlocked) return;
        const {kind, uid} = target;
        const data = await vault.inspect();
        if (!data.entries.some(item => item.kind === kind && item.uid === uid)) {
            if (navigator.onLine === false) throw new Error('Для выбора новой записи требуется подключение.');
            assertWritable();
            await vault.select(kind, uid);
            tell('Копия сохранена на этом устройстве.');
        }
        target = null;
        await openEntry(kind, uid);
    }
    async function open(trigger, requested = null) {
        await run(async () => {
            target = requested;
            if (!panel.open) {
                returningFocus = trigger; panel.showModal();
            }
            if (await refresh()) await selectTarget();
        });
    }
    function close() {
        if (busy || !discardEditor()) return;
        target = null; rotating = false; keyInput.value = '';
        records.replaceChildren(); panel.close(); returningFocus?.focus(); returningFocus = null;
    }
    document.addEventListener('click', event => {
        if (!(event.target instanceof Element)) return;
        const trigger = event.target.closest('[data-offline-open],[data-offline-select]');
        if (!trigger) return;
        event.preventDefault();
        const requested = trigger.dataset.offlineSelect ? {kind:trigger.dataset.offlineSelect,uid:trigger.dataset.offlineUid} : null;
        void open(trigger, requested).catch(error => tell(errorText(error)));
    });
    find('[data-offline-close]').addEventListener('click', close);
    panel.addEventListener('cancel', event => { event.preventDefault(); close(); });
    keyForm.addEventListener('submit', event => {
        event.preventDefault();
        const phrase = keyInput.value; keyInput.value = '';
        void run(async () => {
            if (rotating) { assertWritable(); await vault.rotateKey(phrase); rotating = false; tell('Локальная фраза изменена. Другие вкладки заблокированы.'); }
            else if (state.enabled) { await vault.unlock(phrase); tell('Хранилище разблокировано.'); }
            else { assertWritable(); await vault.enable(phrase); tell('Автономное хранилище включено.'); }
            if (await refresh()) await selectTarget();
        });
    });
    find('[data-offline-sync]').addEventListener('click', () => void run(async () => {
        assertWritable();
        if (!discardEditor()) return;
        tell('Синхронизация…');
        const result = await vault.sync();
        const summary = new Map();
        for (const item of result) summary.set(item.state, (summary.get(item.state) || 0) + 1);
        tell(result.length ? [...summary].map(([key,count]) => (labels[key] || 'Не подтверждено') + ': ' + count).join('. ') + '.' : 'Нет выбранных записей.');
    }));
    find('[data-offline-lock]').addEventListener('click', () => { if (discardEditor()) { vault.lock(); tell('Хранилище заблокировано.'); } });
    find('[data-offline-rotate]').addEventListener('click', () => {
        if (!discardEditor()) return;
        rotating = true; renderControls(commandCount); keyInput.focus();
    });
    clear.addEventListener('click', () => void run(async () => {
        if (!window.confirm('Удалить все локальные копии и неотправленные правки с этого устройства? Данные на сервере останутся.')) return;
        discardEditor(true); await vault.clear(); tell('Локальное хранилище очищено.');
    }));
    // События во время операции не конкурируют с её явным чтением.
    // Блокировку и отзыв по-прежнему обрабатываем немедленно.
    const refreshIdle = () => { if (!busy) void refresh(); };
    window.addEventListener('notes:offline-vault', event => {
        const name = event.detail?.state;
        if (['locked','cleared','access_revoked','cleanup_required'].includes(name)) {
            ++renderId; erase(); state = {...state, unlocked:false};
            if (name === 'access_revoked') tell('Доступ к записи отозван. Её локальные данные удалены.');
            if (name === 'cleanup_required') tell('Требуется очистка карантина. Другие неотправленные правки также могут быть удалены.');
        } else if (name === 'sync_failed') tell('Синхронизация не подтверждена. Проверьте очередь.');
        else if (name === 'verification_failed') tell('Не удалось проверить сессию.');
        refreshIdle();
    });
    window.addEventListener('offline', refreshIdle);
    window.addEventListener('online', refreshIdle);
    window.addEventListener('focus', refreshIdle);
    window.addEventListener('beforeunload', event => {
        if (!dirty && !busy) return;
        event.preventDefault(); event.returnValue = '';
    });
    void refresh();
})();
