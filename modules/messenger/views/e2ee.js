{literal}
window.wspace.page.register('modules/messenger/views/e2ee.js', (pageScope) => {
(() => {
    'use strict';

    pageScope.onInit(() => {
        const app = window.wspace?.messenger;
        const root = document.getElementById('messenger-app');
        const panel = document.getElementById('messenger-e2ee-panel');
        const toggle = document.getElementById('chat-e2ee-button');
        if (!app || !root || !panel || !toggle) return;

        const ui = {
            status: document.getElementById('messenger-e2ee-status'),
            setup: document.getElementById('messenger-e2ee-setup'),
            info: document.getElementById('messenger-e2ee-info'),
            passphrase: document.getElementById('messenger-e2ee-passphrase'),
            activate: document.getElementById('messenger-e2ee-activate'),
            keys: document.getElementById('messenger-e2ee-keys'),
            keysState: document.getElementById('messenger-e2ee-keys-state'),
            refresh: document.getElementById('messenger-e2ee-refresh-devices'),
            devices: document.getElementById('messenger-e2ee-device-list'),
            own: document.getElementById('messenger-e2ee-own-device'),
            ownCode: document.getElementById('messenger-e2ee-own-code'),
            ownId: document.getElementById('messenger-e2ee-own-id'),
            messages: document.getElementById('messenger-e2ee-messages'),
            input: document.getElementById('messenger-e2ee-input'),
            file: document.getElementById('messenger-e2ee-file'),
            fileButton: document.getElementById('messenger-e2ee-file-button'),
            send: document.getElementById('messenger-e2ee-send'),
            archivePassword: document.getElementById('messenger-e2ee-archive-password'),
            archiveRepeat: document.getElementById('messenger-e2ee-archive-repeat'),
            archiveFile: document.getElementById('messenger-e2ee-archive-file'),
            archiveSave: document.getElementById('messenger-e2ee-archive-save'),
            archiveRestore: document.getElementById('messenger-e2ee-archive-restore')
        };
        const path = (resource) => typeof window.wspace?.path === 'function'
            ? window.wspace.path(resource) : resource;
        const clientModule = (name) => path('/messenger/e2ee/client/' + name);
        const state = {
            active: false, pending: false, loading: false, sdk: null,
            machine: null, transport: null, trust: null, conversation: null,
            pairing: null, archiveApi: null,
            session: null, lease: null, disposed: false,
            currentDevice: '', cursor: new Map(), rendered: new Set(), database: null, devicesConfirmed: false,
            generation: 0, refreshing: null, unavailable: new Map(), replayUntil: 0, replayPending: false
        };

        const status = (message, error = false) => {
            ui.status.textContent = message;
            ui.status.classList.toggle('messenger-e2ee-status--error', error);
            ui.status.classList.toggle('messenger-e2ee-status--ok', !error && !!state.conversation);
        };

        const setReady = (ready) => {
            const allow = ready && !state.disposed && !state.pending && state.active
                && app.currentDialog?.encryption_mode === 'e2ee';
            ui.input.disabled = !allow;
            ui.send.disabled = !allow;
            ui.file.disabled = !allow;
            ui.fileButton.disabled = !allow;
        };

        const setBusy = (busy) => {
            state.pending = busy;
            ui.activate.disabled = busy || state.disposed;
            ui.refresh.disabled = busy || state.disposed;
            const archiveAvailable = !busy && Boolean(state.machine) && !state.disposed;
            ui.archiveSave.disabled = !archiveAvailable;
            ui.archiveRestore.disabled = !archiveAvailable;
            ui.archiveFile.disabled = !archiveAvailable;
            setReady(Boolean(state.conversation));
        };

        function togglePanel(visible) {
            state.active = Boolean(!state.disposed && visible && app.currentDialog?.uid
                && app.currentDialog?.encryption_mode === 'e2ee');
            state.generation += 1;
            panel.hidden = !state.active;
            root.dataset.e2eeActive = String(state.active);
            toggle.setAttribute('aria-pressed', String(state.active));
            toggle.title = state.active ? 'Защищённый диалог — обычная отправка здесь запрещена'
                : 'Создать отдельный защищённый диалог';
            // При закрытии/смене диалога не оставляем открытый текст в DOM.
            ui.messages.replaceChildren();
            ui.input.value = '';
            ui.file.value = '';
            state.rendered.clear();
                state.unavailable.clear();
                state.replayUntil = 0;
                state.replayPending = false;
            if (state.active) {
                state.devicesConfirmed = false;
                ui.keysState.textContent = 'Требуется сверка';
                ui.keys.dataset.verification = 'required';
                ui.keys.open = true;
                // После повторного открытия перечитываем всю историю,
                // иначе ранее сохранённый курсор скрывает сообщения.
                state.cursor.delete(app.currentDialog.uid);
                status(state.conversation
                    ? 'Отдельная зашифрованная история. Проверяйте ключи при каждом изменении участников.'
                    : 'Настройте ключи устройства. Никакое сообщение не будет отправлено открытым текстом.');
                if (state.conversation) {
                    void refreshDevices().catch(() => status('Не удалось проверить устройства. Обновите ключи.', true));
                    void refreshMessages();
                }
            }
            setReady(Boolean(state.conversation));
        }

        function deviceIdentifier(userUid) {
            const storageKey = 'notes:e2ee:device:v1:' + userUid;
            let id = localStorage.getItem(storageKey);
            if (!id) {
                if (!crypto?.randomUUID) throw new Error('Нужен безопасный генератор устройства');
                id = 'device_' + crypto.randomUUID().replaceAll('-', '');
                localStorage.setItem(storageKey, id);
            }
            if (!/^[A-Za-z0-9_-]{8,64}$/.test(id)) {
                throw new Error('Сохранённый идентификатор устройства повреждён');
            }
            return id;
        }

        const engineUnavailable = 'Криптодвижок недоступен. Отправка заблокирована.';

        async function loadEngine() {
            if (state.sdk) return;
            if (!window.isSecureContext || !window.indexedDB || !window.crypto?.subtle) {
                throw new Error('Защищённый режим требует HTTPS и доступного хранилища ключей.');
            }
            // Все модули загружаются только с сервера Notes: никаких внешних CDN.
            // Версия в пути исключает смешивание модулей разных поставок в браузере.
            const http = await import(clientModule('matrix-http-transport.mjs'))
                .catch((cause) => { throw new Error(engineUnavailable, { cause }); });
            const modules = await Promise.all([
                import(path('/messenger/e2ee/sdk/' + http.SDK_VERSION + '/index.mjs')),
                import(clientModule('matrix-device-bootstrap.mjs')),
                import(clientModule('matrix-device-session.mjs')),
                import(clientModule('matrix-device-pairing.mjs')),
                import(clientModule('matrix-room-key-archive.mjs')),
                import(clientModule('matrix-device-trust.mjs')),
                import(clientModule('matrix-conversation.mjs'))
            ]).catch((cause) => { throw new Error(engineUnavailable, { cause }); });
            const [sdk, bootstrap, sessions, pairing, archiveApi, trust, conversations] = modules;
            if (!sdk.OlmMachine?.initialize) throw new Error('Локальный криптодвижок не установлен.');
            state.sdk = sdk;
            state.bootstrap = bootstrap;
            state.session = sessions;
            state.pairing = pairing;
            state.archiveApi = archiveApi;
            state.http = http;
            state.trustApi = trust;
            state.conversations = conversations;
        }

        async function initialize() {
            if (state.disposed || state.loading || state.conversation) return;
            const userUid = app.userUid;
            const passphrase = String(ui.passphrase.value);
            if (passphrase.length < 16) {
                status('Введите отдельную парольную фразу не короче 16 символов.', true);
                return;
            }
            state.loading = true;
            setBusy(true);
            status('Загружается локальный криптографический движок…');
            let opened = null;
            let db = null;
            try {
                await loadEngine();
                const deviceId = deviceIdentifier(userUid);
                const lease = await state.session.acquireDeviceSession(userUid, deviceId);
                if (state.disposed) {
                    lease.release();
                    throw new Error('Страница защищённой переписки закрыта');
                }
                state.lease = lease;
                opened = await state.bootstrap.openClientMachine(
                    state.sdk, userUid, deviceId, passphrase
                );
                if (state.disposed) {
                    throw new Error('Страница защищённой переписки закрыта');
                }
                const transport = state.http.createMessengerE2eeTransport({
                    messengerPath: path('/messenger'),
                    getCsrfToken: () => window.wspace?.security?.getCSRFToken?.() || ''
                });
                const database = state.trustApi.openTrustDatabase(userUid);
                db = await database;
                const trust = state.trustApi.createLocalDeviceTrust(db);
                const identityKeys = opened.machine.identityKeys;
                if (!identityKeys?.ed25519?.toBase64 || !identityKeys?.curve25519?.toBase64) {
                    throw new Error('Криптодвижок не раскрыл публичные ключи своего устройства');
                }
                const ownSigning = identityKeys.ed25519.toBase64();
                const ownAgreement = identityKeys.curve25519.toBase64();
                const ownCode = await state.pairing.deviceComparisonCode({
                    userUid, deviceId, signingKey: ownSigning, agreementKey: ownAgreement
                });
                await state.bootstrap.publishInitialKeys(
                    opened.machine, userUid, deviceId,
                    (route, body) => {
                        if (route === '/e2ee/devices') {
                            return transport.registerDevice(body.device_id, body.identity);
                        }
                        if (route === '/e2ee/prekeys') {
                            return transport.publishPrekeys(body.device_id, body.keys);
                        }
                        throw new Error('Криптодвижок запросил неизвестную операцию');
                    }
                );

                // Собственный ключ получен непосредственно от локальной OlmMachine.
                // Подтверждать его через серверный список устройств не требуется.
                await trust.pin(userUid, deviceId, ownSigning, () => true);
                if (state.disposed) throw new Error('Сеанс защищённой переписки завершён');
                ui.ownCode.textContent = ownCode;
                ui.ownId.textContent = 'Идентификатор: ' + deviceId;
                ui.own.hidden = false;
                state.machine = opened.machine;
                state.currentDevice = deviceId;
                state.transport = transport;
                state.database = db;
                state.trust = trust;
                state.conversation = state.conversations.createE2eeConversation({
                    sdk: state.sdk, machine: state.machine, transport, trust,
                    userUid, deviceId
                });
                ui.setup.hidden = true;
                ui.info.open = false;
                ui.keys.hidden = false;
                ui.keys.open = true;
                status('Загружается список устройств участников…');
                await refreshDevices();
                if (!state.disposed && state.active) {
                    status(state.devicesConfirmed ? 'Устройство подготовлено. Ключи сверены локально.'
                        : 'Устройство подготовлено. Требуется сверка ключей участников.');
                }
            } catch (error) {
                // Не оставляем заблокированное устройство при ошибке инициализации.
                // Отпускаем межвкладочную блокировку только после закрытия машины.
                if (!state.conversation) {
                    let closed = true;
                    try {
                        await opened?.machine?.close?.();
                    } catch (_) {
                        // Не выдаём блокировку второму окну, если закрытие
                        // криптодвижка завершилось ошибкой.
                        closed = false;
                    }
                    db?.close?.();
                    if (closed) state.lease?.release();
                    state.lease = null;
                }
                if (!state.disposed) {
                    status(error?.message || engineUnavailable, true);
                }
            } finally {
                // Парольная фраза не хранится в DOM после попытки открытия.
                ui.passphrase.value = '';
                state.loading = false;
                setBusy(false);
                if (state.disposed) {
                    // Если навигация закрыла страницу во время инициализации,
                    // освобождаем устройство только после завершения открытия.
                    let closed = true;
                    try {
                        await state.machine?.close?.();
                    } catch (_) {
                        closed = false;
                    }
                    state.database?.close?.();
                    if (closed) state.lease?.release();
                    state.lease = null;
                    state.machine = null;
                    return;
                }
                if (state.conversation && state.active) void refreshMessages();
            }
        }

        async function confirmPairing(row, typed) {
            if (!state.active || !state.conversation || state.disposed) {
                throw new Error('Защищённый диалог уже закрыт');
            }
            const dialogUid = app.currentDialog?.uid;
            const generation = state.generation;
            const live = await state.transport.participants(dialogUid);
            if (dialogUid !== app.currentDialog?.uid || generation !== state.generation) {
                throw new Error('Диалог изменился во время сверки устройства');
            }
            if (!Array.isArray(live?.members) || !live.members.includes(row.uid)) {
                throw new Error('Устройство больше не принадлежит участникам диалога');
            }
            await state.pairing.confirmIndependentDevice({
                userUid: row.uid, device: row.device, input: typed,
                fetchDevices: uid => state.transport.getDevices(uid),
                localTrust: state.trust
            });
            await refreshDevices();
            status(state.devicesConfirmed ? 'Ключи участников сверены локально.'
                : 'Ключ устройства подтверждён. Сверьте остальные устройства.');
        }

        async function submitPairing(row, entry, verify, submit) {
            verify.disabled = true;
            submit.disabled = true;
            const typed = entry.value;
            entry.value = '';
            try {
                await confirmPairing(row, typed);
            } catch (error) {
                status(error?.message || 'Код сравнения не подтверждён', true);
            } finally {
                verify.disabled = false;
                submit.disabled = false;
            }
        }

        function createPairingControls(row) {
            const verify = document.createElement('button');
            verify.type = 'button';
            verify.className = 'messenger-secondary-button';
            verify.textContent = 'Сверить код другого устройства';

            const form = document.createElement('form');
            form.className = 'messenger-e2ee-pairing-form';
            form.hidden = true;

            const label = document.createElement('label');
            label.textContent = 'Введите код с экрана второго устройства: '
                + row.device.device_id;
            const entry = document.createElement('input');
            entry.type = 'text';
            entry.autocomplete = 'off';
            entry.spellcheck = false;
            entry.maxLength = 48;
            entry.placeholder = 'XXXX XXXX XXXX XXXX XXXX XXXX XXXX XXXX';
            label.append(entry);

            const submit = document.createElement('button');
            submit.type = 'submit';
            submit.className = 'messenger-secondary-button';
            submit.textContent = 'Проверить совпадение ключей';
            form.append(label, submit);

            verify.addEventListener('click', () => {
                form.hidden = !form.hidden;
                if (!form.hidden) entry.focus();
            });
            form.addEventListener('submit', event => {
                event.preventDefault();
                void submitPairing(row, entry, verify, submit);
            });
            return { verify, form };
        }

        /**
         * Отзыв управляет всеми защищёнными комнатами владельца, а не только
         * текущим диалогом. Для исключения случайного отзыва нужен явный
         * выбор конкретного идентификатора устройства.
         */
        async function revokeOwnDevice(row, button) {
            if (state.pending || state.disposed || !state.active
                || row.uid !== app.userUid
                || row.device.device_id === state.currentDevice) return;
            const dialogUid = app.currentDialog?.uid;
            const generation = state.generation;
            if (!window.confirm(
                'Отозвать E2EE-устройство ' + row.device.device_id + '?\n\n'
                + 'Оно перестанет получать новые ключи и отправлять шифротекст. '
                + 'Во ВСЕХ ваших защищённых диалогах потребуется новая эпоха ключей. '
                + 'Все другие веб-сеансы аккаунта станут недействительными. '
                + 'Ранее известную устройству историю отозвать невозможно. Продолжить?'
            )) return;
            button.disabled = true;
            setBusy(true);
            try {
                // Не доверяем ранее показанному списку: проверяем, что
                // устройство всё ещё имеет ту же публичную идентичность.
                const live = (await state.transport.getDevices(app.userUid))?.devices;
                if (!Array.isArray(live) || !live.some(device =>
                    device.device_id === row.device.device_id
                    && device.signing_key === row.device.signing_key
                )) {
                    throw new Error('Устройство уже отсутствует или его идентичность изменилась');
                }
                const result = await state.transport.revokeDevice(row.device.device_id);
                if (result?.revoked !== true
                    || result?.other_sessions_revoked !== true
                    || !Number.isSafeInteger(result.rooms_affected)
                    || result.rooms_affected < 0) {
                    throw new Error('Сервер не подтвердил полный отзыв устройства');
                }
                if (state.disposed || generation !== state.generation
                    || dialogUid !== app.currentDialog?.uid) return;
                status('Устройство отозвано. Изменено защищённых диалогов: '
                    + result.rooms_affected
                    + '. Остальные веб-сеансы закрыты; текущий сохранён. '
                    + 'Следующее сообщение потребует нового комнатного ключа.');
                // Отзыв уже завершён на сервере. Ошибка перерисовки не
                // должна изображать успешный отзыв как неудачный.
                try {
                    await refreshDevices();
                } catch (_) {
                    status('Отзыв выполнен, но список устройств пока не обновлён.', true);
                }
            } catch (error) {
                status(error?.message || 'Не удалось подтвердить отзыв устройства', true);
            } finally {
                setBusy(false);
                button.disabled = false;
            }
        }

        async function refreshDevices() {
            if (!state.conversation || !app.currentDialog?.uid || !state.active) return;
            const generation = state.generation;
            ui.keysState.textContent = 'Проверяем устройства…';
            const deviceRows = [];
            let users = [];
            try {
                const participants = await state.transport.participants(app.currentDialog.uid);
                users = Array.isArray(participants?.members) ? participants.members : [];
                for (const uid of users) {
                    const response = await state.transport.getDevices(uid);
                    for (const device of response?.devices || []) {
                        if (!device.signing_key || !device.device_id) continue;
                        const fingerprint = await state.trust.fingerprint(device.signing_key);
                        const confirmed = await state.trust.isTrusted(uid, device.device_id, device.signing_key);
                        deviceRows.push({ uid, device, fingerprint, confirmed });
                    }
                }
            } catch (error) {
                if (generation === state.generation && state.active) {
                    state.devicesConfirmed = false;
                    ui.keysState.textContent = 'Не удалось проверить';
                    ui.keys.dataset.verification = 'required';
                    ui.keys.open = true;
                }
                throw error;
            }
            if (generation !== state.generation || !state.active) return;
            // Это только состояние представления по уже проверенным данным.
            // Требования к отправке и фактическая проверка ключей не меняются.
            const allConfirmed = users.length > 0 && users.every(uid => deviceRows.some(row => row.uid === uid))
                && deviceRows.every(row => row.confirmed);
            const wasConfirmed = state.devicesConfirmed;
            state.devicesConfirmed = allConfirmed;
            ui.keysState.textContent = allConfirmed ? 'Сверено локально' : 'Требуется сверка';
            ui.keys.dataset.verification = allConfirmed ? 'confirmed' : 'required';
            if (!allConfirmed) ui.keys.open = true;
            else if (!wasConfirmed) {
                // Сверку завершили: освобождаем место сообщениям, не теряем
                // клавиатурный фокус и оставляем раскрытие доступным.
                const hadFocus = ui.keys.contains(document.activeElement);
                ui.keys.open = false;
                if (hadFocus) ui.keys.querySelector('summary')?.focus();
            }
            ui.devices.replaceChildren();
            if (deviceRows.length === 0) {
                const empty = document.createElement('p');
                empty.textContent = 'Участники ещё не зарегистрировали устройства. Защищённая отправка недоступна.';
                ui.devices.append(empty);
            }
            for (const row of deviceRows) {
                const item = document.createElement('div');
                item.className = 'messenger-e2ee-device';
                const data = document.createElement('div');
                const title = document.createElement('strong');
                title.textContent = (row.uid === app.userUid ? 'Моё устройство' : row.uid)
                    + ' · ' + row.device.device_id;
                const code = document.createElement('code');
                code.textContent = row.fingerprint;
                const info = document.createElement('p');
                info.textContent = row.confirmed ? 'Отпечаток подтверждён локально'
                    : 'Не подтверждено — сверьте отпечаток вне этого чата';
                data.append(title, code, info);
                item.append(data);
                if (!row.confirmed) {
                    const controls = createPairingControls(row);
                    item.append(controls.verify, controls.form);
                }
                if (row.uid === app.userUid
                    && row.device.device_id !== state.currentDevice) {
                    const revoke = document.createElement('button');
                    revoke.type = 'button';
                    revoke.className = 'messenger-secondary-button messenger-e2ee-revoke';
                    revoke.textContent = 'Отозвать устройство';
                    revoke.title = 'Заблокировать устройство во всех защищённых диалогах';
                    revoke.addEventListener('click', () =>
                        void revokeOwnDevice(row, revoke)
                    );
                    item.append(revoke);
                }
                ui.devices.append(item);
            }
        }

        function appendMessage(message, replace = null) {
            const item = document.createElement('article');
            item.className = 'messenger-e2ee-message';
            item.dataset.own = String(message.sender_uid === app.userUid);
            item.dataset.restored = String(message.restored === true);
            const header = document.createElement('strong');
            header.textContent = message.type === 'unavailable' ? 'Недоступное сообщение' : (message.sender_uid === app.userUid ? 'Вы' : 'Участник')
                + (message.restored
                    ? ' · из архива, подлинность не подтверждена'
                    : ' · шифрование');
            const body = document.createElement('span');
            body.textContent = message.type === 'unavailable' ? 'На этом устройстве нет ключа истории.' : message.type === 'file' ? 'Зашифрованный файл: '
                + message.attachment.name : message.text;
            item.append(header, body);
            if (message.type === 'file' && message.attachment) {
                const download = document.createElement('button');
                download.type = 'button';
                download.className = 'messenger-secondary-button';
                download.textContent = 'Расшифровать и сохранить';
                download.addEventListener('click', () => void (async () => {
                    download.disabled = true;
                    try {
                        const bytes = await state.conversation.receiveFile(
                            app.currentDialog.uid, message.attachment
                        );
                        const url = URL.createObjectURL(new Blob([bytes], {
                            type: 'application/octet-stream'
                        }));
                        const link = document.createElement('a');
                        link.href = url;
                        link.download = message.attachment.name;
                        link.click();
                        pageScope.setTimeout(() => URL.revokeObjectURL(url), 30000);
                    } catch (error) {
                        status(error?.message || 'Не удалось расшифровать файл', true);
                    } finally {
                        download.disabled = false;
                    }
                })());
                item.append(download);
            }
            if (replace) replace.replaceWith(item);
            else ui.messages.append(item);
            return item;
        }

        async function refreshMessages() {
            if (!state.active || !state.conversation || state.pending || !app.currentDialog?.uid
                || state.refreshing === state.generation) return;
            const dialogUid = app.currentDialog.uid;
            const generation = state.generation;
            state.refreshing = generation;
            try {
                const cursor = state.cursor.get(dialogUid) || 0;
                const result = await state.conversation.receive(dialogUid, cursor);
                if (!state.active || generation !== state.generation
                    || app.currentDialog?.uid !== dialogUid) return;
                // Новые ключи могут открыть ранее недоступные записи. Перечитываем
                // только после получения ключевых пакетов, а не при каждом опросе.
                if (result.new_keys > 0 && state.unavailable.size) state.replayPending = true;
                for (const message of result.messages || []) {
                    const key = dialogUid + ':' + message.id;
                    if (state.rendered.has(key)) {
                        const previous = state.unavailable.get(message.id);
                        if (previous && message.type !== 'unavailable') {
                            appendMessage(message, previous);
                            state.unavailable.delete(message.id);
                        }
                        continue;
                    }
                    state.rendered.add(key);
                    const item = appendMessage(message);
                    if (message.type === 'unavailable') state.unavailable.set(message.id, item);
                }
                let next = result.next_cursor || cursor;
                // Не прерываем уже начатую перепроверку при поступлении новых
                // ключей. На следующем круге учитываем их одним повтором.
                if (state.replayUntil && (next >= state.replayUntil || !result.messages?.length)) {
                    next = Math.max(next, state.replayUntil);
                    state.replayUntil = 0;
                }
                if (!state.replayUntil && state.replayPending) {
                    state.replayPending = false;
                    if (state.unavailable.size) {
                        const first = state.unavailable.keys().next().value;
                        if (first <= next) {
                            state.replayUntil = next;
                            next = first - 1;
                        }
                    }
                }
                state.cursor.set(dialogUid, next);
                if (result.messages?.length) ui.messages.scrollTop = ui.messages.scrollHeight;
            } catch (error) {
                status(error?.message || 'Не удалось расшифровать входящие сообщения', true);
            } finally {
                if (state.refreshing === generation) state.refreshing = null;
            }
        }

        async function sendMessage() {
            if (!state.active || !state.conversation || !app.currentDialog?.uid || state.pending) return;
            const dialogUid = app.currentDialog.uid;
            const text = String(ui.input.value).trim();
            if (!text) return;
            setBusy(true);
            status('Проверка доверия и шифрование сообщения…');
            try {
                await state.conversation.send(dialogUid, text);
                if (ui.input.value.trim() === text) ui.input.value = '';
                status('Шифротекст сохранён сервером. Ключ остался на устройстве.');
            } catch (error) {
                status(error?.message || 'Защищённая отправка отклонена', true);
            } finally {
                setBusy(false);
                if (state.conversation && state.active) void refreshMessages();
            }
        }

        async function sendFile() {
            const file = ui.file.files?.[0];
            ui.file.value = '';
            if (!file || !state.active || !state.conversation || !app.currentDialog?.uid || state.pending) return;
            if (file.size < 1 || file.size > 10 * 1024 * 1024) {
                status('Размер файла должен быть от 1 байта до 10 МиБ.', true);
                return;
            }
            setBusy(true);
            status('Файл шифруется на вашем устройстве…');
            try {
                await state.conversation.sendFile(
                    app.currentDialog.uid, new Uint8Array(await file.arrayBuffer()), file.name
                );
                status('Зашифрованный файл отправлен. Исходный файл серверу недоступен.');
            } catch (error) {
                status(error?.message || 'Не удалось отправить зашифрованный файл', true);
            } finally {
                setBusy(false);
                if (state.conversation && state.active) void refreshMessages();
            }
        }

        function clearArchiveSecrets() {
            ui.archivePassword.value = '';
            ui.archiveRepeat.value = '';
            ui.archiveFile.value = '';
        }

        async function saveRoomKeyArchive() {
            if (state.pending || !state.machine || state.disposed || !state.active) return;
            const passphrase = String(ui.archivePassword.value);
            if (passphrase !== ui.archiveRepeat.value) {
                status('Пароль архива и повторное подтверждение не совпадают.', true);
                return;
            }
            setBusy(true);
            status('Шифруем архив комнатных ключей только на этом устройстве…');
            try {
                const {archive,keyCount} = await state.archiveApi.createEncryptedRoomKeyArchive({
                    sdk:state.sdk,machine:state.machine,userUid:app.userUid,passphrase
                });
                const blob = new Blob([archive],{type:'application/json'});
                const url = URL.createObjectURL(blob);
                try {
                    const link = document.createElement('a');
                    link.href = url;
                    link.download = 'notes-e2ee-room-keys-'
                        + new Date().toISOString().slice(0,10) + '.json';
                    document.body.append(link);
                    link.click();
                    link.remove();
                } finally {
                    pageScope.setTimeout(() => URL.revokeObjectURL(url),30000);
                }
                status('Сохранён зашифрованный архив: '+keyCount
                    +' ключей. Держите файл и пароль отдельно.');
            } catch (error) {
                status(error?.message || 'Не удалось зашифровать ключи истории',true);
            } finally {
                clearArchiveSecrets();
                setBusy(false);
            }
        }

        async function restoreRoomKeyArchive() {
            if (state.pending || !state.machine || state.disposed || !state.active) return;
            const file = ui.archiveFile.files?.[0];
            if (!file || file.size < 1 || file.size > 12 * 1024 * 1024) {
                status('Выберите архив Notes размером не более 12 МиБ.',true);
                return;
            }
            const passphrase = String(ui.archivePassword.value);
            const dialogUid = app.currentDialog?.uid;
            const generation = state.generation;
            setBusy(true);
            status('Восстанавливаем старые комнатные ключи локально…');
            try {
                const archive = await file.text();
                const result = await state.archiveApi.restoreEncryptedRoomKeyArchive({
                    sdk:state.sdk,machine:state.machine,userUid:app.userUid,
                    archive,passphrase
                });
                await state.trust.recordRestoredRoomKeys(result.sessions);
                if (state.disposed || !state.active || state.generation !== generation
                    || app.currentDialog?.uid !== dialogUid) return;
                state.generation += 1;
                state.cursor.delete(dialogUid);
                state.rendered.clear();
                state.unavailable.clear();
                state.replayUntil = 0;
                state.replayPending = false;
                ui.messages.replaceChildren();
                status('Обработано '+result.totalCount+' комнатных ключей, новых: '
                    +result.importedCount+'. Восстановленные сообщения отмечены как '
                    +'неподтверждённые. Повторно читаем историю.');
            } catch (error) {
                status(error?.message || 'Не удалось восстановить ключи истории',true);
                return;
            } finally {
                clearArchiveSecrets();
                setBusy(false);
            }
            void refreshMessages();
        }

        async function startEncryptedDialog() {
            if (state.disposed) return;
            const selected = app.currentDialog;
            if (!selected || selected.encryption_mode === 'e2ee') {
                togglePanel(true);
                return;
            }
            if (selected.type !== 'group' && (selected.type !== 'private' || !selected.partner?.uid)) {
                window.alert('Выберите личный или групповой диалог для создания защищённой копии.');
                return;
            }
            if (!window.confirm(
                (selected.type === 'group'
                    ? 'Создать отдельную защищённую группу с нынешним составом?\n\n'
                    : 'Создать отдельный защищённый диалог?\n\n')
                + 'Обычная история останется в старом чате. Для отправки в новой группе '
                + 'потребуется подтверждение ключей всех устройств участников. Продолжить?'
            )) return;
            toggle.disabled = true;
            try {
                // Диалог нельзя сделать обычным после создания. Поэтому сначала
                // убеждаемся, что клиент способен реально запустить локальный WASM,
                // иначе останется недоступная защищённая беседа.
                await loadEngine();
                await state.sdk.initAsync();
                const http = state.http;
                const transport = state.transport || http.createMessengerE2eeTransport({
                    messengerPath: path('/messenger'),
                    getCsrfToken: () => window.wspace?.security?.getCSRFToken?.() || ''
                });
                const result = selected.type === 'group'
                    ? await transport.createEncryptedGroup(selected.uid)
                    : await transport.createEncryptedDialog(selected.partner.uid);
                const dialogUid = result?.dialog?.uid;
                if (typeof dialogUid !== 'string' || !dialogUid) {
                    throw new Error('Сервер не создал защищённый диалог');
                }
                app.pendingOpenUid = dialogUid;
                app.sendEvent('MessangerSocket:get_dialogs', {});
            } catch (error) {
                window.alert(error?.message || 'Не удалось открыть защищённый диалог');
            } finally {
                toggle.disabled = state.disposed;
            }
        }

        const originalCloseDialog = app.closeCurrentDialog?.bind(app);
        if (originalCloseDialog) {
            app.closeCurrentDialog = (...args) => {
                togglePanel(false);
                return originalCloseDialog(...args);
            };
        }
        const originalOpenDialog = app.openDialog.bind(app);
        app.openDialog = (uid) => {
            togglePanel(false);
            originalOpenDialog(uid);
            if (app.currentDialog?.encryption_mode === 'e2ee') {
                togglePanel(true);
            }
        };
        toggle.addEventListener('click', () => {
            if (app.currentDialog?.encryption_mode === 'e2ee') {
                togglePanel(true);
                return;
            }
            void startEncryptedDialog();
        });
        ui.archiveSave.addEventListener('click', () => void saveRoomKeyArchive());
        ui.archiveRestore.addEventListener('click', () => void restoreRoomKeyArchive());
        ui.activate.addEventListener('click', () => void initialize());
        ui.refresh.addEventListener('click', () => void refreshDevices().catch(
            (error) => status(error?.message || 'Не удалось получить устройства', true)
        ));
        ui.send.addEventListener('click', () => void sendMessage());
        ui.input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                void sendMessage();
            }
        });
        ui.fileButton.addEventListener('click', () => {
            if (!ui.fileButton.disabled && !ui.file.disabled) ui.file.click();
        });
        ui.file.addEventListener('change', () => void sendFile());

        // Даже если старый обработчик загрузок активен, никакие файлы из
        // защищённой вкладки не должны попадать в обычный серверный Messenger.
        for (const name of ['drop', 'paste']) {
            app.el.chatActive.addEventListener(name, (event) => {
                if (!state.active) return;
                if (name === 'paste' && event.target === ui.input
                    && !(event.clipboardData?.files?.length)) return;
                event.preventDefault();
                event.stopImmediatePropagation();
                status('Используйте отдельное поле или кнопку шифрования файла.');
            }, true);
        }
        const legacyFileInput = document.getElementById('message-file-input');
        legacyFileInput?.addEventListener('change', (event) => {
            if (!state.active) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            legacyFileInput.value = '';
            status('Обычная загрузка заблокирована в защищённой вкладке.', true);
        }, true);

        pageScope.setInterval(() => {
            if (state.active && state.conversation && !state.pending) void refreshMessages();
        }, 7000);
        function disposeDevice() {
            if (state.disposed) return;
            state.disposed = true;
            togglePanel(false);
            ui.passphrase.value = '';
            clearArchiveSecrets();
            setBusy(false);
            toggle.disabled = true;
            // Инициализация сама закроет только что открытое устройство в
            // finally; преждевременный unlock вызовет гонку между вкладками.
            if (state.loading) return;
            const machine = state.machine;
            const lease = state.lease;
            state.machine = null;
            state.lease = null;
            // Закрываем хранилище Matrix ДО освобождения блокировки, чтобы
            // следующая вкладка никогда не увидела двух активных писателей.
            void Promise.resolve().then(() => machine?.close?.())
                .then(() => {
                    state.database?.close?.();
                    lease?.release();
                })
                .catch(() => {
                    // Если закрытие Matrix не завершилось, оставляем
                    // эксклюзивную блокировку до уничтожения вкладки.
                    state.database?.close?.();
                });
        }
        pageScope.listen(document, 'wspace:messenger-session-unavailable', disposeDevice);
        pageScope.onDispose(disposeDevice);
        pageScope.listen(window, 'pagehide', disposeDevice);
        setReady(false);
        if (app.currentDialog?.encryption_mode === 'e2ee') togglePanel(true);
    });
})();
});
{/literal}
