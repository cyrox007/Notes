{literal}
window.wspace.page.register('modules/messenger/views/script.js', (pageScope) => {
(() => {
    'use strict';

    class MessengerApp {
        constructor(root) {
            this.root = root;
            this.userUid = root.dataset.userUid || '';
            this.userName = root.dataset.userName || 'Вы';
            this.canUseProfile = root.dataset.canUseProfile === '1';
            this.socket = null;
            this.socketAuthorized = false;
            this.sessionUnavailable = false;
            this.transportSuspended = false;
            this.reconnectTimer = null;
            this.reconnectAttempt = 0;
            this.longPollActive = false;
            this.longPollCursor = '';
            this.longPollRevision = null;
            this.longPollActivityCursor = '';
            this.longPollAbortController = null;
            this.longPollGeneration = 0;
            this.longPollRetryTimer = null;
            this.longPollWatchdogTimer = null;
            this.longPollRetryAttempt = 0;
            this.typingTimer = null;
            this.typingSent = false;
            this.pendingOpenUid = null;
            const deepLink = new URLSearchParams(window.location.search);
            this.requestedDialogUid = String(deepLink.get('dialog') || '').trim();
            this.requestedMessageUid = String(deepLink.get('message') || '').trim();
            this.requestedMessageAttempts = 0;
            if (this.requestedDialogUid) this.pendingOpenUid = this.requestedDialogUid;

            this.dialogs = [];
            this.dialogMap = new Map();
            this.dialogFolder = 'active';
            this.dialogOffset = 0;
            this.dialogSearch = '';
            this.dialogHistory = [];
            this.dialogRequestId = 0;
            this.emptyDialogSearch = null;
            this.dialogPageMode = false;
            this.dialogNextOffset = null;
            this.dialogFolderCounts = null;
            this.dialogOpenRequest = 0;
            this.initialHistoryRequest = null;
            this.dialogSnapshotState = 'loading';
            this.dialogSnapshotTimer = null;
            this.currentDialog = null;
            this.messages = [];
            this.readCursors = new Map();
            this.replyTo = null;
            this.editing = null;
            this.composerPending = false;
            this.hasMore = false;

            this.el = {
                connection: document.getElementById('messenger-connection'),
                connectionText: document.getElementById('messenger-connection-text'),
                dialogSearch: document.getElementById('dialog-search'),
                dialogList: document.getElementById('dialog-list'),
                dialogPagination: document.getElementById('dialog-pagination'),
                dialogPrevious: document.getElementById('dialog-previous'),
                dialogNext: document.getElementById('dialog-next'),
                dialogLoading: document.getElementById('dialog-list-loading'),
                dialogEmpty: document.getElementById('dialog-list-empty'),
                dialogEmptyTitle: document.getElementById('dialog-list-empty-title'),
                dialogEmptyText: document.getElementById('dialog-list-empty-text'),
                dialogRetry: document.getElementById('dialog-list-retry'),
                newChatButton: document.getElementById('new-chat-button'),
                newChatDialog: document.getElementById('new-chat-dialog'),
                newChatName: document.getElementById('new-chat-name'),
                contactSearch: document.getElementById('contact-search'),
                contactList: document.getElementById('contact-list'),
                createChatButton: document.getElementById('create-chat-button'),
                chat: document.getElementById('messenger-chat'),
                chatEmpty: document.getElementById('chat-empty-state'),
                chatActive: document.getElementById('chat-active'),
                chatBack: document.getElementById('chat-back-button'),
                chatAvatar: document.getElementById('chat-avatar'),
                chatIdentity: document.getElementById('chat-identity'),
                chatTitle: document.getElementById('chat-title'),
                chatSubtitle: document.getElementById('chat-subtitle'),
                messageScroll: document.getElementById('message-scroll'),
                messageList: document.getElementById('message-list'),
                historyRecovery: document.getElementById('message-history-recovery'),
                historyStatus: document.getElementById('message-history-status'),
                historyRetry: document.getElementById('message-history-retry'),
                loadOlder: document.getElementById('load-older-button'),
                typingIndicator: document.getElementById('typing-indicator'),
                typingText: document.getElementById('typing-text'),
                composeContext: document.getElementById('compose-context'),
                composeContextTitle: document.getElementById('compose-context-title'),
                composeContextText: document.getElementById('compose-context-text'),
                composeContextClose: document.getElementById('compose-context-close'),
                input: document.getElementById('message-input'),
                send: document.getElementById('message-send-button')
            };
            this.contactAvatarUrls = this.readContactAvatarUrls();
        }

        init() {
            this.setupMobileChatActions();
            this.bindEvents();
            this.renderDialogSnapshotState();
            void this.loadInitialDialogs();
            this.connect();
            this.presenceTimer = pageScope.setInterval(() => {
                if (this.socketAuthorized && !this.sessionUnavailable && !this.transportSuspended) {
                    this.sendEvent('MessangerSocket:get_dialogs', {});
                }
            }, 25000);
        }

        setupMobileChatActions() {
            const host = this.root.querySelector('.messenger-chat__actions');
            if (!host || host.querySelector('.messenger-chat-actions-toggle')) return;
            const header = host.closest('.messenger-chat__header');
            const isCompact = () => header.getBoundingClientRect().width <= 680;
            let compact = isCompact();
            const toggle = document.createElement('button');
            toggle.type = 'button';toggle.className = 'messenger-icon-button messenger-chat-actions-toggle';
            toggle.textContent = '⋯';toggle.setAttribute('aria-label', 'Действия с чатом');toggle.setAttribute('aria-expanded', 'false');
            const panel = document.createElement('div');panel.className = 'messenger-chat-actions-panel';panel.id = 'messenger-chat-actions-panel';
            toggle.setAttribute('aria-controls', panel.id);
            while(host.firstChild) panel.append(host.firstChild);
            host.append(toggle,panel);
            const close = () => {host.classList.remove('is-expanded');toggle.setAttribute('aria-expanded','false');panel.inert = compact;};
            const syncCompact = () => {
                const next = isCompact();
                if (next !== compact) {
                    compact = next;
                    close();
                }
            };
            close();
            toggle.addEventListener('click', () => {
                // A click can arrive after layout changes but before ResizeObserver runs.
                syncCompact();
                if (!compact) return;
                const open = toggle.getAttribute('aria-expanded') !== 'true';
                host.classList.toggle('is-expanded', open);
                toggle.setAttribute('aria-expanded', String(open));
                panel.inert = !open;
            });
            host.addEventListener('keydown', event => {if(event.key==='Escape'){close();toggle.focus();event.stopPropagation();}});
            panel.addEventListener('click', event => {if(event.target.closest('button')) close();});
            pageScope.listen(document, 'click', event => {if(!host.contains(event.target)) close();});
            pageScope.observer(ResizeObserver, syncCompact).observe(header);
            // Search and call modules add their actions after the main app starts.
            pageScope.observer(MutationObserver, () => {for(const child of Array.from(host.childNodes)) if(child!==toggle && child!==panel) panel.append(child);}).observe(host,{childList:true});
        }

        bindEvents() {
            pageScope.setTimeout(() => {
                const tools = this.root.querySelector('.messenger-composer__tools');
                if (!tools || tools.querySelector('.messenger-tools-toggle')) return;
                const toggle = document.createElement('button');toggle.type = 'button';toggle.className = 'messenger-icon-button messenger-tools-toggle';toggle.textContent = '+';toggle.setAttribute('aria-label', 'Вложения и действия');toggle.setAttribute('aria-expanded', 'false');
                const panel = document.createElement('div');panel.className = 'messenger-tools-panel';panel.id = 'messenger-tools-panel';panel.inert = true;toggle.setAttribute('aria-controls', panel.id);
                while (tools.firstChild) panel.append(tools.firstChild);
                tools.append(toggle, panel);
                const close = () => {panel.classList.remove('is-open');panel.inert = true;toggle.setAttribute('aria-expanded', 'false');};
                toggle.addEventListener('click', () => {const open = toggle.getAttribute('aria-expanded') !== 'true';panel.classList.toggle('is-open', open);panel.inert = !open;toggle.setAttribute('aria-expanded', String(open));});
                tools.addEventListener('keydown', event => {if (event.key === 'Escape') {close();toggle.focus();event.stopPropagation();}});
                pageScope.listen(document, 'click', event => {if (!tools.contains(event.target)) close();});
                pageScope.observer(MutationObserver, () => {for (const child of Array.from(tools.childNodes)) if (child !== toggle && child !== panel) panel.append(child);}).observe(tools, {childList:true});
            }, 0);
            let searchTimer;
            this.el.dialogSearch?.addEventListener('input', () => {
                clearTimeout(searchTimer);
                if (this.emptyDialogSearch && this.emptyDialogSearch.search !== this.dialogSearchInput()) {
                    this.hideEmptyDialogSearch();
                }
                searchTimer = setTimeout(() => {
                    this.dialogSearch = this.dialogSearchInput();
                    this.resetDialogPage();
                }, 250);
            });
            this.el.dialogPrevious?.addEventListener('click', () => {
                if (!this.dialogHistory.length) return;
                this.dialogOffset = this.dialogHistory.pop();
                this.refreshDialogPage();
            });
            this.el.dialogNext?.addEventListener('click', () => {
                if (this.dialogNextOffset === null) return;
                this.dialogHistory.push(this.dialogOffset);
                this.dialogOffset = this.dialogNextOffset;
                this.refreshDialogPage();
            });
            this.el.newChatButton?.addEventListener('click', () => this.openNewChatDialog());
            this.el.dialogRetry?.addEventListener('click', () => void this.loadInitialDialogs());
            this.contactPicker = this.bindContactPicker(this.el.contactList, this.el.contactSearch,
                document.getElementById('contact-more'));
            this.el.createChatButton?.addEventListener('click', () => this.createChat());
            this.el.chatBack?.addEventListener('click', () => this.root.classList.remove('messenger-app--chat-open'));
            [this.el.chatAvatar, this.el.chatIdentity].forEach((element) => {
                element?.addEventListener('click', () => this.openCurrentProfile());
                element?.addEventListener('keydown', (event) => {
                    if (event.key !== 'Enter' && event.key !== ' ') return;
                    event.preventDefault();
                    this.openCurrentProfile();
                });
            });
            this.el.loadOlder?.addEventListener('click', () => this.loadOlder());
            this.el.historyRetry?.addEventListener('click', () => {
                if (this.currentDialog && !this.el.historyRecovery.hidden && !this.initialHistoryRequest) {
                    this.loadInitialHistory(this.currentDialog.uid);
                }
            });
            this.el.send?.addEventListener('click', () => this.submitComposer());
            this.el.composeContextClose?.addEventListener('click', () => this.clearComposeContext());

            this.el.input?.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' && !event.shiftKey) {
                    event.preventDefault();
                    this.submitComposer();
                }
                if (event.key === 'Escape') {
                    this.clearComposeContext();
                }
            });

            this.el.input?.addEventListener('input', () => {
                this.autosizeComposer();
                this.notifyTyping();
            });

            pageScope.listen(window, 'focus', () => this.markCurrentRead());
            pageScope.listen(document, 'wspace:update-install-start', () => this.suspendTransportForUpdate());
        }

        suspendTransportForUpdate() {
            if (this.transportSuspended) return;
            this.transportSuspended = true;

            if (this.reconnectTimer) {
                window.clearTimeout(this.reconnectTimer);
                this.reconnectTimer = null;
            }
            this.stopLongPoll();
            this.socketAuthorized = false;

            const currentSocket = this.socket;
            this.socket = null;
            try {
                currentSocket?.close();
            } catch (_) {
                // Уже закрытое соединение не требует отдельной обработки.
            }
        }

        connect() {
            if (this.sessionUnavailable || this.transportSuspended) return;
            const wspace = window.wspace = window.wspace || {};
            const runtime = window.wspaceRuntime && typeof window.wspaceRuntime === 'object'
                ? window.wspaceRuntime
                : {};
            const existing = wspace.socketConfig && typeof wspace.socketConfig === 'object'
                ? wspace.socketConfig
                : {};
            const rawUrl = String(
                existing.url
                || runtime.socketUrl
                || this.root.dataset.socketUrl
                || ''
            ).trim();
            const ticket = String(
                existing.ticket
                || runtime.socketTicket
                || this.root.dataset.socketTicket
                || ''
            ).trim();
            const resolveSocketUrl = typeof window.wspaceResolveSocketUrl === 'function'
                ? window.wspaceResolveSocketUrl
                : (value) => {
                    if (!value || !value.startsWith('/')) return value;
                    const protocol = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
                    return `${protocol}//${window.location.host}${value}`;
                };
            const url = resolveSocketUrl(rawUrl);

            // Messenger остаётся автономным, даже если общий runtime bootstrap
            // задержался из-за браузера или кэша.
            wspace.socketConfig = { url, ticket };

            // Long Poll — основной обязательный транспорт. Фоновый WebSocket
            // не должен менять видимый статус, пока Long Poll работает.
            this.startLongPoll();

            if (!url || !ticket) {
                return;
            }

            try {
                const separator = url.includes('?') ? '&' : '?';
                this.socket = new WebSocket(`${url}${separator}ticket=${encodeURIComponent(ticket)}`);
            } catch (error) {
                console.error(error);
                this.startLongPoll();
                this.scheduleReconnect();
                return;
            }

            this.socket.addEventListener('open', () => {
                this.reconnectAttempt = 0;
            });

            this.socket.addEventListener('message', (event) => this.handleSocketMessage(event));
            this.socket.addEventListener('error', () => {
                this.socketAuthorized = false;
                this.startLongPoll();
            });
            this.socket.addEventListener('close', () => {
                this.socketAuthorized = false;
                this.startLongPoll();
                this.scheduleReconnect();
            });
        }

        scheduleReconnect() {
            if (this.sessionUnavailable || this.transportSuspended || this.reconnectTimer) return;
            const base = 1000 * (2 ** Math.min(this.reconnectAttempt, 3));
            const delay = base + Math.floor(Math.random() * (Math.min(10000, base * 2) - base));
            this.reconnectAttempt += 1;
            this.reconnectTimer = pageScope.setTimeout(() => {
                this.reconnectTimer = null;
                this.connect();
            }, delay);
        }

        handleSocketMessage(event) {
            let data;
            try {
                data = JSON.parse(event.data);
            } catch (error) {
                console.warn('Invalid messenger payload', error);
                return;
            }

            switch (data.action) {
                case 'Ping':
                    this.sendEvent('PingSocket:index', { ping: 'Pong' });
                    break;
                case 'Authorized':
                    this.socketAuthorized = true;
                    this.stopLongPoll();
                    this.setConnectionTransport('websocket');
                    this.setConnectionState('online', 'WebSocket');
                    this.sendEvent('MessangerSocket:get_dialogs', {});
                    break;
                case 'get_dialogs':
                    if (data.scope === 'open' || data.scope === 'forward' || data.scope === 'notifications') break;
                    if (data.scope === 'page' && (data.request_id !== this.dialogRequestId || data.folder !== this.dialogFolder || data.offset !== this.dialogOffset || data.search !== this.dialogSearch)) break;
                    this.applyDialogs(Array.isArray(data.dialogs) ? data.dialogs : [], data);
                    break;
                case 'get_messages':
                    this.applyMessages(data);
                    break;
                case 'dialog_created':
                    this.pendingOpenUid = data.dialog?.uid || null;
                    this.closeNewChatDialog();
                    this.sendEvent('MessangerSocket:get_dialogs', {});
                    break;
                case 'new_dialog':
                    this.sendEvent('MessangerSocket:get_dialogs', {});
                    break;
                case 'send_message':
                    this.receiveMessage(data);
                    break;
                case 'message_edited':
                    this.receiveEditedMessage(data);
                    break;
                case 'message_deleted':
                    this.receiveDeletedMessage(data);
                    break;
                case 'read_update':
                    this.receiveReadUpdate(data);
                    break;
                case 'sync_required':
                    this.syncDurableState();
                    break;
                case 'user_typing':
                    this.receiveTyping(data, true);
                    break;
                case 'typing_stop':
                    this.receiveTyping(data, false);
                    break;
                case 'error':
                    this.showToast(data.message || 'Ошибка мессенджера');
                    break;
                default:
                    break;
            }
        }

        syncDurableState() {
            this.sendEvent('MessangerSocket:get_dialogs', {});
            if (this.currentDialog?.uid) {
                this.sendEvent('MessangerSocket:load', { dialog_uid: this.currentDialog.uid });
                this.sendEvent('ReceiptSocket:list', { dialog_uid: this.currentDialog.uid });
            }
        }

        dialogSearchInput() {
            return (this.el.dialogSearch?.value || '').trim().slice(0, 160);
        }

        hideEmptyDialogSearch() {
            if (this.dialogSnapshotState === 'loaded' && this.emptyDialogSearch && this.el.dialogEmpty) {
                this.el.dialogEmpty.hidden = true;
            }
        }

        dialogPageRequest() {
            return {scope:'page', folder:this.dialogFolder, offset:this.dialogOffset, search:this.dialogSearch, request_id:this.dialogRequestId, current_dialog_uid:this.currentDialog?.uid || ''};
        }

        resetDialogPage() {
            this.dialogOffset = 0;
            this.dialogHistory = [];
            this.refreshDialogPage();
        }

        setDialogFolder(folder) {
            if (this.dialogFolder === folder) return;
            this.dialogFolder = folder;
            this.resetDialogPage();
        }

        refreshDialogPage() {
            this.hideEmptyDialogSearch();
            this.dialogRequestId++;
            this.dialogNextOffset = null;
            if (this.el.dialogPrevious) this.el.dialogPrevious.disabled = true;
            if (this.el.dialogNext) this.el.dialogNext.disabled = true;
            this.sendEvent('MessangerSocket:get_dialogs', {});
        }

        sendEvent(action, data = {}, onHttpFailure) {
            if (action === 'MessangerSocket:get_dialogs' && !data.scope) data = {...this.dialogPageRequest(), ...data};
            if (this.socket && this.socket.readyState === WebSocket.OPEN && this.socketAuthorized) {
                this.socket.send(JSON.stringify({ action, data }));
                return true;
            }

            return this.sendHttpEvent(action, data, onHttpFailure);
        }

        async sendEventConfirmed(action, data = {}) {
            // Отправка в открытый WebSocket подтверждает только передачу байтов,
            // но не запись в БД. Операции редактора выполняем через HTTP
            // с проверкой ответа обработчика; WebSocket продолжает доставлять события.
            return this.sendHttpEventConfirmed(action, data);
        }

        isSessionLoginRedirect(response) {
            if (!response.redirected || !response.url) return false;
            try {
                const loginPath = typeof window.wspace?.path === 'function'
                    ? window.wspace.path('/auth/login/')
                    : '/auth/login/';
                const login = new URL(loginPath, window.location.href);
                const target = new URL(response.url, window.location.href);
                const normalize = path => path.replace(/\/+$/, '');
                return login.origin === window.location.origin
                    && target.origin === login.origin
                    && normalize(target.pathname) === normalize(login.pathname);
            } catch (_) {
                return false;
            }
        }

        markSessionUnavailable() {
            if (this.sessionUnavailable) return;
            this.sessionUnavailable = true;
            this.stopLongPoll();
            this.socketAuthorized = false;
            this.dialogs = [];
            this.dialogMap.clear();
            this.closeCurrentDialog();
            this.el.dialogList?.replaceChildren();
            this.setConnectionState('offline', 'Сессия завершена');
            this.showToast('Сессия завершена. Обновите страницу и войдите снова.');
            document.dispatchEvent(new CustomEvent('wspace:messenger-session-unavailable'));
            try {
                this.socket?.close();
            } catch (_) {
                // Уже закрытое соединение не требует отдельной обработки.
            }
        }

        sendHttpEvent(action, data = {}, onFailure) {
            if (navigator.onLine === false) {
                if (onFailure) onFailure();
                else this.showToast('Нет подключения к интернету');
                return false;
            }

            void this.performHttpEvent(action, data).catch((error) => {
                if (error?.code === 'session_unavailable') return;
                console.warn('Messenger HTTP fallback action failed', error);
                if (onFailure) onFailure();
                else this.showToast('Резервный канал временно недоступен');
            });
            return true;
        }

        async sendHttpEventConfirmed(action, data = {}) {
            if (navigator.onLine === false) {
                this.showToast('Нет подключения к интернету');
                return false;
            }

            try {
                const result = await this.performHttpEvent(action, data);
                const expected = {
                    'MessangerSocket:message_send': 'send_message',
                    'MessangerSocket:edit_message': 'message_edited',
                    'MediaSocket:send': 'send_message'
                }[action];
                if (expected && !result?.events?.some(event => event?.action === expected)) {
                    throw new Error('Сервер не подтвердил сохранение сообщения');
                }
                return true;
            } catch (error) {
                if (error?.code === 'session_unavailable') return false;
                console.warn('Messenger HTTP fallback action failed', error);
                this.showToast(error?.code === 'server_rejected' && error?.message
                    ? error.message
                    : 'Резервный канал временно недоступен');
                return false;
            }
        }

        async performHttpEvent(action, data = {}) {
            if (action === 'MessangerSocket:get_dialogs' && !data.scope) data = {...this.dialogPageRequest(), ...data};
            const body = new URLSearchParams();
            body.set('action', String(action || ''));
            body.set('data', JSON.stringify(data || {}));

            const endpoint = typeof window.wspace?.path === 'function'
                ? window.wspace.path('/messenger/realtime/action')
                : '/messenger/realtime/action';

            const resumeLongPoll = this.pauseLongPollRequest();
            try {
                const csrfToken = String(window.wspace?.security?.getCSRFToken?.() || '').trim();
                const headers = { 'Accept': 'application/json' };
                if (csrfToken) {
                    headers['X-CSRF-Token'] = csrfToken;
                }

                const response = await pageScope.fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    // Запросы перечня и истории только читают состояние диалога.
                    // Они не должны блокировать уход с открытой страницы Messenger.
                    workspaceReadOnly: [
                        'MessangerSocket:get_dialogs',
                        'MessangerSocket:load',
                        'DialogStateSocket:list',
                        'ReceiptSocket:list',
                    ].includes(action),
                    headers,
                    body
                });
                if (response.status === 401 || response.status === 403) {
                    this.markSessionUnavailable();
                    const error = new Error('Сессия Messenger завершена');
                    error.code = 'session_unavailable';
                    throw error;
                }
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }

                const payload = await response.json();
                if (payload?.status !== 'ok') {
                    const rejection = new Error(payload?.message || 'Сервер отклонил действие');
                    rejection.code = 'server_rejected';
                    throw rejection;
                }

                this.dispatchRealtimeEvents(payload.events);
                return payload;
            } finally {
                if (resumeLongPoll && this.longPollActive && !this.socketAuthorized) {
                    this.resumeLongPoll();
                }
            }
        }

        dispatchRealtimeEvents(events) {
            (Array.isArray(events) ? events : []).forEach((payload) => {
                if (!payload || typeof payload !== 'object') return;
                this.handleSocketMessage({ data: JSON.stringify(payload) });
            });
        }

        startLongPoll() {
            if (this.sessionUnavailable || this.transportSuspended) return;

            this.setConnectionTransport('long-poll');

            if (!this.longPollActive) {
                this.longPollActive = true;
                this.longPollRetryAttempt = 0;
            }

            if (navigator.onLine === false) {
                this.setConnectionState('offline', 'Нет интернета');
                return;
            }

            this.setConnectionState('online', 'Long Poll');

            // Если предыдущий запрос завершился из-за браузерной/proxy-гонки,
            // активный флаг не должен оставлять Messenger без нового poll.
            if (!this.longPollAbortController && !this.longPollRetryTimer) {
                this.resumeLongPoll();
            }
        }

        stopLongPoll() {
            if (!this.longPollActive && !this.longPollAbortController) return;
            this.longPollActive = false;
            this.longPollGeneration += 1;
            this.longPollRetryAttempt = 0;
            if (this.longPollRetryTimer) {
                window.clearTimeout(this.longPollRetryTimer);
                this.longPollRetryTimer = null;
            }
            if (this.longPollWatchdogTimer) {
                window.clearTimeout(this.longPollWatchdogTimer);
                this.longPollWatchdogTimer = null;
            }
            if (this.longPollAbortController) {
                this.longPollAbortController.abort();
                this.longPollAbortController = null;
            }
        }

        pauseLongPollRequest() {
            if (!this.longPollActive) return false;
            this.longPollGeneration += 1;
            if (this.longPollRetryTimer) {
                window.clearTimeout(this.longPollRetryTimer);
                this.longPollRetryTimer = null;
            }
            if (this.longPollWatchdogTimer) {
                window.clearTimeout(this.longPollWatchdogTimer);
                this.longPollWatchdogTimer = null;
            }
            if (this.longPollAbortController) {
                this.longPollAbortController.abort();
                this.longPollAbortController = null;
            }
            return true;
        }

        resumeLongPoll() {
            if (this.sessionUnavailable || this.transportSuspended || !this.longPollActive || this.socketAuthorized || this.longPollAbortController || this.longPollRetryTimer) {
                return;
            }
            if (navigator.onLine === false) {
                this.setConnectionState('offline', 'Нет интернета');
                return;
            }
            const generation = ++this.longPollGeneration;
            void this.runLongPoll(generation);
        }

        longPollRetryDelay() {
            return Math.min(10000, 600 * (2 ** Math.min(this.longPollRetryAttempt, 4)));
        }

        async runLongPoll(generation) {
            while (this.longPollActive && generation === this.longPollGeneration) {
                const query = new URLSearchParams();
                if (this.longPollCursor) query.set('cursor', this.longPollCursor);
                if (Number.isInteger(this.longPollRevision) && this.longPollRevision >= 0) {
                    query.set('revision', String(this.longPollRevision));
                }
                if (this.longPollActivityCursor) {
                    query.set('activity_cursor', this.longPollActivityCursor);
                }
                if (this.currentDialog?.uid) query.set('dialog_uid', this.currentDialog.uid);
                const page = this.dialogPageRequest();
                for (const [key,value] of Object.entries(page)) query.set('dialog_' + key, String(value));

                const path = `/messenger/realtime/poll?${query.toString()}`;
                const endpoint = typeof window.wspace?.path === 'function'
                    ? window.wspace.path(path)
                    : path;
                const controller = new AbortController();
                let watchdogExpired = false;
                this.longPollAbortController = controller;
                const watchdogTimer = pageScope.setTimeout(() => {
                    watchdogExpired = true;
                    if (this.longPollAbortController === controller) {
                        controller.abort();
                    }
                }, 32000);
                this.longPollWatchdogTimer = watchdogTimer;

                try {
                    const response = await pageScope.fetch(endpoint, {
                        method: 'GET',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'Accept': 'application/json' },
                        signal: controller.signal
                    });
                    if (!this.longPollActive || generation !== this.longPollGeneration) return;
                    // Истёкшая сессия может вернуть штатный redirect на форму
                    // входа. fetch следует за ним и получает HTML вместо JSON.
                    // Это завершение сессии, а не временная ошибка Long Poll.
                    if (response.status === 401 || response.status === 403 || this.isSessionLoginRedirect(response)) {
                        this.markSessionUnavailable();
                        return;
                    }
                    if (!response.ok) {
                        throw new Error(`HTTP ${response.status}`);
                    }

                    const payload = await response.json();
                    if (payload?.status !== 'ok') {
                        throw new Error(payload?.message || 'Long Poll failed');
                    }

                    if (Number.isInteger(Number(payload.revision)) && Number(payload.revision) >= 0) {
                        this.longPollRevision = Number(payload.revision);
                    }
                    if (typeof payload.activity_cursor === 'string' && /^[a-f0-9]{64}$/u.test(payload.activity_cursor)) {
                        this.longPollActivityCursor = payload.activity_cursor;
                    }

                    if (payload.suspended === true) {
                        const retryAfter = Math.max(
                            500,
                            Math.min(10000, Number(payload.retry_after_ms || 3000))
                        );
                        this.setConnectionState('fallback', 'Синхронизация временно приостановлена…');
                        await new Promise((resolve) => {
                            this.longPollRetryTimer = pageScope.setTimeout(resolve, retryAfter);
                        });
                        this.longPollRetryTimer = null;
                        continue;
                    }

                    if (typeof payload.cursor === 'string' && payload.cursor) {
                        this.longPollCursor = payload.cursor;
                    }
                    if (payload.changed) {
                        this.dispatchRealtimeEvents(payload.events);
                    }
                    this.longPollRetryAttempt = 0;
                    this.setConnectionState('online', 'Long Poll');
                } catch (error) {
                    const manuallyAborted = error?.name === 'AbortError' && !watchdogExpired;
                    if (manuallyAborted) return;
                    if (!this.longPollActive || generation !== this.longPollGeneration) return;

                    if (navigator.onLine === false) {
                        this.setConnectionState('offline', 'Нет интернета');
                        return;
                    }

                    this.longPollRetryAttempt += 1;
                    const delay = this.longPollRetryDelay();
                    console.warn('Messenger long poll will reconnect', error);
                    this.setConnectionState('fallback', 'Восстанавливаем синхронизацию…');
                    await new Promise((resolve) => {
                        this.longPollRetryTimer = pageScope.setTimeout(resolve, delay);
                    });
                    this.longPollRetryTimer = null;
                } finally {
                    window.clearTimeout(watchdogTimer);
                    if (this.longPollWatchdogTimer === watchdogTimer) {
                        this.longPollWatchdogTimer = null;
                    }
                    if (this.longPollAbortController === controller) {
                        this.longPollAbortController = null;
                    }
                }
            }
        }

        setConnectionTransport(transport) {
            if (!this.el.connection) return;
            this.el.connection.dataset.transport = transport;
        }

        setConnectionState(state, text) {
            if (!this.el.connection) return;
            this.el.connection.dataset.state = state;
            if (state === 'offline') this.setConnectionTransport('none');
            if (this.el.connectionText) this.el.connectionText.textContent = text;
            if (this.el.send) this.el.send.disabled = this.currentDialog?.encryption_mode !== 'server_encrypted'
                || (state !== 'online' && state !== 'fallback');
        }

        applyDialogs(dialogs, snapshot = {}) {
            this.dialogPageMode = snapshot.scope === 'page';
            // Пустой результат относится только к подтверждённому поиску, не к сохранённому списку.
            this.emptyDialogSearch = this.dialogPageMode && snapshot.search && Array.isArray(snapshot.dialogs) && dialogs.length === 0
                ? { search: snapshot.search, requestId: snapshot.request_id }
                : null;
            this.dialogFolderCounts = this.dialogPageMode ? snapshot.folder_counts : null;
            this.dialogNextOffset = this.dialogPageMode && Number.isInteger(snapshot.next_offset) ? snapshot.next_offset : null;
            if (this.el.dialogPagination) this.el.dialogPagination.hidden = !this.dialogPageMode || (!this.dialogHistory.length && this.dialogNextOffset === null);
            if (this.el.dialogPrevious) this.el.dialogPrevious.disabled = !this.dialogHistory.length;
            if (this.el.dialogNext) this.el.dialogNext.disabled = this.dialogNextOffset === null;
            this.dialogSnapshotState = 'loaded';
            if (this.dialogSnapshotTimer !== null) {
                window.clearTimeout(this.dialogSnapshotTimer);
                this.dialogSnapshotTimer = null;
            }
            this.dialogs = dialogs;
            this.dialogMap = new Map(dialogs.map((dialog) => [dialog.uid, dialog]));
            this.renderDialogSnapshotState();
            this.renderDialogs();
            document.dispatchEvent(new CustomEvent('wspace:messenger-dialogs', {
                detail: { dialogs: this.dialogPageMode ? (snapshot.notification_dialogs || []) : this.dialogs }
            }));

            if (this.currentDialog && this.dialogMap.has(this.currentDialog.uid)) {
                this.currentDialog = this.dialogMap.get(this.currentDialog.uid);
                this.renderChatHeader();
            } else if (this.currentDialog && (!this.dialogPageMode ||
                (snapshot.current_dialog_uid === this.currentDialog.uid && snapshot.current_dialog_available !== true))) {
                // Отсутствие на странице не равно отзыву доступа; проверяем отдельное подтверждение.
                this.closeCurrentDialog();
            } else if (this.currentDialog && snapshot.current_dialog_uid === this.currentDialog.uid && snapshot.current_dialog_state) {
                this.currentDialog = {...this.currentDialog, ...snapshot.current_dialog_state};
                this.renderChatHeader();
            }

            if (this.dialogPageMode && this.pendingOpenUid && !this.dialogMap.has(this.pendingOpenUid)) {
                const uid = this.pendingOpenUid;
                this.pendingOpenUid = null;
                this.openDialog(uid);
            }
            if (!this.dialogPageMode && this.pendingOpenUid && !this.dialogMap.has(this.pendingOpenUid)) {
                if (this.pendingOpenUid === this.requestedDialogUid) this.replaceDialogLocation('');
                this.pendingOpenUid = null;
            }
            if (this.pendingOpenUid && this.dialogMap.has(this.pendingOpenUid)) {
                const uid = this.pendingOpenUid;
                this.pendingOpenUid = null;
                this.openDialog(uid);
            }
        }

        async loadInitialDialogs() {
            if (this.sessionUnavailable || this.transportSuspended) return;

            this.dialogSnapshotState = this.dialogs.length > 0 ? 'syncing' : 'loading';
            this.renderDialogSnapshotState();

            if (this.dialogSnapshotTimer !== null) {
                window.clearTimeout(this.dialogSnapshotTimer);
            }
            this.dialogSnapshotTimer = pageScope.setTimeout(() => {
                if (!['loading', 'syncing'].includes(this.dialogSnapshotState)) return;
                this.dialogSnapshotState = this.dialogs.length > 0 ? 'stale' : 'error';
                this.renderDialogSnapshotState();
            }, 7000);

            try {
                await this.performHttpEvent('MessangerSocket:get_dialogs', {});
            } catch (error) {
                if (error?.code === 'session_unavailable') return;
                console.warn('Initial messenger snapshot failed', error);
                if (this.dialogSnapshotState !== 'loaded') {
                    this.dialogSnapshotState = this.dialogs.length > 0 ? 'stale' : 'error';
                    this.renderDialogSnapshotState();
                }
            }
        }

        renderDialogSnapshotState() {
            const state = this.dialogSnapshotState;
            const loading = state === 'loading';
            const syncing = state === 'syncing' || state === 'stale';
            const failed = state === 'error';

            if (this.el.dialogLoading) this.el.dialogLoading.hidden = !loading;
            if (this.el.newChatButton) {
                this.el.newChatButton.disabled = state !== 'loaded';
                this.el.newChatButton.title = state === 'loaded'
                    ? 'Новый чат'
                    : 'Список диалогов ещё синхронизируется';
            }

            if (this.el.dialogRetry) this.el.dialogRetry.hidden = !failed && state !== 'stale';
            if (this.el.dialogEmpty && !failed && state !== 'loaded') {
                this.el.dialogEmpty.hidden = true;
            }

            if (failed && this.el.dialogEmpty) {
                this.el.dialogEmpty.hidden = false;
                if (this.el.dialogEmptyTitle) this.el.dialogEmptyTitle.textContent = 'Не удалось загрузить диалоги';
                if (this.el.dialogEmptyText) this.el.dialogEmptyText.textContent = 'Список чатов не подтверждён сервером. Повторите загрузку.';
            }

            if (syncing && this.dialogs.length > 0) {
                if (this.el.dialogLoading) {
                    this.el.dialogLoading.hidden = false;
                    const label = this.el.dialogLoading.querySelector('.messenger-dialog-loading__label');
                    if (label) label.textContent = state === 'stale'
                        ? 'Показан сохранённый список. Повторяем синхронизацию…'
                        : 'Показываем сохранённый список. Синхронизируем…';
                    this.el.dialogLoading.classList.add('messenger-dialog-loading--compact');
                }
                if (this.el.dialogList) this.el.dialogList.hidden = false;
            } else if (this.el.dialogLoading) {
                this.el.dialogLoading.classList.remove('messenger-dialog-loading--compact');
                const label = this.el.dialogLoading.querySelector('.messenger-dialog-loading__label');
                if (label) label.textContent = 'Загружаем диалоги…';
            }
        }

        renderDialogs() {
            const query = (this.el.dialogSearch?.value || '').trim().toLocaleLowerCase('ru');
            const dialogs = this.dialogs.filter((dialog) => {
                const haystack = `${dialog.title || ''} ${dialog.last_message_preview || ''}`.toLocaleLowerCase('ru');
                return this.dialogPageMode || !query || haystack.includes(query);
            });

            this.el.dialogList.replaceChildren();

            const confirmed = this.dialogSnapshotState === 'loaded';
            const noSearchMatches = confirmed && this.emptyDialogSearch?.search === this.dialogSearchInput()
                && this.emptyDialogSearch?.requestId === this.dialogRequestId;
            const showEmptyState = noSearchMatches || (
                confirmed && this.dialogs.length === 0 && query === '' && !this.emptyDialogSearch
            );
            this.el.dialogList.hidden = this.dialogs.length === 0;
            if (this.el.dialogEmpty) {
                this.el.dialogEmpty.hidden = !showEmptyState;
                if (showEmptyState) {
                    const archive = this.dialogFolder === 'archive';
                    if (this.el.dialogEmptyTitle) this.el.dialogEmptyTitle.textContent = noSearchMatches
                        ? 'Чаты не найдены' : (archive ? 'Архив пуст' : 'Диалогов пока нет');
                    if (this.el.dialogEmptyText) this.el.dialogEmptyText.textContent = noSearchMatches
                        ? 'Попробуйте изменить поисковый запрос.'
                        : (archive ? 'Архивированные чаты появятся здесь.' : 'Создайте первый чат с коллегой.');
                    if (this.el.dialogRetry) this.el.dialogRetry.hidden = true;
                }
            }

            dialogs.forEach((dialog) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'messenger-dialog-item';
                button.dataset.dialogUid = dialog.uid;
                if (this.currentDialog?.uid === dialog.uid) {
                    button.classList.add('messenger-dialog-item--active');
                }
                button.addEventListener('click', () => this.openDialog(dialog.uid));

                const avatar = this.createAvatar(
                    dialog.title,
                    'messenger-avatar',
                    dialog.type === 'private' ? dialog.partner : null
                );
                const body = document.createElement('span');
                body.className = 'messenger-dialog-item__body';

                const top = document.createElement('span');
                top.className = 'messenger-dialog-item__top';
                const title = document.createElement('strong');
                title.textContent = (dialog.encryption_mode === 'e2ee' ? '🔒 ' : '')
                    + (dialog.title || 'Диалог');
                const time = document.createElement('time');
                time.textContent = this.formatListTime(dialog.last_message_at || dialog.updated_at);
                top.append(title, time);

                const bottom = document.createElement('span');
                bottom.className = 'messenger-dialog-item__bottom';
                const preview = document.createElement('span');
                preview.className = 'messenger-dialog-item__preview';
                preview.textContent = dialog.encryption_mode === 'e2ee'
                    ? 'Только сквозное шифрование'
                    : (dialog.last_message_preview || 'Нет сообщений');
                bottom.append(preview);

                const unread = Number(dialog.unread_count || 0);
                if (unread > 0) {
                    const badge = document.createElement('b');
                    badge.className = 'messenger-dialog-item__unread';
                    badge.textContent = unread > 99 ? '99+' : String(unread);
                    bottom.append(badge);
                }

                body.append(top, bottom);
                button.append(avatar, body);
                this.el.dialogList.append(button);
            });
        }

        // В адресе сохраняется только уже поддерживаемый идентификатор диалога,
        // без названия, сообщений, участников или текста черновика.
        replaceDialogLocation(uid) {
            const url = new URL(window.location.href);
            if (uid) url.searchParams.set('dialog', uid);
            else url.searchParams.delete('dialog');
            if (!uid || this.requestedDialogUid !== uid) {
                url.searchParams.delete('message');
                this.requestedMessageUid = '';
                this.requestedMessageAttempts = 0;
            }
            this.requestedDialogUid = uid;
            window.history.replaceState(window.history.state, '', url.href);
        }

        closeCurrentDialog() {
            this.dialogOpenRequest++;
            this.root.dataset.dialogMode = 'unknown';
            if (this.el.input) this.el.input.disabled = true;
            if (this.el.send) this.el.send.disabled = true;
            this.currentDialog = null;
            this.messages = [];
            this.pendingOpenUid = null;
            this.replaceDialogLocation('');
            this.clearComposeContext();
            if (this.el.input) this.el.input.value = '';
            this.el.messageList?.replaceChildren();
            this.clearInitialHistory();
            if (this.el.chatActive) this.el.chatActive.hidden = true;
            if (this.el.chatEmpty) this.el.chatEmpty.hidden = false;
            this.root.classList.remove('messenger-app--chat-open');
        }

        openDialog(uid) {
            const dialog = this.dialogMap.get(uid);
            const openRequest = ++this.dialogOpenRequest;
            if (!dialog) {
                void this.performHttpEvent('MessangerSocket:get_dialogs', {scope:'open',dialog_uid:uid})
                    .then(payload => {
                        if (this.dialogOpenRequest !== openRequest || this.sessionUnavailable) return;
                        const item = payload?.events?.find(e => e.action === 'get_dialogs' && e.scope === 'open')?.dialogs?.[0];
                        if (!item || item.uid !== uid) {
                            if (this.requestedDialogUid === uid) this.replaceDialogLocation('');
                            this.showToast('Диалог больше недоступен');
                            return;
                        }
                        this.dialogMap.set(uid,item);
                        this.openDialog(uid);
                    }).catch(() => this.showToast('Не удалось открыть диалог'));
                return;
            }

            this.replaceDialogLocation(uid);
            if (this.currentDialog?.uid !== uid && this.el.input) {
                this.el.input.value = '';
                this.autosizeComposer();
            }
            this.currentDialog = dialog;
            this.root.dataset.dialogMode = dialog.encryption_mode || 'unknown';
            if (this.el.input) this.el.input.disabled = dialog.encryption_mode !== 'server_encrypted';
            if (this.el.send) this.el.send.disabled = dialog.encryption_mode !== 'server_encrypted';
            this.messages = [];
            this.replyTo = null;
            this.editing = null;
            this.clearComposeContext();
            this.el.chatEmpty.hidden = true;
            this.el.chatActive.hidden = false;
            this.root.classList.add('messenger-app--chat-open');
            this.renderDialogs();
            this.renderChatHeader();
            this.el.messageList.replaceChildren();
            this.clearInitialHistory();
            this.keepHistoryAtBottom = true;
            if (!this.historyResizeObserver && typeof ResizeObserver === 'function') {
                this.historyResizeObserver = pageScope.observer(ResizeObserver, () => {
                    if (this.keepHistoryAtBottom && !this.requestedMessageUid) this.scrollToBottom();
                });
                this.historyResizeObserver.observe(this.el.messageList);
                this.el.messageScroll.addEventListener('scroll', () => {
                    const scroll = this.el.messageScroll;
                    this.keepHistoryAtBottom = scroll.scrollHeight - scroll.scrollTop - scroll.clientHeight <= 48;
                }, { passive: true });
            }
            this.el.loadOlder.hidden = true;
            this.loadInitialHistory(uid);
        }

        loadInitialHistory(uid) {
            const request = {};
            this.initialHistoryRequest = request;
            this.el.messageList.dataset.loading = 'true';
            this.el.messageList.setAttribute('aria-busy', 'true');
            this.el.messageList.setAttribute('aria-label', 'Загружаем сообщения');
            if (!this.el.historyRecovery.hidden) {
                this.el.historyRetry.setAttribute('aria-disabled', 'true');
                this.el.historyStatus.textContent = '';
            }
            this.sendEvent('MessangerSocket:load', { dialog_uid: uid }, () => {
                if (this.initialHistoryRequest !== request || this.currentDialog?.uid !== uid
                    || this.sessionUnavailable || this.transportSuspended) return;
                this.clearInitialHistory({ failed: true });
            });
        }

        clearInitialHistory({ failed = false } = {}) {
            this.initialHistoryRequest = null;
            delete this.el.messageList.dataset.loading;
            this.el.messageList.setAttribute('aria-busy', 'false');
            this.el.messageList.setAttribute('aria-label', 'Сообщения');
            this.el.historyRecovery.hidden = !failed;
            this.el.historyStatus.textContent = failed ? 'Не удалось загрузить сообщения' : '';
            this.el.historyRetry.removeAttribute('aria-disabled');
        }

        formatLastSeen(timestamp) {
            const seconds = Number(timestamp);
            if (!Number.isFinite(seconds) || seconds <= 0) return 'не в сети';
            const date = new Date(seconds * 1000);
            if (!Number.isFinite(date.getTime())) return 'не в сети';
            const now = new Date();
            const yesterday = new Date(now);yesterday.setDate(now.getDate()-1);
            const day = date.toDateString() === now.toDateString() ? 'сегодня'
                : date.toDateString() === yesterday.toDateString() ? 'вчера'
                : date.toLocaleDateString('ru-RU', {day:'numeric',month:'short',...(date.getFullYear()!==now.getFullYear()?{year:'numeric'}:{})});
            return `был(а) ${day} в ${date.toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit'})}`;
        }

        renderChatHeader() {
            if (!this.currentDialog) return;
            this.root.dataset.dialogMode = this.currentDialog.encryption_mode || 'unknown';
            if (this.el.input) this.el.input.disabled = this.currentDialog.encryption_mode !== 'server_encrypted';
            if (this.el.send && this.currentDialog.encryption_mode !== 'server_encrypted') this.el.send.disabled = true;
            this.el.chatTitle.textContent = (this.currentDialog.encryption_mode === 'e2ee' ? '🔒 ' : '')
                + (this.currentDialog.title || 'Диалог');
            const profileUser = this.currentDialog.type === 'private' ? this.currentDialog.partner : null;
            this.setAvatar(this.el.chatAvatar, this.currentDialog.title || '?', profileUser);
            this.configureProfileShortcut(profileUser);

            if (this.currentDialog.type === 'private') {
                const online = Boolean(this.currentDialog.partner?.online);
                this.el.chatSubtitle.textContent = online ? 'в сети' : this.formatLastSeen(this.currentDialog.partner?.last_seen);
                this.el.chatSubtitle.title = this.el.chatSubtitle.textContent;
                this.el.chatAvatar.dataset.presence = online ? 'online' : 'offline';
                this.el.chatSubtitle.dataset.state = online ? 'online' : 'offline';
            } else {
                const count = Array.isArray(this.currentDialog.participants)
                    ? this.currentDialog.participants.length
                    : 0;
                const online = Number(this.currentDialog.online_count || 0);
                this.el.chatSubtitle.textContent = `${count} участников${online ? `, ${online} онлайн` : ''}`;
                this.el.chatSubtitle.dataset.state = '';
                delete this.el.chatAvatar.dataset.presence;
                this.el.chatSubtitle.title = '';
            }
        }

        applyMessages(data) {
            if (!this.currentDialog || data.dialog_uid !== this.currentDialog.uid) return;
            const restoreHistoryFocus = !data.prepend && document.activeElement === this.el.historyRetry;
            if (!data.prepend) this.clearInitialHistory();

            const incoming = Array.isArray(data.messages) ? data.messages : [];
            if (data.dialog) {
                this.currentDialog = { ...this.currentDialog, ...data.dialog };
                this.dialogMap.set(this.currentDialog.uid, this.currentDialog);
                this.renderChatHeader();
            }

            if (data.prepend) {
                const existing = new Set(this.messages.map((message) => message.uid));
                this.messages = [
                    ...incoming.filter((message) => !existing.has(message.uid)),
                    ...this.messages
                ];
                this.renderMessages({ preservePosition: true });
            } else {
                this.messages = incoming;
                this.renderMessages({ scrollBottom: true });
            }

            this.hasMore = Boolean(data.has_more);
            this.el.loadOlder.hidden = !this.hasMore;
            if (restoreHistoryFocus) this.el.messageList.focus({ preventScroll: true });
            this.markCurrentRead();
            this.focusRequestedMessage();
        }

        renderMessages(options = {}) {
            const oldHeight = this.el.messageScroll.scrollHeight;
            const oldTop = this.el.messageScroll.scrollTop;
            const list = this.el.messageList;
            const existing = new Map(Array.from(list.children)
                .filter(node => node.dataset.uid)
                .map(node => [node.dataset.uid, node]));
            const separators = new Map(Array.from(list.children)
                .filter(node => node.dataset.day)
                .map(node => [node.dataset.day, node]));
            const desired = [];
            let lastDay = '';
            this.messages.forEach((message) => {
                const day = this.dayKey(message.created_at);
                if (day !== lastDay) {
                    lastDay = day;
                    const separator = separators.get(day) || document.createElement('div');
                    separator.className = 'messenger-day';
                    separator.dataset.day = day;
                    separator.textContent = this.formatDay(message.created_at);
                    desired.push(separator);
                }
                const content = { ...message };
                for (const field of ['message_status', 'read_at', 'delivered_at', 'updated_at']) delete content[field];
                const signature = JSON.stringify([content, this.userUid, this.currentDialog?.type]);
                const previous = existing.get(message.uid);
                // Receipt renderers use cursor state outside the message object.
                // Refresh metadata without disconnecting unchanged media or transcription.
                const rendered = this.renderMessage(message);
                const actionBar = rendered.querySelector('.messenger-message__actions');
                const moreActions = rendered.querySelector('.messenger-message__actions-toggle');
                if (actionBar && moreActions) {
                    moreActions.className = 'messenger-message__action messenger-message__more-actions';
                    moreActions.title = 'Ещё действия';
                    actionBar.append(moreActions);
                }
                if (previous && previous.messageRenderSignature === signature) {
                    const oldMeta = previous.querySelector('.messenger-message__meta');
                    const newMeta = rendered.querySelector('.messenger-message__meta');
                    if (oldMeta && newMeta) oldMeta.replaceWith(newMeta);
                    const oldReactions = previous.querySelector('.messenger-reactions');
                    const newReactions = rendered.querySelector('.messenger-reactions');
                    if (oldReactions && newReactions) oldReactions.replaceWith(newReactions);
                    else if (oldReactions) oldReactions.remove();
                    else if (newReactions) previous.querySelector('.messenger-message__bubble')?.append(newReactions);
                    desired.push(previous);
                } else {
                    rendered.messageRenderSignature = signature;
                    desired.push(rendered);
                }
            });
            let cursor = list.firstChild;
            for (const node of desired) {
                if (node === cursor) cursor = cursor.nextSibling;
                else list.insertBefore(node, cursor);
            }
            while (cursor) {
                const next = cursor.nextSibling;
                list.removeChild(cursor);
                cursor = next;
            }

            if (options.preservePosition) {
                const newHeight = this.el.messageScroll.scrollHeight;
                this.el.messageScroll.scrollTop = oldTop + (newHeight - oldHeight);
            } else if (options.scrollBottom) {
                this.keepHistoryAtBottom = !this.requestedMessageUid;
                const dialogUid = this.currentDialog?.uid;
                requestAnimationFrame(() => {
                    if (this.currentDialog?.uid === dialogUid && this.keepHistoryAtBottom) this.scrollToBottom();
                });
            }
        }

        renderMessage(message) {
            const own = message.user?.uid === this.userUid;
            const row = document.createElement('article');
            row.className = `messenger-message ${own ? 'messenger-message--own' : 'messenger-message--other'}`;
            row.dataset.uid = message.uid;
            row.dataset.id = String(message.id || 0);

            const bubble = document.createElement('div');
            bubble.className = 'messenger-message__bubble';

            if (!own && this.currentDialog?.type === 'group') {
                const author = document.createElement('strong');
                author.className = 'messenger-message__author';
                author.textContent = this.displayUser(message.user);
                bubble.append(author);
            }

            if (message.reply) {
                const quote = document.createElement('button');
                quote.type = 'button';
                quote.className = 'messenger-message__reply';
                const quoteName = document.createElement('strong');
                quoteName.textContent = message.reply.user_name || 'Сообщение';
                const quoteText = document.createElement('span');
                quoteText.textContent = this.truncate(message.reply.message || '', 110);
                quote.append(quoteName, quoteText);
                quote.addEventListener('click', () => this.scrollToMessage(message.reply.uid));
                bubble.append(quote);
            }

            const body = document.createElement('div');
            body.className = 'messenger-message__text';
            this.renderMessageText(body, message.message || '');
            bubble.append(body);

            const meta = document.createElement('div');
            meta.className = 'messenger-message__meta';
            if (message.edited_at) {
                const edited = document.createElement('span');
                edited.textContent = 'изменено';
                meta.append(edited);
            }
            const time = document.createElement('time');
            time.textContent = this.formatMessageTime(message.created_at);
            meta.append(time);
            if (own) {
                const status = document.createElement('span');
                status.className = 'messenger-message__status';
                status.dataset.state = this.isMessageRead(message) ? 'read' : 'sent';
                status.setAttribute('aria-label', this.isMessageRead(message) ? 'Прочитано' : 'Отправлено');
                status.textContent = this.isMessageRead(message) ? '✓✓' : '✓';
                meta.append(status);
            }
            bubble.append(meta);

            const actions = document.createElement('div');
            actions.className = 'messenger-message__actions';
            actions.append(
                this.messageAction('Ответить', 'fa-reply', () => this.startReply(message)),
                this.messageAction('Удалить сообщение', 'fa-trash-o', () => this.deleteMessage(message))
            );
            if (own) {
                actions.append(
                    this.messageAction('Изменить', 'fa-pencil', () => this.startEdit(message))
                );
            }

            const actionsToggle = document.createElement('button');
            actionsToggle.type = 'button';
            actionsToggle.className = 'messenger-message__actions-toggle';
            actionsToggle.title = 'Действия с сообщением';
            actionsToggle.setAttribute('aria-label', 'Показать действия с сообщением');
            actionsToggle.setAttribute('aria-expanded', 'false');

            const actionsId = `message-actions-${String(message.uid || message.id || 'item').replace(/[^a-zA-Z0-9_-]/g, '-')}`;
            actions.id = actionsId;
            actionsToggle.setAttribute('aria-controls', actionsId);

            const toggleIcon = document.createElement('i');
            toggleIcon.className = 'fa fa-ellipsis-h';
            toggleIcon.setAttribute('aria-hidden', 'true');
            actionsToggle.append(toggleIcon);

            actionsToggle.addEventListener('click', (event) => {
                event.stopPropagation();
                const opened = row.classList.toggle('messenger-message--actions-open');
                actionsToggle.setAttribute('aria-expanded', opened ? 'true' : 'false');
                actionsToggle.setAttribute(
                    'aria-label',
                    opened ? 'Скрыть действия с сообщением' : 'Показать действия с сообщением'
                );
            });

            actions.querySelector('button')?.classList.add('messenger-message__reply-action');
            row.append(bubble, actionsToggle, actions);
            return row;
        }

        messageAction(label, icon, handler) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'messenger-message__action';
            button.title = label;
            button.setAttribute('aria-label', label);
            const i = document.createElement('i');
            i.className = `fa ${icon}`;
            i.setAttribute('aria-hidden', 'true');
            button.append(i);
            button.addEventListener('click', handler);
            return button;
        }

        receiveMessage(data) {
            const message = data.message;
            if (!message) return;

            if (this.currentDialog?.uid === data.dialog_uid) {
                if (!this.messages.some((item) => item.uid === message.uid)) {
                    this.messages.push(message);
                }
                this.renderMessages({ scrollBottom: true });
                if (message.user?.uid !== this.userUid) {
                    this.markCurrentRead();
                }
            }

            this.sendEvent('MessangerSocket:get_dialogs', {});
        }

        receiveEditedMessage(data) {
            if (!data.message) return;
            const index = this.messages.findIndex((message) => message.uid === data.message.uid);
            if (index !== -1) {
                this.messages[index] = data.message;
                this.renderMessages();
            }
            this.sendEvent('MessangerSocket:get_dialogs', {});
        }

        receiveDeletedMessage(data) {
            const index = this.messages.findIndex((message) => message.uid === data.message_uid);
            if (index !== -1) {
                this.messages.splice(index, 1);
                this.renderMessages();
            }
            if (this.replyTo?.uid === data.message_uid || this.editing?.uid === data.message_uid) {
                this.clearComposeContext();
            }
            this.sendEvent('MessangerSocket:get_dialogs', {});
        }

        receiveReadUpdate(data) {
            if (!data.user_uid) return;
            this.readCursors.set(data.user_uid, Number(data.last_read_message_id || 0));
            if (this.currentDialog?.uid === data.dialog_uid) {
                this.renderMessages();
            }
            this.sendEvent('MessangerSocket:get_dialogs', {});
        }

        receiveTyping(data, typing) {
            if (!this.currentDialog || data.dialog_uid !== this.currentDialog.uid || data.user_uid === this.userUid) {
                return;
            }
            this.el.typingIndicator.hidden = !typing;
            if (typing) {
                const participant = (this.currentDialog.participants || []).find((item) => item.uid === data.user_uid);
                this.el.typingText.textContent = `${this.displayUser(participant)} печатает…`;
            }
        }

        startReply(message) {
            this.replyTo = message;
            this.editing = null;
            this.el.composeContextTitle.textContent = `Ответ: ${this.displayUser(message.user)}`;
            this.el.composeContextText.textContent = this.truncate(message.message || '', 120);
            this.el.composeContext.hidden = false;
            this.el.input.focus();
        }

        startEdit(message) {
            if (message.user?.uid !== this.userUid) return;
            this.editing = message;
            this.replyTo = null;
            this.el.composeContextTitle.textContent = 'Редактирование сообщения';
            this.el.composeContextText.textContent = this.truncate(message.message || '', 120);
            this.el.composeContext.hidden = false;
            this.el.input.value = message.message || '';
            this.autosizeComposer();
            this.el.input.focus();
            this.el.input.setSelectionRange(this.el.input.value.length, this.el.input.value.length);
        }

        clearComposeContext() {
            this.replyTo = null;
            this.editing = null;
            if (this.el.composeContext) this.el.composeContext.hidden = true;
            if (this.el.composeContextTitle) this.el.composeContextTitle.textContent = '';
            if (this.el.composeContextText) this.el.composeContextText.textContent = '';
        }

        async submitComposer() {
            if (!this.currentDialog || this.composerPending) return;
            // Дополнительная защита: обычный редактор не отправляет содержимое E2EE,
            // даже когда отдельный криптографический модуль не загрузился.
            if (this.currentDialog.encryption_mode !== 'server_encrypted') return;

            const draftValue = this.el.input.value || '';
            const text = draftValue.trim();
            if (!text) return;

            const submittedEditing = this.editing;
            const submittedReply = this.replyTo;
            this.composerPending = true;
            if (this.el.send) this.el.send.disabled = true;

            try {
                let sent = false;
                if (submittedEditing) {
                    sent = await this.sendEventConfirmed('MessangerSocket:edit_message', {
                        dialog_uid: this.currentDialog.uid,
                        message_uid: submittedEditing.uid,
                        new_text: text
                    });
                } else {
                    sent = await this.sendEventConfirmed('MessangerSocket:message_send', {
                        dialog_uid: this.currentDialog.uid,
                        message: text,
                        reply_to_uid: submittedReply?.uid || null
                    });
                }

                if (!sent) return;

                // Очищаем только тот черновик, который действительно был
                // подтверждён. Текст, набранный во время ожидания HTTP-ответа,
                // и новый reply/edit context не должны исчезнуть из-за позднего ответа.
                if (this.el.input.value === draftValue) {
                    this.el.input.value = '';
                    this.autosizeComposer();
                    this.stopTyping();

                    if (this.editing === submittedEditing && this.replyTo === submittedReply) {
                        this.clearComposeContext();
                    }
                }
            } finally {
                this.composerPending = false;
                if (this.el.send) this.el.send.disabled = this.currentDialog?.encryption_mode !== 'server_encrypted';
            }
        }

        deleteMessage(message) {
            if (this.deleteConfirmation?.open) return;
            const dialog = document.createElement('dialog');dialog.className = 'messenger-delete-dialog';this.deleteConfirmation = dialog;
            dialog.setAttribute('aria-labelledby', 'messenger-delete-title');
            const title = document.createElement('h2');title.id = 'messenger-delete-title';title.textContent = 'Удалить сообщение?';
            const description = document.createElement('p');description.textContent = 'Выберите, у кого удалить сообщение. Это действие нельзя отменить.';
            dialog.append(title, description);
            let forAll = false;
            if (message.user?.uid === this.userUid) {
                const choices = document.createElement('fieldset');const legend = document.createElement('legend');legend.textContent = 'Область удаления';choices.append(legend);
                for (const [value, label] of [['self','Только у меня'],['all','У всех участников']]) {
                    const option = document.createElement('label');const input = document.createElement('input');input.type = 'radio';input.name = 'message-delete-scope';input.value = value;input.checked = value === 'self';input.addEventListener('change', () => {if (input.checked) forAll = value === 'all';});option.append(input, document.createTextNode(label));choices.append(option);
                }
                dialog.append(choices);
            } else description.textContent = 'Сообщение будет удалено только у вас. У остальных участников оно останется.';
            const status = document.createElement('p');status.setAttribute('role','status');dialog.append(status);
            const actions = document.createElement('div');actions.className = 'messenger-delete-dialog__actions';
            const cancel = document.createElement('button');cancel.type = 'button';cancel.textContent = 'Отмена';cancel.autofocus = true;cancel.addEventListener('click', () => window.wspace.modalMotion.closeDialog(dialog));
            const confirm = document.createElement('button');confirm.type = 'button';confirm.className = 'messenger-delete-dialog__confirm';confirm.textContent = 'Удалить';confirm.addEventListener('click', () => {
                if (this.sendEvent('MessangerSocket:delete_message', {message_uid:message.uid,for_all:forAll})) window.wspace.modalMotion.closeDialog(dialog);
                else status.textContent = 'Нет соединения. Сообщение не удалено. Повторите попытку после подключения.';
            });
            actions.append(cancel, confirm);dialog.append(actions);dialog.addEventListener('close', () => {dialog.remove();if (this.deleteConfirmation === dialog) this.deleteConfirmation = null;}, {once:true});pageScope.append(dialog);window.wspace.modalMotion.openDialog(dialog);
        }

        notifyTyping() {
            if (!this.currentDialog) return;
            if (!this.typingSent) {
                this.typingSent = this.sendEvent('MessangerSocket:user_typing', {
                    dialog_uid: this.currentDialog.uid
                });
            }
            window.clearTimeout(this.typingTimer);
            this.typingTimer = pageScope.setTimeout(() => this.stopTyping(), 1400);
        }

        stopTyping() {
            window.clearTimeout(this.typingTimer);
            if (this.typingSent && this.currentDialog) {
                this.sendEvent('MessangerSocket:stop_typing', {
                    dialog_uid: this.currentDialog.uid
                });
            }
            this.typingSent = false;
        }

        markCurrentRead() {
            if (!this.currentDialog || document.hidden || this.messages.length === 0) return;
            const last = this.messages[this.messages.length - 1];
            if (last.user?.uid === this.userUid) return;
            this.sendEvent('MessangerSocket:mark_read', {
                dialog_uid: this.currentDialog.uid,
                message_uid: last.uid
            });
        }

        loadOlder() {
            if (!this.currentDialog || !this.hasMore || this.messages.length === 0) return;
            this.sendEvent('MessangerSocket:load', {
                dialog_uid: this.currentDialog.uid,
                before_id: Number(this.messages[0].id)
            });
        }

        openNewChatDialog() {
            if (this.dialogSnapshotState !== 'loaded') {
                this.showToast('Сначала дождитесь загрузки существующих диалогов');
                void this.loadInitialDialogs();
                return;
            }
            if (!this.el.newChatDialog) return;
            this.el.newChatName.value = '';
            this.el.newChatDialog.querySelectorAll('.messenger-contact__checkbox').forEach((input) => {
                input.checked = false;
            });
            this.contactPicker?.reset();
            window.wspace.modalMotion.openDialog(this.el.newChatDialog);
        }

        closeNewChatDialog() {
            if (this.el.newChatDialog?.open) window.wspace.modalMotion.closeDialog(this.el.newChatDialog);
        }

        // Один интерфейс справочника для нового чата и редактирования группы.
        bindContactPicker(list, search, more, groupMode = false, onChange = () => {}) {
            if (!list || !search || !more) return null;
            let nextPage = Number(more.dataset.nextPage) || null;
            let term = '';
            let sequence = 0;
            let timer;
            const append = (user) => {
                const uid = String(user.uid || '');
                if (!uid || [...list.querySelectorAll('input[type="checkbox"]')].some(input => input.value === uid)) return;
                const label = document.createElement('label');
                label.className = 'messenger-contact' + (groupMode ? ' messenger-group-add-contact' : '');
                label.dataset.contactUid = uid;
                const input = document.createElement('input');
                input.type = 'checkbox';
                input.className = 'messenger-contact__checkbox' + (groupMode ? ' messenger-group-add-checkbox' : '');
                input.value = uid;
                const avatar = this.createAvatar(this.displayUser(user), 'messenger-avatar messenger-avatar--small', user);
                const identity = document.createElement('span');
                identity.className = 'messenger-contact__identity';
                const title = document.createElement('strong');
                title.textContent = this.displayUser(user);
                const sub = document.createElement('small');
                sub.textContent = '@' + (user.username || '');
                identity.append(title, sub);
                label.append(input, avatar, identity);
                list.append(label);
            };
            const load = async (page, replace) => {
                const request = ++sequence;
                more.disabled = true;
                try {
                    const query = new URLSearchParams({q:term,page:String(page)});
                    const response = await pageScope.fetch('/messenger/contacts?' + query.toString(), {headers:{Accept:'application/json'}});
                    const data = await response.json();
                    if (request !== sequence) return;
                    if (!response.ok || !data.success || !Array.isArray(data.items)) throw new Error('Не удалось загрузить пользователей');
                    if (replace) {
                        // Выбранные пользователи остаются доступны даже при новом поиске.
                        for (const row of list.querySelectorAll('.messenger-contact')) {
                            if (!row.querySelector('input:checked:not([disabled])')) row.remove();
                        }
                    }
                    list.querySelector('.messenger-contact-list__empty')?.remove();
                    for (const user of data.items) append(user);
                    if (!list.querySelector('.messenger-contact')) {
                        const empty = document.createElement('div');
                        empty.className = 'messenger-contact-list__empty';
                        empty.textContent = 'Нет доступных пользователей';
                        list.append(empty);
                    }
                    nextPage = Number.isInteger(data.next_page) ? data.next_page : null;
                    more.hidden = nextPage === null;
                    onChange();
                } catch (error) {
                    if (request === sequence) this.showToast(error.message || 'Не удалось загрузить пользователей');
                } finally {
                    if (request === sequence) more.disabled = false;
                }
            };
            search.addEventListener('input', () => {
                clearTimeout(timer);
                sequence++;
                more.disabled = true;
                timer = pageScope.setTimeout(() => {
                    term = search.value.trim().slice(0,100);
                    void load(1, true);
                }, 250);
            });
            more.addEventListener('click', () => {
                if (nextPage !== null && !more.disabled) void load(nextPage, false);
            });
            return {reset: () => {
                clearTimeout(timer);
                if (term === '' && search.value === '') return;
                search.value = '';
                term = '';
                void load(1, true);
            }};
        }

        createChat() {
            const selected = Array.from(
                this.el.newChatDialog.querySelectorAll('.messenger-contact__checkbox:checked')
            ).map((input) => input.value);

            if (selected.length === 0) {
                this.showToast('Выберите хотя бы одного участника');
                return;
            }

            const name = (this.el.newChatName.value || '').trim();
            const type = selected.length === 1 && !name ? 'private' : 'group';
            this.sendEvent('MessangerSocket:create_dialog', {
                type,
                participants: selected,
                name: name || null
            });
        }

        isMessageRead(message) {
            if (!this.currentDialog || message.user?.uid !== this.userUid) return false;
            const others = (this.currentDialog.participants || []).filter((member) => member.uid !== this.userUid);
            return others.some((member) => Number(this.readCursors.get(member.uid) || 0) >= Number(message.id));
        }

        focusRequestedMessage() {
            if (!this.requestedMessageUid || !this.currentDialog) return;
            if (this.requestedDialogUid && this.currentDialog.uid !== this.requestedDialogUid) return;

            const found = this.messages.some((message) => message.uid === this.requestedMessageUid);
            if (found) {
                const uid = this.requestedMessageUid;
                this.requestedMessageUid = '';
                this.requestedMessageAttempts = 0;
                requestAnimationFrame(() => this.scrollToMessage(uid));
                return;
            }

            if (this.hasMore && this.messages.length > 0 && this.requestedMessageAttempts < 8) {
                this.requestedMessageAttempts += 1;
                this.sendEvent('MessangerSocket:load', {
                    dialog_uid: this.currentDialog.uid,
                    before_id: Number(this.messages[0].id)
                });
                return;
            }

            this.requestedMessageUid = '';
            this.requestedMessageAttempts = 0;
            this.showToast('Исходное сообщение больше недоступно');
        }

        scrollToMessage(uid) {
            const node = Array.from(this.el.messageList.querySelectorAll('.messenger-message'))
                .find((element) => element.dataset.uid === uid);
            if (!node) return;
            node.scrollIntoView({ behavior: 'smooth', block: 'center' });
            node.classList.add('messenger-message--highlight');
            pageScope.setTimeout(() => node.classList.remove('messenger-message--highlight'), 1200);
        }

        scrollToBottom() {
            this.el.messageScroll.scrollTop = this.el.messageScroll.scrollHeight;
        }

        autosizeComposer() {
            const input = this.el.input;
            if (!input) return;
            const maxHeight = 120;
            input.style.height = 'auto';
            input.style.height = `${Math.min(input.scrollHeight, maxHeight)}px`;
            input.style.overflowY = input.scrollHeight > maxHeight ? 'auto' : 'hidden';
        }

        renderMessageText(container, value) {
            const text = String(value || '');
            const urlPattern = /https?:\/\/[^\s<>"']+/giu;
            let offset = 0;
            for (const match of text.matchAll(urlPattern)) {
                const index = Number(match.index || 0);
                if (index > offset) container.append(document.createTextNode(text.slice(offset, index)));

                let urlText = match[0];
                let trailing = '';
                while (/[),.!?;:]$/.test(urlText)) {
                    trailing = urlText.slice(-1) + trailing;
                    urlText = urlText.slice(0, -1);
                }

                try {
                    const url = new URL(urlText);
                    if (url.protocol === 'http:' || url.protocol === 'https:') {
                        const link = document.createElement('a');
                        link.href = url.href;
                        link.target = '_blank';
                        link.rel = 'noopener noreferrer';
                        link.textContent = urlText;
                        container.append(link);
                    } else {
                        container.append(document.createTextNode(urlText));
                    }
                } catch (_) {
                    container.append(document.createTextNode(urlText));
                }
                if (trailing) container.append(document.createTextNode(trailing));
                offset = index + match[0].length;
            }
            if (offset < text.length) container.append(document.createTextNode(text.slice(offset)));
        }

        createAvatar(title, className, user = null) {
            const avatar = document.createElement('span');
            avatar.className = className;
            this.setAvatar(avatar, title, user);
            return avatar;
        }

        renderAvatarFallback(element, title) {
            if (!element) return;
            element.replaceChildren();
            const value = (title || '?').trim();
            element.textContent = value ? Array.from(value)[0].toLocaleUpperCase('ru') : '?';
        }

        setAvatar(element, title, user = null) {
            if (!element) return;
            const avatarUrl = this.profileAvatarUrl(user);
            if (!avatarUrl) {
                this.renderAvatarFallback(element, title);
                return;
            }

            element.replaceChildren();
            const image = document.createElement('img');
            image.src = avatarUrl;
            image.alt = '';
            image.loading = 'lazy';
            image.addEventListener('error', () => this.renderAvatarFallback(element, title), { once: true });
            element.append(image);
        }

        readContactAvatarUrls() {
            const avatars = new Map();
            if (typeof document?.querySelectorAll !== 'function') return avatars;

            document.querySelectorAll('[data-contact-uid][data-contact-avatar-url]').forEach((element) => {
                const uid = String(element.dataset.contactUid || '').trim();
                const url = String(element.dataset.contactAvatarUrl || '').trim();
                if (uid && url && !avatars.has(uid)) avatars.set(uid, url);
            });
            return avatars;
        }

        profileAvatarUrl(user) {
            if (!this.canUseProfile) return '';

            const uid = String(user?.uid || '').trim();
            if (!uid) return '';

            const storedAvatar = String(user?.avatar || '').trim();
            if (storedAvatar && storedAvatar !== 'default_img') {
                const path = `/profile/avatar/${encodeURIComponent(uid)}`;
                return typeof window.wspace?.path === 'function' ? window.wspace.path(path) : path;
            }

            const contactAvatar = this.contactAvatarUrls.get(uid);
            if (contactAvatar) return contactAvatar;

            const defaultPath = '/assets/img/default_avatar.png';
            return typeof window.wspace?.path === 'function' ? window.wspace.path(defaultPath) : defaultPath;
        }

        configureProfileShortcut(user) {
            const active = this.canUseProfile && Boolean(user?.uid);
            [this.el.chatAvatar, this.el.chatIdentity].forEach((element) => {
                if (!element) return;
                element.classList.toggle('messenger-profile-shortcut', active);
                if (active) {
                    element.setAttribute('role', 'link');
                    element.setAttribute('tabindex', '0');
                    element.setAttribute('title', 'Открыть профиль пользователя');
                    element.dataset.profileUid = String(user.uid);
                    return;
                }
                element.removeAttribute('role');
                element.removeAttribute('tabindex');
                element.removeAttribute('title');
                delete element.dataset.profileUid;
            });
        }

        openCurrentProfile() {
            const uid = String(this.currentDialog?.partner?.uid || '').trim();
            if (!this.canUseProfile || !uid || this.currentDialog?.type !== 'private') return;
            const path = `/profile/user/${encodeURIComponent(uid)}`;
            const target = typeof window.wspace?.path === 'function' ? window.wspace.path(path) : path;
            pageScope.visit(target);
        }

        displayUser(user) {
            if (!user) return 'Пользователь';
            const name = `${user.firstname || ''} ${user.lastname || ''}`.trim();
            return name || user.username || 'Пользователь';
        }

        truncate(value, length) {
            const text = String(value || '').replace(/\s+/g, ' ').trim();
            return text.length > length ? `${text.slice(0, length - 1)}…` : text;
        }

        parseDate(value) {
            if (!value) return null;
            const normalized = String(value).replace(' ', 'T');
            const date = new Date(normalized);
            return Number.isNaN(date.getTime()) ? null : date;
        }

        formatMessageTime(value) {
            const date = this.parseDate(value);
            return date ? new Intl.DateTimeFormat('ru-RU', { hour: '2-digit', minute: '2-digit' }).format(date) : '';
        }

        formatListTime(value) {
            const date = this.parseDate(value);
            if (!date) return '';
            const today = new Date();
            if (date.toDateString() === today.toDateString()) return this.formatMessageTime(value);
            return new Intl.DateTimeFormat('ru-RU', { day: '2-digit', month: '2-digit' }).format(date);
        }

        dayKey(value) {
            const date = this.parseDate(value);
            return date ? `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}` : '';
        }

        formatDay(value) {
            const date = this.parseDate(value);
            if (!date) return '';
            const today = new Date();
            const yesterday = new Date();
            yesterday.setDate(today.getDate() - 1);
            if (date.toDateString() === today.toDateString()) return 'Сегодня';
            if (date.toDateString() === yesterday.toDateString()) return 'Вчера';
            return new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'long', year: 'numeric' }).format(date);
        }

        showToast(message) {
            let toast = document.getElementById('messenger-toast');
            if (!toast) {
                toast = document.createElement('div');
                toast.id = 'messenger-toast';
                toast.className = 'messenger-toast';
                pageScope.append(toast);
            }
            toast.textContent = message;
            toast.classList.add('messenger-toast--visible');
            window.clearTimeout(this.toastTimer);
            this.toastTimer = pageScope.setTimeout(() => toast.classList.remove('messenger-toast--visible'), 3200);
        }
    }

    pageScope.onInit( () => {
        const root = document.getElementById('messenger-app');
        if (!root) return;
        const app = new MessengerApp(root);
        window.wspace.messenger = app;
        pageScope.onDispose(() => {
            app.suspendTransportForUpdate();
            if (window.wspace.messenger === app) delete window.wspace.messenger;
        });
        app.init();
    });
})();
});
{/literal}
